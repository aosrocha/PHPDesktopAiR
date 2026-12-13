<?php
declare(strict_types=1);

final class AppLibraryFolders
{
    public static function directory(FileManager $files, int $user, string $path): string
    {
        [$location, , $resolved] = $files->resolveVirtualPath($path, $user);
        $root = realpath($location->path);
        $folder = realpath($resolved);
        if ($root === false || $folder === false || !is_dir($folder) || !is_readable($folder)) {
            throw new FileManagerException('A pasta da biblioteca está indisponível.',404);
        }
        $root = self::comparable($root);
        $candidate = self::comparable($folder);
        if ($candidate !== $root && !str_starts_with($candidate,$root.'/')) {
            throw new FileManagerException('Pasta fora do local virtual.',403);
        }
        return $folder;
    }

    public static function folders(FileManager $files, int $user, string $path): array
    {
        $folders = [];
        $unavailable = [];
        if ($path !== '') {
            self::directory($files,$user,$path);
            foreach ($files->listDir($path,$user)['items'] as $item) {
                if ($item['isDir'] && $item['readable']) $folders[] = ['name'=>$item['name'],'path'=>$item['vpath']];
            }
            return ['folders'=>$folders,'unavailable'=>$unavailable];
        }

        $visible = $files->getVisibleLocations($user);
        foreach ($files->libraryFolderCandidates() as $id=>$label) {
            if (!isset($visible[$id])) {
                $reason = $label['reason'];
            } else {
                try {
                    self::directory($files,$user,'/'.$id);
                    $folders[] = ['name'=>$label['name'],'path'=>'/'.$id];
                    continue;
                } catch (FileManagerException) {
                    $reason = 'pasta indisponível. Confira o caminho local e as permissões de leitura do PHP.';
                }
            }
            $unavailable[] = ['name'=>$label['name'],'reason'=>$reason];
        }
        return ['folders'=>$folders,'unavailable'=>$unavailable];
    }

    public static function setting(FileManager $files, int $user, mixed $path): string
    {
        if (!is_string($path) || strlen($path) > 2048 || preg_match('/[\x00-\x1f]/', $path)) {
            throw new FileManagerException('Escolha uma pasta virtual válida.', 400);
        }
        if (trim($path) === '') return '';
        $path = '/' . trim(str_replace(chr(92), '/', trim($path)), '/');
        self::directory($files, $user, $path);
        return $path;
    }

    public static function comparable(string $path): string
    {
        $path = rtrim(str_replace('\\','/',$path),'/');
        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
    }
}
