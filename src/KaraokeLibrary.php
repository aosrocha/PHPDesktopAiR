<?php
declare(strict_types=1);

final class KaraokeLibrary
{
    private const EXTENSIONS = [
        'songs' => ['mid','midi','kar','mk1','st3','mp4'],
        'images' => ['png','jpg','jpeg','webp','gif','avif'],
    ];

    public static function directory(FileManager $files, int $user, string $path): string
    {
        [$location, , $resolved] = $files->resolveVirtualPath($path, $user);
        $root = realpath($location->path);
        $folder = realpath($resolved);
        if ($root === false || $folder === false || !is_dir($folder) || !is_readable($folder)) {
            throw new FileManagerException('A pasta do Karaokê está indisponível.',404);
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
        foreach ($files->karaokeFolderCandidates() as $id=>$label) {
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

    public static function downloadSite(mixed $value): string
    {
        if (!is_string($value) || strlen($value)>2048) {
            throw new FileManagerException('Informe um endereço válido para o site de download.',400);
        }
        $value=trim($value);
        if ($value==='') return '';
        $probe=str_replace('{%video%}','pfm-video-placeholder',$value);
        $url=parse_url($probe);
        if ($probe===$value || $url===false || preg_match('/[\x00-\x20\x7f]/',$value) ||
            str_contains($value,chr(92)) || !in_array(strtolower($url['scheme'] ?? ''),['http','https'],true) ||
            empty($url['host']) || str_contains($url['host'],'pfm-video-placeholder') ||
            isset($url['user']) || isset($url['pass']) || !filter_var($probe,FILTER_VALIDATE_URL)) {
            throw new FileManagerException('Use um endereço HTTP ou HTTPS com {%video%} no caminho ou nos parâmetros.',400);
        }
        return $value;
    }

    public static function settings(FileManager $files, int $user, array $data): array
    {
        $settings = [];
        foreach (self::EXTENSIONS as $key => $unused) {
            $path = $data[$key] ?? '';
            if (!is_string($path) || strlen($path)>2048 || preg_match('/[\x00-\x1f]/',$path)) {
                throw new FileManagerException('Escolha uma pasta virtual válida.',400);
            }
            $path = trim($path);
            if ($path !== '') {
                $path = '/'.trim(str_replace('\\','/',$path),'/');
                self::directory($files,$user,$path);
            }
            $settings[$key] = $path;
        }
        return $settings;
    }

    private static function comparable(string $path): string
    {
        $path = rtrim(str_replace('\\','/',$path),'/');
        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
    }

    private static function validName(string $kind, string $name): bool
    {
        return isset(self::EXTENSIONS[$kind]) && $name !== ''
            && !preg_match('~[\\x00-\\x1f/\\\\\\\\:]~',$name)
            && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)),self::EXTENSIONS[$kind],true);
    }

    private static function midiFormat(string $file): string
    {
        $stream = @fopen($file,'rb');
        if ($stream === false) return '';
        try {
            return match (fread($stream,4)) {
                'MThd'=>'midi', "PK\x03\x04"=>class_exists(ZipArchive::class) ? 'zip' : '', default=>'',
            };
        } finally {
            fclose($stream);
        }
    }

    public static function sendLegacyMidi(string $file): void
    {
        if (self::midiFormat($file) === 'midi') {
            header('Content-Type: audio/midi');
            header('X-Content-Type-Options: nosniff');
            readfile($file);
            return;
        }
        $bytes = self::archiveMidi($file);
        if ($bytes === null) {
            throw new FileManagerException('O contêiner não fornece uma faixa MIDI compatível. Use um KAR ou uma exportação MIDI.',415);
        }
        header('Content-Type: audio/midi');
        header('Content-Length: '.strlen($bytes));
        header('X-Content-Type-Options: nosniff');
        echo $bytes;
    }

    private static function archiveMidi(string $file): ?string
    {
        if (self::midiFormat($file) !== 'zip') return null;
        $zip = new ZipArchive();
        if ($zip->open($file,ZipArchive::RDONLY) !== true) return null;
        try {
            if ($zip->numFiles > 64) return null;
            for ($i=0; $i<$zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                if (!$entry || !empty($entry['encryption_method']) || $entry['size'] < 14 ||
                    $entry['size'] > 8*1024*1024 ||
                    !in_array(strtolower(pathinfo($entry['name'],PATHINFO_EXTENSION)),['mid','midi','kar'],true)) continue;
                $bytes = $zip->getFromIndex($i,8*1024*1024);
                if (is_string($bytes) && strlen($bytes)===$entry['size'] && str_starts_with($bytes,'MThd')) return $bytes;
            }
            return null;
        } finally { $zip->close(); }
    }

