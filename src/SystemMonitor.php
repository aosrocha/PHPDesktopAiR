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
            $metrics['runtime'] = [
                'php'=>PHP_VERSION,'sapi'=>PHP_SAPI,'memoryLimit'=>(string)ini_get('memory_limit'),
                'requestMemory'=>memory_get_usage(true),'databaseDriver'=>$this->db->getAttribute(PDO::ATTR_DRIVER_NAME),
                'webServer'=>substr((string)($_SERVER['SERVER_SOFTWARE'] ?? ''),0,100),
                'collection'=>PHP_OS_FAMILY === 'Windows'
                    ? ['com'=>class_exists('COM'),'process'=>is_callable('proc_open')]
                    : null,
            ];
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
        if ($metrics) $metrics['source'] = 'Linux /proc';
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

    // Only fixed PowerShell queries are executed, with a deadline and no shell interpolation.
    private function windowsProbe(string $view): ?array
    {
        if (PHP_OS_FAMILY !== 'Windows' || !is_callable('proc_open')) return null;
        $root = rtrim((string)getenv('SystemRoot'),'\\/');
        if ($root === '') return null;
        $exe = $root . '\System32\WindowsPowerShell\v1.0\powershell.exe';
        if (!is_file($exe)) return null;
        $script = $view === 'storage' ? <<<'PS'
$drives = @([Environment]::GetLogicalDrives() | ForEach-Object {
    try { $type = [IO.DriveInfo]::new($_).DriveType.ToString() } catch { $type = 'Unknown' }
    if ($type -in @('Fixed','Network','Unknown')) { @{path=$_;type=$type} }
})
$aliases = @(& "$env:SystemRoot\System32\subst.exe" 2>$null)
@{drives=$drives;aliases=$aliases} | ConvertTo-Json -Compress -Depth 4
PS
        : <<<'PS'
$cpu = $null
$os = $null
try { $cpu = (Get-CimInstance Win32_Processor | Measure-Object -Property LoadPercentage -Average).Average } catch {}
try { $os = Get-CimInstance Win32_OperatingSystem } catch {}
$uptime = $null
if ($os.LastBootUpTime) { $uptime = [long](((Get-Date) - $os.LastBootUpTime).TotalSeconds) }
@{cpu=$cpu; total=$os.TotalVisibleMemorySize; free=$os.FreePhysicalMemory; uptime=$uptime; cores=$env:NUMBER_OF_PROCESSORS} | ConvertTo-Json -Compress
PS;
        $output = tempnam(sys_get_temp_dir(),'pfm-mon-');
        if ($output === false) return null;
        try {
            $command = [$exe,'-NoProfile','-NonInteractive','-Command',
                '$ErrorActionPreference="Stop";[Console]::OutputEncoding=[Text.UTF8Encoding]::new($false);' . $script];
            $process = @proc_open($command,[['file','NUL','r'],['file',$output,'w'],['file','NUL','w']],$pipes,null,null,['bypass_shell'=>true]);
            if (!is_resource($process)) return null;
            $deadline = microtime(true)+6;
            try {
                while (proc_get_status($process)['running']) {
                    if (microtime(true) >= $deadline) {
                        proc_terminate($process);
                        return null;
                    }
                    usleep(50000);
                }
            } finally {
                proc_close($process);
            }
            $raw = @file_get_contents($output,false,null,0,16384);
            $result = is_string($raw) ? json_decode($raw,true) : null;
            return is_array($result) ? $result : null;
        } catch (Throwable) {
            return null;
        } finally {
            @unlink($output);
        }
    }

    private function windowsMetrics(): array
    {
        $metrics = [];
        $wmi = $this->windowsService();
        if ($wmi !== null) {
            try {
                $sum = $count = $cores = 0;
                foreach ($wmi->ExecQuery('SELECT LoadPercentage, NumberOfLogicalProcessors FROM Win32_Processor') as $processor) {
                    $cores += (int)(string)$processor->NumberOfLogicalProcessors;
                    if (!is_numeric((string)$processor->LoadPercentage)) continue;
                    $sum += (float)(string)$processor->LoadPercentage;
                    $count++;
                }
                if ($count > 0) $metrics['cpu'] = round($sum/$count,1);
                if ($cores > 0) $metrics['cores'] = $cores;
            } catch (Throwable) {
            }
            try {
                foreach ($wmi->ExecQuery('SELECT TotalVisibleMemorySize, FreePhysicalMemory, LastBootUpTime FROM Win32_OperatingSystem') as $os) {
                    $metrics['memory'] = self::capacity(
                        (float)(string)$os->TotalVisibleMemorySize*1024,(float)(string)$os->FreePhysicalMemory*1024
                    );
                    $boot = (string)$os->LastBootUpTime;
                    if (preg_match('/^(\d{14})\.\d{6}([+-]\d{3})$/D',$boot,$match)) {
                        $date = DateTimeImmutable::createFromFormat('!YmdHis',$match[1],new DateTimeZone('UTC'));
                        if ($date !== false) $metrics['uptime'] = max(0,time()-$date->getTimestamp()+(int)$match[2]*60);
                    }
                    break;
                }
            } catch (Throwable) {
            }
            if (isset($metrics['cpu']) || isset($metrics['memory'])) $metrics['source'] = 'COM / WMI';
        }
        if (!isset($metrics['cpu'],$metrics['memory'],$metrics['uptime'])) {
            $probe = $this->windowsProbe('overview');
            if ($probe !== null) {
                if (is_numeric($probe['cpu'] ?? null)) $metrics['cpu'] ??= round((float)$probe['cpu'],1);
                if (is_numeric($probe['total'] ?? null) && is_numeric($probe['free'] ?? null)) {
                    $metrics['memory'] ??= self::capacity((float)$probe['total']*1024,(float)$probe['free']*1024);
                }
                if (is_numeric($probe['uptime'] ?? null)) $metrics['uptime'] ??= max(0,(int)$probe['uptime']);
                if (is_numeric($probe['cores'] ?? null)) $metrics['cores'] ??= (int)$probe['cores'];
                if (isset($metrics['cpu']) || isset($metrics['memory']) || isset($metrics['uptime'])) {
                    $metrics['source'] ??= 'PowerShell / CIM';
                }
            }
        }
        $cores = getenv('NUMBER_OF_PROCESSORS');
        if (is_numeric($cores) && (int)$cores > 0) $metrics['cores'] ??= (int)$cores;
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

    public function storage(array $targets = []): array
    {
        $mounts = [];
        $paths = [];
        foreach ($this->files->getLocations() as $location) {
            if (str_starts_with($location->id,'pessoal-')) continue;
            if ($location->isSupported()) $paths[] = $location->path;
            $mounts[] = [
                'name'=>$location->name,'path'=>$location->isSupported() ? $location->path : null,
                'type'=>$location->type,'capacity'=>$location->isSupported() ? $this->disk($location->path) : null,
            ];
        }
        $custom = [];
        foreach ($targets as $target) {
            $paths[] = $target['path'];
            $custom[] = $target + ['type'=>'Configurado','capacity'=>$this->disk($target['path'])];
        }
        return ['disks'=>$this->disks($paths,$targets),'mounts'=>$mounts,'custom'=>$custom,'platform'=>PHP_OS_FAMILY];
    }

    private static function driveRoot(string $path): ?string
    {
        $path = str_replace(chr(92),'/',$path);
        return preg_match('~^([a-z]:)(?:/|$)~i',$path,$match) ? strtoupper($match[1]) . chr(92) : null;
    }

    private function disks(array $paths,array $targets): array
    {
        $windows = PHP_OS_FAMILY === 'Windows';
        $root = $windows ? strtoupper((string)(getenv('SystemDrive') ?: 'C:')) . chr(92) : '/';
        $drives = [];
        if ($windows) {
            $aliases = [];
            $rows = $this->windowsProbe('storage');
            foreach ($rows['aliases'] ?? [] as $line) {
                if (!is_string($line) || !str_contains($line,'=>')) continue;
                [$from,$to] = array_map('trim',explode('=>',$line,2));
                if (($alias = self::driveRoot($from)) !== null && ($original = self::driveRoot($to)) !== null) {
                    $aliases[$alias] = $original;
                }
            }
            foreach ($targets as $target) {
                $alias = self::driveRoot($target['path']);
                $original = self::driveRoot($target['aliasOf'] ?? '');
                if ($alias !== null && $original !== null && $alias !== $original) $aliases[$alias] ??= $original;
            }
            foreach ($rows['drives'] ?? [] as $drive) {
                $path = self::driveRoot($drive['path'] ?? '');
                if ($path !== null) $drives[$path] = ['name'=>$path,'type'=>$drive['type'] === 'Network' ? 'Rede' : 'Local'];
            }
            if (!$drives) {
                try {
                    $wmi = $this->windowsService();
                    if ($wmi !== null) {
                        foreach ($wmi->ExecQuery('SELECT DeviceID, DriveType FROM Win32_LogicalDisk WHERE DriveType=3 OR DriveType=4') as $drive) {
                            $path = self::driveRoot((string)$drive->DeviceID);
                            if ($path !== null) $drives[$path] = ['name'=>$path,'type'=>(int)(string)$drive->DriveType === 4 ? 'Rede' : 'Local'];
                        }
                    }
                } catch (Throwable) {
                }
            }
            foreach (array_merge($paths,[dirname(__DIR__),$root],array_keys($aliases),array_values($aliases)) as $candidate) {
                $path = self::driveRoot($candidate);
                if ($path !== null) $drives[$path] ??= ['name'=>$path,'type'=>$path === $root ? 'Sistema' : 'Caminho conhecido'];
            }
            ksort($drives);
            foreach ($drives as $key => &$drive) {
                $drive['aliasOf'] = $aliases[$key] ?? null;
                if ($drive['aliasOf'] !== null) $drive['type'] = 'Alias';
                $drive['capacity'] = $this->disk($key);
            }
            unset($drive);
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
