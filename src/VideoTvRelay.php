<?php
declare(strict_types=1);

final class VideoTvRelay
{
    private const MANIFEST_LIMIT = 2 * 1024 * 1024;

    public static function link(string $url, string $key): string
    {
        $encoded = rtrim(strtr(base64_encode($url), '+/', '-_'), '=');
        $expires = time() + 6 * 3600;
        $signature = hash_hmac('sha256', $expires . ':' . $encoded, $key);
        return '?' . http_build_query(['action'=>'videoTvRelay','resource'=>$encoded,'expires'=>$expires,'signature'=>$signature],
            '', '&', PHP_QUERY_RFC3986);
    }

    /** Some live providers publish both .ts and .m3u8 for the same numeric channel. */
    public static function alternatives(string $url, string $transport, string $key): array
    {
        $primary = ['relay'=>self::link($url,$key),'transport'=>$transport];
        if ($transport !== 'mpegts') return [$primary];
        $hls = preg_replace('~^(https?://[^?#]+/live/(?:[^/?#]+/){2}[0-9]+)\.ts(?=[?#]|$)~i','$1.m3u8',$url,1,$count);
        if ($count !== 1 || $hls === null) return [$primary];
        // A segmented stream can start even if the PHP handler buffers continuous responses.
        return [['relay'=>self::link($hls,$key),'transport'=>'hls'],$primary];
    }

    public static function authorizedUrl(array $args, string $key): string
    {
        $resource = $args['resource'] ?? null;
        $expires = $args['expires'] ?? null;
        $signature = $args['signature'] ?? null;
        if (!is_string($resource) || strlen($resource) > 2800 || !is_string($expires) ||
            !preg_match('/^\d{1,12}$/D',$expires) || (int)$expires < time() || !is_string($signature) ||
            strlen($signature) !== 64 || !hash_equals(hash_hmac('sha256',$expires . ':' . $resource,$key),$signature)) {
            throw new FileManagerException('Abra o canal novamente para continuar.',403);
        }
        $url = base64_decode(strtr($resource,'-_','+/'),true);
        if ($url === false) throw new FileManagerException('Endereço de TV inválido.',400);
        return $url;
    }

    public static function resolve(string $base, string $ref): string
    {
        if (preg_match('~^https?://~i',$ref)) return $ref;
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i',$ref)) return '';
        $parts = parse_url($base);
        if (str_starts_with($ref,'//')) return $parts['scheme'] . ':' . $ref;
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $path = $parts['path'] ?? '/';
        if (str_starts_with($ref,'?')) return $origin . $path . $ref;
        if (str_starts_with($ref,'/')) return $origin . $ref;
        $slash = strrpos($path,'/');
        return $origin . substr($path,0,$slash+1) . $ref;
    }

    public static function rewrite(string $body, string $url, string $key, string $endpoint = ''): string
    {
        if (!str_starts_with(ltrim($body,"\xef\xbb\xbf\r\n\t "), '#EXTM3U')) {
            throw new FileManagerException('A origem não enviou um manifesto HLS válido.',502);
        }
        $convert = static function (string $ref) use ($url,$key,$endpoint): string {
            $resolved = self::resolve($url,$ref);
            if ($resolved === '') throw new FileManagerException('O manifesto HLS usa um endereço incompatível.',415);
            return $endpoint . self::link($resolved,$key);
        };
        $lines = preg_split('/\r?\n/', $body);
        foreach ($lines as &$line) {
            $content = trim($line);
            if ($content === '') continue;
            if ($content[0] === '#') {
                $line = preg_replace_callback('/\bURI="([^"]+)"/',static fn(array $m): string => 'URI="'.$convert($m[1]).'"',$line);
            } else {
                $line = $convert($content);
            }
        }
        unset($line);
        return implode("\n",$lines);
    }

