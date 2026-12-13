<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
foreach (['FileManager','Auth','GoogleIdentity','MicrosoftIdentity','MailFormat','MailConnection','MailDiscovery','MailOAuth','MailApp'] as $class) {
    require_once $root . '/src/' . $class . '.php';
}

try {
    $database = $root . '/config/filemanager.sqlite';
    new Auth($database);
    $mail = new MailApp(Database::connect($database), 0);
    $loop = in_array('--loop', $argv, true);
    do {
        $count = $mail->work(5);
        if ($count > 0 || !$loop) fwrite(STDOUT, gmdate('c') . " — mensagens processadas: $count\n");
        if ($loop) sleep(2);
    } while ($loop);
} catch (Throwable $error) {
    fwrite(STDERR, "Falha ao processar a fila de e-mail. Confira a configuração do PHPDesktopAiR.\n");
    exit(1);
}
