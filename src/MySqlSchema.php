<?php
declare(strict_types=1);

final class MySqlSchema
{
    public static function apply(PDO $db): void
    {
        $schema = file_get_contents(dirname(__DIR__) . '/database/mysql.sql');
        if ($schema === false) throw new RuntimeException('Não foi possível abrir database/mysql.sql.');
        foreach (explode(';', $schema) as $statement) {
            if (trim($statement) !== '') $db->exec($statement);
        }
        $columns = $db->query('SHOW COLUMNS FROM locations')->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('options_json', $columns, true)) {
            $db->exec('ALTER TABLE locations ADD COLUMN options_json JSON NULL');
        }
    }
}
