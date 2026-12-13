<?php
declare(strict_types=1);

final class WebAppCatalog
{
    public function __construct(private PDO $db)
    {
        $db->exec("CREATE TABLE IF NOT EXISTS desktop_web_apps (
            id CHAR(24) PRIMARY KEY, name VARCHAR(96) NOT NULL, description VARCHAR(240) NOT NULL,
            url VARCHAR(2048) NOT NULL, icon MEDIUMTEXT NOT NULL, favicon VARCHAR(2048) NOT NULL,
            open_mode VARCHAR(12) NOT NULL DEFAULT 'auto'
        )");
        if (!$this->hasOpenMode()) {
            try {
                $db->exec("ALTER TABLE desktop_web_apps ADD COLUMN open_mode VARCHAR(12) NOT NULL DEFAULT 'auto'");
            } catch (PDOException $error) {
                if (!$this->hasOpenMode()) throw $error;
            }
        }
    }

    private function hasOpenMode(): bool
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            return $this->db->query("SHOW COLUMNS FROM desktop_web_apps WHERE Field = 'open_mode'")->fetchColumn() !== false;
        }
        $columns = $this->db->query('PRAGMA table_info(desktop_web_apps)')->fetchAll(PDO::FETCH_ASSOC);
        return in_array('open_mode',array_column($columns,'name'),true);
    }

    public function apps(): array
    {
        return $this->db->query('SELECT id,name,description,url,icon,favicon,open_mode AS openMode FROM desktop_web_apps ORDER BY LOWER(name),id')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function save(array $data): void
    {
        $id = $data['id'] ?? '';
        $name = trim(is_string($data['name'] ?? null) ? $data['name'] : '');
        $description = trim(is_string($data['description'] ?? null) ? $data['description'] : '');
        $url = self::requiredUrl($data['url'] ?? null);
        $icon = $data['icon'] ?? '';
        $favicon = $data['favicon'] ?? '';
        $mode = $data['openMode'] ?? 'auto';
        if (!is_string($id) || ($id !== '' && !preg_match('/^[a-f0-9]{24}$/D',$id)) ||
            $name === '' || strlen($name) > 96 || strlen($description) > 240 ||
            !preg_match('//u',$name . $description) || !is_string($icon) || !is_string($favicon) || !in_array($mode,['auto','embedded','external'],true)) {
            throw new FileManagerException('Informe um nome e dados válidos para o aplicativo.',400);
        }
        if ($icon !== '') $icon = str_starts_with($icon,'data:') ? self::uploadedIcon($icon) : self::requiredUrl($icon);
        $favicon = $favicon === '' ? self::rootIcon($url) : self::requiredUrl($favicon);
        if ($id === '') {
            $stmt = $this->db->prepare('INSERT INTO desktop_web_apps (name,description,url,icon,favicon,open_mode,id) VALUES (?,?,?,?,?,?,?)');
            $id = bin2hex(random_bytes(12));
        } else {
            $stmt = $this->db->prepare('UPDATE desktop_web_apps SET name=?,description=?,url=?,icon=?,favicon=?,open_mode=? WHERE id=?');
        }
        $stmt->execute([$name,$description,$url,$icon,$favicon,$mode,$id]);
    }

    public function remove(mixed $id): void
    {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{24}$/D',$id)) {
            throw new FileManagerException('Aplicativo inválido.',400);
        }
        $stmt = $this->db->prepare('DELETE FROM desktop_web_apps WHERE id=?');
        $stmt->execute([$id]);
    }

    private static function requiredUrl(mixed $input): string
    {
        if (!is_string($input) || !self::validUrl(trim($input))) {
            throw new FileManagerException('Informe um endereço HTTP ou HTTPS sem credenciais.',400);
        }
        return trim($input);
    }

    private static function validUrl(string $url): bool
    {
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/',$url) || str_contains($url,chr(92)) ||
            !filter_var($url,FILTER_VALIDATE_URL)) return false;
        $parts = parse_url($url);
        return $parts !== false && in_array(strtolower($parts['scheme'] ?? ''),['https','http'],true) &&
            !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']);
    }

    private static function uploadedIcon(string $data): string
    {
        if (strlen($data) > 350000 || !preg_match('~^data:(image/(?:png|jpeg|webp));base64,([A-Za-z0-9+/=]+)$~D',$data,$parts)) {
            throw new FileManagerException('Use um ícone PNG, JPEG ou WebP de até 256 KiB.',400);
        }
        $bytes = base64_decode($parts[2],true);
        $size = $bytes === false ? false : @getimagesizefromstring($bytes);
        if (!$size || strlen($bytes) > 256*1024 || $size['mime'] !== $parts[1] ||
            $size[0] < 1 || $size[1] < 1 || $size[0] > 512 || $size[1] > 512) {
            throw new FileManagerException('O ícone deve ter até 512 × 512 pixels e 256 KiB.',400);
        }
        return 'data:' . $parts[1] . ';base64,' . base64_encode($bytes);
    }

    private static function rootIcon(string $url): string
    {
        return VideoTvRelay::resolve($url,'/favicon.ico');
    }

    private static function reference(string $base,mixed $url): string
    {
        if (!is_string($url) || trim($url) === '') return '';
        $resolved = VideoTvRelay::resolve($base,trim($url));
        return self::validUrl($resolved) ? $resolved : '';
    }

    private static function text(mixed $value,int $limit): string
    {
        if (!is_string($value)) return '';
        $value = trim(preg_replace('/\s+/u',' ',$value) ?? '');
        $value = substr($value,0,$limit);
        while (preg_match('//u',$value) !== 1) $value = substr($value,0,-1);
        return $value;
    }

    public static function discover(mixed $input): array
    {
        $url = self::requiredUrl($input);
        $result = ['name'=>self::text(parse_url($url,PHP_URL_HOST),96),'description'=>'','icon'=>'',
            'favicon'=>self::rootIcon($url),'source'=>'favicon','notice'=>''];
        if (!class_exists(DOMDocument::class)) {
            $result['notice'] = 'O PHP não tem DOM. Você pode preencher os dados e enviar um ícone.';
            return $result;
        }
        try {
            $html = self::download($url,$effective,512*1024);
        } catch (FileManagerException $error) {
            $result['notice'] = str_ireplace('origem de TV','origem do site',$error->getMessage());
            return $result;
        }
        $page = new DOMDocument();
        if (!@$page->loadHTML('<meta charset="utf-8">' . $html,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return $result;
        $title = self::text($page->getElementsByTagName('title')->item(0)?->textContent,96);
        if ($title !== '') $result['name'] = $title;
        foreach ($page->getElementsByTagName('meta') as $meta) {
            if (strtolower($meta->getAttribute('name')) === 'description') {
                $result['description'] = self::text($meta->getAttribute('content'),240);
                break;
            }
        }
        $base = self::reference($effective,$page->getElementsByTagName('base')->item(0)?->getAttribute('href')) ?: $effective;
        $result['favicon'] = self::rootIcon($effective);
        $manifest = '';
        $favicon = '';
        foreach ($page->getElementsByTagName('link') as $link) {
            $relations = preg_split('/\s+/',strtolower(trim($link->getAttribute('rel')))) ?: [];
            if ($manifest === '' && in_array('manifest',$relations,true)) $manifest = self::reference($base,$link->getAttribute('href'));
            if ($favicon === '' && array_intersect(['icon','apple-touch-icon'],$relations)) {
                $favicon = self::reference($base,$link->getAttribute('href'));
            }
        }
        if ($favicon !== '') {
            $result['icon'] = $favicon;
        }
        if ($manifest !== '') {
            try {
                $data = json_decode(self::download($manifest,$manifestUrl,256*1024),true,32,JSON_THROW_ON_ERROR);
                if (is_array($data)) {
                    $name = self::text($data['name'] ?? null,96) ?: self::text($data['short_name'] ?? null,96);
                    $description = self::text($data['description'] ?? null,240);
                    if ($name !== '') $result['name'] = $name;
                    if ($description !== '') $result['description'] = $description;
                    $icon = self::manifestIcon($manifestUrl,$data['icons'] ?? null);
                    if ($icon !== '') {
                        $result['icon'] = $icon;
                        if ($favicon !== '') $result['favicon'] = $favicon;
                    }
                    if ($name !== '' || $description !== '' || $icon !== '') $result['source'] = 'manifest';
                }
            } catch (JsonException | FileManagerException) {
                $result['notice'] = 'O manifesto não pôde ser lido. Foram usados os dados disponíveis na página.';
            }
        }
        return $result;
    }

    private static function manifestIcon(string $base,mixed $icons): string
    {
        if (!is_array($icons)) return '';
        $best = '';
        $highest = -1;
        foreach ($icons as $entry) {
            if (!is_array($entry)) continue;
            $src = self::reference($base,$entry['src'] ?? null);
            if ($src === '') continue;
            $sizes = is_string($entry['sizes'] ?? null) ? $entry['sizes'] : '';
            $pixels = strtolower($sizes) === 'any' ? 512 : 1;
            if (preg_match_all('/\b(\d{1,4})x(\d{1,4})\b/i',$sizes,$matches)) {
                foreach ($matches[1] as $i=>$width) $pixels = max($pixels,min((int)$width,(int)$matches[2][$i],512));
            }
            $purpose = is_string($entry['purpose'] ?? null) ? $entry['purpose'] : 'any';
            $score = $pixels + (preg_match('/\bany\b/i',$purpose) ? 512 : 0);
            if ($score > $highest) {
                $best = $src;
                $highest = $score;
            }
        }
        return $best;
    }

    private static function download(string $url,?string &$effective,int $limit): string
    {
        $configPath = dirname(__DIR__) . '/config/video-library.local.php';
        $config = is_file($configPath) ? require $configPath : [];
        $stream = VideoVod::download($url,$config['ca_file'] ?? null,$effective,$limit,9,true);
        try {
            $data = stream_get_contents($stream);
            if ($data === false) throw new FileManagerException('Não foi possível ler a resposta.',502);
            return $data;
        } finally {
            fclose($stream);
        }
    }
}
