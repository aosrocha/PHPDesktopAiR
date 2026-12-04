<?php
declare(strict_types=1);

final class Database
{
    public static function connect(string $sqliteFile): PDO
    {
        return self::usesMysql() ? self::mysql() : self::sqlite($sqliteFile);
    }

    public static function usesMysql(): bool
    {
        $dsn = getenv('PHPFILEMAN_MYSQL_DSN');
        return $dsn !== false && $dsn !== '';
    }

    public static function mysql(): PDO
    {
        $dsn = getenv('PHPFILEMAN_MYSQL_DSN');
        if ($dsn === false || !str_starts_with($dsn, 'mysql:')) {
            throw new RuntimeException('Configure PHPFILEMAN_MYSQL_DSN com um DSN mysql:.');
        }
        return new PDO(
            $dsn,
            getenv('PHPFILEMAN_MYSQL_USER') ?: '',
            (string)getenv('PHPFILEMAN_MYSQL_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    public static function sqlite(string $file): PDO
    {
        return new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
