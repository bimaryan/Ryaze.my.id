<?php

namespace App\Services;

class ServerMonitorService
{
    /**
     * Get overall server status (CPU, RAM, Disk)
     */
    public static function getStatus(): array
    {
        $panelUrl = \App\Models\Setting::where('key', '1panel_url')->value('value');
        $panelKey = \App\Models\Setting::where('key', '1panel_api_key')->value('value');

        if ($panelUrl && $panelKey) {
            try {
                $panelUrl = rtrim($panelUrl, '/');
                $timestamp = time();
                $token = md5('1panel' . $panelKey . $timestamp);

                $response = \Illuminate\Support\Facades\Http::withHeaders([
                    '1Panel-Token' => $token,
                    '1Panel-Timestamp' => $timestamp
                ])->timeout(3)->post($panelUrl . '/api/v1/dashboard/system/info');

                if ($response->successful()) {
                    $resData = $response->json('data');
                    if ($resData) {
                        return [
                            'cpu' => [
                                'load_1m' => $resData['cpuUsage'] ?? 0,
                                'usage_percent' => $resData['cpuUsage'] ?? 0
                            ],
                            'ram' => [
                                'percentage' => $resData['memoryUsage'] ?? 0,
                                'used_mb' => ($resData['memoryUsed'] ?? 0) / 1024 / 1024,
                                'total_mb' => ($resData['memoryTotal'] ?? 0) / 1024 / 1024
                            ],
                            'disk' => self::getDiskStats(function_exists('base_path') ? base_path() : '/', 'os'),
                            'disk_hdd' => self::getDiskStats(function_exists('hosting_clients_dir') ? hosting_clients_dir() : (function_exists('storage_path') ? storage_path('app/hosting_clients') : '/'), 'hdd'),
                            'uptime' => $resData['uptime'] ?? 'Online'
                        ];
                    }
                }
            } catch (\Exception $e) {
                \Log::error('1Panel API Error: ' . $e->getMessage());
            }
        }

        // Fallback to local script
        $cpu = self::getCpuLoad();
        $ram = self::getRamUsage();
        $disk = self::getDiskStats(function_exists('base_path') ? base_path() : '/', 'os');
        
        $hddPath = function_exists('hosting_clients_dir') ? hosting_clients_dir() : (function_exists('storage_path') ? storage_path('app/hosting_clients') : '/');
        $disk_hdd = self::getDiskStats($hddPath, 'hdd');
        
        $uptime = self::getUptime();

        return [
            'cpu' => $cpu,
            'ram' => $ram,
            'disk' => $disk,
            'disk_hdd' => $disk_hdd,
            'uptime' => $uptime
        ];
    }

    private static function getCpuLoad(): array
    {
        // Pengukuran /proc/stat butuh sleep(1) antar sampel — cache 30 detik
        // agar dashboard tidak tertahan 1 detik setiap request.
        return \Illuminate\Support\Facades\Cache::remember('server-monitor:cpu-load', 30, function () {
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        $load = is_array($load) ? $load : [0, 0, 0];
        // Return 1 minute average load as a percentage (approximate based on cores if known, assuming 100% is full load, but load is just process queue)
        // Better way to get CPU usage percentage on Linux:
        $cpuUsage = 0;
        if (is_readable('/proc/stat')) {
            $stat1 = file('/proc/stat');
            sleep(1);
            $stat2 = file('/proc/stat');
            $info1 = explode(" ", preg_replace("!cpu +!", "", $stat1[0]));
            $info2 = explode(" ", preg_replace("!cpu +!", "", $stat2[0]));
            $dif['user'] = $info2[0] - $info1[0];
            $dif['nice'] = $info2[1] - $info1[1];
            $dif['sys'] = $info2[2] - $info1[2];
            $dif['idle'] = $info2[3] - $info1[3];
            $total = array_sum($dif);
            if ($total > 0) {
                $cpuUsage = round(100 * ($total - $dif['idle']) / $total, 1);
            }
        }
        
        return [
            'load_1m' => $load[0] ?? 0,
            'load_5m' => $load[1] ?? 0,
            'load_15m' => $load[2] ?? 0,
            'usage_percent' => $cpuUsage
        ];
        });
    }