    public static function image(string $url,?string $caFile = null): void
    {
        if (!function_exists('curl_init')) throw new FileManagerException('O servidor não pode carregar a imagem.',503);
        [, $resolve] = VideoVod::pinned($url);
        $body = '';
        $curl = curl_init($url);
        $opts = [
            CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>8, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_PROXY=>'', CURLOPT_RESOLVE=>[$resolve], CURLOPT_ENCODING=>'',
            CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 2 * 1024 * 1024) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($caFile) $opts[CURLOPT_CAINFO] = $caFile;
        curl_setopt_array($curl,$opts);
        $ok = curl_exec($curl);
        $status = curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        $info = $ok !== false && $status === 200 && $body !== '' ? @getimagesizefromstring($body) : false;
        if (!$info || $info[0] > 4096 || $info[1] > 4096 ||
            !in_array($info['mime'],['image/jpeg','image/png','image/webp','image/gif'],true)) {
            http_response_code(204);
            return;
        }
        header('Content-Type: ' . $info['mime']);
        header('X-Content-Type-Options: nosniff');
        echo $body;
    }

    public static function sampleFormat(string $bytes): string
    {
        $trimmed = ltrim($bytes,"\xef\xbb\xbf\r\n\t ");
        if (str_starts_with($trimmed,'#EXTM3U')) return 'hls';
        if (preg_match('/^<(?:!doctype|html|\?xml)\b/i',$trimmed)) return 'text';
        $length = strlen($bytes);
        foreach ([188,192,204] as $size) {
            for ($start = 0; $start < $size && $start + 3 * $size < $length; $start++) {
                if ($bytes[$start] === "G" && $bytes[$start+$size] === "G" &&
                    $bytes[$start+2*$size] === "G" && $bytes[$start+3*$size] === "G") return 'mpegts';
            }
        }
        return $bytes === '' ? 'empty' : 'other';
    }

