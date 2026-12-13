<?php
declare(strict_types=1);

final class TwoFactor
{
    private PDO $db;
    private const KEY_FILE = __DIR__ . '/../config/totp.key';

    public function __construct(PDO $db)
    {
        $this->db = $db;
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS user_totp (
                    user_id INTEGER PRIMARY KEY,
                    encrypted_secret TEXT NOT NULL,
                    last_step INTEGER NOT NULL,
                    recovery_hashes TEXT NOT NULL,
                    failures INTEGER NOT NULL DEFAULT 0,
                    blocked_until INTEGER NOT NULL DEFAULT 0
                )'
            );
        }
    }

    public function enabled(int $user): bool
    {
        return $this->record($user) !== false;
    }

    private function record(int $user): array|false
    {
        $st = $this->db->prepare('SELECT * FROM user_totp WHERE user_id = ?');
        $st->execute([$user]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }

    public static function newSecret(): string
    {
        return random_bytes(20);
    }

    public static function base32(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $buffer = 0;
        $bits = 0;
        $text = '';
        foreach (unpack('C*', $secret) as $byte) {
            $buffer = ($buffer << 8) | $byte;
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $text .= $alphabet[($buffer >> $bits) & 31];
            }
            $buffer &= (1 << $bits) - 1;
        }
        return $bits === 0 ? $text : $text . $alphabet[$buffer << (5 - $bits)];
    }

    private static function key(bool $create): string
    {
        if (!$create && !is_file(self::KEY_FILE)) {
            throw new RuntimeException('A chave de segurança do autenticador está ausente.');
        }
        $file = fopen(self::KEY_FILE, $create ? 'c+b' : 'rb');
        if ($file === false) throw new RuntimeException('Não foi possível abrir a chave de segurança.');
        try {
            if (!flock($file, $create ? LOCK_EX : LOCK_SH)) {
                throw new RuntimeException('Não foi possível ler a chave de segurança.');
            }
            $key = stream_get_contents($file);
            if ($key === '' && $create) {
                if (PHP_OS_FAMILY !== 'Windows' && !chmod(self::KEY_FILE, 0600)) {
                    throw new RuntimeException('Não foi possível proteger a chave de segurança.');
                }
                $key = random_bytes(32);
                if (fwrite($file, $key) !== 32 || !fflush($file)) {
                    throw new RuntimeException('Não foi possível gravar a chave de segurança.');
                }
            }
            if ($key === false || strlen($key) !== 32) {
                throw new RuntimeException('A chave de segurança do autenticador é inválida.');
            }
            return $key;
        } finally {
            fclose($file);
        }
    }

    private static function encrypt(string $secret): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($secret, 'aes-256-gcm', self::key(true), OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false) throw new RuntimeException('Não foi possível proteger a chave do autenticador.');
        return base64_encode($nonce . $tag . $cipher);
    }

    private static function decrypt(string $encoded): string
    {
        $data = base64_decode($encoded, true);
        if ($data === false || strlen($data) !== 48) {
            throw new RuntimeException('Cadastro de autenticador inválido.');
        }
        $secret = openssl_decrypt(
            substr($data, 28), 'aes-256-gcm', self::key(false), OPENSSL_RAW_DATA,
            substr($data, 0, 12), substr($data, 12, 16)
        );
        if ($secret === false) throw new RuntimeException('Não foi possível abrir o cadastro do autenticador.');
        return $secret;
    }

    public static function matchStep(string $secret, string $code): ?int
    {
        if (!preg_match('/^[0-9]{6}$/D', $code)) return null;
        $current = intdiv(time(), 30);
        foreach ([$current, $current - 1, $current + 1] as $step) {
            $mac = hash_hmac('sha1', pack('J', $step), $secret, true);
            $offset = ord($mac[19]) & 15;
            $number = unpack('N', substr($mac, $offset, 4))[1] & 0x7fffffff;
            if (hash_equals(sprintf('%06d', $number % 1000000), $code)) return $step;
        }
        return null;
    }

    public static function allowsImport(array $record, string $code): bool
    {
        $step = self::matchStep(self::decrypt($record['encrypted_secret']), trim($code));
        return $step !== null && $step > (int)$record['last_step'];
    }

    public function enable(int $user, string $secret, int $step): array
    {
        $codes = [];
        $hashes = [];
        for ($i = 0; $i < 8; $i++) {
            $code = bin2hex(random_bytes(8));
            $codes[] = implode('-', str_split($code, 4));
            $hashes[] = hash('sha256', $code);
        }
        $st = $this->db->prepare(
            'INSERT INTO user_totp (user_id, encrypted_secret, last_step, recovery_hashes) VALUES (?, ?, ?, ?)'
        );
        $st->execute([$user, self::encrypt($secret), $step, json_encode($hashes, JSON_THROW_ON_ERROR)]);
        return $codes;
    }

    public function verify(int $user, string $code): bool
    {
        $row = $this->record($user);
        if ($row === false) return false;
        $now = time();
        if ((int)$row['failures'] >= 5 && (int)$row['blocked_until'] > $now) {
            throw new RuntimeException('Muitas tentativas. Aguarde alguns minutos e tente novamente.', 429);
        }
        $step = self::matchStep(self::decrypt($row['encrypted_secret']), trim($code));
        $hashes = json_decode($row['recovery_hashes'], true, 512, JSON_THROW_ON_ERROR);
        $candidate = str_replace('-', '', strtolower(trim($code)));
        $found = preg_match('/^[a-f0-9]{16}$/D', $candidate)
            ? array_search(hash('sha256', $candidate), $hashes, true) : false;
        if (($step !== null && $step > (int)$row['last_step']) || $found !== false) {
            if ($found !== false) unset($hashes[$found]);
            $newStep = $found === false ? $step : (int)$row['last_step'];
            $st = $this->db->prepare(
                'UPDATE user_totp SET last_step = ?, recovery_hashes = ?, failures = 0, blocked_until = 0 WHERE user_id = ?'
            );
            $st->execute([$newStep, json_encode(array_values($hashes), JSON_THROW_ON_ERROR), $user]);
            return true;
        }

        $failed = (int)$row['blocked_until'] > $now ? (int)$row['failures'] + 1 : 1;
        $until = $failed === 1 ? $now + 300 : (int)$row['blocked_until'];
        $this->db->prepare('UPDATE user_totp SET failures = ?, blocked_until = ? WHERE user_id = ?')
            ->execute([$failed, $until, $user]);
        return false;
    }

    public function disable(int $user): void
    {
        $this->db->prepare('DELETE FROM user_totp WHERE user_id = ?')->execute([$user]);
    }
}
