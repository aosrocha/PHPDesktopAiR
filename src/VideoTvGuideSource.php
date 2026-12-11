<?php
declare(strict_types=1);

final class VideoTvGuideSource
{
    private const DAY = 86400;
    private const RETRY_DELAY = 3600;

    public function __construct(private PDO $db, private string $databasePath)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS video_tv_guide_source (
            id INT PRIMARY KEY, url TEXT NOT NULL, interval_days INT NOT NULL,
            last_success BIGINT NOT NULL, last_attempt BIGINT NOT NULL, failed INT NOT NULL
        )');
    }

    public function settings(): array
    {
        $row = $this->db->query('SELECT url,interval_days,last_success,last_attempt,failed FROM video_tv_guide_source WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['url'=>'','intervalDays'=>7,'lastSuccess'=>0,'lastAttempt'=>0,'failed'=>false];
        return ['url'=>$row['url'],'intervalDays'=>(int)$row['interval_days'],
            'lastSuccess'=>(int)$row['last_success'],'lastAttempt'=>(int)$row['last_attempt'],'failed'=>(bool)$row['failed']];
    }

    public function withLock(callable $work, bool $skipBusy = false): ?array
    {
        $lock = @fopen($this->databasePath . '.tv-guide.lock','c');
        if ($lock === false) throw new FileManagerException('Não foi possível bloquear a importação do guia.',503);
        try {
            if (!flock($lock,LOCK_EX | LOCK_NB)) {
                if ($skipBusy) return null;
                throw new FileManagerException('Já existe uma importação de guia em andamento.',409);
            }
            return $work();
        } finally {
            fclose($lock);
        }
    }

    public function configure(string $url, int $days): array
    {
        $url = trim($url);
        if ($days < 1 || $days > 365) throw new FileManagerException('Informe um intervalo de 1 a 365 dias.',400);
        return $this->withLock(function () use ($url,$days): array {
            $old = $this->settings();
            $result = [];
            if ($url !== '' && $url !== $old['url']) {
                $result = $this->importUrl($url);
                $old['lastAttempt'] = $old['lastSuccess'] = time();
                $old['failed'] = false;
            }
            if ($url === '') {
                $old['lastSuccess'] = $old['lastAttempt'] = 0;
                $old['failed'] = false;
            }
            $this->save($url,$days,$old['lastSuccess'],$old['lastAttempt'],$old['failed']);
            return ['settings'=>$this->settings()] + $result;
        });
    }

    public function refresh(bool $force = false): ?array
    {
        return $this->withLock(function () use ($force): ?array {
            $settings = $this->settings();
            $url = $settings['url'];
            $days = $settings['intervalDays'];
            $last = $settings['lastSuccess'];
            $now = time();
            if ($url === '') {
                if ($force) throw new FileManagerException('Configure uma URL para o guia.',400);
                return null;
            }
            if (!$force && ($now < $last + $days * self::DAY || $now < $settings['lastAttempt'] + self::RETRY_DELAY)) return null;

            $this->save($url,$days,$last,$now,true);
            $result = $this->importUrl($url);
            $this->save($url,$days,time(),$now,false);
            return ['settings'=>$this->settings()] + $result;
        },!$force);
    }

    private function save(string $url,int $days,int $success,int $attempt,bool $failed): void
    {
        $stmt = $this->db->prepare('REPLACE INTO video_tv_guide_source (id,url,interval_days,last_success,last_attempt,failed) VALUES (1,?,?,?,?,?)');
        $stmt->execute([$url,$days,$success,$attempt,(int)$failed]);
    }

    private function importUrl(string $url): array
    {
        $configFile = dirname(__DIR__) . '/config/video-library.local.php';
        $config = is_file($configFile) ? require $configFile : [];
        $input = VideoVod::download($url,$config['ca_file'] ?? null);
        $file = null;
        try {
            $file = tempnam(sys_get_temp_dir(),'pfm-epg-');
            if ($file === false || !copy(stream_get_meta_data($input)['uri'],$file)) {
                throw new FileManagerException('Não foi possível preparar o arquivo do guia.',503);
            }
            return (new VideoTvGuide($this->db))->import($file);
        } finally {
            fclose($input);
            if (is_string($file)) @unlink($file);
        }
    }
}
