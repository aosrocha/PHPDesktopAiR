<?php
declare(strict_types=1);

require_once __DIR__ . '/Mp3TagEditor.php';

final class MusicLibrary
{
    private const MAX_ENTRIES = 100000;
    private const MAX_TRACKS = 15000;
    private const MAX_FOLDERS = 4000;

    private static function supported(string $name): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['mp3','ogg'], true);
    }

    public static function personalFolder(FileManager $files, int $user, mixed $path, bool $allowHome = false): string
    {
        if ($path === '') return '';
        $home = '/pessoal-' . $user;
        if (!is_string($path) || (!($allowHome && $path === $home) && !str_starts_with($path, $home . '/'))) {
            throw new FileManagerException('Escolha uma subpasta da sua pasta pessoal.', 403);
        }
        $clean = AppLibraryFolders::setting($files, $user, $path);
        if ($clean !== $path || (!$allowHome && $clean === $home) ||
            array_intersect(explode('/', substr($clean, 1)), ['', '.', '..']) ||
            str_contains($path, chr(92))) {
            throw new FileManagerException('Escolha uma subpasta da sua pasta pessoal.', 400);
        }
        return $clean;
    }

    public static function lyrics(string $audio): array
    {
        $directory = dirname($audio);
        $name = pathinfo($audio, PATHINFO_FILENAME);
        $expected = $directory . '/' . $name . '.lrc';
        $resolved = realpath($expected);
        if ($resolved !== false && !is_link($expected) && is_file($resolved) &&
            AppLibraryFolders::comparable($expected) === AppLibraryFolders::comparable($resolved)) {
            $text = @file_get_contents($resolved, false, null, 0, 65537);
            if (is_string($text) && strlen($text) <= 65536 && preg_match('//u', $text) && trim($text) !== '') {
                return ['format'=>'lrc','text'=>$text];
            }
        }
        if (strtolower(pathinfo($audio, PATHINFO_EXTENSION)) === 'mp3') {
            try { return ['format'=>'text','text'=>Mp3TagEditor::lyrics($audio)]; }
            catch (FileManagerException $error) {
                if ($error->getCode() !== 415) throw $error;
            }
        }
        return ['format'=>'text','text'=>''];
    }

    private static function rootId(string $root): string
    {
        return hash('sha256', $root);
    }

    public static function requestedRoot(array $roots, string $id): string
    {
        foreach ($roots as $root) {
            if (self::rootId($root) === $id) return $root;
        }
        throw new FileManagerException('Playlist inicial indisponível.', 404);
    }

    public static function listing(FileManager $files, int $user, array $roots): array
    {
        $pending = [];
        $playlists = [];
        $order = [];
        $partial = false;
        foreach ($roots as $index=>$root) {
            try {
                $folder = AppLibraryFolders::directory($files, $user, $root);
                [$location, $relative] = $files->resolveVirtualPath($root, $user);
            } catch (FileManagerException) {
                $partial = true;
                continue;
            }
            $id = self::rootId($root);
            $order[$id] = $index;
            $title = $relative === '' ? $location->name : basename($relative);
            $playlists[] = ['root'=>$id, 'path'=>'', 'name'=>$title];
            $pending[] = [$folder, '', $title, $id, $location];
        }
        $pending = array_reverse($pending);
        $tracks = [];
        $entries = 0;

        while ($pending) {
            [$directory, $relative, $title, $rootId, $location] = array_pop($pending);
            if ($relative !== '') $playlists[] = ['root'=>$rootId, 'path'=>$relative, 'name'=>$title];
            $handle = @opendir($directory);
            if ($handle === false) {
                $partial = true;
                continue;
            }
            try {
                while (($name = readdir($handle)) !== false) {
                    if ($name === '.' || $name === '..') continue;
                    if (++$entries > self::MAX_ENTRIES || count($tracks) >= self::MAX_TRACKS ||
                        count($playlists) + count($pending) >= self::MAX_FOLDERS) {
                        $partial = true;
                        break 2;
                    }
                    if (!preg_match('//u', $name) || preg_match('/[\x00-\x1f]/', $name) || str_contains($name, chr(92))) continue;
                    $expected = rtrim($directory, '/' . chr(92)) . DIRECTORY_SEPARATOR . $name;
                    $resolved = realpath($expected);
                    if ($resolved === false || is_link($expected) ||
                        AppLibraryFolders::comparable($resolved) !== AppLibraryFolders::comparable($expected) ||
                        !is_readable($resolved)) continue;
                    $path = $relative === '' ? $name : $relative . '/' . $name;
                    if (is_dir($resolved)) {
                        $pending[] = [$resolved, $path, $name, $rootId, $location];
                    } elseif (is_file($resolved) && self::supported($name) && $location->acceptsFile($name)) {
                        $mp3 = strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'mp3';
                        $tags = $mp3 ? Mp3Tags::read($resolved) : [];
                        $tracks[] = ['root'=>$rootId, 'path'=>$path, 'name'=>$tags['title'] ?? $name,
                            'canEditTags'=>$mp3 && !$location->isReadOnly() && is_writable($resolved)] + $tags;
                    }
                }
            } finally {
                closedir($handle);
            }
        }
        $byPath = static fn(array $a, array $b): int => ($order[$a['root']] <=> $order[$b['root']]) ?: strnatcasecmp($a['path'], $b['path']) ?: strcmp($a['path'], $b['path']);
        usort($playlists, $byPath);
        usort($tracks, $byPath);
        return compact('playlists', 'tracks', 'partial');
    }

    private static function coverFile(string $directory): ?string
    {
        $expected = rtrim($directory, '/' . chr(92)) . '/cover.png';
        $resolved = realpath($expected);
        if ($resolved === false || is_link($expected) || !is_file($resolved) || !is_readable($resolved) ||
            AppLibraryFolders::comparable($resolved) !== AppLibraryFolders::comparable($expected)) return null;
        return $resolved;
    }

    public static function cover(FileManager $files, int $user, string $root, string $relative): ?string
    {
        if ($root === '' || strlen($relative) > 4096 || str_contains($relative, chr(92)) ||
            preg_match('/[\x00-\x1f]/', $relative) ||
            ($relative !== '' && array_intersect(explode('/', $relative), ['', '.', '..']))) {
            throw new FileManagerException('Capa indisponível.', 404);
        }
        $rootFolder = AppLibraryFolders::directory($files, $user, $root);
        $directory = $rootFolder;
        if ($relative !== '') {
            $directory = AppLibraryFolders::directory($files, $user, $root . '/' . $relative);
            if (AppLibraryFolders::comparable($directory) !==
                AppLibraryFolders::comparable(rtrim($rootFolder, '/' . chr(92)) . '/' . $relative)) {
                throw new FileManagerException('Capa indisponível.', 404);
            }
        }
        $cover = self::coverFile($directory);
        if ($cover === null) return null;
        $info = @getimagesize($cover);
        if ($info === false || $info[2] !== IMAGETYPE_PNG) {
            throw new FileManagerException('O arquivo cover.png não é uma imagem PNG válida.', 415);
        }
        return $cover;
    }

    public static function track(FileManager $files, int $user, string $root, string $relative): array
    {
        if ($root === '' || $relative === '' || strlen($relative) > 4096 || !self::supported($relative) ||
            str_contains($relative, chr(92)) || preg_match('/[\x00-\x1f]/', $relative) ||
            array_intersect(explode('/', $relative), ['', '.', '..'])) {
            throw new FileManagerException('Faixa indisponível.', 404);
        }
        $folder = AppLibraryFolders::directory($files, $user, $root);
        [$path, $mime, $name] = $files->previewFile($root . '/' . $relative, $user);
        if (AppLibraryFolders::comparable($path) !== AppLibraryFolders::comparable(rtrim($folder, '/' . chr(92)) . '/' . $relative) ||
            !in_array($mime, ['audio/mpeg','audio/ogg'], true)) {
            throw new FileManagerException('Faixa indisponível.', 404);
        }
        return [$path, $mime, $name];
    }
}
