<?php
declare(strict_types=1);

require_once __DIR__ . '/SettingsFile.php';

final class OneDrive
{
    private const ROOT = '/~onedrive';
    public const MAX_UPLOAD_BYTES = 32 * 1024 * 1024;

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
        $next = self::resource($path) . '/children?%24select=id,name,size,lastModifiedDateTime,eTag,file,folder,package,remoteItem&%24top=200';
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
                    'remote' => true, 'transferSupported' => ($folder || isset($item['file'])) && !isset($item['remoteItem']),
                    'canDownload' => isset($item['file']), 'canStream' => isset($item['file']) && !isset($item['remoteItem']),
                    'version' => $item['eTag'] ?? null,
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
        $this->createTransferFolder($directory, $name);
    }

    public function createTransferFolder(string $directory, string $name): string
    {
        $this->assertWritable();
        self::validateName($name);
        $folder = $this->mutate(self::resource($directory) . '/children', 'POST', [
            'name' => $name, 'folder' => (object)[], '@microsoft.graph.conflictBehavior' => 'fail',
        ]);
        $id = $folder['id'] ?? '';
        self::id($id);
        return rtrim($directory, '/') . '/' . $id;
    }

    public function renameItem(string $path, string $name): void
    {
        $this->assertWritable();
        self::validateName($name);
        $this->mutate(self::itemResource($path), 'PATCH', ['name' => $name]);
    }

    public function moveItem(string $path, string $destination): array
    {
        $this->assertWritable();
        $source = self::itemResource($path);
        if ($destination === $path || str_starts_with($destination, $path . '/')) {
            throw new FileManagerException('O destino está dentro da origem.', 400);
        }
        $parent = MicrosoftIdentity::graph($this->config, $this->token, self::resource($destination) . '?%24select=id,folder');
        if (!isset($parent['folder']) || !is_string($parent['id'] ?? null)) {
            throw new FileManagerException('O destino precisa ser uma pasta do OneDrive.', 400);
        }
        $item = $this->mutate($source, 'PATCH', ['parentReference' => ['id' => $parent['id']]]);
        $id = $item['id'] ?? '';
        self::id($id);
        return ['ok' => true, 'vpath' => rtrim($destination, '/') . '/' . $id];
    }

    public function deleteItem(string $path, ?string $version = null): void
    {
        $this->assertWritable();
        if ($version === null) {
            $this->mutate(self::itemResource($path), 'DELETE');
            return;
        }
        if ($version === '' || preg_match('/[[:cntrl:]]/', $version)) {
            throw new FileManagerException('O OneDrive não confirmou a versão atual da origem.', 409);
        }
        MicrosoftIdentity::graph($this->config, $this->token, self::itemResource($path), [
            CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_HTTPHEADER => ['If-Match: ' . $version],
        ]);
    }

    public function upload(string $directory, array $file): array
    {
        $this->assertWritable();
        $name = $file['name'] ?? null;
        $temp = $file['tmp_name'] ?? null;
        if (!is_string($name) || !is_string($temp) || !is_uploaded_file($temp)) {
            throw new FileManagerException('Arquivo enviado inválido.', 400);
        }
        $input = fopen($temp, 'rb');
        if ($input === false) throw new FileManagerException('Não foi possível ler o arquivo enviado.', 503);
        try {
            $this->storeTransferFile($directory, $name, $input);
            return ['name' => $name];
        } finally {
            fclose($input);
        }
    }

    public function storeTransferFile(string $directory, string $name, $input, int $timeout = 90): string
    {
        $this->assertWritable();
        self::validateName($name);
        $stat = fstat($input);
        if ($stat === false || !rewind($input)) throw new FileManagerException('Não foi possível ler o arquivo enviado.', 503);
        $size = $stat['size'];
        if ($size > self::MAX_UPLOAD_BYTES) {
            throw new FileManagerException('O envio ao OneDrive aceita arquivos de até 32 MiB.', 413);
        }
        $parent = MicrosoftIdentity::graph($this->config, $this->token, self::resource($directory) . '?%24select=id,folder');
        if (!isset($parent['folder']) || !is_string($parent['id'] ?? null)) {
            throw new FileManagerException('O destino do upload precisa ser uma pasta do OneDrive.', 400);
        }
        $resource = '/me/drive/items/' . self::id($parent['id']) . ':/' . rawurlencode($name) . ':/content';
        $created = MicrosoftIdentity::graph($this->config, $this->token, $resource . '?%40microsoft.graph.conflictBehavior=fail', [
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $input,
            CURLOPT_INFILESIZE => $size,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'If-None-Match: *'],
        ]);
        $id = $created['id'] ?? '';
        self::id($id);
        return rtrim($directory, '/') . '/' . $id;
    }

    public function download(string $path): void
    {
        $url = $this->downloadUrl($path);
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $url, true, 303);
    }

    public function fetchTransferFile(string $path, $output, int $limit): void
    {
        $url = $this->downloadUrl($path);
        $ca = $this->config['ca_file'] ?? '';
        if (!is_string($ca) || ($ca !== '' && (!is_file($ca) || !is_readable($ca)))) {
            throw new FileManagerException('Confira o pacote PEM da Microsoft em ca_file.', 502);
        }
        $deadline = microtime(true) + 40;
        for ($hop = 0; $hop < 3; $hop++) {
            self::assertDownloadUrl($url);
            if (!ftruncate($output, 0) || !rewind($output)) {
                throw new FileManagerException('Não foi possível preparar o download do OneDrive.', 503);
            }
            $remaining = (int)ceil($deadline - microtime(true));
            if ($remaining < 1) throw new FileManagerException('O download do OneDrive excedeu o tempo permitido.', 504);
            $received = 0;
            $curl = curl_init($url);
            try {
                $options = [
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_TIMEOUT => $remaining,
                    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($output, $limit, &$received): int {
                        $received += strlen($chunk);
                        if ($received > $limit) return 0;
                        return fwrite($output, $chunk) ?: 0;
                    },
                ];
                if ($ca !== '') $options[CURLOPT_CAINFO] = $ca;
                curl_setopt_array($curl, $options);
                if (curl_exec($curl) === false) {
                    if ($received > $limit) throw new FileManagerException('O arquivo do OneDrive excedeu o limite da transferência.', 413);
                    $error = curl_errno($curl);
                    throw new FileManagerException("Não foi possível baixar o arquivo do OneDrive (cURL $error).", 502);
                }
                $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                if ($status === 200) return;
                $redirect = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
                if (!in_array($status, [301, 302, 303, 307, 308], true) || !is_string($redirect) || $redirect === '') {
                    throw new FileManagerException("O OneDrive recusou o download (HTTP $status).", 502);
                }
                $url = $redirect;
            } finally {
                curl_close($curl);
            }
        }
        throw new FileManagerException('O download do OneDrive excedeu o limite de redirecionamentos.', 502);
    }

    private function downloadUrl(string $path): string
    {
        $response = MicrosoftIdentity::graph($this->config, $this->token,
            self::itemResource($path) . '/content', [], true);
        $url = $response['location'] ?? null;
        if (!is_string($url) || $url === '') {
            throw new FileManagerException('O Microsoft Graph não retornou um link para baixar este item do OneDrive.', 502);
        }
        self::assertDownloadUrl($url);
        return $url;
    }

    private static function assertDownloadUrl(string $url): void
    {
        // Examine only the authority. Keep the signed path and query exactly as issued.
        if (preg_match('/[[:cntrl:] ]/', $url) || str_contains($url, chr(92))
            || !preg_match('~^https://([a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*)(?::443)?(?:[/?]|$)~iD', $url, $match)
            || str_contains($url, '#')) {
            throw new FileManagerException('O OneDrive retornou uma URL de download fora do formato HTTPS esperado.', 502);
        }

        $host = strtolower($match[1]);
        $hosts = self::downloadHosts();
        if (in_array($host, $hosts['exact'], true)) return;
        foreach ($hosts['suffixes'] as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) return;
        }
        throw new FileManagerException("Domínio de download do OneDrive não reconhecido: $host.", 502);
    }

    private static function downloadHosts(): array
    {
        static $hosts = null;
        if ($hosts !== null) return $hosts;

        $accepted = ['exact' => [], 'suffixes' => []];
        $directory = dirname(__DIR__) . '/config/';
        $default = $directory . 'onedrive-download-hosts.json';
        if (!is_file($default)) {
            throw new FileManagerException('A lista de downloads do OneDrive está ausente em config/onedrive-download-hosts.json.', 503);
        }
        $local = $directory . 'onedrive-download-hosts.local.json';
        foreach ([$default, $local] as $file) {
            if (!is_file($file)) continue;
            $name = basename($file);
            try {
                $config = SettingsFile::read($file);
            } catch (FileManagerException) {
                throw new FileManagerException("Configuração JSON inválida em config/$name.", 503);
            }
            if (array_diff_key($config, $accepted)) {
                throw new FileManagerException("Use apenas exact e suffixes em config/$name.", 503);
            }
            foreach ($accepted as $group => $entries) {
                $extra = $config[$group] ?? [];
                if (!is_array($extra) || array_values($extra) !== $extra) {
                    throw new FileManagerException("O campo $group precisa ser uma lista em config/$name.", 503);
                }
                foreach ($extra as $domain) {
                    if (!is_string($domain) || strlen($domain) > 253
                        || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD', $domain)) {
                        throw new FileManagerException("Use somente nomes de domínio em config/$name, sem URL, porta ou curinga.", 503);
                    }
                    $entries[] = strtolower($domain);
                }
                $accepted[$group] = array_values(array_unique($entries));
            }
        }
        return $hosts = $accepted;
    }

}
