<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/FileManager.php';

try {
    $total = (new FileManager())->migratePrivateLocations();
    echo "Locais privados migrados para SQLite: $total", PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
