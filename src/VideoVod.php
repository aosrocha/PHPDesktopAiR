<?php
declare(strict_types=1);

final class VideoVod
{
    public const MAX_BYTES = 4 * 1024 * 1024;
    private const MAX_ITEMS = 10000;

    private static function publicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
        if (defined('FILTER_FLAG_GLOBAL_RANGE')) return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
        [$a,$b,$c] = array_map('intval', explode('.', $ip));
        return $a > 0 && $a < 224 && !($a === 100 && $b >= 64 && $b <= 127) &&
            !($a === 198 && in_array($b, [18,19], true)) && !($a === 192 && $b === 0 && $c === 0);
    }

    private static function url(string $url): ?array
    {
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || !filter_var($url, FILTER_VALIDATE_URL)) return null;
        $parts = parse_url($url);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) ||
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

    public static function download(string $url, ?string $caFile = null): string
    {
        $parsed = self::url($url);
        if (!$parsed || ($parsed['port'] ?? 443) !== 443 || isset($parsed['fragment'])) {
            throw new FileManagerException('Informe uma URL HTTPS pública na porta 443.', 400);
        }
        if (!function_exists('curl_init')) throw new FileManagerException('Ative cURL para importar uma lista online.', 503);
        $host = $parsed['host'];
        $addresses = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? [$host] : gethostbynamel($host);
        if (!$addresses) throw new FileManagerException('A origem da lista não pôde ser resolvida.', 400);
        foreach ($addresses as $address) {
            if (!self::publicIp($address)) throw new FileManagerException('A origem da lista precisa ter endereço público.', 400);
        }
        $body = '';
        $curl = curl_init($url);
        $options = [
            CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>15, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_PROXY=>'', CURLOPT_RESOLVE=>[$host . ':443:' . $addresses[0]], CURLOPT_ENCODING=>'',
            CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($caFile !== null && $caFile !== '') $options[CURLOPT_CAINFO] = $caFile;
        curl_setopt_array($curl,$options);
        $ok = curl_exec($curl);
        $status = curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($ok === false || $status !== 200) {
            throw new FileManagerException('Não foi possível baixar a lista. Use o endereço HTTPS final de uma lista de até 4 MiB.', 502);
        }
        return $body;
    }

    public static function parse(string $text, string $base = ''): array
    {
        $text = str_starts_with($text, "\xef\xbb\xbf") ? substr($text, 3) : $text;
        if (strlen($text) > self::MAX_BYTES || !preg_match('//u', $text) ||
            !preg_match('/^#EXTM3U(?:[ \t][^\r\n]*)?(?:\r?\n|$)/D', $text) ||
            preg_match('/^#EXT-X-/m', $text)) {
            throw new FileManagerException('Envie um catálogo M3U/M3U8 em UTF-8. Um manifesto HLS avulso não é um catálogo.', 400);
        }
        $source = $base === '' ? null : self::url($base);
        $movies = [];
        $series = [];
        $channels = [];
        $links = [];
        $ignored = 0;
        $entry = null;
        for ($line = strtok($text, "\n"); $line !== false; $line = strtok("\n")) {
            $line = trim($line);
            if (str_starts_with($line,'#EXTINF:')) {
                $entry = strlen($line) <= 8192 ? self::entry(substr($line,8)) : null;
                continue;
            }
            if ($line === '' || $line[0] === '#' || $entry === null) continue;
            [$title,$attrs] = $entry;
            $entry = null;
            if ($source && !str_contains($line, '://') && !str_starts_with($line,'//') && !str_contains($line, ':')) {
                $basePath = $source['path'] ?? '/';
                $line = 'https://' . $source['host'] . (str_starts_with($line,'/') ? $line : rtrim(dirname($basePath), '/') . '/' . $line);
            }
            $url = self::url($line);
            $kind = $url ? self::kind($attrs,$url['path'] ?? '',$title) : '';
            if ($kind === '' || $title === '') { $ignored++; continue; }
            $section = $kind === 'tv' ? 'tv' : 'vod';
            $id = hash('sha256', $section . ':' . $line);
            if (isset($links[$id])) continue;
            if (count($links) >= self::MAX_ITEMS) throw new FileManagerException('A lista tem mais de 10.000 vídeos. Divida-a antes de importar.',413);
            $path = $url['path'] ?? '';
            $hls = (bool)preg_match('/\.m3u8$/iD',$path) || preg_match('/(?:^|&)output=m3u8(?:&|$)/i',$url['query'] ?? '');
            $links[$id] = ['url'=>$line,'hls'=>(bool)$hls,'section'=>$section];
            $info = ['id'=>$id,'name'=>self::short($title)];
            if ($kind === 'tv') {
                $channels[] = $info;
                continue;
            }
            if ($kind === 'movies') {
                $movies[] = $info;
                continue;
            }
            $name = trim($attrs['series-title'] ?? $attrs['show-title'] ?? '');
            $season = $attrs['season'] ?? '';
            if (preg_match('/^(.+?)[ ._-]+(?:S(\d{1,3})[ ._-]*E\d{1,4}|(\d{1,3})x\d{1,4})\b/iu',$title,$match)) {
                if ($name === '') $name = trim($match[1]);
                if ($season === '') $season = $match[2] !== '' ? $match[2] : $match[3];
            }
            if ($name === '') $name = $title;
            $key = hash('sha256', $name);
            $season = preg_match('/^[0-9]{1,3}$/D',$season) ? (string)(int)$season : '0';
            $series[$key]['name'] = self::short($name);
            $series[$key]['seasons'][$season][] = $info;
        }
        if (!$links) throw new FileManagerException('Nenhum filme, série ou canal de TV foi identificado. Confira os grupos e URLs HTTPS da lista.',400);
        return compact('movies','series','channels','links','ignored');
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
