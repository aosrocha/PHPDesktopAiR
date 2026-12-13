<?php
declare(strict_types=1);

final class CloudAuthorizationExpired extends FileManagerException
{
}

final class CloudConnectionUnavailable extends FileManagerException
{
}

final class CloudConnection
{
    private const KEY = __DIR__ . '/../config/cloud-oauth.key';

    public function __construct(private PDO $db, private int $owner, private string $provider, private bool $calendar = false, private ?string $account = null)
    {
        if (!in_array($provider, ['google', 'microsoft'], true) || $owner < 1) {
            throw new InvalidArgumentException('Identificador de conexão inválido.');
        }
        if ($account !== null && (!$calendar || !preg_match('/^[a-f0-9]{64}$/D', $account))) {
            throw new InvalidArgumentException('Conta de agenda inválida.');
        }
        $table = $this->table();
        $db->exec("CREATE TABLE IF NOT EXISTS $table (
            user_id BIGINT NOT NULL, provider VARCHAR(80) NOT NULL, credentials TEXT NOT NULL,
            PRIMARY KEY (user_id, provider)
        )");
    }

    public function status(array $config): ?array
    {
        try {
            $auth = $this->active($config) ?? $this->recoverCalendar($config);
        } catch (CloudConnectionUnavailable) {
            return null;
        }
        return $auth === null ? null : ['access' => $auth['access']];
    }

    public function calendarAccountId(array $config): ?string
    {
        $auth = $this->active($config) ?? $this->recoverCalendar($config);
        return $auth === null ? null : hash('sha256', $auth['subject']);
    }

    public function save(array $auth): void
    {
        if (!$this->accepts($auth['access'] ?? null)) {
            throw new FileManagerException('A permissão recebida não corresponde à conexão solicitada.', 403);
        }
        if (!is_string($auth['refresh'] ?? null) || $auth['refresh'] === '') {
            throw new FileManagerException('O provedor não liberou a renovação automática. Autorize novamente a conexão.', 403);
        }
        $lock = $this->lock();
        try {
            if (!$this->linked($auth['subject'])) {
                throw new FileManagerException('A conta vinculada mudou. Autorize a conexão novamente.', 403);
            }
            $this->write($auth);
        } finally {
            fclose($lock);
        }
    }

    public function forget(): void
    {
        $lock = $this->lock();
        try {
            $this->delete();
        } finally {
            fclose($lock);
        }
    }

    public function access(array $config): ?array
    {
        $auth = $this->active($config) ?? $this->recoverCalendar($config);
        if ($auth === null || $auth['expires'] > time()) return $auth;

        $lock = $this->lock();
        try {
            $auth = $this->active($config);
            if ($auth === null || $auth['expires'] > time()) return $auth;

            try {
                $updated = $this->provider === 'google'
                    ? GoogleIdentity::refreshDrive($config, $auth)
                    : MicrosoftIdentity::refreshDrive($config, $auth);
            } catch (CloudAuthorizationExpired $error) {
                $this->delete();
                throw $error;
            }
            // Keep a valid connection on temporary provider failures. Only a confirmed
            // invalid grant removes the saved credentials.
            $auth = $updated + $auth;
            if (!$this->linked($auth['subject'])) return null;
            $this->write($auth);
            return $auth;
        } finally {
            fclose($lock);
        }
    }

    private function active(array $config, bool $misplacedCalendar = false): ?array
    {
        $st = $this->db->prepare('SELECT credentials FROM ' . $this->table() . ' WHERE user_id = ? AND provider = ?');
        $st->execute([$this->owner, $this->slot()]);
        $stored = $st->fetchColumn();
        if ($stored === false) return null;
        $auth = $this->decode($stored);
        if (!($misplacedCalendar ? ($auth['access'] ?? null) === 'CAL' : $this->accepts($auth['access'] ?? null))
            || $auth['owner'] !== $this->owner || $auth['client'] !== $config['client_id']
            || ($this->provider === 'microsoft' && $auth['authority'] !== $config['authority'])
            || !$this->linked($auth['subject'])) return null;
        return $auth;
    }

    private function accepts(mixed $access): bool
    {
        return $this->calendar ? $access === 'CAL' : in_array($access, ['RO', 'RW'], true);
    }

    private function recoverCalendar(array $config): ?array
    {
        if (!$this->calendar || $this->account !== null) return null;
        $drive = new self($this->db, $this->owner, $this->provider);
        if ($drive->active($config, true) === null) return null;

        // Older callbacks saved calendar credentials in the file storage slot.
        $calendarLock = $this->lock();
        try {
            if (($auth = $this->active($config)) !== null) return $auth;
            $driveLock = $drive->lock();
            try {
                $auth = $drive->active($config, true);
                if ($auth !== null) {
                    $this->write($auth);
                    $drive->delete();
                }
                return $auth;
            } finally {
                fclose($driveLock);
            }
        } finally {
            fclose($calendarLock);
        }
    }

