<?php
declare(strict_types=1);

final class OneDrive
{
    private const ROOT = '/~onedrive';

    private function __construct(private array $config, private string $token, private bool $writable)
    {
    }

    public static function contains(string $path): bool
    {
        return $path === self::ROOT || str_starts_with($path, self::ROOT . '/');
    }

    public static function mount(array $auth): array
    {
        return ['id' => substr(self::ROOT, 1), 'name' => 'OneDrive', 'type' => 'onedrive',
            'access' => $auth['access'] ?? 'RO', 'supported' => true];
    }

    public static function authorization(int $owner, PDO $db, array $config): ?array
    {
        $auth = $_SESSION['oneDrive'] ?? null;
        if (!$auth || $auth['owner'] !== $owner || $auth['expires'] <= time()
            || $auth['client'] !== $config['client_id']
            || (new MicrosoftIdentity($db))->linked($owner) !== $auth['subject']) {
            unset($_SESSION['oneDrive']);
            return null;
        }
        return $auth;
    }

    public static function open(int $owner, PDO $db): self
    {
        $config = MicrosoftIdentity::config();
        $auth = $config === null ? null : self::authorization($owner, $db, $config);
        if ($auth === null) throw new FileManagerException('Autorize novamente o OneDrive no menu da conta.', 403);
        return new self($config, $auth['token'], ($auth['access'] ?? 'RO') === 'RW');
    }

