<?php
declare(strict_types=1);

final class VideoLibrary
{
    public const KINDS = ['movies'=>'Filmes','series'=>'Séries','anime'=>'Animes','clips'=>'Clipes','private'=>'XXX','home-videos'=>'Vídeos Caseiros'];
    private const VIDEO = ['mp4','m4v','webm','ogv','mov','mkv'];

    public function __construct(private PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS video_library_metadata (
            item_id CHAR(64) PRIMARY KEY, payload TEXT NOT NULL
        )');
    }

    public static function kind(mixed $kind): string
    {
        if (!is_string($kind) || !isset(self::KINDS[$kind])) throw new FileManagerException('Biblioteca inválida.', 400);
        return $kind;
    }

    /** Resolve an existing item against the configured root and its canonical local path. */
    public static function item(FileManager $fm, int $user, string $root, string $relative): array
    {
        if ($root === '' || strlen($relative) > 4096 || str_contains($relative, chr(92)) ||
            preg_match('/[\x00-\x1f]/', $relative) || ($relative !== '' &&
            array_intersect(explode('/', $relative), ['', '.', '..']))) {
            throw new FileManagerException('Item indisponível na biblioteca.', 404);
        }
        $vpath = $root . ($relative === '' ? '' : '/' . $relative);
        $base = AppLibraryFolders::directory($fm, $user, $root);
        [$location, , $path] = $fm->resolveVirtualPath($vpath, $user);
        $resolved = realpath($path);
        $expected = rtrim($base, '/' . chr(92)) . ($relative === '' ? '' : '/' . $relative);
        if ($resolved === false || !is_readable($resolved) ||
            AppLibraryFolders::comparable($resolved) !== AppLibraryFolders::comparable($expected)) {
            throw new FileManagerException('Item indisponível na biblioteca.', 404);
        }
        if (!is_dir($resolved) && (!is_file($resolved) || !self::video($resolved))) {
            throw new FileManagerException('Selecione um vídeo ou uma pasta.', 415);
        }
        return [$location,$resolved,$vpath];
    }

    private static function video(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::VIDEO, true);
    }

    private static function id(string $kind, string $path): string
    {
        return hash('sha256', $kind . ':' . AppLibraryFolders::comparable($path));
    }

    public static function artwork(string $item): ?array
    {
        $folder = is_dir($item);
        $prefix = $folder ? rtrim($item, '/' . chr(92)) . '/' : dirname($item) . '/' . pathinfo($item, PATHINFO_FILENAME);
        $names = $folder ? ['cover.png','cover.jpg','cover.jpeg','cover.webp','poster.jpg','poster.png','poster.webp','folder.jpg','folder.png'] :
            ['.jpg','.png','.jpeg','.webp','.poster.jpg','.cover.png'];
        foreach ($names as $name) {
            $path = $prefix . $name;
            $real = realpath($path);
            if ($real === false || is_link($path) || !is_file($real) || !is_readable($real) ||
                AppLibraryFolders::comparable($real) !== AppLibraryFolders::comparable($path)) continue;
            $info = @getimagesize($real);
            if ($info !== false && in_array($info['mime'], ['image/png','image/jpeg','image/webp'], true) &&
                $info[0] <= 6000 && $info[1] <= 6000 && filesize($real) <= 10 * 1024 * 1024) return [$real,$info['mime']];
        }
        return null;
    }

    public function listing(string $kind, object $location, string $directory, string $vpath, string $relative): array
    {
        $handle = @opendir($directory);
        if ($handle === false) throw new FileManagerException('Não foi possível ler esta pasta.', 403);
        $items = [];
        $scanned = 0;
        try {
            while (($name = readdir($handle)) !== false && ++$scanned <= 10000) {
                if ($name === '.' || $name === '..' || !preg_match('//u', $name) || str_contains($name, chr(92)) ||
                    preg_match('/[\x00-\x1f]/', $name)) continue;
                $candidate = rtrim($directory, '/' . chr(92)) . '/' . $name;
                $real = realpath($candidate);
                if ($real === false || is_link($candidate) || !is_readable($real) ||
                    AppLibraryFolders::comparable($real) !== AppLibraryFolders::comparable($candidate)) continue;
                $dir = is_dir($real);
                if (!$dir && (!is_file($real) || !self::video($name) || !$location->acceptsFile($name))) continue;
                $path = ($relative === '' ? '' : $relative . '/') . $name;
                $key = self::id($kind, $vpath . '/' . $name);
                $items[$key] = ['path'=>$path, 'name'=>$dir ? $name : pathinfo($name, PATHINFO_FILENAME),
                    'folder'=>$dir, 'cover'=>self::artwork($real) !== null, 'canEdit'=>!$location->isReadOnly(),
                    'modified'=>@filemtime($real) ?: null, 'details'=>[]];
            }
        } finally {
            closedir($handle);
        }
        foreach (array_chunk(array_keys($items), 200) as $ids) {
            $query = $this->db->prepare('SELECT item_id,payload FROM video_library_metadata WHERE item_id IN (' .
                implode(',', array_fill(0,count($ids),'?')) . ')');
            $query->execute($ids);
            foreach ($query->fetchAll(PDO::FETCH_KEY_PAIR) as $key=>$json) {
                $items[$key]['details'] = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            }
        }
        uasort($items, static fn(array $a,array $b): int => ($b['folder'] <=> $a['folder']) ?: strnatcasecmp($a['name'],$b['name']));
        return ['items'=>array_values($items), 'partial'=>$scanned > 10000];
    }

    private static function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || strlen($value) > $limit || !preg_match('//u', $value) || str_contains($value, "\0")) {
            throw new FileManagerException('Informe dados de catálogo válidos.', 400);
        }
        return trim($value);
    }

    public function save(string $kind, string $path, array $data): array
    {
        $fields = [];
        foreach (['title'=>500,'year'=>48,'genre'=>500,'plot'=>12000,'artist'=>500,'imdb'=>20,'anidb'=>12,'poster'=>2048] as $key=>$limit) {
            $fields[$key] = self::text($data[$key] ?? '', $limit);
        }
        if (($fields['imdb'] !== '' && !preg_match('/^tt[0-9]{7,12}$/D', $fields['imdb'])) ||
            ($fields['anidb'] !== '' && !preg_match('/^[0-9]{1,10}$/D', $fields['anidb']))) {
            throw new FileManagerException('Informe identificadores válidos de IMDb ou AniDB.', 400);
        }
        if ($fields['poster'] !== '') {
            $url = parse_url($fields['poster']);
            if (!$url || ($url['scheme'] ?? '') !== 'https' ||
                !in_array(strtolower($url['host'] ?? ''), ['m.media-amazon.com','ia.media-imdb.com','cdn.anidb.net'], true) ||
                isset($url['user']) || isset($url['pass']) || isset($url['port'])) {
                throw new FileManagerException('Use uma capa local ou uma imagem da fonte de catálogo.', 400);
            }
        }
        $query = $this->db->prepare('REPLACE INTO video_library_metadata (item_id,payload) VALUES (?,?)');
        $query->execute([self::id($kind,$path),json_encode($fields,JSON_THROW_ON_ERROR)]);
        return $fields;
    }
}
