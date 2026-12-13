<?php
declare(strict_types=1);

final class VideoMetadata
{
    private static function request(string $url, array $params, array $config): string
    {
        if (!function_exists('curl_init')) throw new FileManagerException('Ative cURL no PHP para importar metadados.', 503);
        $handle = curl_init($url . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
        $body = '';
        $opts = [
            CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>14, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_ENCODING=>'', CURLOPT_USERAGENT=>'PHPDesktopAiR Video Library/1.0',
            CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 4 * 1024 * 1024) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if (!empty($config['ca_file'])) $opts[CURLOPT_CAINFO] = $config['ca_file'];
        curl_setopt_array($handle, $opts);
        $ok = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($ok === false || $status !== 200) throw new FileManagerException('A fonte de metadados não respondeu com sucesso.', 502);
        return $body;
    }

    public static function lookup(string $kind, array $data, PDO $db, string $lockPath): array
    {
        $file = dirname(__DIR__) . '/config/video-library.local.php';
        $config = is_file($file) ? require $file : [];
        $query = $data['query'] ?? '';
        if (!is_string($query) || strlen($query) > 240 || trim($query) === '' || !preg_match('//u', $query)) {
            throw new FileManagerException('Informe um título ou identificador válido.', 400);
        }
        $query = trim($query);
        if (($data['provider'] ?? '') === 'anidb' && $kind === 'anime') {
            return self::anime($query, $config, $db, $lockPath);
        }
        if (($data['provider'] ?? '') !== 'imdb' || !in_array($kind,['movies','series','anime'],true)) throw new FileManagerException('Fonte indisponível nesta biblioteca.', 400);
        if (empty($config['omdb_key'])) throw new FileManagerException('Configure a chave OMDb em config/video-library.local.php.', 503);
        $params = preg_match('/^tt[0-9]{7,12}$/D', $query) ? ['i'=>$query]
            : ['t'=>$query,'type'=>$kind === 'movies' ? 'movie' : 'series'];
        if ($kind !== 'movies') {
            foreach (['Season'=>'season','Episode'=>'episode'] as $parameter=>$field) {
                $value = $data[$field] ?? '';
                if ($value === '') continue;
                if (!is_string($value) || !preg_match('/^[0-9]{1,4}$/D', $value)) {
                    throw new FileManagerException('Informe números válidos para temporada e episódio.',400);
                }
                $params[$parameter] = (int)$value;
            }
            if (isset($params['Episode']) && !isset($params['Season'])) {
                throw new FileManagerException('Informe a temporada para consultar um episódio.',400);
            }
        }
        $data = json_decode(self::request('https://www.omdbapi.com/', $params + ['apikey'=>$config['omdb_key'],'plot'=>'full'], $config),true);
        if (($data['Response'] ?? '') !== 'True') throw new FileManagerException('Título não encontrado. Confira o nome ou use um ID IMDb.', 404);
        $result = [];
        foreach (['Title'=>'title','Year'=>'year','Genre'=>'genre','Plot'=>'plot','imdbID'=>'imdb','Poster'=>'poster'] as $field=>$key) {
            if (is_string($data[$field] ?? null) && $data[$field] !== 'N/A') $result[$key] = $data[$field];
        }
        if (isset($params['Season']) && !isset($params['Episode']) && isset($data['Episodes'], $result['title'])) {
            $result['title'] .= ' · Temporada ' . $params['Season'];
        }
        if (isset($result['poster']) && !preg_match('~^https://(?:m\.media-amazon\.com|ia\.media-imdb\.com)/~i', $result['poster'])) {
            unset($result['poster']);
        }
        return $result;
    }

    private static function anime(string $id, array $config, PDO $db, string $lockPath): array
    {
        $client = $config['anidb_client'] ?? '';
        if (!is_string($client) || !preg_match('/^[a-z0-9_]{1,32}$/D', $client) || !function_exists('simplexml_load_string')) {
            throw new FileManagerException('Configure o cliente AniDB e ative SimpleXML no PHP.', 503);
        }
        if (!preg_match('/^[0-9]{1,10}$/D', $id)) throw new FileManagerException('Informe o número AniDB do anime.', 400);
        $db->exec('CREATE TABLE IF NOT EXISTS video_anidb_cache (anime_id VARCHAR(10) PRIMARY KEY, payload TEXT NOT NULL, checked_at BIGINT NOT NULL)');
        $lock = @fopen($lockPath, 'c+');
        if ($lock === false) throw new FileManagerException('Não foi possível preparar a consulta AniDB.', 503);
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) throw new FileManagerException('Já há uma consulta AniDB em andamento.', 429);
            $read = $db->prepare('SELECT payload FROM video_anidb_cache WHERE anime_id=? AND checked_at>?');
            $read->execute([$id,time() - 7 * 86400]);
            $cached = $read->fetchColumn();
            if ($cached !== false) return json_decode($cached, true, 512, JSON_THROW_ON_ERROR);
            if ((float)stream_get_contents($lock) > microtime(true) - 5) {
                throw new FileManagerException('Aguarde cinco segundos entre consultas AniDB.', 429);
            }
            rewind($lock);
            ftruncate($lock,0);
            fwrite($lock,(string)microtime(true));
            fflush($lock);
            $body = self::request('http://api.anidb.net:9001/httpapi',
                ['request'=>'anime','client'=>$client,'clientver'=>(int)($config['anidb_client_version'] ?? 1),'protover'=>1,'aid'=>$id],$config);
            if (stripos($body, '<!DOCTYPE') !== false) throw new FileManagerException('Resposta AniDB inválida.', 502);
            $xml = @simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET);
            if ($xml === false || $xml->getName() !== 'anime') throw new FileManagerException('O AniDB não retornou este anime.', 404);
            $titles = $xml->xpath('./titles/title[@type="main"]');
            $result = ['title'=>(string)($titles[0] ?? $xml->titles->title[0] ?? ''),
                'year'=>substr((string)$xml->startdate,0,4),'plot'=>(string)$xml->description,'anidb'=>$id];
            $picture = (string)$xml->picture;
            if (preg_match('/^[a-zA-Z0-9_.-]+\.(?:jpg|png|webp)$/D', $picture)) {
                $result['poster'] = 'https://cdn.anidb.net/images/main/' . $picture;
            }
            $save = $db->prepare('REPLACE INTO video_anidb_cache (anime_id,payload,checked_at) VALUES (?,?,?)');
            $save->execute([$id,json_encode($result,JSON_THROW_ON_ERROR),time()]);
            return $result;
        } finally {
            fclose($lock);
        }
    }
}
