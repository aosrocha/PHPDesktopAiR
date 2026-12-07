<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/SettingsFile.php';

final class RemoteFtp
{
    private const CONFIG = __DIR__ . '/../config/ftp-servers.json';
    private const KEY = __DIR__ . '/../config/ftp.key';
    private const CA = __DIR__ . '/../config/ftp-ca.pem';
    private const MAX_FILE = 256 * 1024 * 1024;
    private PDO $db;

    public function __construct(string $dbFile)
    {
        $this->db = Database::connect($dbFile);
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->db->exec('CREATE TABLE IF NOT EXISTS remote_ftp_mounts (
                id TEXT PRIMARY KEY, owner_id INTEGER NOT NULL, name TEXT NOT NULL,
                server_id TEXT NOT NULL, endpoint_hash TEXT NOT NULL, credentials TEXT NOT NULL
            ); CREATE INDEX IF NOT EXISTS remote_ftp_mounts_by_owner ON remote_ftp_mounts (owner_id)');
        }
    }

    public static function contains(string $path): bool
    {
        return preg_match('~^/(?:ftp|sftp)-[a-f0-9]{24}(?:/|$)~D', $path) === 1;
    }

    public function settings(): array
    {
        return $this->normalize(SettingsFile::read(self::CONFIG));
    }

    public function saveSettings(array $settings): void
    {
        SettingsFile::save(self::CONFIG, $this->normalize($settings));
    }

    private function normalize(array $settings): array
    {
        $servers = [];
        foreach ($settings as $id => $server) {
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) || !is_array($server)
                || !is_string($server['name'] ?? null) || trim($server['name']) === '' || strlen($server['name']) > 100
                || !is_string($server['url'] ?? null) || !filter_var($server['url'], FILTER_VALIDATE_URL)) {
                throw new FileManagerException('Informe identificador, nome e URL válidos para cada servidor FTP/SFTP.', 400);
            }
            $parts = parse_url($server['url']);
            $scheme = $parts['scheme'] ?? '';
            if (!in_array($scheme, ['ftp', 'ftps', 'sftp'], true) || empty($parts['host'])
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
                || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))) {
                throw new FileManagerException('Use uma URL ftp://, ftps:// ou sftp:// sem credenciais, consulta ou fragmento.', 400);
            }
            $base = trim($parts['path'] ?? '', '/');
            foreach ($base === '' ? [] : explode('/', $base) as $name) self::validName(rawurldecode($name));
            $url = rtrim($server['url'], '/') . '/';
            $entry = ['name' => trim($server['name']), 'url' => $url];
            if ($scheme === 'sftp') {
                $pin = $server['hostKeySha256'] ?? null;
                if (!is_string($pin) || !preg_match('~^SHA256:[A-Za-z0-9+/]{43}=?$~D', $pin)) {
                    throw new FileManagerException('Informe a impressão digital SHA256 da chave do servidor SFTP.', 400);
                }
                $entry['hostKeySha256'] = rtrim($pin, '=');
            } elseif ($scheme === 'ftp') {
                $tls = $server['tls'] ?? false;
                if (!is_bool($tls)) throw new FileManagerException('Use true ou false na opção TLS do FTP.', 400);
                $entry['tls'] = $tls;
            }
            $servers[$id] = $entry;
        }
        return $servers;
    }

    public function availableServers(): array
    {
        $servers = [];
        foreach ($this->settings() as $id => $server) {
            $servers[] = ['id' => $id, 'name' => $server['name'], 'protocol' => self::scheme($server)];
        }
        return $servers;
    }

    private static function scheme(array $server): string
    {
        return (string)parse_url($server['url'], PHP_URL_SCHEME);
    }

    private static function endpointHash(array $server): string
    {
        unset($server['name']);
        return hash('sha256', json_encode($server, JSON_THROW_ON_ERROR));
    }

    public function mounts(int $owner): array
    {
        $servers = $this->settings();
        if (!is_file(self::CONFIG)) return [];
        $query = $this->db->prepare('SELECT id, name, server_id, endpoint_hash FROM remote_ftp_mounts WHERE owner_id = ? ORDER BY name');
        $query->execute([$owner]);
        $mounts = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $server = $servers[$row['server_id']] ?? null;
            $mounts[] = [
                'id' => $row['id'], 'name' => $row['name'], 'server_id' => $row['server_id'],
                'access' => 'RO', 'type' => str_starts_with($row['id'], 'sftp-') ? 'sftp' : 'ftp',
                'supported' => $server !== null && hash_equals($row['endpoint_hash'], self::endpointHash($server)),
            ];
        }
        return $mounts;
    }

    public function add(int $owner, string $serverId, string $name, string $username, string $password): void
    {
        $server = $this->settings()[$serverId] ?? null;
        if ($server === null) throw new FileManagerException('Escolha um servidor FTP/SFTP permitido.', 400);
        if ($name === '' || strlen($name) > 100 || $username === '' || strlen($username) > 255
            || strlen($password) > 1024 || preg_match('/[[:cntrl:]]/', $username . $password)) {
            throw new FileManagerException('Nome da conexão ou credenciais inválidas.', 400);
        }
        $protocol = self::scheme($server);
        self::capabilities($protocol);
        $id = ($protocol === 'sftp' ? 'sftp-' : 'ftp-') . bin2hex(random_bytes(12));
        $endpoint = self::endpointHash($server);
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode([$username, $password], JSON_THROW_ON_ERROR), 'aes-256-gcm', self::key(true),
            OPENSSL_RAW_DATA, $nonce, $tag, "$owner:$id:$endpoint");
        if ($cipher === false) throw new FileManagerException('Não foi possível criptografar as credenciais FTP/SFTP.', 503);
        $this->db->prepare('INSERT INTO remote_ftp_mounts (id, owner_id, name, server_id, endpoint_hash, credentials)
            VALUES (?, ?, ?, ?, ?, ?)')->execute([$id, $owner, $name, $serverId, $endpoint, base64_encode($nonce . $tag . $cipher)]);
    }

    public function remove(int $owner, string $id): void
    {
        $query = $this->db->prepare('DELETE FROM remote_ftp_mounts WHERE id = ? AND owner_id = ?');
        $query->execute([$id, $owner]);
        if (!$query->rowCount()) throw new FileManagerException('Conexão não encontrada.', 404);
    }

    private static function key(bool $create): string
    {
        if (!function_exists('openssl_encrypt')) throw new FileManagerException('Habilite OpenSSL no PHP.', 501);
        $file = @fopen(self::KEY, $create ? 'c+b' : 'rb');
        if ($file === false) throw new FileManagerException('Confira a chave ftp.key e as permissões da pasta config.', 503);
        try {
            if (!flock($file, $create ? LOCK_EX : LOCK_SH)) throw new FileManagerException('Não foi possível bloquear ftp.key.', 503);
            $key = stream_get_contents($file);
            if ($key === '' && $create) {
                if (PHP_OS_FAMILY !== 'Windows' && !chmod(self::KEY, 0600)) {
                    throw new FileManagerException('Não foi possível proteger ftp.key.', 503);
                }
                $key = random_bytes(32);
                if (fwrite($file, $key) !== 32 || !fflush($file)) throw new FileManagerException('Não foi possível gravar ftp.key.', 503);
            }
            if (!is_string($key) || strlen($key) !== 32) throw new FileManagerException('Chave FTP/SFTP inválida.', 503);
            return $key;
        } finally {
            fclose($file);
        }
    }

    private static function validName(string $name): void
    {
        if ($name === '' || $name === '.' || $name === '..' || strlen($name) > 512
            || str_contains($name, '/') || str_contains($name, chr(92))
            || (str_contains($name, '%') && preg_match('/%[0-9a-f]{2}/i', $name))
            || !preg_match('//u', $name) || preg_match('/[[:cntrl:]]/', $name)) {
            throw new FileManagerException('Nome de arquivo ou pasta FTP/SFTP inválido.', 400);
        }
    }

    private function target(int $owner, string $path): array
    {
        if (!self::contains($path)) throw new FileManagerException('Caminho FTP/SFTP inválido.', 400);
        $parts = explode('/', trim($path, '/'));
        $id = array_shift($parts);
        if (count($parts) > 64) throw new FileManagerException('O caminho FTP/SFTP é profundo demais.', 400);
        foreach ($parts as $part) self::validName($part);
        $query = $this->db->prepare('SELECT server_id, endpoint_hash, credentials FROM remote_ftp_mounts WHERE id = ? AND owner_id = ?');
        $query->execute([$id, $owner]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new FileManagerException('Conexão FTP/SFTP não encontrada.', 404);
        $server = $this->settings()[$row['server_id']] ?? null;
        if ($server === null || !hash_equals($row['endpoint_hash'], self::endpointHash($server))) {
            throw new FileManagerException('O endereço ou a segurança do servidor mudou. Cadastre a conexão novamente.', 409);
        }
        $raw = base64_decode($row['credentials'], true);
        if ($raw === false || strlen($raw) <= 28) throw new FileManagerException('Credenciais FTP/SFTP inválidas.', 503);
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(false),
            OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), "$owner:$id:" . $row['endpoint_hash']);
        if ($plain === false) throw new FileManagerException('Não foi possível ler as credenciais FTP/SFTP.', 503);
        return [$server, json_decode($plain, true, 512, JSON_THROW_ON_ERROR), $parts];
    }

    private static function capabilities(string $scheme): void
    {
        if (!function_exists('curl_init') || !in_array($scheme, curl_version()['protocols'] ?? [], true)) {
            throw new FileManagerException('O cURL deste PHP não oferece suporte a ' . strtoupper($scheme) . '.', 501);
        }
        if ($scheme === 'sftp' && !defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256')) {
            throw new FileManagerException('O PHP/cURL precisa oferecer verificação SHA256 da chave do servidor SFTP.', 501);
        }
    }

    private static function url(array $server, array $parts, bool $directory): string
    {
        $path = implode('/', array_map('rawurlencode', $parts));
        return $server['url'] . $path . ($directory && $path !== '' ? '/' : '');
    }

    /** @return array{code:int,status:int,limited:bool,tlsHint:string} */
    private function request(array $server, array $credentials, array $parts, bool $list, $output, int $limit, bool $mlsd = false): array
    {
        $scheme = self::scheme($server);
        self::capabilities($scheme);
        $mode = match ($scheme) { 'sftp' => CURLPROTO_SFTP, 'ftps' => CURLPROTO_FTPS, default => CURLPROTO_FTP };
        $written = 0;
        $curl = curl_init(self::url($server, $parts, $list));
        try {
            $options = [
                CURLOPT_PROTOCOLS => $mode,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY => '',
                CURLOPT_USERNAME => $credentials[0],
                CURLOPT_PASSWORD => $credentials[1],
                CURLOPT_CONNECTTIMEOUT => 7,
                CURLOPT_TIMEOUT => $list ? 15 : 60,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($output, $limit, &$written): int {
                    $written += strlen($chunk);
                    if ($written > $limit) return 0;
                    return fwrite($output, $chunk) ?: 0;
                },
            ];
            if ($scheme === 'sftp') {
                $options[CURLOPT_SSH_AUTH_TYPES] = CURLSSH_AUTH_PASSWORD;
                $options[CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256] = substr($server['hostKeySha256'], 7) . '=';
            } else {
                $options[CURLOPT_FTP_SKIP_PASV_IP] = true;
                if ($scheme === 'ftps' || ($server['tls'] ?? false)) {
                    $options[CURLOPT_USE_SSL] = CURLUSESSL_ALL;
                    $options[CURLOPT_SSL_VERIFYPEER] = true;
                    $options[CURLOPT_SSL_VERIFYHOST] = 2;
                    if (file_exists(self::CA)) {
                        if (!is_file(self::CA) || !is_readable(self::CA)) {
                            throw new FileManagerException('O PHP não conseguiu ler config/ftp-ca.pem.', 503);
                        }
                        $options[CURLOPT_CAINFO] = self::CA;
                    }
                }
                if ($mlsd) $options[CURLOPT_CUSTOMREQUEST] = 'MLSD';
            }
            if (!curl_setopt_array($curl, $options)) {
                throw new FileManagerException('O cURL não conseguiu aplicar a configuração de segurança FTP/SFTP.', 502);
            }
            curl_exec($curl);
            $code = curl_errno($curl);
            $tlsHint = '';
            if ($scheme !== 'sftp' && in_array($code, [51, 60, 77, 90], true)) {
                $detail = curl_error($curl);
                if (preg_match('/subject name|hostname mismatch|does not match .*host/i', $detail)) {
                    $tlsHint = 'O nome da URL não corresponde ao certificado FTPS. Use o nome DNS indicado no certificado.';
                } elseif (preg_match('/certificate has expired|certificate is not yet valid/i', $detail)) {
                    $tlsHint = 'O certificado FTPS está vencido ou ainda não é válido. Confira o certificado do servidor e o relógio.';
                } else {
                    $tlsHint = 'O PHP não conseguiu validar o certificado FTPS. Confira config/ftp-ca.pem ou curl.cainfo.';
                }
            }
            return ['code' => $code, 'status' => (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
                'limited' => $written > $limit, 'tlsHint' => $tlsHint];
        } finally {
            curl_close($curl);
        }
    }

    private static function check(array $result): void
    {
        if ($result['limited']) throw new FileManagerException('O FTP/SFTP excedeu o limite de transferência.', 413);
        if ($result['code'] === 0) return;
        $message = match ($result['code']) {
            9, 78 => 'O servidor recusou o caminho ou o item não existe.',
            51, 60, 77, 90 => $result['tlsHint'] ?: 'Confira a chave SHA256 cadastrada para o servidor SFTP.',
            67 => 'O servidor recusou o usuário ou a senha.',
            28 => 'O servidor excedeu o tempo de resposta.',
            default => 'O servidor FTP/SFTP não concluiu a operação.',
        };
        throw new FileManagerException($message . ' (cURL ' . $result['code'] . ', servidor ' . $result['status'] . ').', 502);
    }

    private static function parseLine(string $line, bool $mlsd): ?array
    {
        if ($mlsd && preg_match('/^((?:[^=; ]+=[^;]*;)+) (.+)$/D', $line, $match)) {
            $facts = [];
            foreach (explode(';', rtrim($match[1], ';')) as $fact) {
                [$key, $value] = explode('=', $fact, 2);
                $facts[strtolower($key)] = $value;
            }
            $type = strtolower($facts['type'] ?? '');
            if (!in_array($type, ['dir', 'file'], true)) return null;
            $date = preg_match('/^[0-9]{14}(?:\.[0-9]+)?$/D', $facts['modify'] ?? '')
                ? DateTimeImmutable::createFromFormat('!YmdHis', substr($facts['modify'], 0, 14), new DateTimeZone('UTC')) : false;
            return [$match[2], $type === 'dir', isset($facts['size']) && ctype_digit($facts['size']) ? (int)$facts['size'] : null,
                $date === false ? null : $date->getTimestamp()];
        }
        if (!$mlsd && preg_match('/^([d-])[rwxstST-]{9}[+@.]?\s+\d+\s+\S+\s+\S+\s+(\d+)\s+\S+\s+\d{1,2}\s+\S+ ([^\r\n]+)$/D', $line, $match)) {
            return [$match[3], $match[1] === 'd', (int)$match[2], null];
        }
        if (!$mlsd && preg_match('/^\d{2}-\d{2}-\d{2,4}\s+\d{1,2}:\d{2}(?:AM|PM)\s+(<DIR>|[\d,]+)\s+(.+)$/iD', $line, $match)) {
            return [$match[2], strtoupper($match[1]) === '<DIR>', (int)str_replace(',', '', $match[1]), null];
        }
        return null;
    }

    private function directory(array $server, array $credentials, array $parts): array
    {
        $output = tmpfile();
        if ($output === false) throw new FileManagerException('Não foi possível preparar a listagem FTP/SFTP.', 503);
        try {
            $mlsd = self::scheme($server) !== 'sftp';
            $result = $this->request($server, $credentials, $parts, true, $output, 2 * 1024 * 1024, $mlsd);
            if ($mlsd && $result['code'] !== 0 && in_array($result['status'], [500, 501, 502, 504], true)) {
                if (!ftruncate($output, 0) || !rewind($output)) throw new FileManagerException('Falha ao preparar a listagem.', 503);
                $mlsd = false;
                $result = $this->request($server, $credentials, $parts, true, $output, 2 * 1024 * 1024);
            }
            self::check($result);
            rewind($output);
            $entries = [];
            while (($line = fgets($output)) !== false) {
                $entry = self::parseLine(rtrim($line, "\r\n"), $mlsd);
                if ($entry === null) continue;
                try {
                    self::validName($entry[0]);
                } catch (FileManagerException) {
                    continue;
                }
                $entries[$entry[0]] = $entry;
            }
            return $entries;
        } finally {
            fclose($output);
        }
    }

    private function verifyPath(array $server, array $credentials, array $parts, bool $directory): void
    {
        $prefix = [];
        foreach ($parts as $index => $part) {
            $entry = $this->directory($server, $credentials, $prefix)[$part] ?? null;
            $expected = $directory || $index < count($parts) - 1;
            if ($entry === null || $entry[1] !== $expected) {
                throw new FileManagerException('Item FTP/SFTP não encontrado na pasta permitida.', 404);
            }
            $prefix[] = $part;
        }
    }

    public function listing(int $owner, string $path): array
    {
        [$server, $credentials, $parts] = $this->target($owner, $path);
        $this->verifyPath($server, $credentials, $parts, true);
        $items = [];
        foreach ($this->directory($server, $credentials, $parts) as [$name, $dir, $size, $mtime]) {
            $items[] = ['name' => $name, 'vpath' => rtrim($path, '/') . '/' . $name,
                'isDir' => $dir, 'size' => $dir ? null : $size, 'mtime' => $mtime,
                'readable' => true, 'writable' => false, 'remote' => true, 'canStream' => !$dir];
        }
        usort($items, static fn(array $a, array $b): int =>
            ($b['isDir'] <=> $a['isDir']) ?: strnatcasecmp($a['name'], $b['name']));
        return ['vpath' => $path, 'items' => $items, 'writable' => false];
    }

    public function fetchTransferFile(int $owner, string $path, $output, int $limit): void
    {
        [$server, $credentials, $parts] = $this->target($owner, $path);
        if ($parts === []) throw new FileManagerException('Escolha um arquivo FTP/SFTP.', 400);
        $this->verifyPath($server, $credentials, $parts, false);
        self::check($this->request($server, $credentials, $parts, false, $output, min($limit, self::MAX_FILE)));
    }

    public function download(int $owner, string $path): void
    {
        $output = tmpfile();
        if ($output === false) throw new FileManagerException('Não foi possível preparar o download.', 503);
        try {
            $this->fetchTransferFile($owner, $path, $output, self::MAX_FILE);
            rewind($output);
            header('Content-Type: application/octet-stream');
            header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode(basename($path)));
            header('Content-Length: ' . fstat($output)['size']);
            header('X-Content-Type-Options: nosniff');
            fpassthru($output);
        } finally {
            fclose($output);
        }
    }
}
