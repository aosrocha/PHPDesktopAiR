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
require_once __DIR__ . '/UserStatus.php';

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
        UserStatus::init($this->db);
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
        $st = $this->db->prepare(
            'SELECT u.id, u.username, u.password, u.is_admin, COALESCE(s.session_version, 0) AS session_version
             FROM users u LEFT JOIN user_status s ON s.user_id = u.id
             WHERE u.username = ? AND s.deleted_at IS NULL'
        );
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
        unset($_SESSION['totpAuth'], $_SESSION['totpSetup'], $_SESSION['googleDrive'], $_SESSION['oneDrive'], $_SESSION['microsoftFlow']);
        $_SESSION['userID'] = (int)$user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['isAdmin'] = (bool)$user['is_admin'];
        $_SESSION['userVersion'] = (int)$user['session_version'];
    }

    public function activeIdentity(int $id): ?array
    {
        $st = $this->db->prepare(
            'SELECT u.id, u.username, u.is_admin, COALESCE(s.session_version, 0) AS session_version
             FROM users u LEFT JOIN user_status s ON s.user_id = u.id
             WHERE u.id = ? AND s.deleted_at IS NULL'
        );
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function validateSession(): ?int
    {
        $id = self::userID();
        if ($id === null) return null;
        $identity = $this->activeIdentity($id);
        if ($identity === null || (int)$identity['session_version'] !== (int)($_SESSION['userVersion'] ?? 0)) {
            unset($_SESSION['userID'], $_SESSION['username'], $_SESSION['isAdmin'], $_SESSION['userVersion'],
                $_SESSION['totpAuth'], $_SESSION['totpSetup'], $_SESSION['googleDrive'], $_SESSION['oneDrive'], $_SESSION['microsoftFlow']);
            return null;
        }
        return $id;
    }

    public function setDeleted(int $id, bool $deleted): void
    {
        UserStatus::setDeleted($this->db, $id, $deleted);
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

    public function listUsers(bool $includeDeleted = false): array
    {
        $filter = $includeDeleted ? '' : 'WHERE s.deleted_at IS NULL';
        $rows = $this->db->query(
            "SELECT u.id, u.username, u.is_admin, s.deleted_at
             FROM users u LEFT JOIN user_status s ON s.user_id = u.id
             $filter ORDER BY LOWER(u.username), u.id"
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'username' => $row['username'],
            'isAdmin' => (bool)$row['is_admin'],
            'deleted' => $row['deleted_at'] !== null,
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
