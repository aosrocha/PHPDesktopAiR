<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
foreach (['FileManager','Database','VideoVod','VideoTvGuide','VideoTvGuideSource','VideoVodStore'] as $class) {
    require_once $root . '/src/' . $class . '.php';
}

$failed = false;
$database = $root . '/config/filemanager.sqlite';
try {
    $source = new VideoTvGuideSource(Database::connect($database),$database);
    $result = $source->refresh();
    if ($result !== null) fwrite(STDOUT,"Guia atualizado: {$result['channels']} canais, {$result['programs']} programas.\n");
} catch (Throwable $error) {
    $message = $error instanceof FileManagerException ? $error->getMessage() : 'Confira a configuração do servidor.';
    fwrite(STDERR,"Falha ao atualizar o guia de TV. $message\n");
    $failed = true;
}

try {
    $lock = @fopen($database . '.vod-import.lock','c');
    if ($lock === false) throw new RuntimeException('Não foi possível bloquear a importação da lista.');
    try {
        if (flock($lock,LOCK_EX | LOCK_NB)) {
            $feed = new VideoVodStore(Database::connect($database));
            $info = $feed->info();
            $settings = $feed->refreshSettings();
            $now = time();
            if (!empty($info['source']) && $now >= (int)$info['updated'] + $settings['intervalDays'] * 86400
                && $now >= $settings['lastAttempt'] + 3600) {
                $feed->saveRefreshSettings($settings['intervalDays'],$now);
                $info = $feed->refreshOnline($info['source']);
                fwrite(STDOUT,"Lista atualizada: {$info['tv_count']} canais, {$info['vod_count']} vídeos.\n");
            }
        }
    } finally {
        fclose($lock);
    }
} catch (Throwable $error) {
    $message = $error instanceof FileManagerException ? $error->getMessage() : 'Confira a configuração do servidor.';
    fwrite(STDERR,"Falha ao atualizar a lista de TV e VOD. $message\n");
    $failed = true;
}

exit($failed ? 1 : 0);
