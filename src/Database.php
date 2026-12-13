<?php
declare(strict_types=1);

final class Database
{
    private static ?array $config = null;
    private static ?PDO $mysqlConnection = null;
    private static bool $databaseMissing = false;

    private static function config(): array
    {
        if (self::$config !== null) return self::$config;

        $file = dirname(__DIR__) . '/config/database.local.php';
        if (is_file($file)) {
            $config = require $file;
            if (!is_array($config) || !in_array($config['driver'] ?? null, ['auto', 'mysql', 'sqlite'], true)) {
                throw new RuntimeException('Configuração de banco inválida em config/database.local.php.');
            }
            return self::$config = $config;
        }

        $dsn = (string)getenv('PHPFILEMAN_MYSQL_DSN');
        return self::$config = [
            'driver' => $dsn === '' ? 'sqlite' : 'mysql',
            'mysql_dsn' => $dsn,
            'mysql_user' => (string)getenv('PHPFILEMAN_MYSQL_USER'),
            'mysql_password' => (string)getenv('PHPFILEMAN_MYSQL_PASSWORD'),
        ];
    }

    public static function connect(string $sqliteFile): PDO
    {
        $driver = self::config()['driver'];
        if ($driver !== 'sqlite' && !self::$databaseMissing) {
            try {
                return self::mysql();
            } catch (PDOException $e) {
                $code = (int)($e->errorInfo[1] ?? 0);
                if ($driver !== 'auto' || $code !== 1049) {
                    $message = match ($code) {
                        1049 => 'O banco MySQL configurado ainda não existe.',
                        1044, 1045 => 'O MySQL recusou o acesso. Confira o usuário, a senha e as permissões do banco.',
                        2002, 2003 => 'Não foi possível conectar ao MySQL. Confira o serviço, o endereço e a porta.',
                        default => 'Não foi possível conectar ao MySQL. Confira a configuração e a extensão pdo_mysql.',
                    };
                    throw new RuntimeException($message, 0, $e);
                }
                self::$databaseMissing = true;
            }
        }
        return self::sqlite(self::sqlitePath($sqliteFile));
    }

    public static function sessionKey(string $sqliteFile): string
    {
        $source = self::$mysqlConnection !== null && self::config()['driver'] !== 'sqlite'
            ? self::config()['mysql_dsn']
            : 'sqlite:' . self::sqlitePath($sqliteFile);
        return hash('sha256', $source);
    }

    public static function sqlitePath(string $default): string
    {
        $file = self::config()['sqlite_file'] ?? '';
        if (!is_string($file) || $file === '') return $default;

        $normalized = str_replace('\\', '/', $file);
        if (str_starts_with($normalized, '/') || preg_match('#^[A-Za-z]:/#', $normalized)) {
            return $file;
        }
        return dirname(__DIR__) . '/config/' . $file;
    }

    public static function mysql(): PDO
    {
        if (self::$mysqlConnection !== null) return self::$mysqlConnection;
        $config = self::config();
        $dsn = $config['mysql_dsn'] ?? '';
        if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:') || !preg_match('/(?:^mysql:|;)dbname=[^;]+/', $dsn)) {
            throw new RuntimeException('Informe um DSN MySQL com dbname na configuração do banco.');
        }
        return self::$mysqlConnection = new PDO(
            $dsn,
            (string)($config['mysql_user'] ?? ''),
            (string)($config['mysql_password'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    public static function sqlite(string $file): PDO
    {
        return new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
