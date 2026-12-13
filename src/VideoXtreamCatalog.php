<?php
declare(strict_types=1);

final class VideoXtreamCatalog
{
    private float $deadline;
    private int $bytes = 0;
    private int $entries = 0;

    public function __construct(
        private string $server,
        private string $username,
        private string $password,
        private ?string $caFile
    ) {
        $this->deadline = microtime(true) + 3300;
    }

    private function request(string $action = '', array $params = []): array
    {
        $remaining = (int)ceil($this->deadline - microtime(true));
        if ($remaining <= 0) throw new FileManagerException('A importação Xtream Codes excedeu o tempo limite.',504);
        $query = ['username'=>$this->username,'password'=>$this->password] + $params;
        if ($action !== '') $query['action'] = $action;
        $url = $this->server . '/player_api.php?' . http_build_query($query,'','&',PHP_QUERY_RFC3986);
        $effectiveUrl = null;
        $stream = VideoVod::download($url,$this->caFile,$effectiveUrl,VideoVod::MAX_BYTES,min(60,$remaining));
        try {
            try {
                $result = json_decode(stream_get_contents($stream),true,512,JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new FileManagerException('O provedor Xtream Codes retornou uma resposta que não é JSON.',502);
            }
            if (!is_array($result)) throw new FileManagerException('Resposta inválida do provedor Xtream Codes.',502);
            return $result;
        } finally {
            fclose($stream);
        }
    }

    public function playlist()
    {
        $auth = $this->request();
        if (!in_array($auth['user_info']['auth'] ?? null,[1,'1',true],true)) {
            throw new FileManagerException('O servidor Xtream Codes recusou o usuário ou a senha.',401);
        }
        $formats = $auth['user_info']['allowed_output_formats'] ?? [];
        $liveExtension = is_array($formats) && in_array('ts',$formats,true) &&
            !in_array('m3u8',$formats,true) ? 'ts' : 'm3u8';
        $stream = tmpfile();
        if ($stream === false) throw new FileManagerException('Não foi possível criar o catálogo temporário.',503);
        try {
            $this->write($stream,"#EXTM3U\n");
            foreach (['live'=>'get_live_streams','vod'=>'get_vod_streams','series'=>'get_series'] as $kind=>$action) {
                $categories = [];
                foreach ($this->request('get_' . $kind . '_categories') as $category) {
                    if (is_array($category) && is_scalar($category['category_id'] ?? null)) {
                        $categories[(string)$category['category_id']] = self::text($category['category_name'] ?? '');
                    }
                }
                $items = $this->request($action);
                if (!array_is_list($items)) throw new FileManagerException('O provedor retornou um catálogo Xtream Codes inválido.',502);
                foreach ($items as $item) {
                    if (!is_array($item)) continue;
                    $category = $item['category_id'] ?? null;
                    $group = is_scalar($category) ? ($categories[(string)$category] ?? '') : '';
                    if ($kind === 'series') {
                        $this->series($stream,$item,$group);
                    } else {
                        $this->entry($stream,$kind === 'live' ? 'live' : 'movie',$item['stream_id'] ?? null,
                            $item['name'] ?? '',$group,$item['stream_icon'] ?? '',$item['epg_channel_id'] ?? '',
                            $kind === 'live' ? $liveExtension : ($item['container_extension'] ?? 'mp4'));
                    }
                }
                unset($items);
            }
            rewind($stream);
            return $stream;
        } catch (Throwable $error) {
            fclose($stream);
            throw $error;
        }
    }

    private function series($stream,array $item,string $group): void
    {
        $id = self::id($item['series_id'] ?? null);
        if ($id === null) return;
        $info = $this->request('get_series_info',['series_id'=>$id]);
        $title = self::text($item['name'] ?? '');
        foreach ($info['episodes'] ?? [] as $season=>$episodes) {
            if (!is_array($episodes)) continue;
            foreach ($episodes as $episode) {
                if (!is_array($episode)) continue;
                $this->entry($stream,'series',$episode['id'] ?? null,$episode['title'] ?? $title,$group,
                    $item['cover'] ?? '','',$episode['container_extension'] ?? 'mp4',$title,(string)$season);
            }
        }
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value)) return '';
        $value = trim(str_replace(["\r","\n",'"'],' ',$value));
        return preg_match('/^.{0,512}/us',$value,$match) ? $match[0] : '';
    }

    private static function id(mixed $value): ?string
    {
        return (is_int($value) || is_string($value)) && preg_match('/^[0-9]{1,20}$/D',(string)$value)
            ? (string)$value : null;
    }

    private function entry($stream,string $kind,mixed $id,mixed $name,string $group,mixed $logo,mixed $tvg,
        mixed $ext,string $show = '',string $season = ''): void
    {
        $id = self::id($id);
        $name = self::text($name);
        if ($id === null || $name === '' || str_starts_with($name,'#')) return;
        if (++$this->entries > 500000) throw new FileManagerException('A lista tem mais de 500.000 entradas de vídeo.',413);
        $ext = is_string($ext) && preg_match('/^[a-z0-9]{1,8}$/iD',$ext) ? $ext : 'mp4';
        $url = $this->server . '/' . $kind . '/' . rawurlencode($this->username) . '/' .
            rawurlencode($this->password) . '/' . $id . '.' . $ext;
        $metadata = ' group-title="' . $group . '" tvg-logo="' . self::text($logo) .
            '" tvg-id="' . self::text($tvg) . '" series-title="' . $show . '" season="' . self::text($season) . '"';
        $this->write($stream,'#EXTINF:-1' . $metadata . ',' . $name . "\n" . $url . "\n");
    }

    private function write($stream,string $text): void
    {
        $length = strlen($text);
        $this->bytes += $length;
        if ($this->bytes > VideoVod::MAX_BYTES) throw new FileManagerException('A lista excede o limite de 128 MiB.',413);
        if (fwrite($stream,$text) !== $length) throw new FileManagerException('Não foi possível gravar o catálogo temporário.',503);
    }
}
