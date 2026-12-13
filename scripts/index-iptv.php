<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
foreach (['FileManager','Database','VideoVod','VideoVodStore','VideoXtreamCatalog'] as $class) {
    require_once $root . '/src/' . $class . '.php';
}

$request = $argv[1] ?? '';
$job = json_decode(file_get_contents($request),true,512,JSON_THROW_ON_ERROR);
$file = $job['file'];
$database = $job['database'];
$lock = null;
$input = null;
try {
    $lock = @fopen($database . '.vod-import.lock','c');
    if (!$lock || !flock($lock,LOCK_EX | LOCK_NB)) {
        throw new FileManagerException('Já existe uma importação de lista em andamento.',409);
    }
    $xtream = $job['xtream'] ?? null;
    $url = $job['url'] ?? null;
    $effectiveUrl = null;
    if ($url === null && $xtream === null) {
        $input = @fopen($file,'rb');
    } else {
        // Remove credentials from the job file as soon as they are in the worker.
        @unlink($request);
        $configFile = $root . '/config/video-library.local.php';
        $config = is_file($configFile) ? require $configFile : [];
        $caFile = $config['ca_file'] ?? null;
        $input = $xtream === null
            ? VideoVod::download($url,$caFile,$effectiveUrl)
            : (new VideoXtreamCatalog($xtream['server'],$xtream['username'],$xtream['password'],$caFile))->playlist();
    }
    if (!$input) throw new FileManagerException('Não foi possível abrir a lista enviada.',503);
    $store = new VideoVodStore(Database::connect($database));
    $info = $store->import($input,'',$effectiveUrl);
    $result = ['count'=>$info['vod_count'],'channels'=>$info['tv_count'],'ignored'=>$info['ignored'],
        'online'=>false,'updated'=>$info['updated'],'intervalDays'=>$store->refreshSettings()['intervalDays']];
} catch (Throwable $error) {
    if (!$error instanceof FileManagerException) error_log('Indexação IPTV: ' . $error::class . ' (código ' . $error->getCode() . ')');
    $result = ['error'=>$error instanceof FileManagerException ? $error->getMessage() : 'Falha ao indexar a lista. Consulte o log do PHP.'];
} finally {
    if (is_resource($input)) fclose($input);
    if (is_resource($lock)) fclose($lock);
    @unlink($file);
    @unlink($request);
}
file_put_contents($file . '.result.tmp',json_encode($result,JSON_THROW_ON_ERROR));
rename($file . '.result.tmp',$file . '.result');
