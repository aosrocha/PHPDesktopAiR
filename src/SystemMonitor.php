<?php
declare(strict_types=1);

final class SystemMonitor
{
    public function __construct(private FileManager $files, private PDO $db)
    {
    }

    public function overview(bool $admin): array
    {
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        $metrics = ['load'=>$load === false ? null : $load,'cpu'=>null,'cpuCounters'=>null,'memory'=>null,'uptime'=>null];
        if (PHP_OS_FAMILY === 'Windows') {
            $metrics = $this->windowsMetrics() + $metrics;
        } elseif (PHP_OS_FAMILY === 'Linux') {
            $metrics = $this->linuxMetrics() + $metrics;
        }

        $start = hrtime(true);
        try {
            $online = $this->db->query('SELECT 1')->fetchColumn() !== false;
        } catch (PDOException) {
            $online = false;
        }
        $metrics['status'] = $online ? 'online' : 'degraded';
        if ($admin) {
            $metrics['database'] = $online ? 'online' : 'unavailable';
            $metrics['databaseMs'] = $online ? round((hrtime(true)-$start)/1e6,2) : null;
            $metrics['platform'] = PHP_OS_FAMILY;
        }
        return $metrics;
    }

    private function linuxMetrics(): array
    {
        $metrics = [];
        $stat = @fopen('/proc/stat','rb');
        if ($stat !== false) {
            try {
                $line = fgets($stat,1024);
                if (is_string($line) && preg_match('/^cpu\s+((?:\d+\s+){3,7}\d+)/',$line,$match)) {
                    $ticks = array_map('intval',preg_split('/\s+/',trim($match[1])));
                    $metrics['cpuCounters'] = ['total'=>array_sum($ticks),'idle'=>$ticks[3]+($ticks[4] ?? 0)];
                }
            } finally {
                fclose($stat);
            }
        }
        $memory = @file_get_contents('/proc/meminfo',false,null,0,8192);
        if (is_string($memory) && preg_match('/^MemTotal:\s+(\d+)/m',$memory,$total)
            && preg_match('/^MemAvailable:\s+(\d+)/m',$memory,$available)) {
            $metrics['memory'] = self::capacity((float)$total[1]*1024,(float)$available[1]*1024);
        }
        $uptime = @file_get_contents('/proc/uptime',false,null,0,128);
        if (is_string($uptime) && preg_match('/^(\d+)/',$uptime,$seconds)) $metrics['uptime'] = (int)$seconds[1];
        return $metrics;
    }

    private function windowsService(): ?object
    {
        if (PHP_OS_FAMILY !== 'Windows' || !class_exists('COM')) return null;
        try {
            return new COM('winmgmts:{impersonationLevel=impersonate}!\\\\.\\root\\cimv2');
        } catch (Throwable) {
            return null;
        }
    }

    private function windowsMetrics(): array
    {
        $metrics = [];
        $wmi = $this->windowsService();
        if ($wmi === null) return $metrics;
        try {
            $sum = $count = 0;
            foreach ($wmi->ExecQuery('SELECT LoadPercentage FROM Win32_Processor') as $processor) {
                if (!is_numeric((string)$processor->LoadPercentage)) continue;
                $sum += (float)(string)$processor->LoadPercentage;
                $count++;
            }
            if ($count > 0) $metrics['cpu'] = round($sum/$count,1);
        } catch (Throwable) {
            // Windows installations can restrict access to individual WMI classes.
        }
        try {
            foreach ($wmi->ExecQuery('SELECT TotalVisibleMemorySize, FreePhysicalMemory FROM Win32_OperatingSystem') as $os) {
                $metrics['memory'] = self::capacity(
                    (float)(string)$os->TotalVisibleMemorySize*1024,(float)(string)$os->FreePhysicalMemory*1024
                );
                break;
            }
        } catch (Throwable) {
        }
        return $metrics;
    }

    private static function capacity(float $total,float $free): ?array
    {
        if (!is_finite($total) || !is_finite($free) || $total <= 0 || $free < 0) return null;
        $free = min($free,$total);
        return ['total'=>$total,'free'=>$free,'used'=>$total-$free,'percent'=>round(100*($total-$free)/$total,1)];
    }

    private function disk(string $path): ?array
    {
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        return $total === false || $free === false ? null : self::capacity($total,$free);
    }

    public function userQuotas(array $users): array
    {
        $owners = array_fill_keys(array_column($users,'id'),[]);
        foreach ($this->files->getLocations() as $location) {
            if ($location->userID === null || !isset($owners[$location->userID]) || !$location->isSupported()) continue;
            $personal = $location->id === 'pessoal-' . $location->userID;
            if (!$personal && $location->limitBytes() === null) continue;
            $owners[$location->userID][] = ['name'=>$location->name] + $this->files->getQuota($location,true,true);
        }
        return array_map(static fn(array $user): array => $user + ['quotas'=>$owners[$user['id']]],$users);
    }

    public function storage(): array
    {
        $mounts = [];
        foreach ($this->files->getLocations() as $location) {
            if (str_starts_with($location->id,'pessoal-')) continue;
            $mounts[] = [
                'name'=>$location->name,'path'=>$location->isSupported() ? $location->path : null,
                'type'=>$location->type,'capacity'=>$location->isSupported() ? $this->disk($location->path) : null,
            ];
        }
        return ['disks'=>$this->disks(),'mounts'=>$mounts];
    }

    private function disks(): array
    {
        $windows = PHP_OS_FAMILY === 'Windows';
        $root = $windows ? (getenv('SystemDrive') ?: 'C:') . '\\' : '/';
        $drives = [];
        if ($windows) {
            try {
                $wmi = $this->windowsService();
                if ($wmi !== null) {
                    foreach ($wmi->ExecQuery('SELECT DeviceID, DriveType, Size, FreeSpace FROM Win32_LogicalDisk WHERE DriveType=3 OR DriveType=4') as $drive) {
                        $path = (string)$drive->DeviceID . '\\';
                        $drives[$path] = ['name'=>$path,'type'=>(int)(string)$drive->DriveType === 4 ? 'Rede' : 'Local',
                            'capacity'=>self::capacity((float)(string)$drive->Size,(float)(string)$drive->FreeSpace)];
                    }
                }
            } catch (Throwable) {
            }
        } elseif (PHP_OS_FAMILY === 'Linux') {
            foreach (@file('/proc/self/mountinfo',FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $parts = explode(' - ',$line,2);
                if (count($parts) !== 2) continue;
                $fields = explode(' ',$parts[0]);
                [$type,$device] = array_pad(explode(' ',$parts[1],3),2,'');
                if (!isset($fields[4]) || !str_starts_with($device,'/dev/') || $type === 'squashfs') continue;
                $path = preg_replace_callback('/\\\\([0-7]{3})/',static fn(array $m): string => chr(octdec($m[1])),$fields[4]);
                $drives[$path] = ['name'=>$path,'type'=>$type,'capacity'=>$this->disk($path)];
            }
        }
        $drives[$root] ??= ['name'=>$root,'type'=>'Sistema','capacity'=>$this->disk($root)];
        return array_values($drives);
    }
}
