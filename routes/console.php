<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('hosting:suspend-expired')->hourly()->withoutOverlapping(120);
Schedule::command('hosting:terminate-suspended --days=30')->dailyAt('02:00')->timezone('Asia/Jakarta')->withoutOverlapping(120);
Schedule::command('blog:generate --scheduled')->everyMinute()->withoutOverlapping(10);
Schedule::command('payments:expire-doku')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('payments:expire-qris')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('apps:monitor')->everyMinute()->withoutOverlapping(5);

// Load custom cron jobs from database
try {
    if (\Illuminate\Support\Facades\Schema::hasTable('hosting_crons')) {
        $crons = \App\Models\HostingCron::with('project')->where('is_active', true)->get();
        foreach ($crons as $cron) {
            if (! $cron->project) {
                continue;
            }

            // Lokasi project disimpan per subdomain (bukan project_id)
            $subdomain = $cron->project->subdomain();
            $projectPath = hosting_clients_dir().'/'.$subdomain;
            if (! file_exists($projectPath)) {
                $projectPath = storage_path('app/hosting_clients/'.$subdomain);
            }

            // ════ SECURITY: command cron harus dari allowlist & tanpa shell metachar ════
            $command = trim($cron->command);
            if (empty($command)) {
                continue;
            }

            // Deny metacharacter shell (no chaining, redirection, substitution, glob, quote-breaking)
            $unsafeMeta = [';', '&', '`', '|', '<', '>', '$', '(', ')', '{', '}', '[', ']', '*', '?', '!', '~', '#', '"', "'", '\\', "\n"];
            foreach ($unsafeMeta as $meta) {
                if (str_contains($command, $meta)) {
                    \Illuminate\Support\Facades\Log::warning('[CRON_BLOCKED] Cron command mengandung metachar dilarang: '.$command);
                    continue 2;
                }
            }

            $allowedCronCommands = [
                'ls', 'cat', 'head', 'tail', 'wc', 'grep', 'find', 'echo', 'pwd', 'date',
                'php', 'composer', 'npm', 'npx', 'node',
                'mkdir', 'touch', 'cp', 'mv', 'rm', 'git', 'curl', 'source', 'chmod', 'chown',
                'tar', 'unzip', 'zip', 'mkdir', 'clear', 'true', 'false',
            ];

            $firstWord = explode(' ', $command)[0];
            if (! in_array($firstWord, $allowedCronCommands, true)) {
                \Illuminate\Support\Facades\Log::warning('[CRON_BLOCKED] Cron command tidak diizinkan: '.$command);
                continue;
            }

            // Path jail (defense in depth): tolak '../' dan path absolut di luar project.
            $escaped = false;
            $normalizedProjectPath = rtrim(str_replace('\\', '/', $projectPath), '/');
            foreach (preg_split('/\s+/', $command) ?: [] as $token) {
                if ($token === '' || ! str_contains($token, '/')) {
                    continue;
                }
                if (in_array('..', explode('/', str_replace('\\', '/', $token)), true)) {
                    $escaped = true;
                    break;
                }
                if (str_starts_with($token, '/')) {
                    $normalized = '/' . trim($token, '/');
                    if ($normalized !== $normalizedProjectPath && ! str_starts_with($normalized, $normalizedProjectPath . '/')) {
                        $escaped = true;
                        break;
                    }
                }
            }
            if ($escaped) {
                \Illuminate\Support\Facades\Log::warning('[CRON_BLOCKED] Cron path keluar dari project: '.$command);
                continue;
            }

            Schedule::exec('cd '.escapeshellarg($projectPath).' && '.$command)
                ->cron($cron->schedule_expression)
                ->timezone('Asia/Jakarta')
                ->withoutOverlapping(10)
                ->onOneServer()
                ->runInBackground()
                ->appendOutputTo(storage_path('logs/cron-'.$subdomain.'.log'));
        }
    }
} catch (\Throwable $exception) {
    \Illuminate\Support\Facades\Log::warning('Custom hosting crons tidak dimuat: koneksi database tidak tersedia.', [
        'message' => $exception->getMessage(),
    ]);
}
