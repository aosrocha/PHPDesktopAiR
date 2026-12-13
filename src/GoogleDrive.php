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
    private const FIELDS = 'id,name,mimeType,size,modifiedTime,version,trashed,capabilities(canDownload,canRename,canTrash,canAddChildren,canCopy,canMoveItemWithinDrive)';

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
        $config = GoogleIdentity::config();
        return $config === null ? null : (new CloudConnection($db, $owner, 'google'))->status($config);
    }

    public static function open(int $owner, PDO $db): self
    {
        $config = GoogleIdentity::config();
        $auth = $config === null ? null : (new CloudConnection($db, $owner, 'google'))->access($config);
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
                    'version' => $file['version'] ?? null,
                    'nativeDocument' => !$folder && str_starts_with($file['mimeType'], 'application/vnd.google-apps.'),
                    'canStream' => ($file['capabilities']['canDownload'] ?? false)
                        && !str_starts_with($file['mimeType'], 'application/vnd.google-apps.'),
                    'readable' => true, 'writable' => $this->writable, 'remote' => true,
                    'canRename' => $this->writable && ($file['capabilities']['canRename'] ?? false),
                    'canDelete' => $this->writable && ($file['capabilities']['canTrash'] ?? false),
                    'canDownload' => self::canDownload($file),
                    'canReceive' => $this->writable && ($file['capabilities']['canAddChildren'] ?? false),
                    'canCopy' => $this->writable && ($folder || ($file['capabilities']['canCopy'] ?? false)),
                    'canMove' => $this->writable && ($file['capabilities']['canMoveItemWithinDrive'] ?? false),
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

    private function save(string $resource, array $metadata, string $method, array $query = []): array
    {
        return GoogleIdentity::driveRequest($this->config, $this->token, $resource, $query + ['fields' => 'id'], null, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode((object)$metadata, JSON_THROW_ON_ERROR),
        ]);
    }

    public function transferItem(string $from, string $to, bool $move): array
    {
        $this->assertWritable();
        $sourceId = self::mutationId($from);
        if (str_starts_with($to, $from . '/')) {
            throw new FileManagerException('O destino está dentro da origem.', 400);
        }
        $destination = $this->request('/' . self::resourceId($to),
            ['fields' => 'id,mimeType,trashed,capabilities(canAddChildren)']);
        $destinationId = self::id($destination['id']);
        if ($destination['mimeType'] !== self::FOLDER || !empty($destination['trashed'])
            || empty($destination['capabilities']['canAddChildren'])) {
            throw new FileManagerException('A conta não pode gravar na pasta de destino do Drive.', 403);
        }
        $source = $this->request('/' . $sourceId, ['fields' => self::FIELDS . ',parents']);
        $parents = $source['parents'] ?? [];
        if (!empty($source['trashed']) || $destinationId === $sourceId) {
            throw new FileManagerException('Origem ou destino inválido para a transferência.', 400);
        }
        if ($move && in_array($destinationId, $parents, true)) {
            return ['ok' => true, 'vpath' => rtrim($to, '/') . '/' . $sourceId];
        }
        $name = str_replace([chr(92), "'"], [chr(92) . chr(92), chr(92) . "'"], $source['name']);
        $existing = $this->request('', [
            'q' => "'$destinationId' in parents and trashed = false and name = '$name'",
            'fields' => 'files(id),nextPageToken', 'pageSize' => 1,
        ]);
        if (!empty($existing['files']) || !empty($existing['nextPageToken'])) {
            throw new FileManagerException('Já existe um item com esse nome no destino do Drive.', 409);
        }

        if ($move) {
            if (empty($source['capabilities']['canMoveItemWithinDrive'])) {
                throw new FileManagerException('A conta não pode mover este item no Drive.', 403);
            }
            $query = ['addParents' => $destinationId];
            if ($parents !== []) $query['removeParents'] = implode(',', array_map(static fn(string $id): string => self::id($id), $parents));
            $result = $this->save('/' . $sourceId, [], 'PATCH', $query);
            return ['ok' => true, 'vpath' => rtrim($to, '/') . '/' . self::id($result['id'])];
        }

        $remaining = 200;
        $deadline = microtime(true) + 110;
        $plan = $this->copyPlan($source, $destinationId, $remaining, 0, $deadline);
        $created = null;
        try {
            $created = $this->copyOne($plan, $destinationId);
            $this->copyChildren($plan, $created, $deadline);
        } catch (Throwable $error) {
            if ($created !== null && $plan['mimeType'] === self::FOLDER) {
                try {
                    $this->save('/' . $created, ['trashed' => true], 'PATCH');
                } catch (Throwable) {
                    throw new FileManagerException('A cópia da pasta ficou incompleta no destino e não pôde ser enviada à lixeira.', 502);
                }
            }
            throw $error;
        }
        return ['ok' => true, 'vpath' => rtrim($to, '/') . '/' . $created];
    }

    private function copyPlan(array $file, string $destination, int &$remaining, int $depth, float $deadline): array
    {
        self::checkCopyTime($deadline);
        if (--$remaining < 0 || $depth > 20) {
            throw new FileManagerException('A cópia de pasta no Drive aceita até 200 itens e 20 níveis de subpastas.', 413);
        }
        $id = self::id($file['id']);
        if ($id === $destination) throw new FileManagerException('O destino está dentro da origem.', 400);
        $file['children'] = [];
        if ($file['mimeType'] !== self::FOLDER) {
            if (empty($file['capabilities']['canCopy'])) {
                throw new FileManagerException('A origem contém um item que a conta não pode copiar no Drive.', 403);
            }
            return $file;
        }
        $query = [
            'q' => "'$id' in parents and trashed = false", 'fields' => 'nextPageToken,files(' . self::FIELDS . ')',
            'pageSize' => 200,
        ];
        for ($pages = 0; $pages < 10; $pages++) {
            self::checkCopyTime($deadline);
            $page = $this->request('', $query);
            foreach ($page['files'] ?? [] as $child) {
                $file['children'][] = $this->copyPlan($child, $destination, $remaining, $depth + 1, $deadline);
            }
            if (empty($page['nextPageToken'])) return $file;
            $query['pageToken'] = $page['nextPageToken'];
        }
        throw new FileManagerException('A pasta excedeu o limite de listagem para cópia no Drive.', 413);
    }

    private function copyOne(array $file, string $parent): string
    {
        $metadata = ['name' => $file['name'], 'parents' => [$parent]];
        if ($file['mimeType'] === self::FOLDER) $metadata['mimeType'] = self::FOLDER;
        $resource = $file['mimeType'] === self::FOLDER ? '' : '/' . self::id($file['id']) . '/copy';
        $result = $this->save($resource, $metadata, 'POST');
        return self::id($result['id']);
    }

    private function copyChildren(array $file, string $parent, float $deadline): void
    {
        foreach ($file['children'] as $child) {
            self::checkCopyTime($deadline);
            $copy = $this->copyOne($child, $parent);
            $this->copyChildren($child, $copy, $deadline);
        }
    }

    private static function checkCopyTime(float $deadline): void
    {
        if (microtime(true) >= $deadline) {
            throw new FileManagerException('A cópia excedeu o tempo permitido. Tente copiar uma pasta menor.', 504);
        }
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
        $source = fopen($temp, 'rb');
        if ($source === false) throw new FileManagerException('Não foi possível ler o arquivo enviado.', 503);
        try {
            $this->storeTransferFile($directory, $name, $source);
            return ['name' => $name];
        } finally {
            fclose($source);
        }
    }

    public function createTransferFolder(string $directory, string $name): string
    {
        $this->assertWritable();
        self::validateName($name);
        $result = $this->save('', ['name' => $name, 'mimeType' => self::FOLDER,
            'parents' => [self::resourceId($directory)]], 'POST');
        return rtrim($directory, '/') . '/' . self::id($result['id']);
    }

    public function storeTransferFile(string $directory, string $name, $source): string
    {
        $this->assertWritable();
        self::validateName($name);
        if (!rewind($source)) throw new FileManagerException('Não foi possível ler o arquivo enviado.', 503);
        $limit = 5 * 1024 * 1024;
        $bytes = stream_get_contents($source, $limit + 1);
        if ($bytes === false) throw new FileManagerException('Não foi possível ler o arquivo enviado.', 503);
        if (strlen($bytes) > $limit) {
            throw new FileManagerException('O envio ao Google Drive aceita arquivos de até 5 MiB.', 413);
        }
        $metadata = json_encode(['name' => $name, 'parents' => [self::resourceId($directory)]], JSON_THROW_ON_ERROR);
        $boundary = 'phpfileman-' . bin2hex(random_bytes(16));
        $body = "--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n$metadata\r\n"
            . "--$boundary\r\nContent-Type: application/octet-stream\r\n\r\n$bytes\r\n--$boundary--\r\n";
        $file = GoogleIdentity::driveRequest($this->config, $this->token, '', ['uploadType' => 'multipart', 'fields' => 'id'], null, [
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_HTTPHEADER => ['Content-Type: multipart/related; boundary=' . $boundary],
            CURLOPT_POSTFIELDS => $body,
        ], true);
        return rtrim($directory, '/') . '/' . self::id($file['id']);
    }

    public function fetchTransferFile(string $path, $output, ?int $limit = null): void
    {
        $resource = '/' . self::mutationId($path);
        $file = $this->request($resource, ['fields' => self::FIELDS]);
        if (!empty($file['trashed']) || empty($file['capabilities']['canDownload'])
            || str_starts_with($file['mimeType'], 'application/vnd.google-apps.')) {
            throw new FileManagerException('Este item do Google Drive não pode ser transferido no formato original.', 403);
        }
        GoogleIdentity::driveRequest($this->config, $this->token, $resource, ['alt' => 'media'], $output, [], false, $limit);
    }

    public function fetchPreviewFile(string $path, $output, int $limit): void
    {
        $resource = '/' . self::mutationId($path);
        $file = $this->request($resource, ['fields' => self::FIELDS]);
        if (!empty($file['trashed']) || !self::canDownload($file)) {
            throw new FileManagerException('O Google Drive não permite visualizar este item.', 403);
        }
        if ((int)($file['size'] ?? 0) > $limit) {
            throw new FileManagerException('O arquivo excede o limite da prévia. Use Baixar.', 413);
        }
        $export = in_array($file['mimeType'], self::EXPORT_PDF, true);
        GoogleIdentity::driveRequest(
            $this->config, $this->token, $export ? $resource . '/export' : $resource,
            $export ? ['mimeType' => 'application/pdf'] : ['alt' => 'media'],
            $output, [], false, $limit
        );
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
