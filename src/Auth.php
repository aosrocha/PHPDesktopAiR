<?php
/**
 * Auth.php - autenticação local simples (fase 1).
 * Usuários ficam no SQLite do FileManager (tabela `users`).
 * Sessão PHP padrão. Senhas com password_hash().
 *
 * Usuário inicial criado automaticamente: admin / admin123 (troque depois!).
 */
declare(strict_types=1);

require_once __DIR__ . '/Database.php';

class Auth
{
    private PDO $db;

    public function __construct(string $dbFile)
    {
        if (!is_dir(dirname($dbFile))) @mkdir(dirname($dbFile), 0775, true);
        $this->db = Database::connect($dbFile);
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->db->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT UNIQUE NOT NULL,
                password TEXT NOT NULL,
                is_admin INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            );
            SQL);
        }
        // usuário inicial
        $n = (int)$this->db->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($n === 0) {
            $st = $this->db->prepare('INSERT INTO users (username,password,is_admin) VALUES (?,?,1)');
            $st->execute(['admin', password_hash('admin123', PASSWORD_DEFAULT)]);
        }
    }

    public static function startSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start([
                'cookie_httponly' => true,
                'cookie_samesite' => 'Lax',
            ]);
        }
    }

    public function credentials(string $username, string $password): ?array
    {
        $st = $this->db->prepare('SELECT id, username, password, is_admin FROM users WHERE username = ?');
        $st->execute([$username]);
        $user = $st->fetch(PDO::FETCH_ASSOC);
        if (!$user || !password_verify($password, $user['password'])) return null;
        unset($user['password']);
        return $user;
    }

    public function signIn(array $user): void
    {
        self::startSession();
        session_regenerate_id(true);
        unset($_SESSION['totpAuth'], $_SESSION['totpSetup']);
        $_SESSION['userID'] = (int)$user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['isAdmin'] = (bool)$user['is_admin'];
    }

    public function logout(): void
    {
        self::startSession();
        $_SESSION = [];
        session_destroy();
    }

    public static function userID(): ?int
    {
        self::startSession();
        return isset($_SESSION['userID']) ? (int)$_SESSION['userID'] : null;
    }

    public static function isAdmin(): bool
    {
        self::startSession();
        return !empty($_SESSION['isAdmin']);
    }

    public static function username(): ?string
    {
        self::startSession();
        return $_SESSION['username'] ?? null;
    }

    public function listUsers(): array
    {
        $rows = $this->db->query(
            'SELECT id, username, is_admin FROM users ORDER BY LOWER(username), id'
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'username' => $row['username'],
            'isAdmin' => (bool)$row['is_admin'],
        ], $rows);
    }

    /** Cadastra usuário (uso administrativo) */
    public function createUser(
        string $username,
        string $password,
        bool $isAdmin = false,
        ?callable $provision = null
    ): int {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('INSERT INTO users (username,password,is_admin) VALUES (?,?,?)');
            $st->execute([$username, $hash, (int)$isAdmin]);
            $id = (int)$this->db->lastInsertId();
            if ($provision !== null) {
                $provision($id, $this->db);
            }
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
