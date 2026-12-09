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
    private const RESET_PASSWORD = '123456!';
    private PDO $db;

    public function __construct(string $dbFile, bool $bootstrap = true)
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
        self::initializePasswordState($this->db);
        // usuário inicial
        $n = (int)$this->db->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($bootstrap && $n === 0) {
            $this->createUser('admin', 'admin123', true);
        }
    }

    public static function initializePasswordState(PDO $db): void
    {
        $db->exec('CREATE TABLE IF NOT EXISTS user_password_state (
            user_id BIGINT PRIMARY KEY, must_change INTEGER NOT NULL, changed_at VARCHAR(30) NOT NULL
        )');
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
            'SELECT u.id, u.username, u.password, u.is_admin, COALESCE(s.session_version, 0) AS session_version, COALESCE(p.must_change,0) AS must_change
             FROM users u LEFT JOIN user_status s ON s.user_id = u.id
             LEFT JOIN user_password_state p ON p.user_id=u.id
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
        unset($_SESSION['totpAuth'], $_SESSION['totpSetup'], $_SESSION['googleDrive'], $_SESSION['oneDrive'],
            $_SESSION['microsoftFlow'], $_SESSION['passwordChange'], $_SESSION['userID'], $_SESSION['username'],
            $_SESSION['isAdmin'], $_SESSION['userVersion']);
        if (!empty($user['must_change'])) {
            $_SESSION['passwordChange'] = ['id'=>(int)$user['id'], 'version'=>(int)$user['session_version'], 'expires'=>time()+600];
            return;
        }
        $_SESSION['userID'] = (int)$user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['isAdmin'] = (bool)$user['is_admin'];
        $_SESSION['userVersion'] = (int)$user['session_version'];
    }

    public function activeIdentity(int $id): ?array
    {
        $st = $this->db->prepare(
            'SELECT u.id, u.username, u.is_admin, COALESCE(s.session_version, 0) AS session_version, COALESCE(p.must_change,0) AS must_change
             FROM users u LEFT JOIN user_status s ON s.user_id = u.id
             LEFT JOIN user_password_state p ON p.user_id=u.id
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
        if ($identity === null || !empty($identity['must_change']) || (int)$identity['session_version'] !== (int)($_SESSION['userVersion'] ?? 0)) {
            unset($_SESSION['userID'], $_SESSION['username'], $_SESSION['isAdmin'], $_SESSION['userVersion'],
                $_SESSION['totpAuth'], $_SESSION['totpSetup'], $_SESSION['googleDrive'], $_SESSION['oneDrive'], $_SESSION['microsoftFlow']);
            return null;
        }
        return $id;
    }

    private function storePasswordState(int $id, bool $required): void
    {
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        $query = $this->db->prepare('REPLACE INTO user_password_state (user_id,must_change,changed_at) VALUES (?,?,?)');
        $query->execute([$id,(int)$required,$now]);
    }

    public function pendingPasswordChange(): bool
    {
        $pending = $_SESSION['passwordChange'] ?? null;
        $identity = $pending && $pending['expires'] >= time() ? $this->activeIdentity($pending['id']) : null;
        if (!$identity || empty($identity['must_change']) || (int)$identity['session_version'] !== $pending['version']) {
            unset($_SESSION['passwordChange']);
            return false;
        }
        return true;
    }

    public function resetPassword(int $id): void
    {
        if ($this->activeIdentity($id) === null) {
            throw new FileManagerException('Usuário ativo não encontrado.',404);
        }
        $this->replacePassword($id,self::RESET_PASSWORD,true);
    }

    public function completePasswordChange(mixed $password): void
    {
        if (!$this->pendingPasswordChange()) {
            throw new FileManagerException('A autorização para trocar a senha expirou. Entre novamente.',401);
        }
        if (!is_string($password) || strlen($password)<8 || strlen($password)>72 || str_contains($password,"\0")
            || in_array($password,[self::RESET_PASSWORD,'admin123'],true)) {
            throw new FileManagerException('Escolha uma senha de 8 a 72 bytes diferente das senhas padrão.',400);
        }
        $id = $_SESSION['passwordChange']['id'];
        $this->replacePassword($id,$password,false);
        $this->signIn($this->activeIdentity($id));
    }

    private function replacePassword(int $id, string $password, bool $required): void
    {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE users SET password=? WHERE id=?')->execute([$hash,$id]);
            $this->storePasswordState($id,$required);
            $sql = 'INSERT INTO user_status (user_id,session_version) VALUES (?,1)';
            $sql .= $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
                ? ' ON DUPLICATE KEY UPDATE session_version=session_version+1'
                : ' ON CONFLICT(user_id) DO UPDATE SET session_version=session_version+1';
            $this->db->prepare($sql)->execute([$id]);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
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
            $this->storePasswordState($id, true);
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
