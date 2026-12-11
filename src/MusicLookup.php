<?php
declare(strict_types=1);

final class MusicLookup
{
    public static function discogs(string $artist, string $title): array
    {
        $file = dirname(__DIR__).'/config/music.local.php';
        $config = is_file($file) ? require $file : [];
        $token = $config['discogs_token'] ?? '';
        if (!is_string($token) || !preg_match('/^[a-zA-Z0-9_-]+$/D',$token)) return ['enabled'=>false,'results'=>[]];
        if (!function_exists('curl_init')) throw new FileManagerException('Habilite a extensão cURL para consultar o Discogs.',503);
        $url = 'https://api.discogs.com/database/search?'.http_build_query([
            'type'=>'release','artist'=>$artist,'track'=>$title,'per_page'=>8,
        ],'','&',PHP_QUERY_RFC3986);
        $request = curl_init($url);
        $body = '';
        $options = [
            CURLOPT_USERAGENT=>'PHPDesktopAiR/1.0 (+https://github.com/aosrocha/PHPFileMan)',
            CURLOPT_HTTPHEADER=>['Authorization: Discogs token='.$token,'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>8, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$body): int {
                if (strlen($body)+strlen($chunk)>512*1024) return 0;
                $body.=$chunk;
                return strlen($chunk);
            },
        ];
        if (is_string($config['ca_file'] ?? null) && $config['ca_file'] !== '') $options[CURLOPT_CAINFO]=$config['ca_file'];
        curl_setopt_array($request,$options);
        $ok=curl_exec($request);
        $status=(int)curl_getinfo($request,CURLINFO_RESPONSE_CODE);
        if (!$ok || $status!==200) {
            throw new FileManagerException($status===429 ? 'Limite de consultas do Discogs atingido. Tente novamente mais tarde.' :
                'Consulta ao Discogs indisponível. Confira o token e a configuração do cURL.',503);
        }
        $decoded=json_decode($body,true);
        if (!is_array($decoded['results'] ?? null)) throw new FileManagerException('O Discogs retornou uma resposta inválida.',503);
        $results=[];
        foreach ($decoded['results'] as $row) {
            $id=$row['id'] ?? null;
            if (!is_int($id) || $id<1 || !is_string($row['title'] ?? null)) continue;
            $results[]=['label'=>$row['title'],'year'=>(string)($row['year'] ?? ''),'url'=>'https://www.discogs.com/release/'.$id];
        }
        return ['enabled'=>true,'results'=>$results];
    }
}
