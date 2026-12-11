<?php
declare(strict_types=1);

final class KaraokeYoutubeDownload
{
    private const MAX_BYTES=128*1024*1024;
    private const MAX_SECONDS=180;

    private static function config(): array
    {
        $file=dirname(__DIR__).'/config/music.local.php';
        return is_file($file) ? require $file : [];
    }

    private static function configuredPath(array $config,string $key): string
    {
        $suffix=PHP_OS_FAMILY==='Windows' ? '_windows' : '_unix';
        $path=$config[$key.$suffix] ?? '';
        if (!is_string($path) || trim($path)==='') $path=$config[$key] ?? '';
        return is_string($path) ? trim($path) : '';
    }

    private static function executable(string $configured): ?string
    {
        if ($configured==='') return null;
        $path=realpath($configured);
        return $path!==false && is_file($path) && is_executable($path) ? $path : null;
    }

    public static function available(): bool
    {
        return function_exists('proc_open') && self::executable(self::configuredPath(self::config(),'yt_dlp_path'))!==null;
    }

    private static function failureReason(string $log): string
    {
        // A warning about a runtime can precede a separate, definitive error.
        preg_match_all('/^ERROR:.*$/mi',$log,$matches);
        $error=implode("\n",$matches[0]);
        if (preg_match('/certificate verify failed|SSL certificate problem/i',$error)) {
            return 'O yt-dlp não conseguiu validar o certificado TLS. Confira os certificados do servidor.';
        }
        if (preg_match('/Sign in|confirm you|HTTP Error 403|private video|video is (?:unavailable|not available)/i',$error)) {
            return 'O YouTube recusou o acesso a este vídeo pelo servidor.';
        }
        if (preg_match('/no supported JavaScript runtime|no JS runtimes|deno.*(?:not found|unsupported|too old)/i',$log)) {
            return 'O yt-dlp não encontrou um runtime JavaScript compatível. Instale ou atualize o Deno e configure seu caminho no PHPDesktopAiR.';
        }
        if (preg_match('/challenge solving failed|challenge provider|solver script|yt-dlp-ejs/i',$log)) {
            return 'Falha ao executar os scripts do YouTube. Atualize o yt-dlp e confira se a instalação inclui yt-dlp-ejs e um Deno compatível.';
        }
        if (preg_match('/Requested format is not available|No video formats/i',$error)) {
            return 'O vídeo não oferece um MP4 com áudio e vídeo de até 720p para este servidor.';
        }
        return 'O yt-dlp não obteve um MP4 compatível. Confira o executável, o acesso à rede e o vídeo.';
    }

    public static function store(string $id,callable $save): array
    {
        if (!KaraokeYoutube::isVideoId($id)) throw new FileManagerException('Código de vídeo inválido.',400);
        $config=self::config();
        $executable=self::executable(self::configuredPath($config,'yt_dlp_path'));
        if (!function_exists('proc_open') || $executable===null) {
            throw new FileManagerException('Configure o executável yt-dlp e habilite proc_open no PHP.',503);
        }
        $denoPath=self::configuredPath($config,'deno_path');
        $deno=self::executable($denoPath);
        if ($denoPath!=='' && $deno===null) {
            throw new FileManagerException('O caminho do Deno em config/music.local.php não aponta para um executável acessível ao PHP.',503);
        }
        if ($deno===null) {
            $binary=PHP_OS_FAMILY==='Windows' ? 'deno.exe' : 'deno';
            $deno=self::executable(dirname($executable).DIRECTORY_SEPARATOR.$binary);
        }
        $lock=@fopen(dirname(__DIR__).'/config/youtube-download.storage.lock','c');
        if ($lock===false) throw new FileManagerException('Não foi possível preparar o download.',503);
        $directory=null;
        $process=null;
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) {
                throw new FileManagerException('Já há um download do YouTube em andamento.',409);
            }
            $directory=sys_get_temp_dir().DIRECTORY_SEPARATOR.'pfm-youtube-'.bin2hex(random_bytes(16));
            if (!mkdir($directory,0700)) throw new FileManagerException('Não foi possível preparar o download.',503);
            $output=$directory.DIRECTORY_SEPARATOR.'video.mp4';
            $errorLog=$directory.DIRECTORY_SEPARATOR.'yt-dlp.log';
            $command=[$executable,'--ignore-config','--no-plugin-dirs','--no-playlist','--no-cache-dir',
                '--quiet','--no-part','--no-continue','--socket-timeout','12',
                '--retries','1','--fragment-retries','1','--max-filesize','128M',
                '-f','b[ext=mp4][height<=720]','-S','res:480','-o',$output];
            if ($deno!==null) array_push($command,'--js-runtimes','deno:'.$deno);
            array_push($command,'--','https://www.youtube.com/watch?v='.$id);
            $null=PHP_OS_FAMILY==='Windows' ? 'NUL' : '/dev/null';
            @set_time_limit(self::MAX_SECONDS+30);
            $process=@proc_open($command,[0=>['file',$null,'r'],1=>['file',$null,'w'],2=>['file',$errorLog,'w']],
                $pipes,$directory,null,['bypass_shell'=>true]);
            if (!is_resource($process)) throw new FileManagerException('Não foi possível iniciar o yt-dlp.',503);
            $deadline=microtime(true)+self::MAX_SECONDS;
            do {
                $status=proc_get_status($process);
                clearstatcache();
                if (is_file($errorLog) && filesize($errorLog)>64*1024) {
                    throw new FileManagerException('O yt-dlp excedeu o limite de mensagens de diagnóstico.',502);
                }
                if (is_file($output) && filesize($output)>self::MAX_BYTES) {
                    throw new FileManagerException('O vídeo excede o limite de 128 MiB.',413);
                }
                if (!$status['running']) break;
                if (microtime(true)>=$deadline) throw new FileManagerException('O download excedeu o tempo limite.',504);
                usleep(200000);
            } while (true);
            $exit=proc_close($process);
            $process=null;
            if (($status['exitcode']!==0 && $exit!==0) || !is_file($output) || is_link($output)) {
                $diagnostic=@file_get_contents($errorLog,false,null,0,64*1024);
                throw new FileManagerException(self::failureReason($diagnostic===false ? '' : $diagnostic),502);
            }
            return $save($output);
        } finally {
            if (is_resource($process)) {
                proc_terminate($process,9);
                proc_close($process);
            }
            if ($directory!==null && is_dir($directory)) {
                foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $entry) {
                    if (is_file($entry) || is_link($entry)) @unlink($entry);
                }
                @rmdir($directory);
            }
            fclose($lock);
        }
    }
}