    public static function validateImport(array $file): string
    {
        $name = $file['name'] ?? '';
        $tmp = $file['tmp_name'] ?? '';
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
            !is_string($name) || !is_string($tmp) || !is_uploaded_file($tmp)) {
            throw new FileManagerException('Envie um arquivo válido dentro do limite de upload do PHP.',400);
        }
        $ext = strtolower(pathinfo($name,PATHINFO_EXTENSION));
        if (!in_array($ext,self::EXTENSIONS['songs'],true)) {
            throw new FileManagerException('Escolha um arquivo KAR, MID, MIDI, MK1, ST3 ou MP4.',415);
        }
        if ($ext === 'mp4') {
            if ((new finfo(FILEINFO_MIME_TYPE))->file($tmp) !== 'video/mp4') {
                throw new FileManagerException('O arquivo enviado precisa ser um vídeo MP4.',415);
            }
        } else {
            $size = filesize($tmp);
            if ($size === false || $size < 14 || $size > 8*1024*1024) {
                throw new FileManagerException('O arquivo MIDI deve ter até 8 MiB.',413);
            }
            if (self::midiFormat($tmp) !== 'midi' &&
                (!in_array($ext,['mk1','st3'],true) || self::archiveMidi($tmp) === null)) {
                throw new FileManagerException('O arquivo não contém uma faixa MIDI compatível.',415);
            }
        }
        return $ext;
    }

    public static function media(FileManager $files, int $user, array $settings, string $kind, string $name): string
    {
        if (!self::validName($kind,$name) || empty($settings[$kind])) {
            throw new FileManagerException('Mídia do Karaokê indisponível.',404);
        }
        $path = $settings[$kind];
        $parent = self::directory($files,$user,$path);
        $vpath = $path.'/'.$name;
        $file = realpath($files->realPathFor($vpath,$user));
        if ($file === false || !is_file($file) || !is_readable($file) ||
            self::comparable(dirname($file)) !== self::comparable($parent)) {
            throw new FileManagerException('Mídia do Karaokê indisponível.',404);
        }
        if ($kind === 'songs' && strtolower(pathinfo($name,PATHINFO_EXTENSION)) !== 'mp4' && filesize($file)>8*1024*1024) {
            throw new FileManagerException('O arquivo MIDI excede o limite de 8 MiB.',413);
        }
        return $vpath;
    }

    public static function listing(FileManager $files, int $user, array $settings): array
    {
        $result = ['errors'=>[],'songInfo'=>[
            'path'=>null,'excludedExtensions'=>[],'subfolders'=>0,'incompatibleMidi'=>0,
        ]];
        foreach (self::EXTENSIONS as $kind => $unused) {
            $result[$kind] = [];
            $path = $settings[$kind] ?? '';
            if ($path === '') continue;
            try {
                $directory = self::directory($files,$user,$path);
                $listing = $files->listDir($path,$user);
                if ($kind === 'songs') {
                    $extensions = $listing['loc']['classification']['extensions'] ?? [];
                    $result['songInfo']['path'] = $path;
                    if ($extensions) {
                        $result['songInfo']['excludedExtensions'] = array_values(array_diff(self::EXTENSIONS['songs'],$extensions));
                    }
                }
                foreach ($listing['items'] as $item) {
                    if ($item['isDir']) {
                        if ($kind === 'songs' && $item['readable']) $result['songInfo']['subfolders']++;
                        continue;
                    }
                    if (!$item['readable'] || !self::validName($kind,$item['name'])) continue;
                    $file = realpath($directory.DIRECTORY_SEPARATOR.$item['name']);
                    if ($file === false || !is_file($file) ||
                        self::comparable(dirname($file)) !== self::comparable($directory)) continue;
                    $ext = strtolower(pathinfo($item['name'],PATHINFO_EXTENSION));
                    if ($kind === 'songs' && $ext !== 'mp4' && $item['size']>8*1024*1024) continue;
                    if ($kind === 'songs' && in_array($ext,['mk1','st3'],true) &&
                        self::midiFormat($file) !== 'midi' && self::archiveMidi($file) === null) {
                        $result['songInfo']['incompatibleMidi']++;
                        continue;
                    }
                    $result[$kind][] = $item['name'];
                }
                natcasesort($result[$kind]);
                $result[$kind] = array_values($result[$kind]);
            } catch (FileManagerException) {
                $result['errors'][$kind] = true;
            }
        }
        return $result + ['configured'=>!empty($settings['songs'])];
    }
}
