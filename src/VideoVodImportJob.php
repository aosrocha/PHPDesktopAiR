<?php
declare(strict_types=1);

final class VideoVodImportJob
{
    private const KEY = 'videoVodImportJob';
    private const TIMEOUT = 3600;

    public static function start(int $user, string $database, mixed $upload, ?array $xtream = null): array
    {
        $previous = $_SESSION[self::KEY] ?? null;
        if ($previous && $previous['user'] === $user && self::result($previous) === null) {
            throw new FileManagerException('Já existe uma indexação em andamento.',409);
        }
        if (!function_exists('proc_open')) {
            throw new FileManagerException('Habilite proc_open no PHP para indexar a lista em segundo plano.',503);
        }
        $windows = PHP_OS_FAMILY === 'Windows';
        $binary = PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR . DIRECTORY_SEPARATOR . ($windows ? 'php.exe' : 'php');
        if ($windows && !is_file($binary)) $binary = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php.exe';
        if (!is_file($binary)) throw new FileManagerException('O executável PHP de linha de comando não foi encontrado.',503);
        $file = $xtream === null ? VideoVodUpload::finish($user,$upload) : tempnam(sys_get_temp_dir(),'pfmvod-');
        if ($file === false) throw new FileManagerException('Não foi possível preparar a importação.',503);
        $job = ['user'=>$user,'path'=>$file,'token'=>bin2hex(random_bytes(16)),'started'=>time()];
        $request = $file . '.job';
        try {
            $payload = json_encode(['database'=>$database,'file'=>$file,'xtream'=>$xtream],JSON_THROW_ON_ERROR);
            if (file_put_contents($request,$payload) !== strlen($payload)) throw new RuntimeException('job');
            $arguments = [$binary];
            if ($ini = php_ini_loaded_file()) array_push($arguments,'-c',$ini);
            array_push($arguments,dirname(__DIR__) . '/scripts/index-iptv.php',$request);
            if ($windows) {
                $launch = base64_encode(json_encode($arguments,JSON_THROW_ON_ERROR));
                $script = '$ErrorActionPreference="Stop"; $p = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String("' .
                    $launch . '")) | ConvertFrom-Json; $argsLine = ($p[1..($p.Count-1)] | ForEach-Object { [string][char]34 + $_ + [char]34 }) -join " ";' .
                    ' Start-Process -WindowStyle Hidden -FilePath $p[0] -ArgumentList $argsLine';
                // EncodedCommand expects UTF-16LE. The script contains only ASCII.
                $encoded = implode("\0",str_split($script)) . "\0";
                $command = ['powershell.exe','-NoProfile','-NonInteractive','-EncodedCommand',base64_encode($encoded)];
            } else {
                $line = implode(' ',array_map('escapeshellarg',$arguments));
                $command = ['/bin/sh','-c',$line . ' </dev/null >/dev/null 2>&1 &'];
            }
            $null = $windows ? 'NUL' : '/dev/null';
            $process = @proc_open($command,[['file',$null,'r'],['file',$null,'w'],['file',$null,'w']],$pipes,dirname(__DIR__));
            if (!is_resource($process) || proc_close($process) !== 0) throw new RuntimeException('process');
        } catch (Throwable $error) {
            @unlink($request);
            @unlink($file);
            throw new FileManagerException('Não foi possível iniciar a indexação em segundo plano.',503);
        }
        if ($previous && $previous['user'] === $user) @unlink($previous['path'] . '.result');
        $_SESSION[self::KEY] = $job;
        return ['job'=>$job['token']];
    }

    private static function result(array $job): ?array
    {
        if (isset($job['result'])) return $job['result'];
        $contents = @file_get_contents($job['path'] . '.result');
        if ($contents !== false) return json_decode($contents,true,512,JSON_THROW_ON_ERROR);
        if ($job['started'] < time() - self::TIMEOUT) {
            return ['error'=>'A indexação não respondeu no tempo esperado. Consulte o log do PHP.'];
        }
        return null;
    }

    public static function status(int $user, mixed $token): array
    {
        $job = $_SESSION[self::KEY] ?? null;
        if (!$job || $job['user'] !== $user || !is_string($token) || !hash_equals($job['token'],$token)) {
            throw new FileManagerException('Indexação não encontrada nesta sessão.',404);
        }
        $result = self::result($job);
        if ($result === null) return ['pending'=>true];
        if (is_file($job['path'] . '.result')) {
            $_SESSION[self::KEY]['result'] = $result;
            @unlink($job['path'] . '.result');
        }
        return ['pending'=>false] + $result;
    }
}
