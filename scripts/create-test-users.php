<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Auth.php';
require_once dirname(__DIR__) . '/src/FileManager.php';

$auth = new Auth(dirname(__DIR__) . '/config/filemanager.sqlite');
$manager = new FileManager();
$existing = array_column($auth->listUsers(), 'username');

foreach (['teste-ana', 'teste-bruno', 'teste-carla', 'teste-diego'] as $username) {
    if (in_array($username, $existing, true)) {
        echo "$username já existe.\n";
        continue;
    }
    $password = bin2hex(random_bytes(10));
    $auth->createUser($username, $password, false, [$manager, 'ensureUserHome']);
    echo "$username  $password\n";
}
