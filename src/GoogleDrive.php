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
    private const FIELDS = 'id,name,mimeType,size,modifiedTime,trashed,capabilities(canDownload,canRename,canTrash,canAddChildren)';

    public function __construct(private array $config, private string $token, private bool $writable)
    {
    }

    public static function mount(array $authorization): array
    {
        return ['id' => self::MOUNT, 'name' => 'Google', 'type' => 'google-drive', 'access' => $authorization['access'] ?? 'RO', 'supported' => true];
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
        return new self($config, $auth['token'], ($auth['access'] ?? 'RO') === 'RW');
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
        $parent = $this->writable ? $this->request('/' . $id, ['fields' => 'capabilities(canAddChildren)']) : [];
        $writable = $parent['capabilities']['canAddChildren'] ?? false;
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
                    'readable' => true, 'writable' => $this->writable, 'remote' => true,
                    'canRename' => $this->writable && ($file['capabilities']['canRename'] ?? false),
                    'canDelete' => $this->writable && ($file['capabilities']['canTrash'] ?? false),
                    'canDownload' => self::canDownload($file),
                ];
            }
            $query['pageToken'] = $page['nextPageToken'] ?? '';
            if ((count($items) >= 10000 || ++$pages >= 30) && $query['pageToken'] !== '') {
                throw new FileManagerException('Esta pasta excede o limite de paginação da listagem.', 413);
            }
        } while ($query['pageToken'] !== '');
        return ['vpath' => $path, 'items' => $items, 'writable' => $writable];
    }

    private function assertWritable(): void
    {
        if (!$this->writable) throw new FileManagerException('Autorize o Google Drive com acesso de leitura e gravação.', 403);
    }

    private static function validateName(string $name): void
    {
        if ($name === '' || $name === '.' || $name === '..' || strlen($name) > 255
            || !preg_match('//u', $name) || str_contains($name, '/') || str_contains($name, chr(92))
            || preg_match('/[[:cntrl:]]/', $name)) {
            throw new FileManagerException('Nome inválido para o Google Drive.', 400);
        }
    }

    private static function mutationId(string $path): string
    {
        $id = self::resourceId($path);
        if ($id === 'root') throw new FileManagerException('A raiz do Google Drive está protegida.', 403);
        return $id;
    }

    private function save(string $resource, array $metadata, string $method): void
    {
        GoogleIdentity::driveRequest($this->config, $this->token, $resource, ['fields' => 'id'], null, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($metadata, JSON_THROW_ON_ERROR),
        ]);
    }

    public function makeDirectory(string $path): void
    {
        $this->assertWritable();
        if ($path === '/' . self::MOUNT) throw new FileManagerException('Escolha um nome para a pasta.', 400);
        $split = strrpos($path, '/');
        $name = substr($path, $split + 1);
        self::validateName($name);
        $this->save('', ['name' => $name, 'mimeType' => self::FOLDER,
            'parents' => [self::resourceId(substr($path, 0, $split))]], 'POST');
    }

    public function renameItem(string $path, string $name): void
    {
        $this->assertWritable();
        self::validateName($name);
        $this->save('/' . self::mutationId($path), ['name' => $name], 'PATCH');
    }

    public function deleteItem(string $path): void
    {
        $this->assertWritable();
        $this->save('/' . self::mutationId($path), ['trashed' => true], 'PATCH');
    }

    public function upload(string $directory, array $file): array
    {
        $this->assertWritable();
        $name = $file['name'] ?? '';
        $temp = $file['tmp_name'] ?? '';
        if (!is_string($name) || !is_string($temp) || !is_uploaded_file($temp)) {
            throw new FileManagerException('Arquivo enviado inválido.', 400);
        }
        self::validateName($name);
        $size = filesize($temp);
        if ($size === false || $size > 5 * 1024 * 1024) {
            throw new FileManagerException('O envio ao Google Drive aceita arquivos de até 5 MiB.', 413);
        }
        $bytes = file_get_contents($temp);
        if ($bytes === false) throw new FileManagerException('Não foi possível ler o arquivo enviado.', 503);
        $metadata = json_encode(['name' => $name, 'parents' => [self::resourceId($directory)]], JSON_THROW_ON_ERROR);
        $boundary = 'phpfileman-' . bin2hex(random_bytes(16));
        $body = "--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n$metadata\r\n"
            . "--$boundary\r\nContent-Type: application/octet-stream\r\n\r\n$bytes\r\n--$boundary--\r\n";
        GoogleIdentity::driveRequest($this->config, $this->token, '', ['uploadType' => 'multipart', 'fields' => 'id'], null, [
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_HTTPHEADER => ['Content-Type: multipart/related; boundary=' . $boundary],
            CURLOPT_POSTFIELDS => $body,
        ], true);
        return ['name' => $name];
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