    private function linked(string $subject): bool
    {
        if ($this->account !== null) return hash_equals($this->account, hash('sha256', $subject));
        return $this->provider === 'google'
            ? (new GoogleIdentity($this->db))->matches($this->owner, $subject)
            : (new MicrosoftIdentity($this->db))->linked($this->owner) === $subject;
    }

    private function delete(): void
    {
        $this->db->prepare('DELETE FROM ' . $this->table() . ' WHERE user_id = ? AND provider = ?')
            ->execute([$this->owner, $this->slot()]);
    }

    private function write(array $auth): void
    {
        if (!is_string($auth['token'] ?? null) || strlen($auth['token']) > 16384
            || !is_string($auth['refresh'] ?? null) || strlen($auth['refresh']) > 16384) {
            throw new FileManagerException('O provedor retornou credenciais fora do formato esperado.', 502);
        }
        $key = self::key(true);
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode($auth, JSON_THROW_ON_ERROR), 'aes-256-gcm', $key,
            OPENSSL_RAW_DATA, $nonce, $tag, $this->storageId());
        if ($cipher === false) throw new FileManagerException('Não foi possível proteger a conexão.', 503);
        $this->db->prepare('REPLACE INTO ' . $this->table() . ' (user_id, provider, credentials) VALUES (?, ?, ?)')
            ->execute([$this->owner, $this->slot(), base64_encode($nonce . $tag . $cipher)]);
    }

    private function decode(string $stored): array
    {
        $data = base64_decode($stored, true);
        if ($data === false || strlen($data) <= 28) {
            throw new CloudConnectionUnavailable('A conexão salva está ilegível. Desconecte-a e autorize novamente.', 503);
        }
        $plain = openssl_decrypt(substr($data, 28), 'aes-256-gcm', self::key(false),
            OPENSSL_RAW_DATA, substr($data, 0, 12), substr($data, 12, 16), $this->storageId());
        $auth = $plain === false ? null : json_decode($plain, true);
        if (!is_array($auth)) {
            throw new CloudConnectionUnavailable('A conexão salva está ilegível. Desconecte-a e autorize novamente.', 503);
        }
        return $auth;
    }

    private function table(): string
    {
        return $this->account === null ? 'cloud_connections' : 'calendar_accounts';
    }

    public static function calendarAccounts(PDO $db, int $owner, string $provider): array
    {
        $prototype = new self($db, $owner, $provider, true, str_repeat('0', 64));
        $query = $db->prepare('SELECT provider FROM ' . $prototype->table() . ' WHERE user_id = ? AND provider LIKE ? ORDER BY provider');
        $query->execute([$owner, $provider . '-%']);
        return array_map(static fn(string $slot): string => substr($slot, strlen($provider) + 1),
            $query->fetchAll(PDO::FETCH_COLUMN));
    }

    private function slot(): string
    {
        if ($this->account !== null) return $this->provider . '-' . $this->account;
        return $this->provider . ($this->calendar ? '-cal' : '');
    }

    private function storageId(): string
    {
        return 'cloud-oauth:' . $this->slot() . ':' . $this->owner;
    }

    /** @return resource */
    private function lock()
    {
        $file = @fopen(dirname(self::KEY) . '/cloud-' . $this->slot() . '-' . $this->owner . '.oauth.lock', 'c');
        if ($file === false) throw new FileManagerException('O PHP não conseguiu bloquear a conexão salva.', 503);
        if (!flock($file, LOCK_EX)) {
            fclose($file);
            throw new FileManagerException('O PHP não conseguiu bloquear a conexão salva.', 503);
        }
        return $file;
    }

    private static function key(bool $create): string
    {
        if (!function_exists('openssl_encrypt')) {
            throw new CloudConnectionUnavailable('Habilite a extensão OpenSSL para salvar conexões.', 503);
        }
        $file = @fopen(self::KEY, $create ? 'c+b' : 'rb');
        if ($file === false) {
            throw new CloudConnectionUnavailable('Confira as permissões da pasta config e da chave cloud-oauth.key.', 503);
        }
        try {
            if (!flock($file, $create ? LOCK_EX : LOCK_SH)) {
                throw new CloudConnectionUnavailable('Não foi possível bloquear a chave de conexões.', 503);
            }
            $key = stream_get_contents($file);
            if ($key === '' && $create) {
                if (PHP_OS_FAMILY !== 'Windows' && !chmod(self::KEY, 0600)) {
                    throw new CloudConnectionUnavailable('Não foi possível proteger a chave de conexões.', 503);
                }
                $key = random_bytes(32);
                if (fwrite($file, $key) !== 32 || !fflush($file)) {
                    throw new CloudConnectionUnavailable('Não foi possível gravar a chave de conexões.', 503);
                }
            }
            if (!is_string($key) || strlen($key) !== 32) {
                throw new CloudConnectionUnavailable('A chave de conexões cloud-oauth.key é inválida.', 503);
            }
            return $key;
        } finally {
            fclose($file);
        }
    }
}
