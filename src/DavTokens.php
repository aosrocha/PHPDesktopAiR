<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/UserStatus.php';

final class DavTokens
{
    private PDO $db;

    public function __construct(string $dbFile)
    {
        $this->db = Database::connect($dbFile);
        UserStatus::init($this->db);
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->db->exec(
                'CREATE TABLE IF NOT EXISTS dav_tokens (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL, label TEXT NOT NULL,
                    token_hash TEXT NOT NULL UNIQUE, session_version INTEGER NOT NULL,
                    created_at TEXT NOT NULL DEFAULT (datetime(\'now\'))
                );
                CREATE INDEX IF NOT EXISTS dav_tokens_by_user ON dav_tokens (user_id)'
            );
        }
    }

    public function create(array $identity, string $label): string
    {
        if ($label === '' || strlen($label) > 100) {
            throw new RuntimeException('Informe um nome de até 100 bytes para a senha de aplicativo.', 400);
        }
        $secret = bin2hex(random_bytes(32));
        $st = $this->db->prepare('INSERT INTO dav_tokens (user_id, label, token_hash, session_version) VALUES (?, ?, ?, ?)');
        $st->execute([(int)$identity['id'], $label, hash('sha256', $secret), (int)$identity['session_version']]);
        return $secret;
    }

    public function list(int $id): array
    {
        $st = $this->db->prepare(
            'SELECT d.id, d.label, d.created_at FROM dav_tokens d
             LEFT JOIN user_status s ON s.user_id = d.user_id
             WHERE d.user_id = ? AND d.session_version = COALESCE(s.session_version, 0)
             ORDER BY d.id DESC'
        );
        $st->execute([$id]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function revoke(int $userId, int $tokenId): bool
    {
        $st = $this->db->prepare('DELETE FROM dav_tokens WHERE user_id = ? AND id = ?');
        $st->execute([$userId, $tokenId]);
        return $st->rowCount() === 1;
    }

    public function authenticate(string $username, string $password): ?int
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $password)) return null;
        $st = $this->db->prepare(
            'SELECT d.user_id FROM dav_tokens d
             JOIN users u ON u.id = d.user_id
             LEFT JOIN user_status s ON s.user_id = u.id
             WHERE d.token_hash = ? AND u.username = ?
                 AND s.deleted_at IS NULL AND d.session_version = COALESCE(s.session_version, 0)'
        );
        $st->execute([hash('sha256', $password), $username]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int)$id;
    }
}
