<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Database.php';

try {
    $db = Database::mysql();
    $schema = file_get_contents(dirname(__DIR__) . '/database/mysql.sql');
    if ($schema === false) throw new RuntimeException('Não foi possível abrir database/mysql.sql.');
    foreach (explode(';', $schema) as $statement) {
        if (trim($statement) !== '') $db->exec($statement);
    }
    // Atualiza também instalações que já receberam o esquema preliminar.
    $columns = $db->query('SHOW COLUMNS FROM locations')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('options_json', $columns, true)) {
        $db->exec('ALTER TABLE locations ADD COLUMN options_json JSON NULL');
    }
    echo 'Esquema MySQL pronto.', PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