    private static function id(string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9_.!-]{1,512}$/D', $id) || $id === '.' || $id === '..') {
            throw new FileManagerException('Identificador de item do OneDrive inválido.', 400);
        }
        return rawurlencode($id);
    }

    private static function resource(string $path): string
    {
        if ($path === self::ROOT) return '/me/drive/root';
        $parts = explode('/', substr($path, strlen(self::ROOT) + 1));
        $id = '';
        foreach ($parts as $part) $id = self::id($part);
        return '/me/drive/items/' . $id;
    }

    public function listing(string $path): array
    {
        $next = self::resource($path) . '/children?%24select=id,name,size,lastModifiedDateTime,file,folder,package&%24top=200';
        $items = [];
        for ($page = 0; $next !== '' && $page < 50; $page++) {
            $result = MicrosoftIdentity::graph($this->config, $this->token, $next);
            if (!is_array($result['value'] ?? null)) {
                throw new FileManagerException('O OneDrive não retornou uma lista de arquivos válida.', 502);
            }
            foreach ($result['value'] as $item) {
                $folder = isset($item['folder']);
                self::id($item['id']);
                $items[] = [
                    'name' => $item['name'], 'vpath' => $path . '/' . $item['id'],
                    'isDir' => $folder, 'readable' => true, 'writable' => $this->writable,
                    'remote' => true, 'transferSupported' => false, 'canDownload' => isset($item['file']),
                    'size' => !$folder && isset($item['size']) ? (int)$item['size'] : null,
                    'mtime' => strtotime($item['lastModifiedDateTime'] ?? '') ?: null,
                ];
            }
            $next = $result['@odata.nextLink'] ?? '';
            if (!is_string($next)) throw new FileManagerException('Paginação do OneDrive inválida.', 502);
        }
        if ($next !== '') throw new FileManagerException('A pasta excedeu o limite de listagem do OneDrive.', 413);
        usort($items, static fn(array $a, array $b): int =>
            ($b['isDir'] <=> $a['isDir']) ?: strnatcasecmp($a['name'], $b['name']));
        return ['vpath' => $path, 'items' => $items, 'writable' => $this->writable];
    }

    private function assertWritable(): void
    {
        if (!$this->writable) throw new FileManagerException('Autorize leitura e gravação para o OneDrive.', 403);
    }

    private static function validateName(string $name): void
    {
        if ($name === '' || strlen($name) > 255 || trim($name) !== $name
            || str_ends_with($name, '.') || str_contains($name, chr(92))
            || !preg_match('//u', $name) || preg_match('~[/"*:<>?|[:cntrl:]]~', $name)) {
            throw new FileManagerException('Nome incompatível com o OneDrive.', 400);
        }
    }

    private static function itemResource(string $path): string
    {
        if ($path === self::ROOT) throw new FileManagerException('A raiz do OneDrive está protegida.', 403);
        return self::resource($path);
    }

    private function mutate(string $resource, string $method, ?array $data = null): array
    {
        $options = [CURLOPT_CUSTOMREQUEST => $method];
        if ($data !== null) {
            $options[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
            $options[CURLOPT_POSTFIELDS] = json_encode($data, JSON_THROW_ON_ERROR);
        }
        return MicrosoftIdentity::graph($this->config, $this->token, $resource, $options);
    }

    public function makeDirectory(string $path): void
    {
        $this->assertWritable();
        if ($path === self::ROOT) throw new FileManagerException('Escolha o nome da pasta.', 400);
        $split = strrpos($path, '/');
        $directory = substr($path, 0, $split);
        $name = substr($path, $split + 1);
        self::validateName($name);
        $this->mutate(self::resource($directory) . '/children', 'POST', [
            'name' => $name, 'folder' => (object)[], '@microsoft.graph.conflictBehavior' => 'fail',
        ]);
    }

    public function renameItem(string $path, string $name): void
    {
        $this->assertWritable();
        self::validateName($name);
        $this->mutate(self::itemResource($path), 'PATCH', ['name' => $name]);
    }

    public function deleteItem(string $path): void
    {
        $this->assertWritable();
        $this->mutate(self::itemResource($path), 'DELETE');
    }

    public function upload(string $directory, array $file): array
    {
        $this->assertWritable();
        $name = $file['name'] ?? null;
        $temp = $file['tmp_name'] ?? null;
        if (!is_string($name) || !is_string($temp) || !is_uploaded_file($temp)) {
            throw new FileManagerException('Arquivo enviado inválido.', 400);
        }
        self::validateName($name);
        $size = filesize($temp);
        if ($size === false || $size > 32 * 1024 * 1024) {
            throw new FileManagerException('O envio ao OneDrive aceita arquivos de até 32 MiB.', 413);
        }
        $parent = MicrosoftIdentity::graph($this->config, $this->token, self::resource($directory) . '?%24select=id,folder');
        if (!isset($parent['folder']) || !is_string($parent['id'] ?? null)) {
            throw new FileManagerException('O destino do upload precisa ser uma pasta do OneDrive.', 400);
        }
        $parentResource = '/me/drive/items/' . self::id($parent['id']);
        $input = fopen($temp, 'rb');
        if ($input === false) throw new FileManagerException('Não foi possível ler o arquivo enviado.', 503);
        $temporaryName = 'phpfileman-upload-' . bin2hex(random_bytes(16)) . '.tmp';
        try {
            // O PUT simples pode substituir o conteúdo. Use um nome temporário exclusivo.
            $created = MicrosoftIdentity::graph($this->config, $this->token,
                $parentResource . ':/' . rawurlencode($temporaryName) . ':/content', [
                    CURLOPT_CUSTOMREQUEST => 'PUT',
                    CURLOPT_UPLOAD => true,
                    CURLOPT_INFILE => $input,
                    CURLOPT_INFILESIZE => $size,
                    CURLOPT_TIMEOUT => 90,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'If-None-Match: *'],
                ]);
        } finally {
            fclose($input);
        }
        $id = $created['id'] ?? null;
        if (!is_string($id)) throw new FileManagerException('O OneDrive não confirmou o item enviado.', 502);
        $resource = '/me/drive/items/' . self::id($id);
        try {
            $result = $this->mutate($resource, 'PATCH', ['name' => $name]);
        } catch (Throwable $error) {
            try {
                // Se a renomeação foi concluída no servidor, preserve o arquivo final.
                $item = MicrosoftIdentity::graph($this->config, $this->token, $resource . '?%24select=name,eTag');
                $etag = $item['eTag'] ?? null;
                if (($item['name'] ?? '') === $temporaryName && is_string($etag) && !preg_match('/[[:cntrl:]]/', $etag)) {
                    MicrosoftIdentity::graph($this->config, $this->token, $resource, [
                        CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_HTTPHEADER => ['If-Match: ' . $etag],
                    ]);
                }
            } catch (Throwable) {
                throw new FileManagerException('O envio não foi confirmado. Confira o destino e o arquivo temporário no OneDrive.', 502);
            }
            throw $error;
        }
        return ['name' => $result['name'] ?? $name];
    }

    public function download(string $path): void
    {
        if ($path === self::ROOT) throw new FileManagerException('Escolha um arquivo do OneDrive.', 400);
        $item = MicrosoftIdentity::graph($this->config, $this->token,
            self::resource($path) . '?%24select=file,%40microsoft.graph.downloadUrl');
        $url = $item['@microsoft.graph.downloadUrl'] ?? null;
        if (!isset($item['file']) || !is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new FileManagerException('Esse item não está disponível para download no OneDrive.', 403);
        }
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['port']) || !preg_match('/(?:^|\.)(?:1drv\.com|live\.com|sharepoint\.com|onedrive\.com)$/D', $host)) {
            throw new FileManagerException('O OneDrive retornou um endereço de download inesperado.', 502);
        }
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $url, true, 303);
    }
}
