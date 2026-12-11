<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Abra import-sqlite-to-mysql.php na raiz pública do PHPDesktopAiR.');
}

require_once dirname(__DIR__) . '/src/SqliteImport.php';

try {
    $totals = SqliteImport::run($argv[1] ?? SqliteImport::source());
    foreach ($totals as $table => $count) echo "$table: $count", PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
