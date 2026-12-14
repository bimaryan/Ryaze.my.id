<?php

namespace App\Jobs;

use App\Models\HostingProject;
use App\Models\NodeApp;
use App\Services\CloudflareTunnelService;
use App\Services\NodeServerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AutoDeployProject implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public HostingProject $project;

    /** Jangan retry — deploy ulang harus manual via redeploy button. */
    public int $tries = 1;

    /** Timeout maksimum job (detik). Build NPM + composer bisa lama. */
    public int $timeout = 1800; // 30 menit untuk Laravel install

    public function __construct(HostingProject $project)
    {
        $this->project = $project;
    }

    public function handle(): void
    {
        $deploy = $this->project->deployments()->latest()->first();

        if (! $deploy) {
            Log::error("[AutoDeploy] Tidak ada deployment record untuk project #{$this->project->id}");
            $this->project->update(['status' => 'error']);

            return;
        }

        $deploy->update(['status' => 'building', 'build_logs' => '']);

        $baseDir = hosting_clients_dir();
        $subdomain = $this->project->subdomain();
        $projectDir = $baseDir.'/'.$subdomain;

        try {
            $this->log($deploy, '> Preparing deployment directory...');
            $this->crossPlatformMkdir($baseDir, $deploy);

            $isTemplate = ($this->project->source_type === 'template') || (is_string($this->project->repo_source) && str_starts_with($this->project->repo_source, 'template:'));
            $isUpload = ($this->project->source_type === 'upload') || (is_string($this->project->repo_source) && str_starts_with($this->project->repo_source, 'upload:'));

            $this->log($deploy, '> Debug: source_type = '.($this->project->source_type ?? 'NULL'));
            $this->log($deploy, '> Debug: repo_source = '.($this->project->repo_source ?? 'NULL'));

            if ($isTemplate) {
                $this->log($deploy, "\n> ✅ Mode Template aktif!");
                $templateKey = str_replace('template:', '', $this->project->repo_source);
                $markerFile = "{$projectDir}/.ryaze-template";
                $alreadyScaffolded = file_exists($markerFile);

                if ($alreadyScaffolded) {
                    $this->log($deploy, "\n> [TEMPLATE] Source: {$templateKey}");
                    $this->log($deploy, '> Template already scaffolded. Preserving user files...');
                    $this->log($deploy, '> Re-running build step only...');
                } else {
                    $this->log($deploy, "\n> [TEMPLATE] Scaffolding: {$templateKey}");
                    $this->log($deploy, '> Generating starter files directly on server (no git required)...');

                    $this->crossPlatformRmDir($projectDir, $deploy);
                    $this->crossPlatformMkdir($projectDir, $deploy);

                    $this->scaffoldTemplate($templateKey, $projectDir, $deploy);

                    file_put_contents($markerFile, json_encode([
                        'template' => $templateKey,
                        'scaffolded' => now()->toISOString(),
                        'project_id' => $this->project->id,
                    ]));

                    $this->log($deploy, "> Template files ready in: {$projectDir}");
                }
            } elseif ($isUpload) {
                $this->log($deploy, "\n> ✅ Mode ZIP Upload aktif!");
                $this->log($deploy, "\n> [UPLOAD] Mengekstrak arsip ZIP ke direktori project...");
                $this->extractUploadZip($deploy, $projectDir);
                $this->log($deploy, "> File ZIP berhasil diekstrak ke: {$projectDir}");
            } else {
                $this->log($deploy, "\n> Checking repository status...");

                $this->exec("git config --global url.'https://github.com/'.insteadOf 'git@github.com:'", $deploy);
                $this->exec("git config --global url.'https://gitlab.com/'.insteadOf 'git@gitlab.com:'", $deploy);
                $this->exec("git config --global url.'https://bitbucket.org/'.insteadOf 'git@bitbucket.org:'", $deploy);
                $this->exec("git config --global core.askPass ''", $deploy);
                $this->exec("git config --global --add safe.directory '*'", $deploy);

                $repoUrl = $this->project->repo_source;
                if (preg_match('/^git@([^:]+):(.+?)(?:\.git)?$/', $repoUrl, $m)) {
                    $repoUrl = "https://{$m[1]}/{$m[2]}.git";
                    $this->log($deploy, "> [INFO] Converted SSH URL to HTTPS: {$repoUrl}");
                }

                // Branch hanya boleh berisi karakter aman (anti shell injection).
                $branch = $this->project->branch ?? 'main';
                $branch = preg_replace('/[^A-Za-z0-9_\/\-.]/', '', $branch);
                if ($branch === '') {
                    $branch = 'main';
                }

                $isRepo = is_dir("{$projectDir}/.git");

                if ($isRepo) {
                    $this->log($deploy, '> Repository found. Pulling latest changes...');
                    $this->linuxExec('chown -R root:root '.escapeshellarg($projectDir), $deploy);
                    $this->exec(
                        'cd '.escapeshellarg($projectDir).' && git fetch --all && git reset --hard origin/'.escapeshellarg($branch),
                        $deploy,
                        true
                    );
                } else {
                    if (is_dir($projectDir)) {
                        $this->log($deploy, '> Found stale directory (not a git repo). Cleaning up...');
                        $this->crossPlatformRmDir($projectDir, $deploy);
                    }

                    $this->log($deploy, '> Cloning repository...');
                    $this->exec(
                        'GIT_TERMINAL_PROMPT=0 git clone -b '.escapeshellarg($branch).' '.escapeshellarg($repoUrl).' '.escapeshellarg($projectDir),
                        $deploy,
                        true
                    );
                }
            }

            $this->linuxExec("chown -R www-data:www-data {$projectDir}", $deploy);
            $this->linuxExec("find {$projectDir} -type d -not -path '*/node_modules*' -exec chmod 755 {} \;", $deploy);
            $this->linuxExec("find {$projectDir} -type f -not -path '*/node_modules*' -exec chmod 644 {} \;", $deploy);
            $this->log($deploy, '> Permissions di-set: dir 755, file 644 (mengabaikan node_modules)');

            $framework = strtolower($this->project->framework);
            $this->log($deploy, "\n> Setting up ".strtoupper($framework).' environment...');

            match ($framework) {
                'react', 'nextjs', 'vue', 'node' => $this->setupNodeFramework($deploy, $projectDir, $framework),
                'laravel' => $this->setupLaravel($deploy, $projectDir),
                'html', 'php' => $this->setupNativePhp($deploy, $projectDir, $framework),
                default => $this->log($deploy, "> [WARNING] Framework '{$framework}' tidak dikenali. Melewati build step."),
            };

            clearstatcache();
            // Nginx OpenResty sudah memiliki fallback otomatis ke index.html untuk SPA
            // sehingga PHP SPA Proxy tidak lagi diperlukan.

            $this->log($deploy, "\n> Applying final permissions to all generated files...");
            $this->linuxExec("chown -R www-data:www-data {$projectDir} 2>/dev/null || true", $deploy);
            $this->linuxExec("find {$projectDir} -type d -not -path '*/node_modules*' -exec chmod 755 {} \; 2>/dev/null || true", $deploy);
            $this->linuxExec("find {$projectDir} -type f -not -path '*/node_modules*' -exec chmod 644 {} \; 2>/dev/null || true", $deploy);

            if ($framework === 'laravel') {
                $this->linuxExec("chmod -R 777 {$projectDir}/storage {$projectDir}/bootstrap/cache 2>/dev/null || true", $deploy);
                $this->log($deploy, '> Laravel storage & bootstrap/cache permissions di-set ke 777');
            }

            $this->log($deploy, "\n> Configuring Cloudflare DNS for {$this->project->ryaze_domain}...");
            if (! $this->createCloudflareDNS($deploy)) {
                throw new \RuntimeException('Gagal mengkonfigurasi Cloudflare DNS. Periksa API Token atau pengaturan Zone ID.');
            }

            // DNS saja tidak cukup untuk tunnel remotely-managed — ingress rule
            // (Published application route) harus didaftarkan agar traffic ke
            // hostname diteruskan ke nginx. Tanpa ini web akan 502 Bad Gateway.
            $this->registerTunnelRoute($deploy);

            $this->log($deploy, "\n> [SUCCESS] Deployment finished!\n> Live at: https://{$this->project->ryaze_domain}");

            $deploy->update([
                'status' => 'ready',
                'deployed_at' => now(),
            ]);
            $this->project->update(['status' => 'active']);
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            $this->log($deploy, "\n> [FATAL ERROR] {$message}");
            Log::error("[AutoDeploy] Project #{$this->project->id} failed: {$message}", [
                'exception' => $e,
            ]);
            $this->markAsFailed($deploy);
        }
    }

    private function setupNativePhp($deploy, string $projectDir, string $framework): void
    {
        $this->log($deploy, "> Native/Static project ({$framework}). No build step required.");

        if ($framework === 'php') {
            $htaccessPath = "{$projectDir}/.htaccess";
            if (! file_exists($htaccessPath)) {
                $this->log($deploy, '> [INFO] .htaccess tidak ditemukan. Membuat file .htaccess kosong untuk mencegah HTTP ERROR 500.');
                file_put_contents($htaccessPath, "# Generated by Ryaze AutoDeploy\n");
            }
        }
    }

    private function setupNodeFramework($deploy, string $projectDir, string $framework): void
    {
        // Framework 'node' → aplikasi dikelola panel di container runtime terpisah
        // (ryaze-node). Build & start lewat agent HTTP, BUKAN dari PHP.
        if ($framework === 'node') {
            $this->setupNodeApp($deploy, $projectDir);

            return;
        }

        $isLaravelInertia = file_exists("{$projectDir}/artisan")
            && file_exists("{$projectDir}/composer.json")
            && file_exists("{$projectDir}/package.json");

        if ($isLaravelInertia) {
            $this->log($deploy, '> Laravel+Inertia detected. Running composer install first...');
            $this->runComposerInstall($deploy, $projectDir);
            $this->setupLaravelEnv($deploy, $projectDir);
        }

        $this->log($deploy, '> Installing NPM dependencies...');
        $this->exec(
            "cd {$projectDir} && npm install --legacy-peer-deps 2>&1 || true",
            $deploy,
            false
        );

        // Berikan executable permission ke node_modules/.bin
        clearstatcache();
        if (is_dir("{$projectDir}/node_modules/.bin")) {
            $this->linuxExec("chmod -R +x {$projectDir}/node_modules/.bin 2>&1 || true", $deploy);
            $this->linuxExec("chmod +x {$projectDir}/node_modules/.bin/* 2>/dev/null || true", $deploy);
            $this->linuxExec("find {$projectDir}/node_modules -path '*/bin/*' -type f -exec chmod +x {} \; 2>/dev/null || true", $deploy);
            $this->log($deploy, '> Executable permission di-set untuk node_modules/.bin dan bin files');
        } else {
            // Fallback: pastikan semua isi node_modules memiliki hak eksekusi jika .bin tidak terdeteksi
            $this->linuxExec("chmod -R 755 {$projectDir}/node_modules 2>/dev/null || true", $deploy);
            $this->log($deploy, '> Executable permission fallback di-set untuk seluruh node_modules');
        }

        if (in_array($framework, ['react', 'nextjs', 'vue', 'node'])) {
            // Framework 'node' tidak punya build script — langsung jalankan server
            if ($framework !== 'node') {
                $this->log($deploy, '> Running build script...');
                foreach (['dist', 'build', 'out'] as $buildDir) {
                    $dirPath = "{$projectDir}/{$buildDir}";
                    if (is_dir($dirPath)) {
                        File::deleteDirectory($dirPath);
                    }
                }
                $this->exec(
                    "cd {$projectDir} && npm run build 2>&1 || true",
                    $deploy,
                    false
                );
            }

            if ($isLaravelInertia) {
                $this->log($deploy, '> Laravel+Inertia: Vite output is at public/build. No file move needed.');
                $this->runLaravelPostSetup($deploy, $projectDir);
            } else {
                $this->log($deploy, '> Mengecek tipe output Node.js (Static vs SSR)...');
                clearstatcache();
                $hasStatic = false;
                foreach (['dist', 'build', 'out'] as $staticDir) {
                    if (is_dir("{$projectDir}/{$staticDir}")) {
                        $hasStatic = true;
                        $this->log($deploy, "> Memindahkan hasil build statis ({$staticDir}) ke root agar Nginx dapat melayaninya...");
                        if ($this->isLinux()) {
                            $this->exec("cp -a {$projectDir}/{$staticDir}/* {$projectDir}/ 2>/dev/null || true", $deploy);
                        } else {
                            File::copyDirectory("{$projectDir}/{$staticDir}", $projectDir);
                        }
                        $this->log($deploy, "> Berhasil memindahkan output build {$staticDir} ke root direktori.");
                        break;
                    }
                }

                if (! $hasStatic || $framework === 'node') {
                    $this->log($deploy, "> Project {$framework} berjalan sebagai Server Node.js (SSR/API).");

                    // Cegah 403 Forbidden di Nginx jika server belum aktif atau sedang restart
                    $fallbackFile = "{$projectDir}/index.html";
                    if (! file_exists($fallbackFile) && ! file_exists("{$projectDir}/index.php")) {
                        $this->writeNodeFallbackHtml($fallbackFile);
                    }

                    // Hentikan proses legacy lama jika ada (redeploy)
                    $portFile = "{$projectDir}/" . NodeServerService::PORT_FILE;
                    if (file_exists($portFile)) {
                        $curPort = (int) trim((string) @file_get_contents($portFile));
                        if ($curPort) {
                            $stopLog = [];
                            $stopResult = null;
                            app(NodeServerService::class)->stop($this->project, $projectDir, $stopLog, $stopResult);
                        }
                    }

                    // Next.js + runtime container tersedia → server jalan OTOMATIS
                    // di runtime Node (PM2, sticky port, auto-heal monitor) —
                    // klien tidak perlu jalankan apa pun lewat terminal.
                    if ($framework === 'nextjs' && \App\Services\NodeAppService::available()) {
                        $this->delegateNextjsToRuntime($deploy, $projectDir);

                        return;
                    }

                    // Fallback legacy (runtime Node tidak tersedia): spawn dari PHP container
                    $this->log($deploy, '> Menjalankan server Node.js secara otomatis...');
                    /** @var NodeServerService $srv */
                    $srv = app(NodeServerService::class);

                    $port = $srv->pickFreePort();
                    if ($port) {
                        $startLog = [];
                        $startResult = null;
                        if ($srv->start($this->project, $projectDir, null, $port, $startLog, $startResult)) {
                            $this->log($deploy, "> ✅ Server Node.js ({$framework}) aktif di port {$port} (PID {$startResult['pid']}).");
                            $this->log($deploy, "> Nginx reverse proxy terhubung ke http://127.0.0.1:{$port}");
                            $this->log($deploy, '> Kontrol server tersedia via Terminal: ryaze-start | ryaze-stop | ryaze-status | ryaze-log');
                        } else {
                            $this->log($deploy, "> ⚠️ Server Node belum listen di port {$port} dalam 25 detik. Detail:");
                            foreach ($startLog as $line) {
                                $this->log($deploy, "   {$line}");
                            }
                            $this->log($deploy, '> Anda dapat menjalankannya manual via Terminal project: ryaze-start');
                        }
                    } else {
                        $this->log($deploy, '> ⚠️ Tidak ada port bebas yang tersedia di rentang platform.');
                        $this->log($deploy, '> Silakan cek proses lain atau start manual: ryaze-start');
                    }
                }
            }
        }
    }

    /**
     * Next.js SSR: serahkan ke runtime container (ryaze-node).
     *
     * NodeApp dibuat otomatis — 1:1 dengan project (ini adalah server websitenya
     * sendiri, bukan aplikasi tambahan, jadi tidak dihitung kuota halaman Aplikasi).
     * Build .next sudah selesai di tahap AutoDeploy → agent cukup start (skipBuild).
     */
    private function delegateNextjsToRuntime($deploy, string $projectDir): void
    {
        $app = $this->project->nodeApp;

        if (! $app) {
            $app = NodeApp::create([
                'hosting_project_id' => $this->project->id,
                'status' => 'stopped',
                'node_env' => 'production',
            ]);
            $this->log($deploy, '> Aplikasi runtime Node dibuat otomatis untuk project Next.js ini.');
        }

        $skipBuild = is_dir("{$projectDir}/.next");
        $this->log($deploy, $skipBuild
            ? '> Hasil build (.next) sudah siap — start di runtime container Node...'
            : '> Runtime container Node akan menjalankan build (npm install + next build) lalu start...');

        DeployNodeApp::dispatch($app, $skipBuild);

        $this->log($deploy, '> ✅ Server Next.js berjalan otomatis di runtime container (PM2 + auto-restart).');
        $this->log($deploy, '> Pantau status & log di halaman Hosting → Aplikasi. Tidak perlu jalankan server manual.');
    }

    private function writeNodeFallbackHtml(string $path): void
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ryaze Cloud - Menyiapkan Aplikasi</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 24px;
            background: #0A1322;
            color: #E3EAF1;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
        }
        .card {
            background: #0D1828;
            border: 1px solid #1B2C44;
            padding: 2.5rem 2rem;
            max-width: 480px;
            width: 100%;
            text-align: center;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.6);
        }
        .spinner {
            width: 28px;
            height: 28px;
            border: 2px solid #1B2C44;
            border-top-color: #6BA8DC;
            border-radius: 50%;
            display: inline-block;
            animation: spin 0.9s linear infinite;
            margin-bottom: 1.25rem;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
        .tag {
            display: inline-block;
            background: #12233A;
            border: 1px solid #1D5B96;
            color: #6BA8DC;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.15em;
            text-transform: uppercase;
            padding: 4px 10px;
            margin-bottom: 1.25rem;
        }
        h1 {
            font-size: 1.15rem;
            margin: 0 0 0.5rem 0;
            color: #FFFFFF;
            letter-spacing: 0.05em;
        }
        p {
            font-size: 13px;
            color: #8CA0BA;
            line-height: 1.6;
            margin: 0 0 1.25rem 0;
        }
        .info {
            font-size: 11px;
            color: #556B82;
            border-top: 1px solid #1B2C44;
            padding-top: 1rem;
            margin-top: 1rem;
            line-height: 1.5;
        }
        code {
            background: #12233A;
            color: #6BA8DC;
            padding: 2px 6px;
            border: 1px solid #1B2C44;
        }
    </style>
    <script>
        setTimeout(function() {
            window.location.reload();
        }, 3000);
    </script>
</head>
<body>
    <div class="card">
        <div class="spinner"></div>
        <div><span class="tag">Ryaze Cloud Hosting</span></div>
        <h1>Aplikasi Sedang Memulai</h1>
        <p>Server Node.js / SSR sedang diinisialisasi. Halaman ini akan memuat ulang secara otomatis ketika server siap melayani permintaan.</p>
        <div class="info">
            Jika proses memakan waktu lebih dari 1 menit, buka panel Ryaze dan jalankan <code>ryaze-start</code> di Web Terminal.
        </div>
    </div>
</body>
</html>
HTML;
        @file_put_contents($path, $html);
    }

    /**
     * Aplikasi framework 'node': deploy HANYA menyiapkan file. Build (npm
     * install) & start aplikasi dilakukan terpisah dari halaman "Aplikasi"
     * via runtime container (ryaze-node) — deploy tidak otomatis membuat
     * atau men-start aplikasi.
     */
    private function setupNodeApp($deploy, string $projectDir): void
    {
        // Laravel+Inertia tetap butuh composer di sisi PHP container
        if (file_exists("{$projectDir}/artisan") && file_exists("{$projectDir}/composer.json") && file_exists("{$projectDir}/package.json")) {
            $this->log($deploy, '> Laravel+Inertia detected. Running composer install first...');
            $this->runComposerInstall($deploy, $projectDir);
            $this->setupLaravelEnv($deploy, $projectDir);
        }

        $app = $this->project->nodeApp;

        // Aplikasi belum dibuat → deploy hanya menyiapkan file.
        // User bikin aplikasi manual dari halaman Aplikasi (deploy ≠ bikin aplikasi).
        if (! $app) {
            $this->log($deploy, '> Deploy selesai. File project sudah siap.');
            $this->log($deploy, '> Server Node TIDAK otomatis dibuat/di-start oleh deploy.');
            $this->log($deploy, '> Langkah selanjutnya: buka halaman Hosting → Aplikasi → "Buat Aplikasi Baru"');
            $this->log($deploy, '  untuk build (npm install) & start aplikasi di runtime container Node.');

            return;
        }

        // Aplikasi sudah terdaftar (dibuat dari halaman Aplikasi) → lanjut build + start
        if (! \App\Services\NodeAppService::available()) {
            $this->log($deploy, '> [WARNING] Node runtime tidak tersedia (NODE_RUNTIME_URL belum dikonfigurasi).');
            $this->log($deploy, '> Build & start aplikasi bisa dijalankan dari halaman Aplikasi setelah runtime aktif.');
            $app->update(['status' => 'stopped', 'last_error' => 'Node runtime belum dikonfigurasi saat deploy.']);

            return;
        }

        $this->log($deploy, '> Aplikasi Node terdaftar — build (npm install) & start didelegasikan ke runtime container...');
        \App\Jobs\DeployNodeApp::dispatch($app);
    }

    private function setupLaravel($deploy, string $projectDir): void
    {
        $hotFile = "{$projectDir}/public/hot";
        if (file_exists($hotFile)) {
            @unlink($hotFile);
        }
        $this->log($deploy, '> Menghapus public/hot (jika ada) agar Laravel Vite menggunakan production build.');

        $this->log($deploy, '> Menjalankan composer install...');
        $this->runComposerInstall($deploy, $projectDir);

        $this->log($deploy, '> Menyiapkan file .env...');
        $this->setupLaravelEnv($deploy, $projectDir);

        $envPath = "{$projectDir}/.env";
        if (! file_exists($envPath) && ! file_exists("{$projectDir}/.env.example")) {
            file_put_contents($envPath, "APP_NAME=Laravel\nAPP_ENV=production\nAPP_DEBUG=false\n");
            $this->log($deploy, '> Membuat .env minimal (tidak ada .env.example).');
        }

        if (file_exists($envPath) && is_readable($envPath)) {
            $hasAppKey = preg_match('/^APP_KEY=.+$/m', (string) @file_get_contents($envPath));
            if (! $hasAppKey) {
                $this->log($deploy, '> Men-generate APP_KEY...');
                $this->exec("cd {$projectDir} && php artisan key:generate --force 2>&1 || true", $deploy, false);
            }
            $this->exec("cd {$projectDir} && php artisan storage:link 2>&1 || true", $deploy, false);
        }

        $this->runLaravelPostSetup($deploy, $projectDir);

        $this->log($deploy, '> Laravel setup complete.');
    }

    private function setupLaravelEnv($deploy, string $projectDir): void
    {
        $envPath = "{$projectDir}/.env";
        $envExamplePath = "{$projectDir}/.env.example";

        if (! file_exists($envPath)) {
            if (file_exists($envExamplePath)) {
                $this->log($deploy, '> Creating .env from .env.example...');
                File::copy($envExamplePath, $envPath);
                $this->linuxExec("chmod 660 {$envPath}", $deploy, true);
            }
        }

        $this->linuxExec("chown www-data:www-data {$envPath} && chmod 660 {$envPath} 2>/dev/null || true", $deploy);
    }

    private function runLaravelPostSetup($deploy, string $projectDir): void
    {
        // Menghapus file public/hot peninggalan npm run dev di lokal agar Laravel membaca file build production
        $hotFile = "{$projectDir}/public/hot";
        if (file_exists($hotFile)) {
            @unlink($hotFile);
        }
        $this->log($deploy, '> Menghapus public/hot (jika ada) agar Laravel menggunakan production build.');

        $this->linuxExec("chmod -R 777 {$projectDir}/storage {$projectDir}/bootstrap/cache 2>/dev/null || true", $deploy);
        $this->linuxExec("chown -R www-data:www-data {$projectDir}/storage {$projectDir}/bootstrap/cache 2>/dev/null || true", $deploy);
    }

    private function runComposerInstall($deploy, string $projectDir): void
    {
        $composer = null;
        foreach (['/usr/local/bin/composer', '/usr/bin/composer'] as $path) {
            if (file_exists($path)) {
                $composer = $path;
                break;
            }
        }
        if (! $composer) {
            $composer = trim(shell_exec('which composer 2>/dev/null') ?? '');
        }
        if (! $composer) {
            $this->log($deploy, '> [WARNING] composer not found, skipping install.');

            return;
        }

        $this->log($deploy, "> Using composer: {$composer}");
        $this->exec(
            "cd {$projectDir} && {$composer} install --no-dev --optimize-autoloader --no-interaction --ignore-platform-reqs 2>&1 || true",
            $deploy,
            false
        );
    }

    private function createCloudflareDNS($deploy): bool
    {
        $domainName = $this->project->ryaze_domain;
        $apiToken = config('services.cloudflare.api_token');
        $tunnelUrl = preg_replace('#^https?://#', '', rtrim(
            config('services.cloudflare.tunnel_url'),
            '/'
        ));

        if (! $apiToken || ! $tunnelUrl) {
            $this->log($deploy, '> [WARNING] Cloudflare credentials incomplete, skipping DNS setup.');

            return true;
        }

        // Ambil Zone ID secara dinamis
        $zoneName = explode('.', $domainName, 2)[1] ?? $domainName;
        $zoneId = config('services.cloudflare.zone_id');
        $zoneReq = Http::withToken($apiToken)->timeout(15)->get('https://api.cloudflare.com/client/v4/zones', ['name' => $zoneName]);
        if ($zoneReq->successful() && ! empty($zoneReq->json('result'))) {
            $zoneId = $zoneReq->json('result.0.id');
        }

        if (! $zoneId) {
            $this->log($deploy, '> [WARNING] Cloudflare Zone ID not found for '.$zoneName);

            return false;
        }

        $existing = Http::withToken($apiToken)->timeout(15)
            ->get("https://api.cloudflare.com/client/v4/zones/{$zoneId}/dns_records", [
                'type' => 'CNAME',
                'name' => $domainName,
            ]);

        if ($existing->successful() && count($existing->json('result', [])) > 0) {
            $this->log($deploy, '> DNS record already exists. Skipping.');

            return true;
        }

        $response = Http::withToken($apiToken)->timeout(15)
            ->post("https://api.cloudflare.com/client/v4/zones/{$zoneId}/dns_records", [
                'type' => 'CNAME',
                'name' => $domainName,
                'content' => $tunnelUrl,
                'ttl' => 1,
                'proxied' => true,
            ]);

        if ($response->successful()) {
            $this->log($deploy, '> DNS record created successfully!');

            return true;
        }

        $errorMessage = $response->json('errors.0.message', 'Unknown Cloudflare API Error');
        $this->log($deploy, "> [ERROR] Cloudflare DNS: {$errorMessage}");

        return false;
    }

    /**
     * Daftarkan ingress rule pada Cloudflare Tunnel (remotely-managed).
     *
     * Tanpa rule ini request hanya sampai di tunnel lalu ditolak karena
     * tidak ada routing ke nginx -> 502 Bad Gateway.
     *
     * Sengaja TIDAK melempar exception: bila token Zero Trust belum
     * dikonfigurasi, andalkan wildcard ingress rule yang sudah ada di
     * dashboard. Deploy tetap dianggap sukses.
     */
    private function registerTunnelRoute($deploy): void
    {
        $hostname = $this->project->ryaze_domain;

        try {
            $tunnel = app(CloudflareTunnelService::class);

            if (! $tunnel->isConfigured()) {
                $this->log($deploy, '> [INFO] Cloudflare Tunnel belum dikonfigurasi (CLOUDFLARE_ACCOUNT_ID / CLOUDFLARE_TUNNEL_ID / CLOUDFLARE_TUNNEL_API_TOKEN kosong). Melewati registrasi route; pastikan wildcard ingress rule tersedia di dashboard Zero Trust.');

                return;
            }

            $service = config('services.cloudflare_tunnel.service', 'http://localhost:80');

            if ($tunnel->registerRoute($hostname, $service)) {
                $this->log($deploy, "> Tunnel route terdaftar: {$hostname} -> {$service}");
            } else {
                $this->log($deploy, "> [WARNING] Gagal mendaftarkan tunnel route untuk {$hostname}.");
            }
        } catch (\Throwable $e) {
            $this->log($deploy, '> [WARNING] Error saat registrasi tunnel route: '.$e->getMessage());
        }
    }

    private function exec(string $command, $deploy, bool $throwOnError = false): string
    {
        $unsetEnv = 'unset APP_NAME APP_ENV APP_KEY APP_DEBUG APP_URL LOG_CHANNEL DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD BROADCAST_DRIVER CACHE_DRIVER QUEUE_CONNECTION SESSION_DRIVER SESSION_LIFETIME REDIS_HOST REDIS_PASSWORD REDIS_PORT; ';

        $fullCommand = $unsetEnv."({$command}) 2>&1; echo \"__EXIT_CODE__:$?\"";

        $raw = shell_exec($fullCommand) ?? '';

        $exitCode = 0;
        $output = $raw;

        if (preg_match('/\n?__EXIT_CODE__:(\d+)\s*$/', $raw, $matches)) {
            $exitCode = (int) $matches[1];
            $output = trim(substr($raw, 0, strrpos($raw, "\n__EXIT_CODE__:{$exitCode}")));
            if ($output === false) {
                $output = trim(str_replace($matches[0], '', $raw));
            }
        }

        $output = trim($output);

        if ($output !== '') {
            $this->log($deploy, $output);
        }

        if ($throwOnError && $exitCode !== 0) {
            $lines = array_filter(array_map('trim', explode("\n", $output)));
            $summary = implode(' | ', array_slice(array_values($lines), -3));
            throw new \RuntimeException("Command exited with code {$exitCode}: {$summary}");
        }

        return $output;
    }

    /**
     * Cek apakah OS saat ini adalah Linux.
     */
    private function isLinux(): bool
    {
        return strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN';
    }

    /**
     * Jalankan command hanya jika di Linux. Di Windows, skip dan log saja.
     * Gunakan untuk perintah seperti chown, chmod, kill, dll.
     */
    private function linuxExec(string $command, $deploy, bool $throwOnError = false): string
    {
        if (! $this->isLinux()) {
            $this->log($deploy, "> [SKIP-WIN] {$command}");

            return '';
        }

        return $this->exec($command, $deploy, $throwOnError);
    }

    /**
     * Buat direktori secara cross-platform.
     */
    private function crossPlatformMkdir(string $path, $deploy): void
    {
        if (! is_dir($path)) {
            if (! mkdir($path, 0755, true) && ! is_dir($path)) {
                throw new \RuntimeException("Gagal membuat direktori: {$path}");
            }
            $this->log($deploy, "> Directory created: {$path}");
        }
    }

    /**
     * Hapus direktori secara cross-platform.
     */
    private function crossPlatformRmDir(string $path, $deploy): void
    {
        if (is_dir($path)) {
            File::deleteDirectory($path);
            $this->log($deploy, "> Directory removed: {$path}");
        }
    }

    /**
     * Tulis satu baris ke build log.
     *
     * Semua teks必经 lewat sini — termasuk output mentah dari git/npm/artisan —
     * jadi ini titik yang benar untuk menyembunyikan path server asli dari user.
     */
    private function log($deploy, string $text): void
    {
        if (! $deploy) {
            return;
        }
        $deploy->refresh();
        $deploy->update([
            'build_logs' => $deploy->build_logs."\n".$this->sanitizePaths($text),
        ]);
    }

    /**
     * Ganti path absolut server dengan bentuk yang aman ditampilkan ke user.
     *
     * Contoh: /www/sites/hosting_clients/toko  ->  /sites/toko
     */
    private function sanitizePaths(string $text): string
    {
        $base = rtrim(str_replace('\\', '/', hosting_clients_dir()), '/');

        if ($base === '' || $base === '/') {
            return $text;
        }

        $text = str_replace('\\', '/', $text);

        return str_replace($base, '/sites', $text);
    }

    private function markAsFailed($deploy): void
    {
        $deploy->update(['status' => 'failed']);
        $this->project->update(['status' => 'error']);
    }

    private function scaffoldTemplate(string $key, string $dir, $deploy): void
    {
        $projectName = $this->project->project_name;
        $domain = $this->project->ryaze_domain;
        $scaffolder = app(\App\Services\DeployScaffolder::class);

        match ($key) {
            'html_landing' => $scaffolder->scaffoldHtml($dir, $projectName, $domain),
            'php_basic' => $scaffolder->scaffoldPhp($dir, $projectName),
            'laravel_starter' => $this->scaffoldLaravel($dir, $projectName, $deploy),
            'laravel_starter_10' => $this->scaffoldLaravel($dir, $projectName, $deploy, '10'),
            'laravel_starter_11' => $this->scaffoldLaravel($dir, $projectName, $deploy, '11'),
            'laravel_starter_12' => $this->scaffoldLaravel($dir, $projectName, $deploy, '12'),
            'laravel_starter_13' => $this->scaffoldLaravel($dir, $projectName, $deploy, '13'),
            'react_starter' => $scaffolder->scaffoldReact($dir, $projectName),
            'nextjs_starter' => $scaffolder->scaffoldNextjs($dir, $projectName),
            'vue_starter' => $scaffolder->scaffoldVue($dir, $projectName),
            'nuxt_starter' => $scaffolder->scaffoldNuxt($dir, $projectName),
            'svelte_starter' => $scaffolder->scaffoldSvelte($dir, $projectName),
            'node_express' => $scaffolder->scaffoldNode($dir, $projectName),
            'ghost_cms' => $scaffolder->scaffoldGhost($dir, $projectName, $deploy),
            'wordpress' => $scaffolder->scaffoldWordpress($dir, $projectName, $deploy),
            'tailwind_starter' => $scaffolder->scaffoldTailwind($dir, $projectName),
            'tailwind_portfolio' => $scaffolder->scaffoldTailwindPortfolio($dir, $projectName),
            'tailwind_landing' => $scaffolder->scaffoldTailwindLanding($dir, $projectName),
            'tailwind_blog' => $scaffolder->scaffoldTailwindBlog($dir, $projectName),
            'tailwind_ecommerce' => $scaffolder->scaffoldTailwindEcommerce($dir, $projectName),
            'tailwind_admin' => $scaffolder->scaffoldTailwindAdmin($dir, $projectName),
            'tailwind_linkinbio' => $scaffolder->scaffoldTailwindLinkinbio($dir, $projectName),
            default => throw new \RuntimeException("Unknown template key: {$key}"),
        };
    }

    // ──────────────────────────────────────────────────────────

    private function extractUploadZip($deploy, string $projectDir): void
    {
        $zipRel = ltrim(str_replace('upload:', '', (string) $this->project->repo_source), '/');

        // Keamanan: jangan izinkan path keluar dari storage app
        if ($zipRel === '' || str_contains($zipRel, '..')) {
            throw new \RuntimeException('Lokasi file ZIP tidak valid.');
        }

        $zipPath = storage_path('app/'.$zipRel);
        if (! file_exists($zipPath)) {
            throw new \RuntimeException("File ZIP tidak ditemukan di server: {$zipRel}. Silakan deploy ulang dari halaman Deploy.");
        }

        if (is_dir($projectDir)) {
            File::deleteDirectory($projectDir);
        }
        File::makeDirectory($projectDir, 0755, true);

        $zip = new \ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('Gagal membuka file ZIP. Pastikan file valid dan tidak corrupt.');
        }

        $maxFiles = 10000;
        $maxBytes = 500 * 1024 * 1024; // 500 MB total ukuran file (tidak terkompresi, anti zip-bomb)
        $totalBytes = 0;

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if ($i >= $maxFiles) {
                    throw new \RuntimeException("Terlalu banyak file di dalam ZIP (maks {$maxFiles}).");
                }

                $rawName = $zip->getNameIndex($i);
                if ($rawName === false || $rawName === '') {
                    continue;
                }

                // Normalisasi separator & validasi entry (anti path traversal)
                $clean = str_replace('\\', '/', $rawName);
                if (str_starts_with($clean, '/') || preg_match('#^[A-Za-z]:#', $clean)) {
                    throw new \RuntimeException("Entry ZIP tidak valid (absolute path): {$rawName}");
                }

                $segments = [];
                foreach (explode('/', $clean) as $seg) {
                    if ($seg === '..') {
                        throw new \RuntimeException("Path traversal terdeteksi di entry ZIP: {$rawName}");
                    }
                    if ($seg === '' || $seg === '.') {
                        continue;
                    }
                    $segments[] = $seg;
                }
                if (empty($segments)) {
                    continue;
                }

                $target = $projectDir.'/'.implode('/', $segments);

                // Folder
                if (substr($clean, -1) === '/') {
                    @mkdir($target, 0755, true);

                    continue;
                }

                // Batas ukuran terkompresi total
                $stat = $zip->statIndex($i);
                $totalBytes += (int) ($stat['size'] ?? 0);
                if ($totalBytes > $maxBytes) {
                    throw new \RuntimeException('Total ukuran isi ZIP melebihi batas 500 MB.');
                }

                $content = $zip->getFromIndex($i);
                if ($content === false) {
                    throw new \RuntimeException("Gagal membaca entry ZIP: {$rawName}");
                }

                @mkdir(dirname($target), 0755, true);
                file_put_contents($target, $content);
            }
        } finally {
            $zip->close();
        }

        file_put_contents("{$projectDir}/.ryaze-upload", json_encode([
            'zip' => $zipRel,
            'extracted' => now()->toISOString(),
            'project_id' => $this->project->id,
        ]));
    }

    private function scaffoldLaravel(string $dir, string $name, $deploy, string $version = '11'): void
    {
        $this->log($deploy, "🚀 Memasang Laravel v{$version} resmi...");

        // Cari composer path
        $composer = null;
        foreach (['/usr/local/bin/composer', '/usr/bin/composer'] as $path) {
            if (file_exists($path)) {
                $composer = $path;
                break;
            }
        }
        if (! $composer) {
            $composer = trim(shell_exec('which composer 2>/dev/null') ?? '');
        }
        if (! $composer) {
            throw new \RuntimeException('composer binary tidak ditemukan di server.');
        }

        $parentDir = dirname($dir);
        $baseName = basename($dir);
        $tmpDir = "{$parentDir}/.tmp_{$baseName}";

        // Hapus direktori project dan temp jika ada
        if (is_dir($dir)) {
            File::deleteDirectory($dir);
        }
        if (is_dir($tmpDir)) {
            File::deleteDirectory($tmpDir);
        }
        if (! is_dir($parentDir)) {
            File::makeDirectory($parentDir, 0755, true);
        }

        // Tentukan versi Laravel
        $versionConstraint = match ($version) {
            '10' => '10.*',
            '11' => '11.*',
            '12' => '12.*',
            '13' => '13.*',
            default => '11.*',
        };

        $this->log($deploy, "> Mengunduh Laravel v{$version} via composer...");
        $this->exec(
            "cd {$parentDir} && {$composer} create-project laravel/laravel .tmp_{$baseName} \"{$versionConstraint}\" --no-interaction --prefer-dist --no-progress 2>&1",
            $deploy,
            true
        );

        // Pindahkan dari temp ke direktori project
        $this->log($deploy, '> Memindahkan file ke direktori project...');
        $this->exec("mv {$tmpDir} {$dir}", $deploy);

        // Set permissions yang benar
        $this->log($deploy, '> Mengatur permissions...');
        $this->linuxExec("cd {$dir} && chmod -R 775 storage bootstrap/cache 2>/dev/null || true", $deploy);
        $this->linuxExec("cd {$dir} && chmod -R 777 storage bootstrap/cache 2>/dev/null || true", $deploy);

        // Generate APP_KEY
        $this->log($deploy, '> Generate APP_KEY...');
        $this->exec("cd {$dir} && php artisan key:generate --no-interaction 2>&1 || true", $deploy, false);

        // Tambahkan .htaccess di root untuk redirect ke public
        file_put_contents("{$dir}/.htaccess", <<<'PHP'
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/public/
    RewriteRule ^(.*)$ public/$1 [L]
</IfModule>
PHP
        );

        $this->log($deploy, "✅ Laravel v{$version} resmi berhasil dipasang!");
    }

}
