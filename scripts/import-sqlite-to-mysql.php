<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Database.php';

$tables = [
    'users' => 'id,username,password,is_admin,created_at',
    'locations' => 'id,name,type,path,access,shared,userID,limitKB,ownerUserID,created_at,options_json',
    'folder_recipients' => 'owner_id,location_id,relative_path,recipient_id,real_path',
    'folder_icons' => 'folder_path,icon',
    'media_shares' => 'token,owner_id,title,items',
];

try {
    $source = $argv[1] ?? Database::sqlitePath(dirname(__DIR__) . '/config/filemanager.sqlite');
    if (!is_file($source)) throw new RuntimeException('O arquivo SQLite de origem não existe.');
    $sqlite = Database::sqlite($source);
    $sqlite->exec('PRAGMA query_only=ON');
    $mysql = Database::mysql();
    $sqlite->beginTransaction();
    $mysql->beginTransaction();
    try {
        $existing = $sqlite->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_keys($tables) as $table) {
            if ((int)$mysql->query("SELECT COUNT(*) FROM $table")->fetchColumn() !== 0) {
                throw new RuntimeException('O banco MySQL de destino precisa estar vazio.');
            }
        }
        if (!in_array('users', $existing, true)) {
            throw new RuntimeException('O SQLite de origem não contém a tabela de usuários.');
        }

        $totals = [];
        foreach ($tables as $table => $fields) {
            if (!in_array($table, $existing, true)) continue;
            $columns = explode(',', $fields);
            $sql = $table === 'media_shares' ? "SELECT * FROM $table ORDER BY rowid" : "SELECT * FROM $table";
            $rows = $sqlite->query($sql);
            $placeholders = implode(',', array_fill(0, count($columns), '?'));
            $insert = $mysql->prepare("INSERT INTO $table ($fields) VALUES ($placeholders)");
            $totals[$table] = 0;
            while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                $insert->execute(array_map(static fn(string $col) => $row[$col] ?? null, $columns));
                $totals[$table]++;
            }
            $rows->closeCursor();
        }
        $mysql->commit();
        $sqlite->rollBack();
    } catch (Throwable $exception) {
        if ($mysql->inTransaction()) $mysql->rollBack();
        if ($sqlite->inTransaction()) $sqlite->rollBack();
        throw $exception;
    }
    foreach ($totals as $table => $count) echo "$table: $count", PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
