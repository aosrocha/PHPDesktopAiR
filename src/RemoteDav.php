<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/SettingsFile.php';

final class RemoteDav
{
    private PDO $db;
    private const CONFIG = __DIR__ . '/../config/webdav-servers.local.php';
    private const JSON_CONFIG = __DIR__ . '/../config/webdav-servers.json';
    private const KEY = __DIR__ . '/../config/webdav.key';
    private const CA_FILE = __DIR__ . '/../config/webdav-ca.pem';

    public function __construct(string $dbFile)
    {
        $this->db = Database::connect($dbFile);
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->db->exec(
                'CREATE TABLE IF NOT EXISTS remote_dav_mounts (
                    id TEXT PRIMARY KEY, owner_id INTEGER NOT NULL, name TEXT NOT NULL,
                    server_id TEXT NOT NULL, endpoint TEXT NOT NULL, credentials TEXT NOT NULL
                );
                CREATE INDEX IF NOT EXISTS remote_dav_mounts_by_owner ON remote_dav_mounts (owner_id)'
            );
        }
    }

    public function settings(): array
    {
        $config = is_file(self::JSON_CONFIG) ? SettingsFile::read(self::JSON_CONFIG)
            : (is_file(self::CONFIG) ? require self::CONFIG : []);
        if (!is_array($config)) throw new FileManagerException('Configuração de servidores WebDAV inválida.', 400);
        return $this->normalizeServers($config);
    }

    public function saveSettings(array $config): void
    {
        SettingsFile::save(self::JSON_CONFIG, $this->normalizeServers($config));
    }

    private function normalizeServers(array $config): array
    {
        $servers = [];
        foreach ($config as $id => $server) {
            if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $id)
                || !is_array($server) || !is_string($server['name'] ?? null) || !is_string($server['url'] ?? null)
                || trim($server['name']) === '' || strlen($server['name']) > 100) {
                throw new FileManagerException('Servidor WebDAV configurado de forma inválida.', 400);
            }
            $url = rtrim($server['url'], '/') . '/';
            $parts = parse_url($url);
            $host = $parts['host'] ?? '';
            $scheme = $parts['scheme'] ?? '';
            $loopback = in_array($host, ['127.0.0.1', '[::1]'], true);
            if (filter_var($url, FILTER_VALIDATE_URL) === false || $host === ''
                || ($scheme !== 'https' && !($scheme === 'http' && $loopback))
                || isset($parts['user']) || isset($parts['pass'])
                || isset($parts['query']) || isset($parts['fragment'])) {
                throw new FileManagerException('O servidor WebDAV precisa de uma URL HTTPS sem credenciais, consulta ou fragmento.', 400);
            }
            $this->pathParts($parts['path'] ?? '/');
            $access = $server['access'] ?? 'RO';
            if (!in_array($access, ['RO', 'RW'], true)) {
                throw new FileManagerException('Use RO ou RW para o acesso WebDAV.', 400);
            }
            $servers[$id] = ['name' => $server['name'], 'url' => $url, 'access' => $access];
        }
        return $servers;
    }

    public function availableServers(): array
    {
        $out = [];
        foreach ($this->settings() as $id => $server) {
            $out[] = ['id' => $id, 'name' => $server['name'], 'access' => $server['access']];
        }
        return $out;
    }

    public function mounts(int $owner): array
    {
        $st = $this->db->prepare('SELECT id, name, server_id FROM remote_dav_mounts WHERE owner_id = ? ORDER BY name');
        $st->execute([$owner]);
        $servers = $this->settings();
        return array_map(static fn(array $row): array => $row + [
            'type' => 'webdav', 'access' => $servers[$row['server_id']]['access'] ?? 'RO', 'supported' => true,
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    public function add(int $owner, string $server, string $name, string $username, string $password): void
    {
        $endpoint = $this->settings()[$server]['url'] ?? null;
        if ($endpoint === null) throw new FileManagerException('Escolha um servidor WebDAV autorizado.', 400);
        if ($name === '' || strlen($name) > 100 || strlen($username) > 255 || strlen($password) > 512
            || str_contains($username, ':') || preg_match('/[\x00-\x1f]/', $username . $password)) {
            throw new FileManagerException('Nome ou credenciais da conexão inválidos.', 400);
        }
        $st = $this->db->prepare(
            'INSERT INTO remote_dav_mounts (id, owner_id, name, server_id, endpoint, credentials) VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            'webdav-' . bin2hex(random_bytes(12)), $owner, $name, $server, $endpoint,
            $this->encrypt(json_encode([$username, $password], JSON_THROW_ON_ERROR)),
        ]);
    }

    public function remove(int $owner, string $id): void
    {
        $st = $this->db->prepare('DELETE FROM remote_dav_mounts WHERE id = ? AND owner_id = ?');
        $st->execute([$id, $owner]);
        if ($st->rowCount() === 0) throw new FileManagerException('Conexão não encontrada.', 404);
    }

    private function key(bool $create): string
    {
        if (!$create && !is_file(self::KEY)) throw new RuntimeException('Chave das conexões WebDAV ausente.');
        $file = fopen(self::KEY, $create ? 'c+b' : 'rb');
        if ($file === false) throw new RuntimeException('Não foi possível abrir a chave WebDAV.');
        try {
            if (!flock($file, $create ? LOCK_EX : LOCK_SH)) throw new RuntimeException('Não foi possível ler a chave WebDAV.');
            $key = stream_get_contents($file);
            if ($key === '' && $create) {
                if (PHP_OS_FAMILY !== 'Windows' && !chmod(self::KEY, 0600)) {
                    throw new RuntimeException('Não foi possível proteger a chave WebDAV.');
                }
                $key = random_bytes(32);
                if (fwrite($file, $key) !== 32 || !fflush($file)) throw new RuntimeException('Não foi possível gravar a chave WebDAV.');
            }
            if ($key === false || strlen($key) !== 32) throw new RuntimeException('Chave WebDAV inválida.');
            return $key;
        } finally {
            fclose($file);
        }
    }

    private function encrypt(string $plain): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $data = openssl_encrypt($plain, 'aes-256-gcm', $this->key(true), OPENSSL_RAW_DATA, $nonce, $tag);
        if ($data === false) throw new RuntimeException('Não foi possível proteger as credenciais WebDAV.');
        return base64_encode($nonce . $tag . $data);
    }

    private function decrypt(string $stored): array
    {
        $data = base64_decode($stored, true);
        if ($data === false || strlen($data) <= 28) throw new RuntimeException('Credenciais WebDAV inválidas.');
        $plain = openssl_decrypt(
            substr($data, 28), 'aes-256-gcm', $this->key(false), OPENSSL_RAW_DATA,
            substr($data, 0, 12), substr($data, 12, 16)
        );
        if ($plain === false) throw new RuntimeException('Não foi possível abrir as credenciais WebDAV.');
        return json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function isRemotePath(string $path): bool
    {
        return preg_match('#^/webdav-[a-f0-9]{24}(?:/|$)#D', $path) === 1;
    }

    private static function validName(string $name): bool
    {
        return $name !== '' && $name !== '.' && $name !== '..' && preg_match('//u', $name)
            && !preg_match('~[/\\\\\x00-\x1f]~', $name);
    }

    private function pathParts(string $path): array
    {
        $path = trim($path, '/');
        if ($path === '') return [];
        $parts = array_map('rawurldecode', explode('/', $path));
        foreach ($parts as $part) {
            if (!self::validName($part)) throw new FileManagerException('Caminho WebDAV inválido.', 400);
        }
        return $parts;
    }

    private function target(int $owner, string $virtual): array
    {
        $parts = explode('/', ltrim($virtual, '/'));
        $id = array_shift($parts);
        if (end($parts) === '') array_pop($parts);
        foreach ($parts as $part) {
            if (!self::validName($part)) throw new FileManagerException('Caminho WebDAV inválido.', 400);
        }
        $st = $this->db->prepare('SELECT * FROM remote_dav_mounts WHERE id = ? AND owner_id = ?');
        $st->execute([$id, $owner]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new FileManagerException('Conexão WebDAV não encontrada.', 404);
        $server = $this->settings()[$row['server_id']] ?? null;
        $endpoint = $server['url'] ?? null;
        if ($endpoint !== $row['endpoint']) {
            throw new FileManagerException('O endereço autorizado mudou. Cadastre novamente a conexão.', 409);
        }
        $baseParts = $this->pathParts(parse_url($endpoint, PHP_URL_PATH) ?: '/');
        $row['access'] = $server['access'];
        return [$id, $row, $parts, $baseParts];
    }

    private function transfer(array $mount, string $url, string $method, $output, ?int $limit = null): void
    {
        if (!function_exists('curl_init')) throw new FileManagerException('Habilite a extensão cURL no PHP.', 501);
        $credentials = $this->decrypt($mount['credentials']);
        $response = $this->request($credentials, $url, $method, $output, $limit === null ? [] : [CURLOPT_TIMEOUT => 45], $limit);
        if ($method === 'PROPFIND' && str_ends_with($url, '/')
            && parse_url($url, PHP_URL_PATH) !== '/'
            && ($response['status'] === 404 || (
                in_array($response['status'], [301, 302, 307, 308], true)
                && in_array($response['redirect'], [
                    rtrim($url, '/'), rtrim((string)parse_url($url, PHP_URL_PATH), '/'),
                ], true)
            ))) {
            // Repete somente o mesmo recurso autorizado, sem a barra final.
            if (!ftruncate($output, 0) || !rewind($output)) {
                throw new RuntimeException('Não foi possível preparar a nova resposta WebDAV.');
            }
            $response = $this->request($credentials, rtrim($url, '/'), $method, $output);
        }
        if ($response['limited']) throw new FileManagerException('O WebDAV excedeu o limite de transferência.', 413);
        $status = $response['status'];
        if ($status === 401 || $status === 403) {
            throw new FileManagerException("O servidor WebDAV recusou o acesso (HTTP $status). Confira as credenciais e as permissões.", 502);
        }
        if ($status === 404) {
            throw new FileManagerException('Caminho WebDAV não encontrado (HTTP 404). Confira a URL configurada.', 404);
        }
        if ($response['error'] !== 0) {
            $reason = match ($response['error']) {
                6 => 'o nome do servidor não foi resolvido',
                7 => 'não foi possível conectar ao servidor',
                23 => 'não foi possível receber a resposta completa',
                28 => 'o servidor excedeu o tempo de resposta',
                35 => 'a negociação TLS falhou',
                60, 77 => 'falha ao validar o TLS. Confira o certificado do servidor e o arquivo config/webdav-ca.pem ou a opção curl.cainfo',
                default => 'a transferência falhou',
            };
            throw new FileManagerException("WebDAV: $reason (cURL {$response['error']}).", 502);
        }
        if ($status !== ($method === 'PROPFIND' ? 207 : 200)) {
            $reason = $status >= 300 && $status < 400
                ? 'o servidor redirecionou para outro endereço. Configure a URL WebDAV final'
                : "resposta inesperada para $method";
            throw new FileManagerException("WebDAV: $reason (HTTP $status).", 502);
        }
        rewind($output);
    }

    private function request(array $credentials, string $url, string $method, $output, array $extra = [], ?int $limit = null): array
    {
        [$user, $password] = $credentials;
        $curl = curl_init($url);
        $received = 0;
        $location = '';
        try {
            $options = [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROXY => '',
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => $method === 'PROPFIND' ? 20 : 300,
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                CURLOPT_USERPWD => $user . ':' . $password,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
                    if (str_starts_with($line, 'HTTP/')) $location = '';
                    if (strncasecmp($line, 'Location:', 9) === 0) $location = trim(substr($line, 9));
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use ($output, $method, $limit, &$received): int {
                    $received += strlen($data);
                    if ($received > ($limit ?? ($method === 'GET' ? PHP_INT_MAX : 2 * 1024 * 1024))) return 0;
                    return fwrite($output, $data) ?: 0;
                },
            ];
            if (str_starts_with($url, 'https://') && file_exists(self::CA_FILE)) {
                if (!is_file(self::CA_FILE) || !is_readable(self::CA_FILE)) {
                    throw new FileManagerException('O PHP não conseguiu ler config/webdav-ca.pem.', 502);
                }
                $options[CURLOPT_CAINFO] = self::CA_FILE;
            }
            if ($method === 'PROPFIND') {
                $options[CURLOPT_HTTPHEADER] = ['Depth: 1', 'Content-Type: application/xml; charset=utf-8'];
                $options[CURLOPT_POSTFIELDS] = '<?xml version="1.0" encoding="UTF-8"?>'
                    . '<D:propfind xmlns:D="DAV:"><D:prop><D:resourcetype/><D:getcontentlength/>'
                    . '<D:getlastmodified/><D:getetag/></D:prop></D:propfind>';
            }
            curl_setopt_array($curl, $extra + $options);
            curl_exec($curl);
            return [
                'status' => (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
                'redirect' => $location !== '' ? $location : curl_getinfo($curl, CURLINFO_REDIRECT_URL),
                'error' => curl_errno($curl),
                'limited' => $limit !== null && $received > $limit,
            ];
        } finally {
            curl_close($curl);
        }
    }

    public function listing(int $owner, string $virtual): array
    {
        [$id, $mount, $parts, $base] = $this->target($owner, $virtual);
        if (!class_exists(DOMDocument::class)) throw new FileManagerException('Habilite a extensão DOM do PHP.', 501);
        $url = $mount['endpoint'] . ($parts === [] ? '' : implode('/', array_map('rawurlencode', $parts)) . '/');
        $stream = tmpfile();
        if ($stream === false) throw new RuntimeException('Não foi possível criar o arquivo temporário.');
        try {
            $this->transfer($mount, $url, 'PROPFIND', $stream);
            $dom = new DOMDocument();
            if (!@$dom->loadXML(stream_get_contents($stream) ?: '', LIBXML_NONET)
                || $dom->doctype !== null || $dom->documentElement?->namespaceURI !== 'DAV:'
                || $dom->documentElement?->localName !== 'multistatus') {
                throw new FileManagerException('Resposta XML WebDAV inválida.', 502);
            }
            $xp = new DOMXPath($dom);
            $xp->registerNamespace('d', 'DAV:');
            $items = [];
            $prefix = [...$base, ...$parts];
            $origin = parse_url($mount['endpoint']);
            foreach ($xp->query('/d:multistatus/d:response') as $response) {
                $href = parse_url($xp->evaluate('string(d:href)', $response));
                if (!$href || !isset($href['path']) || !str_starts_with($href['path'], '/')) continue;
                if (isset($href['host']) &&
                    (strcasecmp($href['host'], $origin['host']) !== 0
                     || ($href['scheme'] ?? $origin['scheme']) !== $origin['scheme']
                     || ($href['port'] ?? (isset($href['scheme']) && $href['scheme'] === 'http' ? 80 : 443))
                        !== ($origin['port'] ?? ($origin['scheme'] === 'http' ? 80 : 443)))) {
                    continue;
                }
                try {
                    $child = $this->pathParts($href['path']);
                } catch (FileManagerException $e) {
                    continue;
                }
                if (count($child) !== count($prefix) + 1 || array_slice($child, 0, -1) !== $prefix) continue;
                $property = $xp->query('d:propstat[contains(d:status, " 200 ")]/d:prop', $response)->item(0);
                if ($property === null) continue;
                $name = end($child);
                $dir = $xp->evaluate('boolean(d:resourcetype/d:collection)', $property);
                $modified = $xp->evaluate('string(d:getlastmodified)', $property);
                $length = $xp->evaluate('string(d:getcontentlength)', $property);
                $items[$name] = [
                    'name' => $name, 'vpath' => '/' . $id . '/' . implode('/', [...$parts, $name]),
                    'isDir' => $dir, 'size' => $dir || !preg_match('/^[0-9]+$/D', $length) ? null : (int)$length,
                    'mtime' => $modified === '' ? null : (strtotime($modified) ?: null),
                    'version' => $xp->evaluate('string(d:getetag)', $property),
                    'readable' => true, 'writable' => $mount['access'] === 'RW', 'remote' => true,
                ];
            }
            return ['vpath' => $virtual, 'items' => array_values($items), 'writable' => $mount['access'] === 'RW'];
        } finally {
            fclose($stream);
        }
    }

    private function change(array $mount, array $parts, string $method, array $options = []): void
    {
        if ($mount['access'] !== 'RW' || $parts === []) {
            throw new FileManagerException('A operação exige acesso RW a um item dentro da conexão WebDAV.', 403);
        }
        if (!function_exists('curl_init')) throw new FileManagerException('Habilite a extensão cURL no PHP.', 501);
        $output = tmpfile();
        if ($output === false) throw new FileManagerException('Não foi possível abrir um arquivo temporário.', 503);
        try {
            $url = self::itemUrl($mount, $parts);
            $result = $this->request($this->decrypt($mount['credentials']), $url, $method, $output, $options);
            $status = $result['status'];
            if ($result['error'] === 0 && in_array($status, [200, 201, 204], true)) return;
            $message = match ($status) {
                401, 403 => 'O servidor WebDAV recusou a escrita. Confira as permissões da conta remota.',
                405, 409, 412 => 'O servidor WebDAV recusou a operação. Confira se o destino existe ou se já há um item com esse nome.',
                207 => 'O WebDAV informou falha em parte da operação. Atualize a pasta para conferir o resultado.',
                423 => 'O item está bloqueado no servidor WebDAV.',
                default => 'O servidor WebDAV não concluiu a operação.',
            };
            throw new FileManagerException($message . ' (HTTP ' . $status . ', cURL ' . $result['error'] . ').', 502);
        } finally {
            fclose($output);
        }
    }

    private static function itemUrl(array $mount, array $parts): string
    {
        return $mount['endpoint'] . implode('/', array_map('rawurlencode', $parts));
    }

    public function makeDirectory(int $owner, string $path): void
    {
        [, $mount, $parts] = $this->target($owner, $path);
        $this->change($mount, $parts, 'MKCOL');
    }

    public function renameItem(int $owner, string $path, string $name): void
    {
        [, $mount, $parts] = $this->target($owner, $path);
        if (!self::validName($name) || $parts === []) throw new FileManagerException('Nome ou caminho inválido.', 400);
        if ($mount['access'] === 'RW' && end($parts) === $name) return;
        if (!function_exists('curl_init')) throw new FileManagerException('Habilite a extensão cURL no PHP.', 501);
        $destination = self::itemUrl($mount, [...array_slice($parts, 0, -1), $name]);
        $this->change($mount, $parts, 'MOVE', [
            CURLOPT_HTTPHEADER => ['Destination: ' . $destination, 'Overwrite: F'],
        ]);
    }

    public function transferItem(int $owner, string $from, string $to, bool $move): array
    {
        [$sourceId, $mount, $source] = $this->target($owner, $from);
        [$targetId, , $directory] = $this->target($owner, $to);
        if ($sourceId !== $targetId || $source === []) {
            throw new FileManagerException('Escolha um item e um destino na mesma conexão WebDAV.', 400);
        }
        if (array_slice($directory, 0, count($source)) === $source) {
            throw new FileManagerException('O destino está dentro da origem.', 400);
        }
        $target = [...$directory, end($source)];
        $path = '/' . $sourceId . '/' . implode('/', $target);
        if ($move && $target === $source && $mount['access'] === 'RW') return ['ok' => true, 'vpath' => $path];
        if ($target === $source) throw new FileManagerException('Escolha outra pasta para copiar o item.', 409);
        if (!function_exists('curl_init')) throw new FileManagerException('Habilite a extensão cURL no PHP.', 501);
        $headers = ['Destination: ' . self::itemUrl($mount, $target), 'Overwrite: F'];
        if (!$move) $headers[] = 'Depth: infinity';
        $this->change($mount, $source, $move ? 'MOVE' : 'COPY', [CURLOPT_HTTPHEADER => $headers]);
        return ['ok' => true, 'vpath' => $path];
    }

    public function deleteItem(int $owner, string $path): void
    {
        [, $mount, $parts] = $this->target($owner, $path);
        $this->change($mount, $parts, 'DELETE');
    }

    public function upload(int $owner, string $directory, array $file): array
    {
        $name = $file['name'] ?? '';
        $temp = $file['tmp_name'] ?? '';
        if (!is_string($name) || !is_string($temp) || !is_uploaded_file($temp)) {
            throw new FileManagerException('Arquivo enviado inválido.', 400);
        }
        $source = fopen($temp, 'rb');
        if ($source === false) throw new FileManagerException('Não foi possível ler o arquivo enviado.', 503);
        try {
            $this->storeTransferFile($owner, $directory, $name, $source);
            return ['name' => $name];
        } finally {
            fclose($source);
        }
    }

    public function storeTransferFile(int $owner, string $directory, string $name, $source, int $timeout = 300): string
    {
        [, $mount, $parts] = $this->target($owner, $directory);
        if (!self::validName($name)) throw new FileManagerException('Nome inválido no WebDAV.', 400);
        if (!function_exists('curl_init')) throw new FileManagerException('Habilite a extensão cURL no PHP.', 501);
        $stat = fstat($source);
        if ($stat === false || !rewind($source)) throw new FileManagerException('Não foi possível preparar o arquivo.', 503);
        $this->change($mount, [...$parts, $name], 'PUT', [
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $source,
            CURLOPT_INFILESIZE => $stat['size'],
            CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'If-None-Match: *'],
            CURLOPT_TIMEOUT => $timeout,
        ]);
        return rtrim($directory, '/') . '/' . $name;
    }

    public function fetchTransferFile(int $owner, string $path, $output, int $limit): void
    {
        [, $mount, $parts] = $this->target($owner, $path);
        if ($parts === []) throw new FileManagerException('Escolha um arquivo WebDAV.', 400);
        $this->transfer($mount, self::itemUrl($mount, $parts), 'GET', $output, $limit);
    }

    public function download(int $owner, string $virtual): void
    {
        [, $mount, $parts] = $this->target($owner, $virtual);
        if ($parts === []) throw new FileManagerException('Escolha um arquivo WebDAV.', 400);
        $stream = tmpfile();
        if ($stream === false) throw new RuntimeException('Não foi possível criar o arquivo temporário.');
        try {
            $url = $mount['endpoint'] . implode('/', array_map('rawurlencode', $parts));
            $this->transfer($mount, $url, 'GET', $stream);
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename*=UTF-8\'\'' . rawurlencode(end($parts)));
            header('X-Content-Type-Options: nosniff');
            header('Content-Length: ' . fstat($stream)['size']);
            fpassthru($stream);
        } finally {
            fclose($stream);
        }
    }
}
