<?php
declare(strict_types=1);

final class KaraokeYoutube
{
    public static function isVideoId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/D',$id) === 1;
    }

    public static function preview(mixed $link): array
    {
        $url = is_string($link) && strlen($link)<=1024 ? parse_url(trim($link)) : false;
        $host = strtolower($url['host'] ?? '');
        $path = $url['path'] ?? '';
        if (!in_array($url['scheme'] ?? '',['http','https'],true) ||
            !in_array($host,['youtube.com','www.youtube.com','m.youtube.com','youtu.be'],true) ||
            (isset($url['user']) || isset($url['pass']))) {
            throw new FileManagerException('Informe um link de vídeo ou playlist do YouTube.',400);
        }
        parse_str($url['query'] ?? '',$params);
        $video = $host === 'youtu.be' ? trim($path,'/') : ($params['v'] ?? null);
        if (preg_match('~^/(?:shorts|live|embed)/([A-Za-z0-9_-]{11})/?$~D',$path,$matches)) $video=$matches[1];
        $playlist = $params['list'] ?? null;
        if ($path === '/playlist' || (!self::isVideoId($video) && $playlist !== null)) {
            if (!is_string($playlist) || !preg_match('/^[A-Za-z0-9_-]{2,128}$/D',$playlist)) {
                throw new FileManagerException('O link não contém um código de playlist válido.',400);
            }
            return self::playlist($playlist);
        }
        if (!self::isVideoId($video)) throw new FileManagerException('O link não contém um vídeo válido.',400);
        $config=self::config();
        $label='';
        if (!empty($config['youtube_api_key'])) {
            $data=self::get('videos',['part'=>'snippet,status','id'=>$video],$config);
            $item=$data['items'][0] ?? null;
            if (!$item || ($item['status']['embeddable'] ?? null)===false) {
                throw new FileManagerException('O vídeo está indisponível ou não permite reprodução incorporada.',400);
            }
            $label=(string)($item['snippet']['title'] ?? '');
        }
        return ['items'=>[['id'=>$video,'label'=>$label]],'hasMore'=>false];
    }

    private static function config(): array
    {
        $file=dirname(__DIR__).'/config/music.local.php';
        return is_file($file) ? require $file : [];
    }

    private static function playlist(string $id): array
    {
        $config=self::config();
        if (empty($config['youtube_api_key'])) {
            throw new FileManagerException('Configure youtube_api_key em config/music.local.php para consultar playlists.',503);
        }
        $items=[];
        $page='';
        for ($i=0;$i<3;$i++) {
            $params=['part'=>'snippet','playlistId'=>$id,'maxResults'=>50];
            if ($page!=='') $params['pageToken']=$page;
            $data=self::get('playlistItems',$params,$config);
            foreach ($data['items'] ?? [] as $row) {
                $snippet=$row['snippet'] ?? [];
                $video=$snippet['resourceId']['videoId'] ?? null;
                $title=$snippet['title'] ?? '';
                if (self::isVideoId($video) && !in_array($title,['Private video','Deleted video'],true)) {
                    $items[$video]=['id'=>$video,'label'=>$title];
                }
            }
            $page=$data['nextPageToken'] ?? '';
            if ($page==='') break;
        }
        return ['items'=>array_values($items),'hasMore'=>$page!==''];
    }

    private static function get(string $endpoint,array $params,array $config): array
    {
        if (!function_exists('curl_init')) throw new FileManagerException('Habilite cURL para consultar o YouTube.',503);
        $params['key']=$config['youtube_api_key'];
        $request=curl_init('https://www.googleapis.com/youtube/v3/'.$endpoint.'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
        $body='';
        $options=[
            CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>6,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$body): int {
                if (strlen($body)+strlen($chunk)>1024*1024) return 0;
                $body.=$chunk;
                return strlen($chunk);
            },
        ];
        if (is_string($config['ca_file'] ?? null) && $config['ca_file']!=='') $options[CURLOPT_CAINFO]=$config['ca_file'];
        curl_setopt_array($request,$options);
        $ok=curl_exec($request);
        $status=(int)curl_getinfo($request,CURLINFO_RESPONSE_CODE);
        $result=json_decode($body,true);
        if (!$ok || $status!==200 || !is_array($result)) {
            throw new FileManagerException('Consulta ao YouTube indisponível. Confira a chave e se o conteúdo é público.',503);
        }
        return $result;
    }
}
