<?php
declare(strict_types=1);

final class KaraokeYoutubeDownload
{
    private const MAX_BYTES=128*1024*1024;
    private const MAX_SECONDS=180;

    private static function executable(): ?string
    {
        $file=dirname(__DIR__).'/config/music.local.php';
        $config=is_file($file) ? require $file : [];
        $configured=$config['yt_dlp_path'] ?? '';
        if (!is_string($configured) || $configured==='') return null;
        $path=realpath($configured);
        return $path!==false && is_file($path) && is_executable($path) ? $path : null;
    }

    public static function available(): bool
    {
        return function_exists('proc_open') && self::executable()!==null;
    }

    public static function store(string $id,callable $save): array
    {
        if (!KaraokeYoutube::isVideoId($id)) throw new FileManagerException('Código de vídeo inválido.',400);
        $executable=self::executable();
        if (!function_exists('proc_open') || $executable===null) {
            throw new FileManagerException('Configure o executável yt-dlp e habilite proc_open no PHP.',503);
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
            $command=[$executable,'--ignore-config','--no-plugin-dirs','--no-playlist','--no-cache-dir',
                '--quiet','--no-warnings','--no-part','--no-continue','--socket-timeout','12',
                '--retries','1','--fragment-retries','1','--max-filesize','128M',
                '-f','b[ext=mp4][height<=720]','-S','res:480','-o',$output,
                '--','https://www.youtube.com/watch?v='.$id];
            $null=PHP_OS_FAMILY==='Windows' ? 'NUL' : '/dev/null';
            @set_time_limit(self::MAX_SECONDS+30);
            $process=@proc_open($command,[0=>['file',$null,'r'],1=>['file',$null,'w'],2=>['file',$null,'w']],
                $pipes,$directory,null,['bypass_shell'=>true]);
            if (!is_resource($process)) throw new FileManagerException('Não foi possível iniciar o yt-dlp.',503);
            $deadline=microtime(true)+self::MAX_SECONDS;
            do {
                $status=proc_get_status($process);
                clearstatcache(true,$output);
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
                throw new FileManagerException('O yt-dlp não obteve um MP4 compatível de até 720p. Confira o vídeo e a versão instalada.',502);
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