    private static function getUptime(): string
    {
        $uptime = shell_exec('uptime -p');
        if (is_string($uptime) && trim($uptime) !== '') {
            return trim(str_replace('up ', '', $uptime));
        }

        // Paket procps (uptime/free) sering tidak tersedia di container.
        // /proc/uptime selalu ada (dibaca langsung dari kernel host).
        $raw = @file_get_contents('/proc/uptime');
        if ($raw !== false) {
            $seconds = (int) floor((float) trim($raw));
            if ($seconds > 0) {
                $days = intdiv($seconds, 86400);
                $hours = intdiv($seconds % 86400, 3600);
                $minutes = intdiv($seconds % 3600, 60);
                $parts = [];
                if ($days > 0) {
                    $parts[] = $days . ' day' . ($days > 1 ? 's' : '');
                }
                if ($hours > 0) {
                    $parts[] = $hours . ' hour' . ($hours > 1 ? 's' : '');
                }
                if ($minutes > 0 || empty($parts)) {
                    $parts[] = $minutes . ' minute' . ($minutes > 1 ? 's' : '');
                }
                return implode(', ', $parts);
            }
        }

        return 'Unknown';
    }

    private static function getRamUsage(): array
    {
        $free = shell_exec('free -m');
        if (is_string($free) && trim($free) !== '') {
            $free_arr = explode("\n", $free);

            if (count($free_arr) >= 2) {
                $mem = explode(" ", preg_replace("!\s+!", " ", $free_arr[1])); // Mem: total used free shared buff/cache available
                $total = (float)($mem[1] ?? 0);
                $used = (float)($mem[2] ?? 0);

                if ($total > 0) {
                    $percentage = round(($used / $total) * 100, 1);
                    return [
                        'total_mb' => $total,
                        'used_mb' => $used,
                        'percentage' => $percentage
                    ];
                }
            }
        }

        // Fallback tanpa binary: baca langsung /proc/meminfo
        $meminfo = @file('/proc/meminfo');
        if (is_array($meminfo)) {
            $totalKb = 0;
            $availableKb = 0;
            foreach ($meminfo as $line) {
                if (str_starts_with($line, 'MemTotal:')) {
                    $totalKb = (float) preg_replace('/[^0-9]/', '', $line);
                } elseif (str_starts_with($line, 'MemAvailable:')) {
                    $availableKb = (float) preg_replace('/[^0-9]/', '', $line);
                }
            }
            if ($totalKb > 0) {
                $total = round($totalKb / 1024, 0);
                $used = round(($totalKb - $availableKb) / 1024, 0);
                if ($used < 0) {
                    $used = 0;
                }
                return [
                    'total_mb' => $total,
                    'used_mb' => $used,
                    'percentage' => round(($used / $total) * 100, 1)
                ];
            }
        }

        return [
            'total_mb' => 0,
            'used_mb' => 0,
            'percentage' => 0
        ];
    }

    private static function getDiskStats(string $path, string $identifier): array
    {
        if (!file_exists($path)) {
            @mkdir($path, 0755, true);
        }

        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        $used = $total - $free;
        $percentage = $total > 0 ? round(($used / $total) * 100, 1) : 0;
        
        // Cek Health
        $health = 'Unknown';
        if ($total > 0) {
            $health = 'Healthy';
            if ($percentage > 90) $health = 'Warning';
            if ($percentage > 95) $health = 'Critical';
            if (!is_writable($path)) $health = 'Read-Only';
        }

        // Cek Kecepatan I/O (Cache 5 Menit agar tidak membebani disk)
        $speed = \Illuminate\Support\Facades\Cache::remember('disk_io_' . $identifier, 300, function () use ($path) {
            $testFile = rtrim($path, '/') . '/.io_test_' . uniqid();
            $data = str_repeat('0', 1024 * 1024 * 5); // 5 MB test file
            
            // Uji Tulis
            $start = microtime(true);
            $writeSuccess = @file_put_contents($testFile, $data);
            $writeTime = microtime(true) - $start;
            $writeSpeed = ($writeSuccess && $writeTime > 0) ? (5 / $writeTime) : 0;
            
            // Uji Baca
            $start = microtime(true);
            $readSuccess = @file_get_contents($testFile);
            $readTime = microtime(true) - $start;
            $readSpeed = ($readSuccess && $readTime > 0) ? (5 / $readTime) : 0;
            
            if (file_exists($testFile)) {
                @unlink($testFile);
            }
            
            return [
                'read' => round($readSpeed, 1),
                'write' => round($writeSpeed, 1)
            ];
        });

        return [
            'total_gb' => $total > 0 ? round($total / 1024 / 1024 / 1024, 1) : 0,
            'used_gb' => $total > 0 ? round($used / 1024 / 1024 / 1024, 1) : 0,
            'free_gb' => $total > 0 ? round($free / 1024 / 1024 / 1024, 1) : 0,
            'percentage' => $percentage,
            'health' => $health,
            'read_speed' => $speed['read'] ?? 0,
            'write_speed' => $speed['write'] ?? 0,
        ];
    }
}
