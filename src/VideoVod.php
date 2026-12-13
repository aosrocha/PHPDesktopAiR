<?php
declare(strict_types=1);

final class VideoVod
{
    public const MAX_BYTES = 128 * 1024 * 1024;
    private const MAX_ITEMS = 500000;

    private static function publicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
        if (defined('FILTER_FLAG_GLOBAL_RANGE')) return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
        [$a,$b,$c] = array_map('intval', explode('.', $ip));
        return $a > 0 && $a < 224 && !($a === 100 && $b >= 64 && $b <= 127) &&
            !($a === 198 && in_array($b, [18,19], true)) && !($a === 192 && $b === 0 && $c === 0);
    }

    private static function url(string $url, bool $stream = false): ?array
    {
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || !filter_var($url, FILTER_VALIDATE_URL)) return null;
        $parts = parse_url($url);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), $stream ? ['http','https'] : ['https'], true) || empty($parts['host']) ||
            isset($parts['user']) || isset($parts['pass'])) return null;
        $host = strtolower($parts['host']);
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!self::publicIp($host)) return null;
        } elseif (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*$/D', $host) ||
            preg_match('/\.(?:localhost|local|internal|test|invalid|onion)$/D', $host)) {
            return null;
        }
        $parts['host'] = $host;
        return $parts;
    }

    /** Resolve a source once and pin it to a public IPv4 address for the request. */
    public static function pinned(string $url): array
    {
        $parsed = self::url($url,true);
        if (!$parsed) throw new FileManagerException('Origem de TV inválida.',400);
        $host = $parsed['host'];
        $addresses = filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) ? [$host] : gethostbynamel($host);
        if (!$addresses) throw new FileManagerException('A origem de TV não pôde ser resolvida.',502);
        foreach ($addresses as $address) {
            if (!self::publicIp($address)) throw new FileManagerException('A origem de TV precisa ter endereço público.',400);
        }
        $port = $parsed['port'] ?? (strtolower($parsed['scheme']) === 'https' ? 443 : 80);
        return [$parsed,$host . ':' . $port . ':' . $addresses[0]];
    }

    public static function download(string $url, ?string $caFile = null, ?string &$effectiveUrl = null,
        int $maxBytes = self::MAX_BYTES, int $seconds = 180, bool $standardPortsOnly = false)
    {
        if (!function_exists('curl_init')) throw new FileManagerException('Ative cURL no PHP para baixar a fonte.',503);
        $out = tmpfile();
        if ($out === false) throw new FileManagerException('Não foi possível preparar o arquivo temporário.',503);
        try {
            return self::downloadTo($url,$out,$caFile,$effectiveUrl,$maxBytes,$seconds,$standardPortsOnly);
        } catch (Throwable $error) {
            fclose($out);
            throw $error;
        }
    }

    private static function downloadTo(string $url,$out,?string $caFile,?string &$effectiveUrl,
        int $maxBytes,int $seconds,bool $standardPortsOnly)
    {
        $deadline = microtime(true) + $seconds;
        for ($redirect = 0; $redirect <= 3; $redirect++) {
            [$parts,$resolve] = self::pinned($url);
            $standardPort = strtolower($parts['scheme']) === 'https' ? 443 : 80;
            if ($standardPortsOnly && ($parts['port'] ?? $standardPort) !== $standardPort) {
                throw new FileManagerException('A descoberta requer portas HTTP e HTTPS padrão.',400);
            }
            $timeout = (int)ceil($deadline - microtime(true));
            if ($timeout <= 0) throw new FileManagerException('O download excedeu o tempo limite.',502);
            if (!rewind($out) || !ftruncate($out,0)) throw new FileManagerException('Não foi possível preparar o arquivo temporário.',503);
            $curl = curl_init($url);
            if ($curl === false) throw new FileManagerException('Não foi possível iniciar o download com cURL.',503);
            $bytes = 0;
            try {
                $options = [
                    CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>$timeout, CURLOPT_FOLLOWLOCATION=>false,
                    CURLOPT_PROTOCOLS=>CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_PROXY=>'',
                    CURLOPT_RESOLVE=>[$resolve], CURLOPT_ENCODING=>'',
                    CURLOPT_USERAGENT=>'PHPDesktopAiR/1.0',
                    CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use ($out,&$bytes,$maxBytes): int {
                        $bytes += strlen($chunk);
                        if ($bytes > $maxBytes) return 0;
                        return fwrite($out,$chunk) ?: 0;
                    },
                ];
                if ($caFile) $options[CURLOPT_CAINFO] = $caFile;
                curl_setopt_array($curl,$options);
                $ok = curl_exec($curl);
                $error = curl_errno($curl);
                $status = (int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
                $next = curl_getinfo($curl,CURLINFO_REDIRECT_URL);
            } finally {
                curl_close($curl);
            }
            if ($bytes > $maxBytes) throw new FileManagerException(
                $maxBytes === self::MAX_BYTES ? 'O arquivo excede o limite de 128 MiB.' : 'A resposta excede o limite da descoberta.',413
            );
            if ($ok === false) {
                $message = match ($error) {
                    60, 77 => 'O PHP/cURL não conseguiu validar o certificado HTTPS. Confira curl.cainfo no PHP ou ca_file em config/video-library.local.php.',
                    7 => 'O servidor do PHPDesktopAiR não conseguiu conectar à origem.',
                    28 => 'A origem excedeu o tempo limite para responder.',
                    23 => 'O servidor não conseguiu gravar o arquivo temporário do download.',
                    default => 'Falha de comunicação ao baixar o arquivo.',
                };
                throw new FileManagerException($message . ' (cURL ' . $error . ')',502);
            }
            if ($status === 200) {
                rewind($out);
                $effectiveUrl = $url;
                return $out;
            }
            if (in_array($status,[301,302,303,307,308],true)) {
                if (!is_string($next) || $next === '') throw new FileManagerException('A origem redirecionou sem informar um endereço válido (HTTP ' . $status . ').',502);

                if (strtolower($parts['scheme']) === 'https' && !str_starts_with(strtolower($next),'https://')) {
                    throw new FileManagerException('A origem redirecionou de HTTPS para uma conexão sem TLS.',502);
                }
                $url = $next;
                continue;
            }
            throw new FileManagerException('A origem não disponibilizou o arquivo (HTTP ' . $status . ').',502);
        }
        throw new FileManagerException('A origem excedeu o limite de redirecionamentos do download.',502);
    }

    /**
     * Consume one entry at a time so the full catalog never needs to fit in PHP memory.
     * The callback writes to an uncommitted catalog.
     */
    public static function scan($stream, string $base, callable $consume): int
    {
        $header = fgets($stream,8194);
        if ($header === false) throw new FileManagerException('O arquivo M3U/M3U8 está vazio.',400);
        if (str_starts_with($header, "\xef\xbb\xbf")) $header = substr($header,3);
        if (!preg_match('/^#EXTM3U(?:[ \t][^\r\n]*)?\r?\n?$/D',$header)) {
            throw new FileManagerException('O arquivo não tem um cabeçalho #EXTM3U válido.',400);
        }
        $source = $base === '' ? null : self::url($base,true);
        $ignored = 0;
        $accepted = 0;
        $entry = null;
        $bytes = ftell($stream);
        while (($line = fgets($stream,8194)) !== false) {
            $bytes += strlen($line);
            if ($bytes > self::MAX_BYTES) throw new FileManagerException('A lista excede o limite de 128 MiB.',413);
            if (strlen($line) === 8193 && !str_ends_with($line,"\n")) {
                throw new FileManagerException('A lista tem uma linha com mais de 8 KiB.',400);
            }
            if (!preg_match('//u',$line)) throw new FileManagerException('A lista contém texto fora da codificação UTF-8.',400);
            $line = trim($line);
            if (str_starts_with($line,'#EXT-X-')) {
                throw new FileManagerException('Um manifesto de reprodução HLS não pode ser importado como catálogo.',400);
            }
            if (str_starts_with($line,'#EXTINF:')) {
                $entry = self::entry(substr($line,8));
                continue;
            }
            if ($line === '' || $line[0] === '#' || $entry === null) continue;
            [$title,$attrs] = $entry;
            $entry = null;
            if ($source && str_starts_with($line,'//')) {
                $line = $source['scheme'] . ':' . $line;
            } elseif ($source && !str_contains($line, ':')) {
                $basePath = $source['path'] ?? '/';
                $port = isset($source['port']) ? ':' . $source['port'] : '';
                $line = $source['scheme'] . '://' . $source['host'] . $port
                    . (str_starts_with($line,'/') ? $line : rtrim(dirname($basePath), '/') . '/' . $line);
            }
            $url = self::url($line,true);
            $kind = $url ? self::kind($attrs,$url['path'] ?? '',$title) : '';
            if ($kind === '' || $title === '') { $ignored++; continue; }
            if (++$accepted > self::MAX_ITEMS) throw new FileManagerException('A lista tem mais de 500.000 entradas de vídeo.',413);
            $section = $kind === 'tv' ? 'tv' : 'vod';
            $id = hash('sha256',$section . ':' . $line);
            $hls = (bool)preg_match('/\.m3u8$/iD',$url['path'] ?? '') || preg_match('/(?:^|&)output=m3u8(?:&|$)/i',$url['query'] ?? '');
            $name = $season = '';
            if ($kind === 'series') {
                $name = trim($attrs['series-title'] ?? $attrs['show-title'] ?? '');
                $season = $attrs['season'] ?? '';
                if (preg_match('/^(.+?)[ ._-]+(?:S(\d{1,3})[ ._-]*E\d{1,4}|(\d{1,3})x\d{1,4})\b/iu',$title,$match)) {
                    if ($name === '') $name = trim($match[1]);
                    if ($season === '') $season = $match[2] !== '' ? $match[2] : $match[3];
                }
                if ($name === '') $name = $title;
                $season = preg_match('/^[0-9]{1,3}$/D',$season) ? (string)(int)$season : '0';
            }
            $group = self::short(trim($attrs['group-title'] ?? '')) ?: 'Sem categoria';
            $logo = trim($attrs['tvg-logo'] ?? '');
            if (str_starts_with($logo,'//')) $logo = 'https:' . $logo;
            if ($logo !== '' && self::url($logo,true) === null) $logo = '';
            $consume($section,$kind,$id,self::short($title),$line,(bool)$hls,self::short($name),$season,$group,$logo,self::short(trim($attrs['tvg-id'] ?? '')));
        }
        if (!feof($stream)) throw new FileManagerException('Não foi possível concluir a leitura da lista.',500);
        if (!$accepted) throw new FileManagerException('Nenhum filme, série ou canal de TV foi identificado na lista.',400);
        return $ignored;
    }

    private static function short(string $value): string
    {
        return preg_match('/^.{0,200}/us',$value,$match) ? $match[0] : '';
    }

    private static function entry(string $line): ?array
    {
        if (!preg_match('/^([^",]*(?:"[^"]*"[^",]*)*),(.*)$/sD',$line,$parts)) return null;
        preg_match_all('/([a-z0-9_-]+)\s*=\s*"([^"]*)"/i',$parts[1],$matches,PREG_SET_ORDER);
        $attrs = [];
        foreach ($matches as $match) $attrs[strtolower($match[1])] = trim($match[2]);
        $title = trim($parts[2]);
        if ($title === '') $title = $attrs['tvg-name'] ?? '';
        return [$title,$attrs];
    }

    private static function kind(array $attrs, string $path, string $title): string
    {
        $group = $attrs['group-title'] ?? '';
        $type = $attrs['tvg-type'] ?? $attrs['media-type'] ?? '';
        if (preg_match('/\b(?:radio|rádio)\b/iu',$type . ' ' . $group)) return '';
        if (preg_match('~(?:^|/)live(?:/|$)~i',$path) || preg_match('/^(?:tv|channel|canal|live)$/iu',$type)) return 'tv';
        if (preg_match('~(?:^|/)series(?:/|$)~i',$path) || preg_match('/^(?:series|episode)$/i',$type)) return 'series';
        if (preg_match('~(?:^|/)movies?(?:/|$)~i',$path) || preg_match('/^movies?$/i',$type)) return 'movies';
        if (preg_match('/\b(?:live|ao vivo|canais|channels|linear)\b/iu',$type . ' ' . $group) ||
            preg_match('/^tv\s*(?:[|:–-]|$)/iu',$group)) return 'tv';
        if (preg_match('/\b(?:séries?|series?|episodes?|tv shows?|animes?)\b/iu',$group . ' ' . $type) ||
            preg_match('/\b(?:S\d{1,3}E\d{1,4}|\d{1,3}x\d{1,4})\b/i',$title)) return 'series';
        if (preg_match('/\b(?:filmes?|movies?|cinema|películas?|peliculas?)\b/iu',$group . ' ' . $type)) return 'movies';
        return '';
    }

    public static function items(array $catalog, string $path, string $section): array
    {
        $folder = static fn(string $path,string $name): array => ['path'=>$path,'name'=>$name,'folder'=>true];
        $videos = static fn(array $entries): array => array_map(
            static fn(array $entry): array => ['path'=>$entry['id'],'name'=>$entry['name'],'folder'=>false],$entries);
        if ($section === 'tv') {
            if ($path !== '') throw new FileManagerException('Seção de TV indisponível.',404);
            return $videos($catalog['channels'] ?? []);
        }
        if ($path === '') {
            $sections = [];
            if (!empty($catalog['movies'])) $sections[] = $folder('movies','Filmes');
            if (!empty($catalog['series'])) $sections[] = $folder('series','Séries');
            return $sections;
        }
        if ($path === 'movies') return $videos($catalog['movies'] ?? []);
        if ($path === 'series') {
            $result = [];
            foreach ($catalog['series'] ?? [] as $id=>$show) $result[] = $folder('series/'.$id,$show['name']);
            usort($result,static fn(array $a,array $b): int => strnatcasecmp($a['name'],$b['name']));
            return $result;
        }
        $parts = explode('/',$path);
        $show = $parts[0] === 'series' ? ($catalog['series'][$parts[1] ?? ''] ?? null) : null;
        if ($show && count($parts) === 2) {
            $seasons = array_keys($show['seasons']);
            sort($seasons,SORT_NUMERIC);
            return array_map(static fn($n): array => $folder($path.'/'.$n,$n ? 'Temporada '.$n : 'Episódios'),$seasons);
        }
        if ($show && count($parts) === 3 && isset($show['seasons'][$parts[2]])) return $videos($show['seasons'][$parts[2]]);
        throw new FileManagerException('Pasta VOD indisponível.',404);
    }
}