    public static function probe(string $url,?string $caFile = null): array
    {
        if (!function_exists('curl_init')) throw new FileManagerException('Ative cURL no PHP para diagnosticar a TV.',503);
        for ($redirect = 0; $redirect <= 3; $redirect++) {
            [, $resolve] = VideoVod::pinned($url);
            $curl = curl_init($url);
            $sample = '';
            $location = '';
            $opts = [
                CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>8, CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_PROXY=>'', CURLOPT_RESOLVE=>[$resolve], CURLOPT_ENCODING=>'',
                CURLOPT_USERAGENT=>'PHPDesktopAiR TV/1.0',
                CURLOPT_HEADERFUNCTION=>static function ($handle,string $line) use (&$location): int {
                    if (stripos($line,'Location:') === 0) $location = trim(substr($line,9));
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$sample): int {
                    $sample .= substr($chunk,0,max(0,65536-strlen($sample)));
                    return strlen($sample) >= 65536 ? 0 : strlen($chunk);
                },
            ];
            if ($caFile) $opts[CURLOPT_CAINFO] = $caFile;
            curl_setopt_array($curl,$opts);
            curl_exec($curl);
            $status = (int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
            $error = curl_errno($curl);
            curl_close($curl);
            if (in_array($status,[301,302,303,307,308],true) && $location !== '' && $redirect < 3) {
                $url = self::resolve($url,$location);
                continue;
            }
            return ['status'=>$status,'bytes'=>strlen($sample),'format'=>self::sampleFormat($sample),'timeout'=>$error === 28];
        }
        return ['status'=>0,'bytes'=>0,'format'=>'empty','timeout'=>false];
    }

    public static function send(string $url,string $key,?string $range,?string $caFile = null): void
    {
        if (!function_exists('curl_init')) throw new FileManagerException('Ative cURL no PHP para ver TV.',503);
        @set_time_limit(0);
        @ini_set('zlib.output_compression','0');
        if (function_exists('apache_setenv')) @apache_setenv('no-gzip','1');
        $range = is_string($range) && preg_match('/^bytes=(?:\d{1,15}-\d{0,15}|-\d{1,15})$/D',$range) ? $range : null;
        for ($redirect = 0; $redirect <= 3; $redirect++) {
            [$parsed,$resolve] = VideoVod::pinned($url);
            $curl = curl_init($url);
            $status = 0;
            $headers = [];
            $manifest = null;
            $sent = false;
            $body = '';
            $options = [
                CURLOPT_CONNECTTIMEOUT=>8, CURLOPT_TIMEOUT=>0, CURLOPT_LOW_SPEED_LIMIT=>32, CURLOPT_LOW_SPEED_TIME=>15,
                CURLOPT_BUFFERSIZE=>8192, CURLOPT_USERAGENT=>'PHPDesktopAiR TV/1.0',
                CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROXY=>'', CURLOPT_RESOLVE=>[$resolve],
                CURLOPT_ENCODING=>'', CURLOPT_NOPROGRESS=>false,
                CURLOPT_PROGRESSFUNCTION=>static fn(): int => connection_aborted() ? 1 : 0,
                CURLOPT_HEADERFUNCTION=>static function ($handle,string $line) use (&$status,&$headers): int {
                    if (preg_match('~^HTTP/\S+\s+(\d+)~i',$line,$m)) { $status = (int)$m[1]; $headers = []; }
                    elseif (str_contains($line,':')) {
                        [$name,$value] = explode(':',$line,2);
                        $headers[strtolower(trim($name))] = trim($value);
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$status,&$headers,&$manifest,&$sent,&$body,$parsed): int {
                    if (!in_array($status,[200,206],true)) return strlen($chunk);
                    if ($manifest === null) {
                        $body .= $chunk;
                        if (strlen($body) < 16) return strlen($chunk);
                        $mime = strtolower(explode(';',$headers['content-type'] ?? '')[0]);
                        $manifest = str_starts_with(ltrim($body,"\xef\xbb\xbf\r\n\t "),'#EXTM3U') ||
                            in_array($mime,['application/vnd.apple.mpegurl','application/x-mpegurl','audio/mpegurl','audio/x-mpegurl'],true) ||
                            (bool)preg_match('/\.m3u8$/iD',$parsed['path'] ?? '');
                        if (!$manifest) {
                            if (in_array($mime,['text/html','text/xml','application/json','application/xml'],true)) return 0;
                            http_response_code($status);
                            header('Content-Type: ' . (preg_match('/^(?:video|audio)\/[a-z0-9.+-]+$/D',$mime) ? $mime : 'application/octet-stream'));
                            header('X-Content-Type-Options: nosniff');
                            header('X-Accel-Buffering: no');
                            header('Cache-Control: private, no-store, no-transform');
                            if ($status === 206 && preg_match('/^bytes \d+-\d+\/(?:\d+|\*)$/D',$headers['content-range'] ?? '')) {
                                header('Content-Range: '.$headers['content-range']);
                            }
                            while (ob_get_level() > 0 && @ob_end_flush()) {}
                            $sent = true;
                            echo $body;
                            $body = '';
                            flush();
                            return connection_aborted() ? 0 : strlen($chunk);
                        }
                        return strlen($chunk);
                    }
                    if ($manifest) {
                        if (strlen($body) + strlen($chunk) > self::MANIFEST_LIMIT) return 0;
                        $body .= $chunk;
                    } else {
                        echo $chunk;
                        flush();
                    }
                    return connection_aborted() ? 0 : strlen($chunk);
                },
            ];
            if ($range !== null) $options[CURLOPT_HTTPHEADER] = ['Range: '.$range];
            if ($caFile) $options[CURLOPT_CAINFO] = $caFile;
            curl_setopt_array($curl,$options);
            $ok = curl_exec($curl);
            curl_close($curl);
            if ($sent) return;
            if (in_array($status,[301,302,303,307,308],true) && !empty($headers['location']) && $redirect < 3) {
                $url = self::resolve($url,$headers['location']);
                continue;
            }
            if ($status >= 400 && $status <= 599) {
                throw new FileManagerException('A origem do canal respondeu com HTTP '.$status.'.',$status);
            }
            if ($ok === false || !in_array($status,[200,206],true) || $body === '') {
                throw new FileManagerException('O canal não respondeu com um vídeo ou manifesto válido.',502);
            }
            if ($manifest) {
                $endpoint = $_SERVER['SCRIPT_NAME'] ?? '';
                if (!is_string($endpoint) || !preg_match('~^/(?!/)[a-zA-Z0-9_.%/-]+\.php$~D',$endpoint)) $endpoint = '';
                $body = self::rewrite($body,$url,$key,$endpoint);
                header('Content-Type: application/vnd.apple.mpegurl');
            } else {
                header('Content-Type: application/octet-stream');
            }
            header('X-Content-Type-Options: nosniff');
            echo $body;
            return;
        }
        throw new FileManagerException('A origem da TV excedeu o limite de redirecionamentos.',502);
    }
}
