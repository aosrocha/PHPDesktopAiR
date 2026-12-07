<?php
declare(strict_types=1);

final class GoogleDrive
{
    private const MOUNT = '~google-drive';
    private const FOLDER = 'application/vnd.google-apps.folder';
    private const EXPORT_PDF = [
        'application/vnd.google-apps.document',
        'application/vnd.google-apps.spreadsheet',
        'application/vnd.google-apps.presentation',
    ];
    private const FIELDS = 'id,name,mimeType,size,modifiedTime,trashed,capabilities(canDownload)';

    public function __construct(private array $config, private string $token)
    {
    }

    public static function mount(): array
    {
        return ['id' => self::MOUNT, 'name' => 'Google', 'type' => 'google-drive', 'access' => 'RO', 'supported' => true];
    }

    public static function contains(string $path): bool
    {
        $root = '/' . self::MOUNT;
        return $path === $root || str_starts_with($path, $root . '/');
    }

    public static function authorization(int $owner, PDO $db): ?array
    {
        $auth = $_SESSION['googleDrive'] ?? null;
        if (!$auth || $auth['owner'] !== $owner || $auth['expires'] <= time()
            || !(new GoogleIdentity($db))->matches($owner, $auth['subject'])) {
            unset($_SESSION['googleDrive']);
            return null;
        }
        return $auth;
    }

    public static function open(int $owner, PDO $db): self
    {
        $config = GoogleIdentity::config();
        $auth = $config === null ? null : self::authorization($owner, $db);
        if ($auth === null) {
            throw new FileManagerException('Autorize novamente o Google Drive no menu da conta.', 403);
        }
        return new self($config, $auth['token']);
    }

    private static function id(string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $id)) {
            throw new FileManagerException('Caminho do Google Drive inválido.', 400);
        }
        return $id;
    }

    private static function resourceId(string $path): string
    {
        $parts = explode('/', substr($path, 1));
        if (count($parts) === 1) return 'root';
        foreach (array_slice($parts, 1) as $part) self::id($part);
        return end($parts);
    }

    private function request(string $resource, array $query, mixed $stream = null): array
    {
        return GoogleIdentity::driveRequest($this->config, $this->token, $resource, $query, $stream);
    }

    private static function canDownload(array $file): bool
    {
        $mime = $file['mimeType'] ?? '';
        return ($file['capabilities']['canDownload'] ?? false)
            && $mime !== ''
            && (!str_starts_with($mime, 'application/vnd.google-apps.') || in_array($mime, self::EXPORT_PDF, true));
    }

    public function listing(string $path): array
    {
        $id = self::resourceId($path);
        $items = [];
        $query = [
            'q' => "'$id' in parents and trashed = false",
            'fields' => 'nextPageToken,files(' . self::FIELDS . ')',
            'orderBy' => 'folder,name_natural',
            'pageSize' => 1000,
        ];
        $pages = 0;
        do {
            $page = $this->request('', $query);
            foreach ($page['files'] ?? [] as $file) {
                $folder = $file['mimeType'] === self::FOLDER;
                $items[] = [
                    'name' => $file['name'],
                    'vpath' => $path . '/' . self::id($file['id']),
                    'isDir' => $folder,
                    'size' => isset($file['size']) ? (int)$file['size'] : null,
                    'mtime' => strtotime($file['modifiedTime'] ?? '') ?: null,
                    'readable' => true, 'writable' => false, 'remote' => true,
                    'canDownload' => self::canDownload($file),
                ];
            }
            $query['pageToken'] = $page['nextPageToken'] ?? '';
            if ((count($items) >= 10000 || ++$pages >= 30) && $query['pageToken'] !== '') {
                throw new FileManagerException('Esta pasta excede o limite de paginação da listagem.', 413);
            }
        } while ($query['pageToken'] !== '');
        return ['vpath' => $path, 'items' => $items];
    }

    public function download(string $path): void
    {
        if ($path === '/' . self::MOUNT) throw new FileManagerException('Escolha um arquivo do Google Drive.', 400);
        $resource = '/' . self::resourceId($path);
        $file = $this->request($resource, ['fields' => self::FIELDS]);
        if (($file['trashed'] ?? false) || !self::canDownload($file)) {
            throw new FileManagerException('O Google Drive não permite baixar este item.', 403);
        }
        if ((int)($file['size'] ?? 0) > 256 * 1024 * 1024) {
            throw new FileManagerException('O download direto aceita arquivos de até 256 MiB.', 413);
        }
        $export = in_array($file['mimeType'], self::EXPORT_PDF, true);
        $name = $file['name'] . ($export ? '.pdf' : '');
        $stream = tmpfile();
        if ($stream === false) throw new FileManagerException('Falha ao abrir o arquivo temporário.', 503);
        try {
            $this->request($export ? $resource . '/export' : $resource,
                $export ? ['mimeType' => 'application/pdf'] : ['alt' => 'media'], $stream);
            rewind($stream);
            header('Content-Type: application/octet-stream');
            header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name));
            header('X-Content-Type-Options: nosniff');
            header('Content-Length: ' . fstat($stream)['size']);
            fpassthru($stream);
        } finally {
            fclose($stream);
        }
    }
}
