<?php

namespace App\Http\Controllers\Hosting\User;

use App\Http\Controllers\Controller;
use App\Jobs\AutoDeployProject;
use App\Jobs\CopyFileOrDirectory;
use App\Models\AffiliateCommission;
use App\Models\HostingBilling;
use App\Models\HostingEmail;
use App\Models\HostingPayment;
use App\Models\HostingProject;
use App\Models\InfoUpdate;
use App\Models\Setting;
use App\Models\User;
use App\Models\Voucher;
use App\Models\WalletTransaction;
use App\Notifications\SystemNotification;
use App\Services\IdeChatService;
use App\Services\NodeServerService;
use App\Services\ServerMonitorService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Vinkla\Hashids\Facades\Hashids;

class DashboardController extends Controller
{
    /**
     * File sistem yang tidak boleh dimodifikasi/dihapus oleh user.
     */
    private array $protectedFiles = ['.suspended', '.htaccess', '.user.ini', '.maintenance', '.rate_limit'];

    /**
     * Ekstensi file yang diblokir dari upload (mencegah web shell).
     */
    private array $blockedExtensions = [
        'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'phar',
        'cgi', 'pl', 'py', 'pyc', 'sh', 'bash', 'bat', 'cmd', 'com', 'exe',
        'asp', 'aspx', 'jsp', 'jspx', 'war', 'ear',
    ];

    /**
     * Command prefix yang diizinkan di web terminal.
     */
    private array $allowedCommands = [
        'ls', 'cat', 'head', 'tail', 'wc', 'grep', 'find', 'echo', 'pwd', 'whoami', 'date',
        'php', 'composer', 'npm', 'npx', 'node',
        'mkdir', 'touch', 'cp', 'mv', 'rm', 'git', 'curl', 'apk', 'source', 'chmod', 'clear', 'chown',
        'tar', 'unzip', 'zip', 'ping',
    ];

    // Menampilkan halaman dashboard hosting klien
    public function index()
    {
        // 1. Ambil SEMUA project untuk menghitung statistik yang akurat
        $allProjects = HostingProject::where('user_id', Auth::id())
            ->orWhereHas('teamMembers', function ($query) {
                $query->where('user_id', Auth::id());
            })
            ->latest()->get();

        // 2. Menghitung statistik berdasarkan KESELURUHAN data user (hanya project sendiri)
        $ownProjects = $allProjects->where('user_id', Auth::id());
        $stats = [
            'active' => $ownProjects->where('status', 'active')->count(),
            'unpaid' => $ownProjects->where('status', 'unpaid')->count(),
            'tickets' => 0,
        ];

        // 3. Potong (Limit) hanya ambil 5 teratas untuk ditampilkan di tabel
        $projects = $allProjects->take(5);

        // 4. Data langganan
        $activeBilling = Auth::user()->hostingBillings()
            ->where('status', 'active')
            ->latest('next_due_date')
            ->first();

        // Superadmin & admin_hosting tidak perlu显示 alert expired
        $expiredBilling = null;
        if (! in_array(Auth::user()->role, ['superadmin', 'admin_hosting'])) {
            $expiredBilling = Auth::user()->hostingBillings()
                ->where('status', 'past_due')
                ->latest('next_due_date')
                ->first();
        }

        // 5. Info update yang tampil ke user: aktif DAN sudah masuk
        //    jadwal tayang. Diprioritaskan yang berprioritas tinggi
        //    lalu yang terbaru.
        $infoUpdates = InfoUpdate::published()
            ->orderByDesc('priority')
            ->orderByDesc('published_at')
            ->limit(5)
            ->get();

        return view('pages.hosting.user.index', compact(
            'projects',
            'stats',
            'activeBilling',
            'expiredBilling',
            'infoUpdates',
        ));
    }

    // Menampilkan form deploy baru
    public function create()
    {
        return view('pages.hosting.user.create');
    }

    // Menampilkan daftar project
    public function projects()
    {
        $projects = HostingProject::where('user_id', Auth::id())
            ->orWhereHas('teamMembers', function ($query) {
                $query->where('user_id', Auth::id());
            })
            ->latest()->get();

        return view('pages.hosting.user.project', compact('projects'));
    }

    // Menampilkan halaman dokumentasi
    public function docs()
    {
        return view('pages.hosting.user.docs');
    }

    // Memproses data dan memulai Deploy Otomatis
    public function store(Request $request)
    {
        $sourceType = $request->input('source_type', 'repo');
        Log::info('Store method called', [
            'source_type' => $sourceType,
            'all_input' => $request->all(),
        ]);

        $availableFrameworks = Setting::val('available_frameworks', 'html,php,laravel,react,nextjs,node,vue');
        $allowedFrameworks = implode(',', array_map('trim', explode(',', $availableFrameworks)));

        // Framework 'node' punya alur terpisah (halaman Aplikasi Node)
        if ($request->input('framework') === 'node') {
            return redirect()->route('user_hosting.apps.index')
                ->with('error', 'Aplikasi Node.js dibuat lewat halaman Aplikasi Node, bukan Deploy Aplikasi.');

        }

        $request->validate(['framework' => 'required|in:'.$allowedFrameworks]);
        $framework = $request->input('framework');

        $result = $this->createProjectRecord($request, $framework);

        if ($error = $result['error']) {
            return redirect()->back()->withInput()->with('error', $error);
        }

        $project = $result['project'];

        Log::info('Project created (Building)', [
            'id' => $project->id,
            'source_type' => $project->source_type,
            'repo_source' => $project->repo_source,
        ]);

        return redirect()->route('user_hosting.show', $project->hashid)->with('success', 'Project berhasil dibuat dan sedang dalam proses deployment!');
    }

    /**
     * Core pembuatan project + dispatch deploy (dipakai store() dan
     * NodeAppController@storeProject). Framework dikontrol pemanggil.
     *
     * @return array{project: ?HostingProject, error: ?string}
     */
    public function createProjectRecord(Request $request, string $framework, bool $dispatchDeploy = true): array
    {
        $sourceType = $request->input('source_type', 'repo');
        $user = Auth::user();

        if (! $user->hasActiveHostingSubscription()) {
            return ['project' => null, 'error' => 'Anda harus berlangganan hosting terlebih dahulu untuk mendeploy aplikasi.'];
        }

        // Cek awal untuk gagal cepat. Kuota dicek ulang di dalam transaksi
        // dengan row lock agar dua request bersamaan tidak bisa sama-sama lolos.
        if (! $user->canCreateMoreProjects()) {
            return ['project' => null, 'error' => 'Batas maksimal pembuatan project untuk paket langganan Anda telah tercapai. Silakan upgrade paket.'];
        }

        $subdomain = trim(strtolower(preg_replace('/[^A-Za-z0-9-]+/', '-', trim($request->project_name))), '-');
        $domainExtension = $request->input('domain_extension', '.ryaze.my.id');

        if ($sourceType === 'upload') {
            // ── Mode Upload ZIP ────────────────────────────────────────────
            $request->validate([
                'project_zip' => 'required|file|mimes:zip|max:51200',
                'project_name' => 'required|string|max:50|unique:hosting_projects,project_name',
                'domain_extension' => 'required|in:.ryaze.my.id,.ryz.my.id,.safetalkai.my.id,.ryze.cloud',
            ]);

            if (! $request->hasFile('project_zip')) {
                return ['project' => null, 'error' => 'File ZIP belum diunggah.'];
            }

            // Simpan ZIP ke storage privat; path direkam di repo_source dengan prefix 'upload:'
            $zipName = $subdomain.'-'.time().'.zip';
            $zipPath = $request->file('project_zip')->storeAs('zip_uploads', $zipName, 'local');
            $repoSource = 'upload:'.$zipPath;
            $branch = 'main';
        } else {
            // ── Mode Repository Git ────────────────────────────────────────
            $request->validate([
                'repo_source' => 'required|url',
                'project_name' => 'required|string|max:50|unique:hosting_projects,project_name',
                'domain_extension' => 'required|in:.ryaze.my.id,.ryz.my.id,.safetalkai.my.id,.ryze.cloud',
                'branch' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9][A-Za-z0-9_\/\-.]*$/'],
            ]);

            $repoSource = $request->input('repo_source');
            $branch = $request->input('branch');
        }

        // --- Mencegah Subdomain Collision (dalam transaksi anti race-condition) ---
        $ryazeDomain = $subdomain.$domainExtension;

        $quotaExceeded = false;

        $project = DB::transaction(function () use (&$quotaExceeded, $ryazeDomain, $user, $request, $framework, $repoSource, $branch, $sourceType) {
            // Kunci baris user supaya hitung kuota + insert bersifat atomik.
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->first();
            if (! $lockedUser || ! $lockedUser->canCreateMoreProjects()) {
                $quotaExceeded = true;

                return null;
            }

            $domainExists = HostingProject::where('ryaze_domain', $ryazeDomain)->exists();
            if ($domainExists) {
                return null;
            }

            $activePlan = $user->getActivePlan();
            $planLimit = User::getPlanLimits($activePlan)['storage_mb'] ?? 256;

            return HostingProject::create([
                'user_id' => $user->id,
                'project_name' => $request->project_name,
                'framework' => $framework,
                'repo_source' => $repoSource,
                'branch' => $branch,
                'source_type' => $sourceType,
                'ryaze_domain' => $ryazeDomain,
                'status' => 'building',
                'storage_limit_mb' => $planLimit,
            ]);
        });

        if ($quotaExceeded) {
            return ['project' => null, 'error' => 'Batas maksimal pembuatan project untuk paket langganan Anda telah tercapai. Silakan upgrade paket.'];
        }

        if ($project === null) {
            return ['project' => null, 'error' => "Subdomain '{$ryazeDomain}' sudah terpakai oleh project lain (kemungkinan karena nama yang mirip). Silakan gunakan nama project yang lebih spesifik."];
        }

        Log::info('Project created (Building)', [
            'id' => $project->id,
            'source_type' => $project->source_type,
            'repo_source' => $project->repo_source,
        ]);

        $isUpload = $sourceType === 'upload';
        $project->deployments()->create([
            'status' => 'queued',
            'build_logs' => $isUpload
                ? "> Memulai deploy dari ZIP upload...\n> Mengekstrak file ZIP..."
                : "> Memulai proses Deploy awal...\n> Mengambil repository...",
        ]);

        if ($dispatchDeploy) {
            AutoDeployProject::dispatch($project);
        }

        $user->notify(new SystemNotification('Project Hosting Anda berhasil dibuat dan proses deployment telah dimulai.', 'info'));

        return ['project' => $project, 'error' => null];
    }

    public function show($hashed_id)
    {
        $project = $this->getValidProject($hashed_id, true);

        $subdomain = explode('.', $project->ryaze_domain)[0];
        $projectDir = hosting_clients_dir()."/{$subdomain}";

        // Membaca file .env
        $envPath = $projectDir.'/.env';
        $envContent = '';
        if (file_exists($envPath) && is_readable($envPath)) {
            $envContent = @file_get_contents($envPath) ?: '';
        }

        // Membaca konfigurasi WAF Blocked IPs
        $wafPath = $projectDir.'/.waf_blocks';
        $wafContent = '';
        if (file_exists($wafPath) && is_readable($wafPath)) {
            $wafContent = @file_get_contents($wafPath) ?: '';
        }

        // Monitoring (Disk & Visitors)
        $diskUsage = '0 MB';
        $visitorsCount = 0;

        if (is_dir($projectDir) && strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN') {
            // Disk
            $duCommand = sprintf("du -sh %s | awk '{print $1}'", escapeshellarg($projectDir));
            exec($duCommand, $duOutput, $duReturnVar);
            if ($duReturnVar === 0 && isset($duOutput[0])) {
                $diskUsage = $duOutput[0];
            }

            // Visitors (Unique IPs in access log)
            $logPaths = [
                "/www/sites/{$project->ryaze_domain}/log/access.log", // Dedicated 1Panel site
                hosting_clients_dir().'/log/access.log', // Hosting clients shared log
                '/www/sites/ryaze.my.id/log/access.log', // Wildcard site
                '/www/sites/ryz.my.id/log/access.log',
                '/www/sites/safetalkai.my.id/log/access.log',
            ];

            $validLogPath = null;
            foreach ($logPaths as $path) {
                if (file_exists($path)) {
                    $validLogPath = $path;
                    break;
                }
            }

            if ($validLogPath) {
                // Trafik masuk lewat Cloudflare tunnel, jadi $remote_addr di
                // access.log SELALU 127.0.0.1. IP asli ada di field terakhir
                // ($http_x_forwarded_for pada log_format "main"), sehingga
                // menghitung kolom pertama selalu menghasilkan 1.
                //
                // Parsing dilakukan di PHP, bukan lewat awk di shell: `exec()`
                // memakai /bin/sh yang memecah `;` di dalam program awk.
                $isSharedLog = str_contains($validLogPath, 'ryaze.my.id/log')
                    || str_contains($validLogPath, 'ryz.my.id/log')
                    || str_contains($validLogPath, 'safetalkai.my.id/log')
                    || str_contains($validLogPath, 'hosting_clients/log');

                // Batasi baris agar file log yg besar tidak membebani memory.
                $grepCommand = $isSharedLog
                    ? sprintf('grep -a -F %s %s | tail -n 20000', escapeshellarg($project->ryaze_domain), escapeshellarg($validLogPath))
                    : sprintf('tail -n 20000 %s', escapeshellarg($validLogPath));

                $logLines = [];
                $grepReturnVar = 0;
                @exec($grepCommand, $logLines, $grepReturnVar);

                $uniqueIps = [];
                foreach ($logLines as $line) {
                    // Field terakhir yang diapit tanda kutip adalah XFF.
                    $xff = preg_match('/"([^"]*)"\s*$/', $line, $matches) ? trim($matches[1]) : '';

                    if ($xff !== '') {
                        // Entry pertama XFF = client asli (sebelum proxy).
                        $ip = trim(explode(',', $xff)[0]);
                    } else {
                        $ip = trim(explode(' ', $line)[0]);
                    }

                    if ($ip !== '') {
                        $uniqueIps[$ip] = true;
                    }
                }

                $visitorsCount = count($uniqueIps);
            }
        }

        $projectEmails = HostingEmail::where('user_id', Auth::id())
            ->where(function ($query) use ($project) {
                $query->where('domain', $project->ryaze_domain);
                if ($project->custom_domain) {
                    $query->orWhere('domain', $project->custom_domain);
                }
            })->get();

        return view('pages.hosting.user.show', compact('project', 'envContent', 'wafContent', 'diskUsage', 'visitorsCount', 'projectEmails'));
    }

    public function createStaging($hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project)) {
            return $deny;
        }

        $subdomain = explode('.', $project->ryaze_domain)[0];
        $domainExtension = substr($project->ryaze_domain, strlen($subdomain));
        $stagingSubdomain = 'staging-'.$subdomain;
        $stagingDomain = $stagingSubdomain.$domainExtension;

        $user = Auth::user();

        // Staging juga membuat HostingProject, jadi wajib mematuhi kuota paket.
        // Cek kuota + uniqueness domain dilakukan dalam transaksi berkunci agar
        // dua request bersamaan tidak bisa membuat dua staging sekaligus.
        $result = DB::transaction(function () use ($user, $project, $stagingSubdomain, $stagingDomain) {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->first();
            if (! $lockedUser || ! $lockedUser->canCreateMoreProjects()) {
                return ['error' => 'Batas maksimal project untuk paket langganan Anda telah tercapai. Hapus project atau upgrade paket untuk membuat staging.'];
            }

            if (HostingProject::where('ryaze_domain', $stagingDomain)->exists()) {
                return ['error' => 'Staging environment sudah ada ('.$stagingSubdomain.').'];
            }

            return ['project' => HostingProject::create([
                'user_id' => $user->id,
                'project_name' => substr($project->project_name, 0, 35).' (Staging)',
                'framework' => $project->framework,
                'repo_source' => $project->repo_source,
                'branch' => $project->branch,
                'source_type' => $project->source_type,
                'ryaze_domain' => $stagingDomain,
                'status' => 'active',
                'storage_limit_mb' => $user->hosting_storage_limit_mb ?? User::getPlanLimits('free')['storage_mb'],
            ])];
        });

        if (isset($result['error'])) {
            return back()->with('error', $result['error']);
        }

        $stagingProject = $result['project'];

        $liveDir = hosting_clients_dir()."/{$subdomain}";
        $stagingDir = hosting_clients_dir()."/{$stagingSubdomain}";

        if (is_dir($liveDir)) {
            try {
                File::copyDirectory($liveDir, $stagingDir);
                if (strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN') {
                    exec(sprintf('chown -R www-data:www-data %s', escapeshellarg($stagingDir)));
                }
            } catch (\Throwable $e) {
                \Log::error('Failed to copy staging files: '.$e->getMessage());
            }
        }

        $user->notify(new SystemNotification('Staging Environment berhasil dibuat untuk project '.$project->project_name, 'success'));

        return redirect()->route('user_hosting.show', $stagingProject->hashid)->with('success', 'Staging environment berhasil dibuat!');
    }

    public function ideChat(Request $request, $hashid, IdeChatService $chatService)
    {
        $project = $this->getValidProject($hashid);

        $result = $chatService->processChat(
            $project,
            $request->input('message', ''),
            $request->input('context'),
            $request->input('chat_id')
        );

        if (isset($result['error'])) {
            return response()->json(['error' => $result['error']], $result['status'] ?? 500);
        }

        return response()->json($result);
    }

    public function ideChats(Request $request, $hashid, IdeChatService $chatService)
    {
        $project = $this->getValidProject($hashid);
        $chats = $chatService->getChats($project);

        return response()->json(['chats' => $chats]);
    }

    public function createIdeChat(Request $request, $hashid, IdeChatService $chatService)
    {
        $project = $this->getValidProject($hashid);
        $chat = $chatService->createChat($project);

        return response()->json(['chat_id' => $chat->hashid]);
    }

    public function ideChatMessages(Request $request, $hashid, $chatId, IdeChatService $chatService)
    {
        $project = $this->getValidProject($hashid);
        $messages = $chatService->getChatMessages($project, $chatId);

        return response()->json(['messages' => $messages]);
    }

    public function deleteIdeChat(Request $request, $hashid, $chatId, IdeChatService $chatService)
    {
        $project = $this->getValidProject($hashid);
        $chatService->deleteChat($project, $chatId);

        return response()->json(['ok' => true]);
    }

    public function ideLogTail(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        $subdomain = explode('.', $project->ryaze_domain)[0];
        $logPath = hosting_clients_dir()."/{$subdomain}/storage/logs/laravel.log";

        if (! is_file($logPath)) {
            return response()->json(['content' => '(belum ada file log: storage/logs/laravel.log)']);
        }

        $size = filesize($logPath);
        $fp = fopen($logPath, 'r');
        fseek($fp, max(0, $size - 200000));
        $content = (string) stream_get_contents($fp);
        fclose($fp);

        $lines = array_slice(explode("\n", $content), -250);

        return response()->json(['content' => implode("\n", $lines)]);
    }

    public function ideLintPhp(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        $subdomain = explode('.', $project->ryaze_domain)[0];
        $root = hosting_clients_dir()."/{$subdomain}";

        // Pastikan PHP CLI tersedia
        exec('command -v php 2>/dev/null', $whichOut, $whichCode);
        if ($whichCode !== 0 || empty($whichOut)) {
            return response()->json(['error' => 'PHP CLI tidak tersedia di server.'], 500);
        }

        $files = [];
        foreach (['app', 'routes', 'config', 'database'] as $dir) {
            $base = $root.'/'.$dir;
            if (! is_dir($base)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->getExtension() === 'php') {
                    $files[] = $f->getPathname();
                    if (count($files) >= 80) {
                        break 2;
                    }
                }
            }
        }

        $results = [];
        foreach ($files as $file) {
            $out = null;
            $code = 0;
            exec('php -l '.escapeshellarg($file).' 2>&1', $out, $code);
            if ($code !== 0) {
                $results[] = [
                    'file' => str_replace($root.'/', '', $file),
                    'error' => trim(implode("\n", $out)),
                ];
            }
        }

        return response()->json(['results' => $results]);
    }

    /**
     * Mengeksekusi operasi file yang diminta AI (agentic coding).
     * Memakai path jail + proteksi file yang sama seperti saveFile.
     */
    private function executeAiFileOps(string $reply, HostingProject $project, string $projectDir): array
    {
        $results = [];
        if (preg_match('/<<FILE_OPS>>(.*?)<<END_FILE_OPS>>/s', $reply, $m)) {
            $ops = json_decode(trim($m[1]), true);
            if (! is_array($ops)) {
                return [['action' => 'parse', 'path' => '', 'status' => 'error', 'message' => 'Format FILE_OPS tidak valid (JSON rusak).']];
            }

            $projectRootDir = rtrim($projectDir, '/\\');
            $ops = array_slice($ops, 0, 15);

            foreach ($ops as $op) {
                $action = $op['action'] ?? '';
                $relPath = trim((string) ($op['path'] ?? ''), '/');
                $relPath = str_replace('\\', '/', $relPath);

                if (! in_array($action, ['write', 'mkdir', 'append', 'rename', 'delete'], true) || $relPath === '' || str_contains($relPath, '..')) {
                    $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Operasi ditolak: path atau aksi tidak valid.'];

                    continue;
                }

                $target = $projectRootDir.'/'.$relPath;
                if (strpos($target, $projectRootDir.'/') !== 0) {
                    $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Operasi ditolak: di luar direktori project.'];

                    continue;
                }

                try {
                    // ── mkdir ──
                    if ($action === 'mkdir') {
                        if (is_dir($target)) {
                            $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'info', 'message' => 'Folder sudah ada.'];

                            continue;
                        }
                        if (! @mkdir($target, 0770, true)) {
                            $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Gagal membuat folder (cek permission Linux).'];

                            continue;
                        }
                        @chmod($target, 0770);
                        $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'success', 'message' => 'Folder dibuat.'];

                        continue;
                    }

                    // ── rename ──
                    if ($action === 'rename') {
                        $newRel = trim((string) ($op['new_path'] ?? ''), '/');
                        $newRel = str_replace('\\', '/', $newRel);
                        if ($newRel === '' || str_contains($newRel, '..')) {
                            $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'new_path tidak valid.'];

                            continue;
                        }
                        $newTarget = $projectRootDir.'/'.$newRel;
                        if (strpos($newTarget, $projectRootDir.'/') !== 0) {
                            $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Operasi ditolak: di luar direktori project.'];

                            continue;
                        }
                        if (in_array(basename($target), $this->protectedFiles)) {
                            $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'File sistem ini tidak dapat diubah.'];

                            continue;
                        }
                        if (! file_exists($target) && ! is_dir($target)) {
                            $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Target tidak ditemukan.'];

                            continue;
                        }
                        $parent = dirname($newTarget);
                        if (! is_dir($parent) && ! @mkdir($parent, 0770, true)) {
                            $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Gagal membuat folder tujuan.'];

                            continue;
                        }
                        if (! @rename($target, $newTarget)) {
                            $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Gagal rename/memindahkan (cek permission Linux).'];

                            continue;
                        }
                        $results[] = ['action' => $action, 'path' => $newRel, 'status' => 'success', 'message' => "Dipindah dari {$relPath}."];

                        continue;
                    }

                    // ── delete ──
                    if ($action === 'delete') {
                        if (in_array(basename($target), $this->protectedFiles)) {
                            $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'File sistem ini tidak dapat dihapus.'];

                            continue;
                        }
                        if (is_file($target)) {
                            if (@unlink($target)) {
                                $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'success', 'message' => 'File dihapus.'];
                            } else {
                                $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Gagal menghapus file (cek permission Linux).'];
                            }
                        } elseif (is_dir($target)) {
                            $entries = array_merge(glob($target.'/*') ?: [], glob($target.'/.*') ?: []);
                            $entries = array_filter($entries, fn ($p) => ! in_array(basename($p), ['.', '..'], true));
                            if (! empty($entries)) {
                                $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Folder tidak kosong, tidak bisa dihapus.'];
                            } elseif (@rmdir($target)) {
                                $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'success', 'message' => 'Folder kosong dihapus.'];
                            } else {
                                $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Gagal menghapus folder (cek permission Linux).'];
                            }
                        } else {
                            $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'info', 'message' => 'Target tidak ditemukan (sudah terhapus?).'];
                        }

                        continue;
                    }

                    // ── write / append ──
                    if (in_array(basename($target), $this->protectedFiles)) {
                        $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'File sistem ini tidak dapat diubah.'];

                        continue;
                    }

                    $content = (string) ($op['content'] ?? '');
                    if (strlen($content) > 500000) {
                        $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Ukuran file terlalu besar (maks 500KB).'];

                        continue;
                    }

                    $parent = dirname($target);
                    if (! is_dir($parent) && ! @mkdir($parent, 0770, true)) {
                        $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Gagal membuat folder induk (cek permission Linux).'];

                        continue;
                    }

                    if ($action === 'append' && ! file_exists($target)) {
                        $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'File target tidak ditemukan (gunakan write untuk membuat baru).'];

                        continue;
                    }

                    $oldSize = file_exists($target) ? filesize($target) : 0;
                    $newSize = $action === 'append' ? $oldSize + strlen($content) : strlen($content);
                    if ($newSize > $oldSize && ! $this->checkDiskQuota($project, $newSize - $oldSize)) {
                        $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Penyimpanan Penuh! Kuota disk Anda sudah habis.'];

                        continue;
                    }

                    @chmod($parent, 0770);
                    $written = $action === 'append'
                        ? @file_put_contents($target, $content, FILE_APPEND)
                        : @file_put_contents($target, $content);
                    if ($written === false) {
                        $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Gagal menulis file (cek permission Linux).'];

                        continue;
                    }
                    @chmod($target, 0660);
                    $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'success', 'message' => $action === 'append' ? 'Konten ditambahkan.' : 'File berhasil ditulis.'];
                } catch (\Throwable $e) {
                    Log::warning('AI FILE_OPS exception: '.$e->getMessage());
                    $results[] = ['action' => $action, 'path' => $relPath, 'status' => 'error', 'message' => 'Kesalahan sistem saat mengeksekusi operasi.'];
                }
            }
        }

        return $results;
    }

    /**
     * Membangun snapshot struktur file project (terbatas kedalaman & jumlah)
     * agar AI agent tahu path mana yang valid saat bekerja dengan FILE_OPS.
     */
    private function buildProjectTree(string $projectDir, int $maxDepth = 4, int $maxLines = 100): string
    {
        $skipDirs = ['vendor', 'node_modules', '.git', 'storage', 'public/build', '.cache', '.idea', '.vscode', 'bootstrap/cache'];
        $lines = [];
        $count = 0;

        $walk = function (string $dir, int $depth) use (&$walk, &$lines, &$count, $maxDepth, $maxLines, $skipDirs, $projectDir) {
            if ($count >= $maxLines || $depth > $maxDepth) {
                return;
            }
            $entries = @scandir($dir) ?: [];
            $entries = array_diff($entries, ['.', '..']);
            usort($entries, function ($a, $b) use ($dir) {
                $aIsDir = is_dir($dir.'/'.$a);
                $bIsDir = is_dir($dir.'/'.$b);
                if ($aIsDir !== $bIsDir) {
                    return $aIsDir ? -1 : 1;
                }

                return strcasecmp($a, $b);
            });

            foreach ($entries as $entry) {
                if ($count >= $maxLines) {
                    return;
                }
                $full = $dir.'/'.$entry;
                $rel = str_replace($projectDir.'/', '', $full);
                if (is_dir($full)) {
                    if (in_array($rel, $skipDirs, true)) {
                        continue;
                    }
                    $lines[] = $rel.'/';
                    $count++;
                    $walk($full, $depth + 1);
                } else {
                    $lines[] = $rel;
                    $count++;
                }
            }
        };

        $walk($projectDir, 0);

        if ($count >= $maxLines) {
            $lines[] = '... (terpotong)';
        }

        return implode("\n", $lines);
    }

    public function ideSearch(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        $projectRootDir = $this->getProjectRootDir($project);

        $query = $request->input('query', '');
        $matchCase = filter_var($request->input('matchCase', false), FILTER_VALIDATE_BOOLEAN);

        if (empty($query)) {
            return response()->json(['results' => []]);
        }

        if (strlen($query) > 100) {
            $query = substr($query, 0, 100);
        }

        $caseFlag = $matchCase ? '' : '-i';
        $escapedQuery = escapeshellarg($query);
        $escapedDir = escapeshellarg($projectRootDir);

        // 1. Cari nama file & folder yang cocok dengan query
        $nameResults = [];
        $findCmd = "find {$escapedDir} -iname '*{$escapedQuery}*' -not -path '*/node_modules/*' -not -path '*/vendor/*' -not -path '*/.git/*' -not -path '*/storage/*' -not -path '*/.next/*' -not -path '*/dist/*' | head -n 30";
        $findOutput = shell_exec($findCmd);
        if ($findOutput) {
            foreach (explode("\n", trim($findOutput)) as $path) {
                if (empty($path)) {
                    continue;
                }
                $fullPath = rtrim($path, '/');
                if (strpos($fullPath, $projectRootDir) !== 0) {
                    continue;
                }
                $relativePath = str_replace($projectRootDir.'/', '', $fullPath);
                if (strpos($relativePath, '.') === 0) {
                    continue;
                }
                $nameResults[] = [
                    'path' => $relativePath,
                    'line' => '',
                    'content' => is_dir($fullPath) ? '(folder)' : '',
                    'type' => 'name',
                ];
            }
        }

        // 2. Cari isi file (grep), ignore common big folders
        // Avoid brace expansion {} as it may fail in Alpine's /bin/sh
        $cmd = "grep -rIn {$caseFlag} --exclude-dir=node_modules --exclude-dir=vendor --exclude-dir=.git --exclude-dir=storage --exclude-dir=.next {$escapedQuery} {$escapedDir} | head -n 50";
        $output = shell_exec($cmd);

        $results = [];
        if ($output) {
            $lines = explode("\n", trim($output));
            foreach ($lines as $line) {
                if (empty($line)) {
                    continue;
                }
                // Parse grep output: /full/path:line:content
                $parts = explode(':', $line, 3);
                if (count($parts) >= 3) {
                    $fullPath = $parts[0];
                    $lineNumber = $parts[1];
                    $content = $parts[2];

                    // Ensure the result is within project scope
                    if (strpos($fullPath, $projectRootDir) === 0) {
                        $relativePath = str_replace($projectRootDir.'/', '', $fullPath);
                        $results[] = [
                            'path' => $relativePath,
                            'line' => $lineNumber,
                            'content' => mb_strimwidth(trim($content), 0, 120, '...'),
                            'type' => 'content',
                        ];
                    }
                }
            }
        }

        return response()->json(['results' => array_merge($nameResults, $results)]);
    }

    // 2. Method API untuk navigasi folder
    public function getFiles(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        $subdomain = explode('.', $project->ryaze_domain)[0];
        $baseDir = hosting_clients_dir()."/{$subdomain}";
        if (! is_dir($baseDir)) {
            @mkdir($baseDir, 0755, true);
            clearstatcache(true, $baseDir);
        }
        $realBase = realpath($baseDir);
        $projectRootDir = ($realBase !== false) ? $realBase : rtrim($baseDir, '/\\');
        $requestPath = trim($request->input('path', ''), '/');

        $targetDir = $projectRootDir;
        if (! empty($requestPath)) {
            $realTarget = realpath($projectRootDir.DIRECTORY_SEPARATOR.$requestPath);
            $targetDir = ($realTarget !== false) ? $realTarget : $projectRootDir.DIRECTORY_SEPARATOR.$requestPath;
        }

        if ($targetDir === false || strpos(str_replace('\\', '/', $targetDir), str_replace('\\', '/', $projectRootDir)) !== 0) {
            return response()->json(['error' => 'Akses ditolak! Anda mencoba keluar dari root direktori.'], 403);
        }

        if (! is_dir($targetDir)) {
            return response()->json(['error' => 'Direktori tidak ditemukan.'], 404);
        }

        $items = scandir($targetDir);
        $directories = [];
        $files = [];

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $fullPath = $targetDir.'/'.$item;
            $isDir = is_dir($fullPath);

            $info = [
                'name' => $item,
                'type' => $isDir ? 'dir' : 'file',
                'size' => $isDir ? '-' : $this->formatBytesCustom(filesize($fullPath)),
                'modified' => date('d M Y H:i', filemtime($fullPath)),
                'path' => ! empty($requestPath) ? $requestPath.'/'.$item : $item,
            ];

            if ($isDir) {
                $directories[] = $info;
            } else {
                $files[] = $info;
            }
        }

        usort($directories, fn ($a, $b) => strcmp($a['name'], $b['name']));
        usort($files, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return response()->json([
            'current_path' => $requestPath,
            'items' => array_merge($directories, $files),
        ]);
    }

    // 3. BARU: Method untuk membaca isi file
    public function readFile(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        $projectRootDir = $this->getProjectRootDir($project);

        $requestPath = trim($request->input('path', ''), '/');
        $targetFile = realpath($projectRootDir.'/'.$requestPath);

        // Validasi Anti-Traversal & pastikan itu adalah file (bukan folder)
        if ($targetFile === false || strpos($targetFile, $projectRootDir) !== 0 || is_dir($targetFile)) {
            return response()->json(['error' => 'File tidak valid atau akses ditolak.'], 403);
        }

        if (! is_readable($targetFile)) {
            return response()->json(['error' => 'File tidak dapat dibaca (akses ditolak/permission denied).'], 403);
        }

        $content = @file_get_contents($targetFile);
        if ($content === false) {
            return response()->json(['error' => 'Gagal membaca isi file.'], 500);
        }

        return response()->json(['content' => $content]);
    }

    // 4. BARU: Method untuk menyimpan file yang diedit
    public function saveFile(Request $request, $hashid)
    {
        \Log::info("saveFile route hit! hashid: {$hashid}, path: ".$request->input('path'));
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project, true)) {
            return $deny;
        }
        $projectRootDir = $this->getProjectRootDir($project);

        $requestPath = trim($request->input('path', ''), '/');
        $targetFile = realpath($projectRootDir.'/'.$requestPath);

        if ($targetFile === false || strpos($targetFile, $projectRootDir) !== 0 || is_dir($targetFile)) {
            return response()->json(['error' => 'File tidak valid atau akses ditolak.'], 403);
        }

        // ── PROTEKSI ──
        if (in_array(basename($targetFile), $this->protectedFiles)) {
            return response()->json(['error' => 'File sistem ini tidak dapat diubah.'], 403);
        }

        $newContent = $request->input('content', '');
        $oldSize = file_exists($targetFile) ? filesize($targetFile) : 0;
        $newSize = strlen($newContent);

        if ($newSize > $oldSize) {
            if (! $this->checkDiskQuota($project, $newSize - $oldSize)) {
                return response()->json(['error' => 'Penyimpanan Penuh! Kuota disk Anda sudah habis.'], 403);
            }
        }

        @chmod($targetFile, 0660);
        $result = @file_put_contents($targetFile, $newContent);

        if ($result === false) {
            return response()->json(['error' => 'Gagal menyimpan file. Cek permission Linux.'], 500);
        }

        return response()->json(['success' => true]);
    }

    // Helper
    private function formatBytesCustom($size, $precision = 2)
    {
        if ($size > 0) {
            $size = (int) $size;
            $base = log($size) / log(1024);
            $suffixes = [' bytes', ' KB', ' MB', ' GB', ' TB'];

            return round(pow(1024, $base - floor($base)), $precision).$suffixes[floor($base)];
        }

        return $size.' bytes';
    }

    // --- 1. DOWNLOAD FILE ---
    public function downloadItem(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        $targetPath = $this->getValidTargetPath($project, $request->input('path', ''));

        if (! $targetPath || is_dir($targetPath)) {
            abort(404);
        }

        return response()->download($targetPath);
    }

    // --- 2. HAPUS FILE / FOLDER ---
    public function deleteItem(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project, true)) {
            return $deny;
        }
        $targetPath = $this->getValidTargetPath($project, $request->input('path', ''));

        if (! $targetPath) {
            return response()->json(['error' => 'Akses ditolak.'], 403);
        }

        // ── PROTEKSI FILE SISTEM ──────────────────────────────────────
        $basename = basename($targetPath);
        if (in_array($basename, $this->protectedFiles)) {
            return response()->json(['error' => 'File sistem ini tidak dapat dihapus.'], 403);
        }
        // ─────────────────────────────────────────────────────────────

        try {
            if (is_dir($targetPath)) {
                File::deleteDirectory($targetPath);
            } else {
                if (! @unlink($targetPath)) {
                    return response()->json(['error' => 'Gagal menghapus file (izin ditolak/permission denied).'], 403);
                }
            }

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Gagal menghapus: '.$e->getMessage()], 500);
        }
    }

    // --- 3. RENAME FILE / FOLDER ---
    public function renameItem(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project, true)) {
            return $deny;
        }
        $targetPath = $this->getValidTargetPath($project, $request->input('path', ''));

        if (! $targetPath) {
            return response()->json(['error' => 'Akses ditolak.'], 403);
        }

        // ── PROTEKSI FILE SISTEM ──────────────────────────────────────
        $basename = basename($targetPath);
        if (in_array($basename, $this->protectedFiles)) {
            return response()->json(['error' => 'File sistem ini tidak dapat diubah.'], 403);
        }
        // ─────────────────────────────────────────────────────────────

        $newName = preg_replace('/[^a-zA-Z0-9_.\-]/', '', $request->input('new_name', ''));
        if (! $newName) {
            return response()->json(['error' => 'Nama baru tidak valid.'], 400);
        }

        $parentDir = dirname($targetPath);
        $newPath = $parentDir.'/'.$newName;

        if (file_exists($newPath)) {
            return response()->json(['error' => 'Nama sudah digunakan oleh file/folder lain.'], 400);
        }

        try {
            rename($targetPath, $newPath);

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Gagal rename: '.$e->getMessage()], 500);
        }
    }

    public function copyItem(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project, true)) {
            return $deny;
        }

        $sourcePath = $this->getValidTargetPath($project, $request->input('source', ''));
        $targetDir = $this->getValidTargetPath($project, $request->input('destination', ''));

        if (! $sourcePath || ! $targetDir) {
            return response()->json(['error' => 'Path tidak valid atau akses ditolak.'], 403);
        }

        if (! file_exists($sourcePath)) {
            return response()->json(['error' => 'File sumber tidak ditemukan.'], 404);
        }

        if (! is_dir($targetDir)) {
            return response()->json(['error' => 'Direktori tujuan tidak valid.'], 400);
        }

        $basename = basename($sourcePath);
        $newPath = $targetDir.'/'.$basename;

        if (file_exists($newPath)) {
            $extension = pathinfo($basename, PATHINFO_EXTENSION);
            $filename = pathinfo($basename, PATHINFO_FILENAME);
            $suffix = '-copy-'.time();
            $newPath = $targetDir.'/'.$filename.$suffix.($extension ? '.'.$extension : '');
        }

        // Hitung perkiraan ukuran tambahan
        $additionalBytes = is_file($sourcePath) ? filesize($sourcePath) : File::size($sourcePath);
        if (! $this->checkDiskQuota($project, $additionalBytes)) {
            return response()->json(['error' => 'Penyimpanan Penuh! Kuota disk Anda tidak mencukupi untuk menyalin.'], 403);
        }

        // Untuk file/directory besar (>50MB), gunakan queue job agar tidak timeout
        $thresholdBytes = 50 * 1024 * 1024;
        if ($additionalBytes > $thresholdBytes) {
            $isDir = is_dir($sourcePath);
            CopyFileOrDirectory::dispatch($sourcePath, $newPath, $isDir, Auth::id());

            return response()->json([
                'success' => true,
                'queued' => true,
                'message' => 'Penyalinan file besar sedang diproses di background. Anda akan mendapat notifikasi setelah selesai.',
            ]);
        }

        try {
            if (is_dir($sourcePath)) {
                File::copyDirectory($sourcePath, $newPath);
            } else {
                File::copy($sourcePath, $newPath);
            }

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Gagal copy: '.$e->getMessage()], 500);
        }
    }

    public function moveItem(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project, true)) {
            return $deny;
        }

        $sourcePath = $this->getValidTargetPath($project, $request->input('source', ''));
        $targetDir = $this->getValidTargetPath($project, $request->input('destination', ''));

        if (! $sourcePath || ! $targetDir) {
            return response()->json(['error' => 'Path tidak valid atau akses ditolak.'], 403);
        }

        // PROTEKSI FILE SISTEM (JANGAN DIPINDAH)
        $basename = basename($sourcePath);
        if (in_array($basename, $this->protectedFiles)) {
            return response()->json(['error' => 'File sistem ini tidak dapat dipindahkan.'], 403);
        }

        if (! file_exists($sourcePath)) {
            return response()->json(['error' => 'File sumber tidak ditemukan.'], 404);
        }

        if (! is_dir($targetDir)) {
            return response()->json(['error' => 'Direktori tujuan tidak valid.'], 400);
        }

        $newPath = $targetDir.'/'.$basename;

        if (file_exists($newPath) && $sourcePath !== $newPath) {
            return response()->json(['error' => 'File/folder dengan nama tersebut sudah ada di lokasi tujuan.'], 400);
        }

        if ($sourcePath === $newPath) {
            return response()->json(['success' => true]); // Ga ngapa ngapain
        }

        try {
            rename($sourcePath, $newPath);

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Gagal memindah file: '.$e->getMessage()], 500);
        }
    }

    // --- 4. BUAT FILE / FOLDER BARU ---
    public function createItem(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project, true)) {
            return $deny;
        }
        $dirPath = $this->getValidTargetPath($project, $request->input('current_path', ''));

        if (! $dirPath || ! is_dir($dirPath)) {
            return response()->json(['error' => 'Direktori tujuan tidak valid.'], 403);
        }

        $type = $request->input('type'); // 'file' atau 'dir'
        $name = preg_replace('/[^a-zA-Z0-9_\.-]/', '', $request->input('name')); // Bersihkan nama file
        $targetPath = $dirPath.'/'.$name;

        if (file_exists($targetPath)) {
            return response()->json(['error' => 'Nama sudah digunakan.'], 400);
        }

        if (! $this->checkDiskQuota($project, 0)) {
            return response()->json(['error' => 'Penyimpanan Penuh! Kuota disk Anda sudah habis.'], 403);
        }

        if ($type === 'dir') {
            mkdir($targetPath, 0755);
        } else {
            touch($targetPath);
            chmod($targetPath, 0660);
        }

        return response()->json(['success' => true]);
    }

    // --- 4. UPLOAD FILE --- (HARDENED)
    public function uploadFile(Request $request, $hashid)
    {
        $request->validate([
            'file' => 'required|file|max:10240', // Max 10MB
        ]);

        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project, true)) {
            return $deny;
        }
        $dirPath = $this->getValidTargetPath($project, $request->input('current_path', ''));

        if (! $dirPath || ! is_dir($dirPath)) {
            return response()->json(['error' => 'Direktori tujuan tidak valid.'], 403);
        }

        $file = $request->file('file');

        if (! $this->checkDiskQuota($project, $file->getSize())) {
            return response()->json(['error' => 'Penyimpanan Penuh! Kuota disk Anda tidak cukup untuk mengupload file ini.'], 403);
        }

        // ════════ SECURITY: Block ekstensi berbahaya ════════
        $extension = strtolower($file->getClientOriginalExtension());
        if (in_array($extension, $this->blockedExtensions, true)) {
            return response()->json(['error' => "Tipe file '.{$extension}' tidak diizinkan demi keamanan server."], 403);
        }

        // Double-check MIME type untuk PHP files yang disamarkan
        $mimeType = $file->getMimeType();
        if (str_contains($mimeType, 'php') || str_contains($mimeType, 'x-httpd')) {
            return response()->json(['error' => 'Tipe MIME file tidak diizinkan.'], 403);
        }

        // Sanitize filename (hapus karakter aneh)
        $safeName = preg_replace('/[^a-zA-Z0-9_\.-]/', '_', $file->getClientOriginalName());
        $file->move($dirPath, $safeName);

        return response()->json(['success' => true]);
    }

    // --- HELPER UNTUK KEAMANAN (ANTI-TRAVERSAL) ---
    private function getValidProject($hashid, $withDeployments = false)
    {
        $decoded = Hashids::decode($hashid);
        if (empty($decoded)) {
            abort(404, 'Project tidak ditemukan.');
        }

        $query = HostingProject::query();

        if ($withDeployments) {
            $query->with(['deployments' => function ($q) {
                $q->latest();
            }]);
        }

        if (! in_array(Auth::user()->role, ['superadmin', 'admin_hosting'])) {
            $query->where(function ($q) {
                $q->where('user_id', Auth::id())
                    ->orWhereHas('teamMembers', function ($sq) {
                        $sq->where('user_id', Auth::id());
                    });
            });
        }

        return $query->findOrFail($decoded[0]);
    }

    /**
     * Apakah user saat ini hanya member berperan 'viewer' (tidak boleh menulis)?
     * Pemilik project & role internal super_admin/admin_hosting selalu bisa tulis.
     */
    private function isViewerOnly(HostingProject $project): bool
    {
        if ($project->user_id === Auth::id()) {
            return false;
        }
        if (in_array(Auth::user()->role, ['superadmin', 'admin_hosting'], true)) {
            return false;
        }

        $member = $project->teamMembers()->wherePivot('user_id', Auth::id())->first();

        return $member && ($member->pivot->role ?? null) === 'viewer';
    }

    /** Mengembalikan response error untuk operasi tulis yang dilarang viewer. */
    private function denyViewerWrite(HostingProject $project, bool $json = false)
    {
        if (! $this->isViewerOnly($project)) {
            return null;
        }

        if ($json) {
            return response()->json([
                'error' => 'Akses ditolak. Anda hanya berperan sebagai Viewer pada project ini.',
            ], 403);
        }

        return back()->with('error', 'Akses ditolak. Anda hanya berperan sebagai Viewer pada project ini.');
    }

    private function getValidTargetPath($project, $requestPath)
    {
        $projectRootDir = $this->getProjectRootDir($project);

        // Gabungkan path
        $fullPath = $projectRootDir.'/'.trim($requestPath, '/');

        // Pengecekan realpath untuk Anti-Directory Traversal
        $realTarget = realpath($fullPath);

        // Jika file belum ada (kasus Create File), realpath akan false.
        // Kita izinkan jika parent directory-nya valid.
        if ($realTarget === false) {
            $parentDir = realpath(dirname($fullPath));
            if ($parentDir === false || strpos($parentDir, $projectRootDir) !== 0) {
                return false;
            }

            return $fullPath;
        }

        if (strpos($realTarget, $projectRootDir) !== 0) {
            return false;
        }

        return $realTarget;
    }

    // Memperbarui file .env
    public function updateEnv(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project)) {
            return $deny;
        }
        $subdomain = explode('.', $project->ryaze_domain)[0];

        $envPath = hosting_clients_dir()."/{$subdomain}/.env";
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $envPath = substr(base_path(), 0, 2).str_replace('/', '\\', $envPath);
        }
        $content = $request->input('env_content', '');

        try {
            // Coba paksakan write permission jika file ada
            if (file_exists($envPath)) {
                @chmod($envPath, 0660);
            }

            // Tulis isi textarea langsung ke file .env di server dengan peredam error (@)
            $result = @file_put_contents($envPath, $content);

            if ($result === false) {
                // Jika web server masih ditolak Linux (Permission Denied)
                return back()->with('error', 'Gagal menyimpan .env! Pastikan folder project memiliki permission www-data (chown).');
            }

            return back()->with('success', 'Environment variables berhasil disimpan!');
        } catch (\Exception $e) {
            return back()->with('error', 'Terjadi kesalahan sistem: '.$e->getMessage());
        }
    }

    // Start Dev Server (React/Next.js/Vite)
    public function startDevServer($hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project)) {
            return $deny;
        }

        // Only allow React/Next.js/Vue frameworks
        if (! in_array($project->framework, ['react', 'nextjs', 'vue'])) {
            return back()->with('error', 'Dev Server hanya tersedia untuk React, Next.js, dan Vue!');
        }

        $subdomain = explode('.', $project->ryaze_domain)[0];
        $projectDir = hosting_clients_dir()."/{$subdomain}";

        // Cari port yang tersedia dengan start random (3000-4000) untuk mem-bypass DNS negative caching
        $port = null;
        $startPort = rand(3000, 4000);

        // Cari dari startPort ke 4000
        for ($p = $startPort; $p <= 4000; $p++) {
            $connection = @fsockopen('127.0.0.1', $p, $errCode, $errStr, 0.1);
            if (! is_resource($connection)) {
                $port = $p;
                break;
            }
            fclose($connection);
        }

        // Jika belum ketemu, cari dari 3000 ke startPort
        if (! $port) {
            for ($p = 3000; $p < $startPort; $p++) {
                $connection = @fsockopen('127.0.0.1', $p, $errCode, $errStr, 0.1);
                if (! is_resource($connection)) {
                    $port = $p;
                    break;
                }
                fclose($connection);
            }
        }

        if (! $port) {
            return back()->with('error', 'Tidak ada port yang tersedia!');
        }

        // Hapus process lama jika ada (cleanup)
        if ($project->dev_pid) {
            $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
            if ($isWindows) {
                if (is_numeric($project->dev_pid)) {
                    exec("taskkill /F /T /PID {$project->dev_pid} 2>nul");
                } else {
                    exec("pm2 delete \"{$project->dev_pid}\" 2>nul");
                }
            } else {
                if (is_numeric($project->dev_pid)) {
                    exec("docker exec -u root 1Panel-php8-aJQI sh -c 'kill -9 {$project->dev_pid} 2>/dev/null || true'");
                } else {
                    exec("docker exec -u root 1Panel-php8-aJQI sh -c 'pm2 delete \"{$project->dev_pid}\" 2>/dev/null || true'");
                }
            }
        }

        // Mulai dev server menggunakan PM2
        $appName = "dev{$project->id}";
        $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
        $winProjectDir = $isWindows ? substr(base_path(), 0, 2).str_replace('/', '\\', $projectDir) : $projectDir;

        $pm2Wrapper = function ($cmd) use ($isWindows, $winProjectDir, $projectDir) {
            if ($isWindows) {
                return "cd /D \"{$winProjectDir}\" && {$cmd} 2>&1";
            }

            // PHP is already running inside the container (e.g. 1Panel-php8-aJQI), so just run it directly.
            // We assume pm2 and npm are installed globally inside the PHP container.
            return "cd {$projectDir} && {$cmd} 2>&1";
        };

        if ($project->framework === 'react' || $project->framework === 'vue') {
            shell_exec($pm2Wrapper("pm2 start npm --name \"{$appName}\" -- run dev -- --port {$port}"));
        } elseif ($project->framework === 'nextjs') {
            shell_exec($pm2Wrapper("pm2 start npm --name \"{$appName}\" -- run dev -- -p {$port}"));
        }

        $pid = $appName; // PM2 name as identifier

        if (! $pid) {
            return back()->with('error', 'Gagal memulai Dev Server!');
        }

        // Generate PHP Reverse Proxy to route dev*.ryaze.my.id to the Dev Server Port
        // This solves the issue where Laragon/OpenResty serves the default production site instead of the dev server.
        $proxyScript = <<<PHP
<?php
// Auto-generated Reverse Proxy for Ryaze Dev Server
\$port = {$port};
\$hostHeader = \$_SERVER['HTTP_HOST'] ?? '';

if (preg_match('/^dev\d+\./', \$hostHeader)) {
    \$path = \$_SERVER['REQUEST_URI'];
    \$method = \$_SERVER['REQUEST_METHOD'];
    \$headers = getallheaders();

    \$url = "http://127.0.0.1:{\$port}{\$path}";
    \$ch = curl_init(\$url);
    curl_setopt(\$ch, CURLOPT_CUSTOMREQUEST, \$method);
    curl_setopt(\$ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt(\$ch, CURLOPT_HEADER, true);

    \$reqHeaders = [];
    foreach (\$headers as \$k => \$v) {
        if (strtolower(\$k) === 'host') continue;
        \$reqHeaders[] = "\$k: \$v";
    }
    curl_setopt(\$ch, CURLOPT_HTTPHEADER, \$reqHeaders);

    if (\$method === 'POST' || \$method === 'PUT' || \$method === 'PATCH') {
        curl_setopt(\$ch, CURLOPT_POSTFIELDS, file_get_contents('php://input'));
    }

    \$response = curl_exec(\$ch);
    if (curl_errno(\$ch)) {
        http_response_code(502);
        echo "502 Bad Gateway - Dev Server is still starting up or crashed. Please refresh in a few seconds.";
        exit;
    }

    \$headerSize = curl_getinfo(\$ch, CURLINFO_HEADER_SIZE);
    \$resHeaders = substr(\$response, 0, \$headerSize);
    \$resBody = substr(\$response, \$headerSize);
    \$httpCode = curl_getinfo(\$ch, CURLINFO_HTTP_CODE);

    http_response_code(\$httpCode);
    \$lines = explode("\\n", \$resHeaders);
    foreach (\$lines as \$line) {
        \$line = trim(\$line);
        if (empty(\$line)) continue;
        if (strpos(strtolower(\$line), 'transfer-encoding:') === 0) continue;
        header(\$line, false);
    }
    echo \$resBody;
    exit;
} else {
    // Fallback: serve production index.html
    if (file_exists(__DIR__ . '/index.html')) {
        // Simple mime-type mapping for static assets
        \$ext = pathinfo(\$_SERVER['REQUEST_URI'], PATHINFO_EXTENSION);
        if (\$ext === 'css') header('Content-Type: text/css');
        if (\$ext === 'js') header('Content-Type: application/javascript');
        
        echo file_get_contents(__DIR__ . '/index.html');
    } else {
        echo "Produksi belum di-build!";
    }
}
PHP;
        file_put_contents("{$winProjectDir}/index.php", $proxyScript);
        file_put_contents("{$winProjectDir}/.port", $port);

        // Buat symlink agar OpenResty dapat melakukan routing dev{port}.ryaze.my.id ke projectDir
        $baseDir = dirname($projectDir);
        $devSymlink = $isWindows ? "{$winProjectDir}\\..\\dev{$port}" : "{$baseDir}/dev{$port}";
        if (! file_exists($devSymlink)) {
            if ($isWindows) {
                exec("mklink /D \"{$devSymlink}\" \"{$winProjectDir}\" 2>nul");
            } else {
                exec("ln -s \"{$projectDir}\" \"{$devSymlink}\"");
                exec("chown -h www-data:www-data \"{$devSymlink}\" 2>/dev/null");
            }
        }

        // Update project
        $project->update([
            'dev_mode' => true,
            'dev_port' => $port,
            'dev_pid' => $pid,
        ]);

        // Create Cloudflare DNS for Dev Server
        $apiToken = config('services.cloudflare.api_token');
        $tunnelUrl = preg_replace('#^https?://#', '', rtrim(config('services.cloudflare.tunnel_url'), '/'));

        $domainExtension = substr($project->ryaze_domain, strlen($subdomain));
        $domainName = "dev{$port}".$domainExtension;

        $zoneName = ltrim($domainExtension, '.');
        $zoneId = config('services.cloudflare.zone_id');
        $zoneReq = Http::withToken($apiToken)->get('https://api.cloudflare.com/client/v4/zones', ['name' => $zoneName]);
        if ($zoneReq->successful() && ! empty($zoneReq->json('result'))) {
            $zoneId = $zoneReq->json('result.0.id');
        }

        Log::info("CF Vars: zone=$zoneId, token=$apiToken, tunnel=$tunnelUrl");

        if ($zoneId && $apiToken && $tunnelUrl) {
            $existing = Http::withToken($apiToken)->get("https://api.cloudflare.com/client/v4/zones/{$zoneId}/dns_records", ['type' => 'CNAME', 'name' => $domainName]);
            if ($existing->successful() && empty($existing->json('result'))) {
                $resp = Http::withToken($apiToken)->post("https://api.cloudflare.com/client/v4/zones/{$zoneId}/dns_records", [
                    'type' => 'CNAME',
                    'name' => $domainName,
                    'content' => $tunnelUrl,
                    'proxied' => true,
                    'ttl' => 1,
                ]);
                Log::info('Cloudflare DevServer DNS created: '.$resp->body());
            } else {
                Log::info('Cloudflare DevServer DNS exists or error: '.$existing->body());
            }
        }

        return back()->with('success', "Dev Server berhasil dimulai di port {$port}!");
    }

    // Stop Dev Server
    public function stopDevServer($hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project)) {
            return $deny;
        }

        $subdomain = explode('.', $project->ryaze_domain)[0];
        $projectDir = hosting_clients_dir()."/{$subdomain}";

        if ($project->dev_pid) {
            $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
            if ($isWindows) {
                if (is_numeric($project->dev_pid)) {
                    exec("taskkill /F /T /PID {$project->dev_pid} 2>nul");
                } else {
                    exec("pm2 delete \"{$project->dev_pid}\" 2>nul");
                }
            } else {
                if (is_numeric($project->dev_pid)) {
                    exec("kill -9 {$project->dev_pid} 2>/dev/null || true");
                } else {
                    exec("pm2 delete \"{$project->dev_pid}\" 2>/dev/null || true");
                }
            }
        }

        // Hapus proxy script saat dev server dimatikan
        if (file_exists("{$projectDir}/index.php")) {
            @unlink("{$projectDir}/index.php");
        }

        // Hapus symlink dev server
        $baseDir = dirname($projectDir);
        $devSymlink = "{$baseDir}/dev".$project->dev_port;
        if (file_exists($devSymlink) || is_link($devSymlink)) {
            if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                exec("rmdir \"{$devSymlink}\" 2>nul");
            } else {
                exec("rm -f \"{$devSymlink}\"");
            }
        }

        if (file_exists("{$projectDir}/.port")) {
            @unlink("{$projectDir}/.port");
        }
        if (file_exists("{$projectDir}/index.php")) {
            @unlink("{$projectDir}/index.php");
        }

        $devPort = $project->dev_port;

        $project->update([
            'dev_mode' => false,
            'dev_port' => null,
            'dev_pid' => null,
        ]);

        // Hapus Cloudflare DNS for Dev Server
        if ($devPort) {
            // Hapus dev server DNS jika ada
            $apiToken = config('services.cloudflare.api_token');
            if ($apiToken) {
                $domainExtension = substr($project->ryaze_domain, strlen($subdomain));
                $zoneName = ltrim($domainExtension, '.');
                $zoneId = config('services.cloudflare.zone_id');

                $zoneReq = Http::withToken($apiToken)->get('https://api.cloudflare.com/client/v4/zones', ['name' => $zoneName]);
                if ($zoneReq->successful() && ! empty($zoneReq->json('result'))) {
                    $zoneId = $zoneReq->json('result.0.id');
                }

                if ($zoneId) {
                    $devDomain = "dev{$devPort}".$domainExtension;
                    $response = Http::withToken($apiToken)
                        ->get("https://api.cloudflare.com/client/v4/zones/{$zoneId}/dns_records", [
                            'type' => 'CNAME',
                            'name' => $devDomain,
                        ]);

                    if ($response->successful() && ! empty($response->json('result'))) {
                        $recordId = $response->json('result.0.id');
                        Http::withToken($apiToken)->delete("https://api.cloudflare.com/client/v4/zones/{$zoneId}/dns_records/{$recordId}");
                    }
                }
            }
        }

        return back()->with('success', 'Dev Server berhasil dihentikan!');
    }

    // Memproses Redeploy
    public function redeploy($hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project)) {
            return $deny;
        }

        $project->update(['status' => 'building']);

        $project->deployments()->create([
            'status' => 'queued',
            'build_logs' => "> Memulai proses Redeploy manual...\n> Mengambil perubahan terbaru dari repository...",
        ]);

        AutoDeployProject::dispatch($project);

        return back()->with('success', 'Redeploy berhasil dimulai! Silakan tunggu beberapa saat.');
    }

    /**
     * Antrekan task untuk worker bash (mirip ssl_queue.json).
     * File: storage/app/nginx_queue.json
     */
    private function enqueueNginxTask(array $entry): void
    {
        $queueFile = storage_path('app/nginx_queue.json');
        $dir = dirname($queueFile);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $fp = fopen($queueFile, 'c+');
        if (! $fp) {
            throw new \RuntimeException('Gagal membuka nginx queue file.');
        }

        flock($fp, LOCK_EX);
        $content = stream_get_contents($fp);
        $items = json_decode($content ?: '[]', true);
        if (! is_array($items)) {
            $items = [];
        }
        $items[] = $entry;
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($items));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    /** Menyimpan konfigurasi Nginx custom user untuk subdomain project-nya. */
    public function updateNginxConfig(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project)) {
            return $deny;
        }

        $domain = $project->ryaze_domain;

        $request->validate([
            'nginx_config' => 'required|string|max:60000',
        ], [
            'nginx_config.required' => 'Isi konfigurasi Nginx terlebih dahulu.',
        ]);

        $config = $request->input('nginx_config');

        // Validasi ringan sisi aplikasi; pemeriksaan final oleh nginx -t di worker.
        if (! str_contains($config, 'server {') || ! str_contains($config, 'server_name')) {
            return back()->with('error', 'Konfigurasi harus berisi blok "server { ... }" dengan direktif "server_name".');
        }
        if (! str_contains($config, $domain)) {
            return back()->with('error', "Konfigurasi harus menyertakan server_name untuk domain Anda: {$domain}");
        }
        foreach (['load_module', 'worker_processes', 'pid ', 'master_process', 'daemon '] as $forbidden) {
            if (str_contains($config, $forbidden)) {
                return back()->with('error', "Direktif global \"{$forbidden}\" tidak diizinkan dalam konfigurasi per-subdomain.");
            }
        }

        // Simpan file konfigurasi ke storage privat agar dibaca worker
        $confDir = storage_path('app/nginx/custom');
        if (! is_dir($confDir)) {
            @mkdir($confDir, 0775, true);
        }
        $confFile = "{$confDir}/{$domain}.conf";
        file_put_contents($confFile, $config);

        $project->update([
            'nginx_custom' => $config,
            'nginx_status' => 'pending',
            'nginx_error' => null,
        ]);

        $this->enqueueNginxTask([
            'action' => 'custom',
            'domain' => $domain,
            'project_domain' => $domain,
            'custom_file' => 'storage/app/nginx/custom/'.$domain.'.conf',
        ]);

        return back()->with('success', 'Konfigurasi Nginx dikirim ke server. Status akan diperbarui otomatis setelah diverifikasi (nginx -t).');
    }

    /** Mengembalikan konfigurasi Nginx project ke template default. */
    public function resetNginxConfig(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project)) {
            return $deny;
        }

        $domain = $project->ryaze_domain;
        $confFile = storage_path('app/nginx/custom/'.$domain.'.conf');
        if (file_exists($confFile)) {
            @unlink($confFile);
        }

        $project->update([
            'nginx_custom' => null,
            'nginx_status' => 'pending',
            'nginx_error' => null,
        ]);

        $this->enqueueNginxTask([
            'action' => 'custom',
            'domain' => $domain,
            'project_domain' => $domain,
            'custom_file' => '',
        ]);

        return back()->with('success', 'Konfigurasi Nginx dikembalikan ke default. Proses berjalan otomatis di server.');
    }

    // Mengambil build log terakhir untuk polling AJAX
    public function buildLogs($hashid)
    {
        try {
            $project = $this->getValidProject($hashid, true);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Project tidak ditemukan.'], 404);
        }

        $deployment = $project->deployments->first();

        return response()->json([
            // Disanitasi saat dibaca juga, supaya log lama yang tersimpan
            // sebelum sanitasi masuk ke AutoDeployProject tidak ikut bocor.
            'build_logs' => $this->sanitizeBuildLogs($deployment?->build_logs ?? ''),
            'status' => $project->status,
            'deployment_status' => $deployment?->status,
            'website_url' => 'https://'.$project->ryaze_domain,
            'last_updated' => $deployment?->updated_at?->toDateTimeString(),
        ]);
    }

    /**
     * Sembunyikan path absolut server dari build log yang ditampilkan ke user.
     * Lihat AutoDeployProject::sanitizePaths() untuk versi saat penulisan.
     */
    private function sanitizeBuildLogs(string $logs): string
    {
        $base = rtrim(str_replace('\\', '/', hosting_clients_dir()), '/');

        if ($base === '' || $base === '/') {
            return $logs;
        }

        return str_replace($base, '/sites', str_replace('\\', '/', $logs));
    }

    // Memproses perintah dari Web Terminal (HARDENED)
    public function terminal(Request $request, $hashid)
    {
        try {
            $project = $this->getValidProject($hashid);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Project tidak ditemukan.'], 404);
        }
        if ($deny = $this->denyViewerWrite($project, true)) {
            return $deny;
        }
        $subdomain = explode('.', $project->ryaze_domain)[0];

        $projectDir = hosting_clients_dir()."/{$subdomain}";
        $command = trim($request->input('command', ''));

        if (mb_strlen($command) > 500) {
            return response()->json([
                'output' => '⛔ Perintah terlalu panjang (maksimal 500 karakter).',
                'exit_code' => 1,
                'cwd' => null,
            ]);
        }

        // ── Sesi direktori aktif per project (persistent antar perintah) ──
        // term_id opsional: setiap instance terminal (tab/split) punya cwd sendiri
        $termId = preg_replace('/[^a-zA-Z0-9]/', '', (string) $request->input('term_id', 'main'));
        $termId = $termId === '' ? 'main' : substr($termId, 0, 20);
        $sessionKey = 'terminal_cwd_'.$project->id.'_'.$termId;
        $cwd = session($sessionKey, $projectDir);
        $baseDir = rtrim(str_replace('\\', '/', $projectDir), '/');
        $normCwd = str_replace('\\', '/', $cwd);
        if (! is_dir($cwd) || ! str_starts_with($normCwd.'/', $baseDir.'/')) {
            $cwd = $baseDir;
        }

        if (empty($command)) {
            return response()->json(['output' => '', 'exit_code' => 0, 'cwd' => $cwd]);
        }

        // ── Perintah 'cd' ditangani khusus (resolusi path aman di PHP) ──
        $firstWord = explode(' ', $command)[0];
        if ($firstWord === 'cd') {
            $newCwd = $this->resolveTerminalCwd($cwd, $command, $baseDir);
            if ($newCwd === null) {
                return response()->json([
                    'output' => 'cd: tidak dapat berpindah ke lokasi tersebut (di luar direktori project).',
                    'exit_code' => 1,
                    'cwd' => $cwd,
                ]);
            }
            session([$sessionKey => $newCwd]);

            return response()->json([
                'output' => '',
                'exit_code' => 0,
                'cwd' => $newCwd,
            ]);
        }

        // ════════ Helper server Node klien (ditangani PHP, bukan shell) ════════
        // ryaze-start / ryaze-stop / ryaze-status / ryaze-log:
        // deploy TIDAK auto-start server Node; klien menjalankannya di sini
        // dengan port acak. Ditangani sebelum metachar check karena bukan
        // shell command — argumen divalidasi ketat di handleNodeServerCommand.
        $specialServerCmds = ['ryaze-start', 'ryaze-stop', 'ryaze-status', 'ryaze-log'];
        if (in_array($firstWord, $specialServerCmds, true)) {
            session()->save();
            $serverTokens = array_values(array_filter(explode(' ', $command), fn ($t) => $t !== ''));

            return $this->handleNodeServerCommand($firstWord, array_slice($serverTokens, 1), $project, $projectDir);
        }

        // ════════ SECURITY: Deny Shell Metacharacters (anti-RCE) ════════
        // Tanpa metacharacter shell tidak ada pipe, redirection, command
        // substitution, glob expansion, quote-breaking, maupun escape.
        // Dikombinasikan dengan whitelist + path-jail, kelas serangan RCE
        // (mis: `find -exec {} +`, `curl | sh`, `cat file | nc`) menjadi mustahil.
        $unsafeMetacharacters = [';', '&', '`', '|', '<', '>', '$', '(', ')', '{', '}', '[', ']', '*', '?', '!', '~', '#', '"', "'", '\\'];
        foreach ($unsafeMetacharacters as $meta) {
            if (str_contains($command, $meta)) {
                return response()->json([
                    'output' => "⛔ Karakter '{$meta}' tidak diizinkan di web terminal (mencegah injection & chaining perintah).",
                    'exit_code' => 1,
                ]);
            }
        }

        if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $command)) {
            return response()->json([
                'output' => '⛔ Perintah mengandung karakter kontrol yang tidak diizinkan.',
                'exit_code' => 1,
            ]);
        }

        // ── Tokenisasi perintah (dieksekusi TANPA shell) ──
        $tokens = array_values(array_filter(preg_split('/\s+/', $command), fn ($t) => $t !== ''));
        $firstWord = $tokens[0] ?? '';
        $isArtisan = $firstWord === 'php' && ($tokens[1] ?? '') === 'artisan';

        // ════════ SECURITY: Command Whitelist ════════
        if (! $isArtisan && ! in_array($firstWord, $this->allowedCommands, true)) {
            return response()->json([
                'output' => "⛔ Command '{$firstWord}' tidak diizinkan.\nCommand yang diizinkan: ".implode(', ', $this->allowedCommands),
                'exit_code' => 1,
            ]);
        }

        // Auto-append --force untuk artisan interaktif (terminal non-interactive)
        if ($isArtisan) {
            $interactiveArtisan = ['migrate', 'migrate:fresh', 'migrate:refresh', 'migrate:reset', 'db:seed', 'db:wipe', 'key:generate'];
            if (array_intersect($tokens, $interactiveArtisan) && ! in_array('--force', $tokens, true)) {
                $tokens[] = '--force';
            }
        }

        // ════════ SECURITY: Path Jail — argumen bernama path wajib berada di dalam project ════════
        foreach (array_slice($tokens, 1) as $arg) {
            if ($arg === '' || str_starts_with($arg, '-') || preg_match('/^[a-zA-Z][a-zA-Z0-9+.\-]*:\/\//', $arg)) {
                continue; // flag / opsional URL (mis: curl, git)
            }
            if (str_contains($arg, '/')) {
                $candidate = str_starts_with($arg, '/')
                    ? $arg
                    : rtrim(str_replace('\\', '/', $cwd), '/').'/'.$arg;
                $candidateNorm = $this->normalizeTerminalPath($candidate);
                if ($candidateNorm !== $baseDir && ! str_starts_with($candidateNorm.'/', $baseDir.'/')) {
                    Log::warning('[TERMINAL_BLOCKED] User '.Auth::id()." path-escape attempt: {$arg}");

                    return response()->json([
                        'output' => "⛔ Path '{$arg}' berada di luar direktori project.",
                        'exit_code' => 1,
                    ]);
                }
            }
        }

        // ════════ SECURITY: lingkungan sanitasi (tanpa kredensial utama) ════════
        @set_time_limit(630);

        session()->save(); // Mencegah session lock

        return response()->stream(function () use ($tokens, $cwd, $projectDir, $subdomain) {
            // Disable output buffering
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            // Send initial dummy line to force headers to send
            echo "\n";
            flush();

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $env = $this->terminalEnv();
            $process = proc_open($tokens, $descriptors, $pipes, $cwd, $env);
            if (! is_resource($process)) {
                echo json_encode(['error' => 'Gagal menjalankan perintah.'])."\n";
                flush();

                return;
            }

            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $start = microtime(true);
            $timeout = 600;

            while (true) {
                $chunkOutput = '';
                foreach ([1, 2] as $fd) {
                    $chunk = stream_get_contents($pipes[$fd]);
                    if ($chunk !== false && $chunk !== '') {
                        $chunkOutput .= $chunk;
                    }
                }

                if ($chunkOutput !== '') {
                    $chunkOutput = str_replace($projectDir, '/'.$subdomain, $chunkOutput);
                    if (str_starts_with(str_replace('\\', '/', $cwd), str_replace('\\', '/', $projectDir))) {
                        $relative = ltrim(substr(str_replace('\\', '/', $cwd), strlen(str_replace('\\', '/', $projectDir))), '/');
                        $chunkOutput = str_replace($cwd, '/'.$subdomain.($relative !== '' ? '/'.$relative : ''), $chunkOutput);
                    }
                    echo json_encode(['output' => $chunkOutput])."\n";
                    flush();
                }

                $status = proc_get_status($process);
                if (! $status['running']) {
                    echo json_encode(['exit_code' => $status['exitcode'], 'cwd' => $cwd])."\n";
                    flush();
                    break;
                }
                if ((microtime(true) - $start) > $timeout) {
                    proc_terminate($process, 9);
                    echo json_encode([
                        'output' => "\n\n⏱ Perintah dihentikan karena melebihi batas waktu ({$timeout}s).",
                        'exit_code' => 124,
                        'cwd' => $cwd,
                    ])."\n";
                    flush();
                    break;
                }

                usleep(50000);
            }

            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }, 200, [
            'Cache-Control' => 'no-cache',
            'Content-Type' => 'application/x-ndjson',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Resolusi path untuk perintah 'cd' — murni di PHP, tanpa shell.
     * Hanya memperbolehkan direktori di dalam folder project.
     */
    private function resolveTerminalCwd(string $current, string $command, string $baseDir): ?string
    {
        $target = trim(substr($command, 2));
        $target = trim($target, " \t\n\r\0\x0B\"'");

        if ($target === '' || $target === '~' || $target === '/') {
            return $baseDir;
        }

        $path = str_starts_with($target, '/')
            ? $target
            : rtrim(str_replace('\\', '/', $current), '/').'/'.$target;

        $normalized = $this->normalizeTerminalPath($path);

        if ($normalized === $baseDir) {
            return $baseDir;
        }
        if (! str_starts_with($normalized.'/', $baseDir.'/')) {
            return null;
        }
        if (! is_dir($normalized)) {
            return null;
        }

        return $normalized;
    }

    /**
     * Normalisasi path (resolve . dan ..) tanpa menyentuh filesystem.
     */
    private function normalizeTerminalPath(string $path): string
    {
        $isAbsolute = str_starts_with($path, '/');
        $stack = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if (! empty($stack)) {
                    array_pop($stack);
                }

                continue;
            }
            $stack[] = $part;
        }

        return ($isAbsolute ? '/' : '').implode('/', $stack);
    }

    /**
     * Menangani command helper server Node klien via web terminal:
     *
     *   ryaze-start [entry]   Jalankan server Node dengan port acak (3000-3400 / 8000-8100).
     *                         Entry opsional: nama file atau relative path di root project
     *                         (contoh: ryaze-start server.js / ryaze-start server/start.js).
     *                         Tanpa argumen: otomatis via ecosystem.config.js > npm start >
     *                         package.json main > server.js / index.js / app.js di root.
     *                         Server berjalan detached (tetap hidup setelah terminal ditutup),
     *                         log ditulis ke .app.log, dan .port + .proxy-host di-update agar
     *                         nginx meneruskan traffic domain utama ke server.
     *   ryaze-stop            Matikan server + hapus .port (traffic kembali ke static output).
     *   ryaze-status          Cek apakah server masih hidup dan di port berapa.
     *   ryaze-log             Tampilkan 40 baris terakhir .app.log.
     */
    private function handleNodeServerCommand(string $cmd, array $args, HostingProject $project, string $projectDir)
    {
        $subdomain = explode('.', $project->ryaze_domain)[0];
        // Masker path absolut ke bentuk yang aman ditampilkan.
        $mask = fn (string $text): string => str_replace($projectDir, '/'.$subdomain, str_replace('\\', '/', $text));

        $fail = fn (string $msg) => response()->json(['output' => $msg, 'exit_code' => 1, 'cwd' => $projectDir]);
        $ok = fn (string $msg) => response()->json(['output' => $msg, 'exit_code' => 0, 'cwd' => $projectDir]);

        // Framework 'node' kini dikelola panel (Aplikasi Node, runtime container
        // terpisah) — proses tidak lagi di-spawn dari PHP via terminal.
        if ($project->framework === 'node') {
            return $fail(
                "ℹ️  Aplikasi Node project ini kini dikelola panel.\n" .
                "   Gunakan halaman Hosting → Aplikasi untuk Start / Stop / Restart / Log / Re-deploy.\n" .
                "   Proses Node berjalan di container runtime terpisah — bukan dari terminal ini."
            );
        }

        // Validasi argumen ketat: maksimal satu, nama file sederhana (tanpa path/`.
        if (count($args) > 1) {
            return $fail('⛔ Format: '.$cmd.' [entry]. Hanya satu argumen yang diizinkan.');
        }
        $entry = null;
        if (! empty($args[0])) {
            $entry = $args[0];
            $segments = explode('/', $entry);
            $allValid = array_reduce($segments, fn ($ok, $s) => $ok && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $s), true);
            if (str_contains($entry, '\\') || in_array('..', $segments, true) || count($segments) > 8 || ! $allValid) {
                return $fail("⛔ Argumen '{$entry}' tidak valid. Gunakan nama file / relative path di dalam project (contoh: ryaze-start server.js atau ryaze-start server/start.js).");
            }
        }

        /** @var NodeServerService $srv */
        $srv = app(NodeServerService::class);

        switch ($cmd) {
            case 'ryaze-start':
                if (! in_array($project->framework, ['node', 'react', 'nextjs', 'vue'])) {
                    return $fail('⛔ ryaze-start hanya untuk project framework Node.js/SSR. Framework project ini: '.$project->framework);
                }

                // Server sudah hidup? Jangan double-start (dua prosses di .port akan
                // menimpa file port masing-masing → confusion proxy).
                $portFile = $projectDir.'/'.NodeServerService::PORT_FILE;
                $curPort = file_exists($portFile) ? (int) trim((string) @file_get_contents($portFile)) : null;
                if ($curPort && $srv->isPortListening('127.0.0.1', $curPort)) {
                    return $fail('⛔ Server masih berjalan di port '.$curPort.". Matikan dulu dengan: ryaze-stop\nKalau mau restart: ryaze-stop lalu ryaze-start.");
                }

                $port = $srv->pickFreePort();
                if (! $port) {
                    return $fail('⛔ Tidak ada port bebas di rentang '.NodeServerService::PORT_RANGES[0][0].'-'.NodeServerService::PORT_RANGES[0][1].' / '.NodeServerService::PORT_RANGES[1][0].'-'.NodeServerService::PORT_RANGES[1][1].'.');
                }

                $log = [];
                $result = null;
                if (! $srv->start($project, $projectDir, $entry, $port, $log, $result)) {
                    $out = implode("\n", $log);

                    return $fail($out === '' ? '⛔ Gagal menjalankan server. Cek: ryaze-log' : $out);
                }

                $host = $srv->detectProxyHost($projectDir);
                $out = implode("\n", $log)
                    ."\n✅ Server hidup di port {$port} (PID {$result['pid']})"
                    ."\n   Proxy nginx → {$host}:{$port}"
                    ."\n   URL: https://{$project->ryaze_domain}"
                    ."\n\nMatikan: ryaze-stop | Status: ryaze-status | Log: ryaze-log";

                Log::info('[NodeServer] Start project user '.$project->id.' oleh user '.Auth::id().": port {$port}");

                return $ok($mask($out));

            case 'ryaze-stop':
                $log = [];
                $result = null;
                $srv->stop($project, $projectDir, $log, $result);
                $out = implode("\n", $log);
                if (! empty($result['killed'])) {
                    $out .= "\n✅ Proses dihentikan: ".implode(', ', $result['killed'])."\nTraffic domain kembali ke static output (atau 502/404 kalau tidak ada static).";
                    Log::info('[NodeServer] Stop project user '.$project->id.' oleh user '.Auth::id());
                }

                return $ok(trim($out) === '' ? 'Tidak ada server berjalan.' : $mask($out));

            case 'ryaze-status':
                $log = [];
                $result = null;
                $running = $srv->status($project, $projectDir, $log, $result);
                $out = implode("\n", $log);
                $header = $result['port'] ? "Port tercatat: {$result['port']}" : 'Port tercatat: - (belum pernah start)';
                if ($running) {
                    return $ok($header."\n✅ Server berjalan (port {$result['port']}).".(count($result['pids']) ? "\n".implode("\n", $result['pids']) : ''));
                }

                return $ok($header."\n⛔ Server TIDAK berjalan.".(count($result['pids']) ? "\nAda proses yang masih hidup tapi tidak listen:"."\n".implode("\n", $result['pids']) : '')."\nStart ulang: ryaze-start");

            case 'ryaze-log':
                $logPath = $projectDir.'/'.NodeServerService::LOG_FILE;
                $lines = $srv->tailLines($logPath, 40);

                return $ok($mask(implode("\n", $lines)));
        }

        return $fail('⛔ Command tidak diketahui.');
    }

    /**
     * Lingkungan sanitasi untuk web terminal — turunkan seluruh environment
     * PHP, lalu buang kredensial & konfigurasi sensitif agar perintah yang
     * dijalankan user tidak pernah membaca sekret dari getenv($_ENV).
     */
    private function terminalEnv(): array
    {
        // getenv() tanpa argumen mengembalikan seluruh env (atau false pada SAPI tertentu)
        $env = getenv();
        if (! is_array($env)) {
            $env = [];
        }

        $sensitive = [
            'APP_KEY', 'APP_ENV', 'APP_DEBUG',
            'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE',
            'DB_USERNAME', 'DB_PASSWORD', 'DATABASE_URL',
            'REDIS_CLIENT', 'REDIS_PASSWORD', 'REDIS_HOST', 'REDIS_PORT',
            'BROADCAST_DRIVER', 'CACHE_DRIVER', 'QUEUE_CONNECTION',
            'SESSION_DRIVER', 'LOG_CHANNEL',
            'HASHIDS_SALT', 'PAYMENT_API_KEY', 'PAYMENT_MERCHANT_ID',
            'PAKASIR_API_KEY', 'TELEGRAM_BOT_TOKEN', 'CF_API_TOKEN',
        ];
        foreach ($sensitive as $key) {
            unset($env[$key]);
        }

        return $env;
    }

    /**
     * Jalankan perintah dengan timeout dan tetap kembalikan output parsial.
     */
    private function runTerminalCommand(array $command, string $cwd, int $timeout = 600, ?array $env = null): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        // Argv array → dieksekusi tanpa shell (execvp), isi $env direplace total.
        $process = proc_open($command, $descriptors, $pipes, $cwd, $env);
        if (! is_resource($process)) {
            return ['output' => 'Gagal menjalankan perintah.', 'exit_code' => 1, 'timed_out' => false];
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $start = microtime(true);

        while (true) {
            foreach ([1, 2] as $fd) {
                $chunk = stream_get_contents($pipes[$fd]);
                if ($chunk !== false && $chunk !== '') {
                    $output .= $chunk;
                }
            }

            $status = proc_get_status($process);
            if (! $status['running']) {
                break;
            }
            if ((microtime(true) - $start) > $timeout) {
                proc_terminate($process, 9);
                foreach ([1, 2] as $fd) {
                    $chunk = stream_get_contents($pipes[$fd]);
                    if ($chunk !== false && $chunk !== '') {
                        $output .= $chunk;
                    }
                }
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);

                return [
                    'output' => $output."\n\n⏱ Perintah dihentikan karena melebihi batas waktu ({$timeout}s).",
                    'exit_code' => 124,
                    'timed_out' => true,
                ];
            }

            usleep(50000);
        }

        $exitCode = proc_get_status($process)['exitcode'];
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return ['output' => $output, 'exit_code' => $exitCode, 'timed_out' => false];
    }

    public function subscription()
    {
        return view('pages.hosting.user.subscription');
    }

    public function billingHistory()
    {
        // Mengambil semua invoice/tagihan milik user yang sedang login
        $billings = HostingPayment::where('user_id', Auth::id())
            ->where('invoice_number', 'like', 'HST-INV-%')
            ->latest()
            ->paginate(15);

        return view('pages.hosting.user.billing', compact('billings'));
    }

    public function subscribe(Request $request)
    {
        $user = Auth::user();

        $request->validate([
            'plan' => 'required|in:free,starter,pro,business',
            'billing_cycle' => 'nullable|in:monthly,yearly',
        ]);

        $billingCycle = $request->billing_cycle ?? 'monthly';

        if ($user->hasActiveHostingSubscription()) {
            $activeBilling = $user->hostingBillings()->where('status', 'active')->where('next_due_date', '>', now())->latest()->first();
            if ($activeBilling && $activeBilling->plan === $request->plan && $activeBilling->billing_cycle === $billingCycle) {
                return back()->with('error', 'Anda sudah berlangganan paket ini.');
            }
        }
        $selectedPlan = $request->plan;
        $planConfig = User::hostingPlans()[$selectedPlan] ?? null;

        if (! $planConfig || ! ($planConfig['is_active'] ?? true)) {
            return back()->with('error', 'Paket yang Anda pilih saat ini sedang tidak tersedia atau dinonaktifkan.');
        }

        $planLimits = User::getPlanLimits($selectedPlan);
        $planPrice = User::getPlanPrice($selectedPlan, $billingCycle);

        $voucherFinalPrice = null;
        $voucherMessage = null;

        if ($request->filled('voucher_code')) {
            $voucher = Voucher::where('code', strtoupper(trim($request->voucher_code)))->first();
            if (! $voucher || ! $voucher->isValid()) {
                return back()->withInput()->with('error', 'Kode voucher tidak valid, kuota habis, atau sudah tidak berlaku.');
            }
            $voucherFinalPrice = $planPrice - $voucher->calculateDiscount($planPrice);
            $voucher->increment('uses');
            $voucherMessage = 'Voucher berhasil! Anda mendapatkan potongan harga.';
        }

        $invoiceAmount = isset($voucherFinalPrice) ? $voucherFinalPrice : $planPrice;

        $adminFeePercentage = (float) Setting::val('admin_fee_percentage', '0');
        if ($adminFeePercentage > 0 && $invoiceAmount > 0) {
            $adminFee = $invoiceAmount * ($adminFeePercentage / 100);
            $invoiceAmount += $adminFee;
        }

        $activeBilling = $user->hostingBillings()->where('status', 'active')->latest()->first();
        $oldPlanBaseStorage = $activeBilling ? (User::getPlanLimits($activeBilling->plan)['storage_mb'] ?? 1024) : 1024;
        $currentLimit = $user->hosting_storage_limit_mb ?? 1024;
        $extraStorage = max(0, $currentLimit - $oldPlanBaseStorage);

        if ($invoiceAmount <= 0) {
            // Activate immediately
            // Free plan: berlaku 10 tahun. Paid plan (gratis via voucher): berlaku 1 bulan.
            $isFree = ($selectedPlan === 'free');
            $newDueDate = $isFree ? now()->addYears(10) : ($billingCycle === 'yearly' ? now()->addYear() : now()->addMonth());

            if ($activeBilling) {
                // Nonaktifkan semua billing aktif lain agar tidak ada duplikat
                HostingBilling::where('user_id', $user->id)
                    ->where('status', 'active')
                    ->where('id', '!=', $activeBilling->id)
                    ->update(['status' => 'canceled']);

                $activeBilling->update([
                    'plan_name' => 'Paket '.ucfirst($selectedPlan),
                    'plan' => $selectedPlan,
                    'amount' => 0,
                    'billing_cycle' => $billingCycle,
                    'status' => 'active',
                    'next_due_date' => $newDueDate,
                ]);
            } else {
                HostingBilling::create([
                    'user_id' => $user->id,
                    'hosting_project_id' => null,
                    'plan_name' => 'Paket '.ucfirst($selectedPlan),
                    'plan' => $selectedPlan,
                    'amount' => 0,
                    'billing_cycle' => $billingCycle,
                    'status' => 'active',
                    'next_due_date' => $newDueDate,
                ]);
            }
            $user->update(['hosting_storage_limit_mb' => $planLimits['storage_mb'] + $extraStorage]);

            // Hapus tagihan unpaid sebelumnya jika ada
            HostingPayment::where('user_id', $user->id)->where('invoice_number', 'like', 'HST-INV-%')->where('status', 'unpaid')->delete();

            HostingPayment::create([
                'user_id' => $user->id, 'hosting_project_id' => null,
                'invoice_number' => 'HST-INV-'.strtoupper(uniqid()),
                'amount' => 0, 'status' => 'paid', 'payment_method' => $planPrice == 0 ? 'Free Plan' : 'Voucher',
                'paid_at' => now(), 'notes' => json_encode(['plan' => $selectedPlan, 'billing_cycle' => $billingCycle]),
            ]);

            // Aktifkan project yang tertahan sesuai kuota paket baru.
            $reactivation = app(\App\Services\HostingProjectReactivationService::class)
                ->reactivate($user, $selectedPlan, $planPrice == 0 ? 'Free Plan' : 'Voucher');

            $msg = $planPrice == 0 ? 'Paket Free berhasil diaktifkan secara instan!' : 'Voucher berhasil! Langganan Paket '.ucfirst($selectedPlan).' aktif secara gratis selama 1 '.($billingCycle === 'yearly' ? 'tahun' : 'bulan').'.';
            $msg .= ' '.$reactivation['reactivated'].' project diaktifkan.';
            if ($reactivation['deferred'] > 0) {
                $msg .= ' '.$reactivation['deferred'].' project tetap tidak aktif karena melebihi batas paket Anda.';
            }

            return back()->with('success', $msg);
        }

        // Kalau tidak gratis, buat tagihan
        $existingInvoice = HostingPayment::where('user_id', $user->id)
            ->where('invoice_number', 'like', 'HST-INV-%')->where('status', 'unpaid')->first();

        if (! $existingInvoice) {
            HostingPayment::create([
                'user_id' => $user->id, 'hosting_project_id' => null,
                'invoice_number' => 'HST-INV-'.strtoupper(uniqid()),
                'amount' => $invoiceAmount, 'status' => 'unpaid', 'notes' => json_encode(['plan' => $selectedPlan, 'billing_cycle' => $billingCycle]),
            ]);
        } else {
            $existingInvoice->update([
                'amount' => $invoiceAmount, 'invoice_number' => 'HST-INV-'.strtoupper(uniqid()), 'notes' => json_encode(['plan' => $selectedPlan, 'billing_cycle' => $billingCycle]),
            ]);
        }

        $msg = 'Tagihan Paket '.ucfirst($selectedPlan).' (Rp '.number_format($invoiceAmount, 0, ',', '.').') berhasil dibuat. Silakan selesaikan pembayaran.';
        if ($voucherMessage) {
            $msg = $voucherMessage.' '.$msg;
        }

        // Langsung arahkan ke halaman riwayat tagihan agar user
        // bisa langsung menyelesaikan pembayaran invoice barunya.
        return redirect()->route('user_hosting.billing')->with('success', $msg);
    }

    public function payWithWallet(Request $request)
    {
        $request->validate([
            'invoice_number' => 'required|string',
        ]);

        $user = Auth::user();
        $invoice = HostingPayment::where('invoice_number', $request->invoice_number)
            ->where('user_id', $user->id)
            ->where('status', 'unpaid')
            ->firstOrFail();

        $wallet = $user->wallet()->firstOrCreate(['user_id' => $user->id], ['balance' => 0]);

        if ($wallet->balance < $invoice->amount) {
            return back()->with('error', 'Saldo Wallet Anda tidak mencukupi untuk membayar tagihan ini.');
        }

        // Potong saldo
        $wallet->decrement('balance', $invoice->amount);

        // Catat transaksi wallet
        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'amount' => $invoice->amount,
            'type' => 'debit',
            'description' => 'Pembayaran Tagihan Hosting: '.$invoice->invoice_number,
            'status' => 'completed',
        ]);

        // Update status invoice
        $invoice->update([
            'status' => 'paid',
            'payment_method' => 'Wallet',
            'paid_at' => now(),
        ]);

        // Berikan komisi afiliasi (jika ada)
        if ($user->referred_by) {
            $referrer = $user->referrer;
            if ($referrer) {
                $commissionAmount = $invoice->amount * 0.10; // 10%

                AffiliateCommission::create([
                    'user_id' => $referrer->id,
                    'referred_user_id' => $user->id,
                    'amount' => $commissionAmount,
                    'description' => 'Pembayaran Langganan Hosting',
                    'status' => 'paid',
                ]);

                $referrerWallet = $referrer->wallet()->firstOrCreate(['user_id' => $referrer->id], ['balance' => 0]);
                $referrerWallet->increment('balance', $commissionAmount);

                WalletTransaction::create([
                    'wallet_id' => $referrerWallet->id,
                    'amount' => $commissionAmount,
                    'type' => 'credit',
                    'description' => 'Komisi Affiliate: Pembayaran Langganan Hosting',
                    'status' => 'completed',
                ]);

                $referrer->notify(new SystemNotification('Anda mendapatkan komisi afiliasi sebesar Rp '.number_format($commissionAmount, 0, ',', '.').' dari referal Anda.', 'success'));
            }
        }

        // Update atau buat langganan
        $billing = HostingBilling::where('user_id', $user->id)
            ->where('status', 'active')
            ->latest()
            ->first();

        $oldPlanBaseStorage = $billing ? (User::getPlanLimits($billing->plan)['storage_mb'] ?? 1024) : 1024;
        $currentLimit = $user->hosting_storage_limit_mb ?? 1024;
        $extraStorage = max(0, $currentLimit - $oldPlanBaseStorage);

        $selectedPlan = $invoice->notes;
        $billingCycle = 'monthly';

        $decodedNotes = json_decode($invoice->notes, true);
        if (is_array($decodedNotes)) {
            $selectedPlan = $decodedNotes['plan'] ?? 'starter';
            $billingCycle = $decodedNotes['billing_cycle'] ?? 'monthly';
        }

        $planLimits = User::getPlanLimits($selectedPlan);

        if ($billing) {
            // Nonaktifkan semua billing aktif lain agar tidak ada duplikat
            HostingBilling::where('user_id', $user->id)
                ->where('status', 'active')
                ->where('id', '!=', $billing->id)
                ->update(['status' => 'canceled']);

            // Jika billing sudah expired, mulai dari sekarang. Jika masih aktif, perpanjang dari tanggal jatuh tempo.
            $baseDate = Carbon::parse($billing->next_due_date)->isPast() ? now() : Carbon::parse($billing->next_due_date);
            $newDueDate = $billingCycle === 'yearly' ? $baseDate->addYear() : $baseDate->addMonth();
            $billing->update([
                'plan_name' => 'Paket '.ucfirst($selectedPlan),
                'plan' => $selectedPlan,
                'amount' => $invoice->amount,
                'billing_cycle' => $billingCycle,
                'status' => 'active',
                'next_due_date' => $newDueDate,
            ]);
        } else {
            $newDueDate = $billingCycle === 'yearly' ? now()->addYear() : now()->addMonth();
            HostingBilling::create([
                'user_id' => $user->id,
                'hosting_project_id' => null,
                'plan_name' => 'Paket '.ucfirst($selectedPlan),
                'plan' => $selectedPlan,
                'amount' => $invoice->amount,
                'billing_cycle' => $billingCycle,
                'next_due_date' => $newDueDate,
                'status' => 'active',
            ]);
        }

        // Update storage limit according to plan
        $user->update(['hosting_storage_limit_mb' => $planLimits['storage_mb'] + $extraStorage]);

        // Aktifkan project yang tertahan, dibatasi kuota paket baru agar
        // downgrade tidak menghidupkan semua project yang pernah disuspend.
        $reactivation = app(\App\Services\HostingProjectReactivationService::class)
            ->reactivate($user, $selectedPlan, 'Wallet');

        $message = 'Pembayaran langganan hosting ('.$invoice->invoice_number.') menggunakan saldo wallet berhasil. '
            . $reactivation['reactivated'] . ' project sedang disiapkan.';
        if ($reactivation['deferred'] > 0) {
            $message .= ' ' . $reactivation['deferred'] . ' project tetap tidak aktif karena melebihi batas paket Anda. '
                . 'Upgrade paket atau hapus sebagian project untuk mengaktifkannya.';
        }

        $user->notify(new SystemNotification($message, 'success'));

        return back()->with('success', 'Pembayaran berhasil menggunakan Saldo Wallet.');
    }

    public function deleteProject(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project)) {
            return $deny;
        }
        $subdomain = explode('.', $project->ryaze_domain)[0];
        $projectDir = hosting_clients_dir()."/{$subdomain}";

        // 1. Hapus Record DNS Cloudflare
        $this->deleteCloudflareDNS($project->ryaze_domain);

        // 1.5. Hentikan Proses Background (PM2 / Node)
        $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
        if (! $isWindows) {
            if ($project->dev_pid) {
                $pid = escapeshellarg($project->dev_pid);
                if (is_numeric($project->dev_pid)) {
                    exec("kill -9 {$pid} 2>/dev/null || true");
                } else {
                    exec("pm2 delete {$pid} 2>/dev/null || true");
                }
            }
            exec("pm2 delete \"prod_{$project->id}\" 2>/dev/null || true");
        }

        // 1b. Aplikasi Node (runtime terpisah) — stop via agent.
        // 'nextjs' SSR sekarang juga berjalan sebagai NodeApp runtime.
        if ($nodeApp = $project->nodeApp) {
            app(\App\Services\NodeAppService::class)->stop($nodeApp);
        }

        // 1c. Cabut akses SSH klien (container + port-forward) sebelum folder dihapus.
        app(\App\Services\SshClientService::class)->revokeByProject($project);

        // 2. Hapus Folder Root
        if (is_dir($projectDir)) {
            File::deleteDirectory($projectDir);
        }

        // 3. Hapus Record Database
        $projectName = $project->project_name;
        $project->delete();

        return redirect()->route('user_hosting.projects')->with('success', "Project '{$projectName}' berhasil dihapus sepenuhnya.");
    }

    private function deleteCloudflareDNS($domainName)
    {
        $apiToken = config('services.cloudflare.api_token');

        if (! $apiToken) {
            return;
        }

        $zoneName = explode('.', $domainName, 2)[1] ?? $domainName;
        $zoneId = config('services.cloudflare.zone_id');

        $zoneReq = Http::withToken($apiToken)->get('https://api.cloudflare.com/client/v4/zones', ['name' => $zoneName]);
        if ($zoneReq->successful() && ! empty($zoneReq->json('result'))) {
            $zoneId = $zoneReq->json('result.0.id');
        }

        if (! $zoneId) {
            return;
        }

        // Cari Record ID
        $response = Http::withToken($apiToken)
            ->get("https://api.cloudflare.com/client/v4/zones/{$zoneId}/dns_records", [
                'type' => 'CNAME',
                'name' => $domainName,
            ]);

        if ($response->successful() && ! empty($response->json('result'))) {
            $recordId = $response->json('result.0.id');
            // Hapus Record
            Http::withToken($apiToken)->delete("https://api.cloudflare.com/client/v4/zones/{$zoneId}/dns_records/{$recordId}");
        }
    }

    public function updateSettings(Request $request, $hashid)
    {
        $project = $this->getValidProject($hashid);
        if ($deny = $this->denyViewerWrite($project)) {
            return $deny;
        }
        $subdomain = explode('.', $project->ryaze_domain)[0];
        $projectDir = hosting_clients_dir()."/{$subdomain}";

        // Ambil data checkbox
        $maintenanceMode = $request->has('maintenance_mode');
        $forceHttps = $request->has('force_https');
        $underAttack = $request->has('is_under_attack');

        $blockedIps = trim($request->input('blocked_ips', ''));

        // 1. Terapkan Maintenance Mode (Membuat file .maintenance untuk dibaca Nginx)
        $maintenanceFile = "{$projectDir}/.maintenance";
        if ($maintenanceMode) {
            // Buat file penanda
            file_put_contents($maintenanceFile, "MAINTENANCE MODE ACTIVE\nFile ini digunakan oleh server Nginx sebagai penanda bahwa Maintenance Mode sedang aktif. Tolong jangan dihapus manual.");
            @chmod($maintenanceFile, 0660);
        } else {
            // Hapus file penanda jika dinonaktifkan
            if (file_exists($maintenanceFile)) {
                @unlink($maintenanceFile);
            }
        }

        // 1.5. Terapkan Rate Limit / Under Attack Mode (Membuat file .rate_limit untuk dibaca Nginx)
        $rateLimitFile = "{$projectDir}/.rate_limit";
        if ($underAttack) {
            file_put_contents($rateLimitFile, "UNDER ATTACK MODE ACTIVE\nFile ini digunakan oleh server Nginx sebagai penanda bahwa perlindungan Rate Limiting sedang aktif. Tolong jangan dihapus manual.");
            @chmod($rateLimitFile, 0660);
        } else {
            if (file_exists($rateLimitFile)) {
                @unlink($rateLimitFile);
            }
        }

        // 1.75. Terapkan WAF Blocked IPs
        $wafFile = "{$projectDir}/.waf_blocks";
        if (! empty($blockedIps)) {
            // Bersihkan input (hapus spasi ekstra)
            $ips = array_filter(array_map('trim', explode("\n", $blockedIps)));
            file_put_contents($wafFile, implode("\n", $ips));
            @chmod($wafFile, 0660);
        } else {
            if (file_exists($wafFile)) {
                @unlink($wafFile);
            }
        }

        // 2. Simpan konfigurasi ke Database
        $project->update([
            'maintenance_mode' => $maintenanceMode,
            'force_https' => $forceHttps,
            'is_under_attack' => $underAttack,
        ]);

        // Catat di Logs
        $project->deployments()->create([
            'status' => 'ready',
            'build_logs' => "> Pengaturan aplikasi diperbarui.\n> Maintenance Mode: ".($maintenanceMode ? 'ON' : 'OFF')."\n> Force HTTPS: ".($forceHttps ? 'ON' : 'OFF')."\n> Under Attack Mode: ".($underAttack ? 'ON' : 'OFF'),
        ]);

        return back()->with('success', 'Konfigurasi aplikasi berhasil diperbarui!');
    }

    private function checkDiskQuota($project, $additionalBytes = 0)
    {
        $user = Auth::user() ?? $project->user;
        $projects = HostingProject::where('user_id', $user->id)->get();
        $totalBytes = 0;

        foreach ($projects as $p) {
            $dir = $this->getProjectRootDir($p);
            if ($dir && is_dir($dir)) {
                $output = shell_exec('du -sb '.escapeshellarg($dir).' 2>/dev/null');
                if ($output) {
                    $parts = explode("\t", trim($output));
                    if (isset($parts[0])) {
                        $totalBytes += (int) $parts[0];
                    }
                }
            }
        }

        $totalBytes += $additionalBytes;

        // Shared Hosting: Limit global per akun (bukan per project)
        $limitBytes = in_array($user->role, ['superadmin', 'admin_hosting']) ? -1 : ($user->hosting_storage_limit_mb ?? 1024) * 1024 * 1024;

        if ($limitBytes !== -1 && $totalBytes > $limitBytes) {
            return false;
        }

        return true;
    }

    // ==========================================
    // BACKUP & RESTORE
    // ==========================================
    public function downloadBackup($hashid)
    {
        $project = $this->getValidProject($hashid);
        $subdomain = explode('.', $project->ryaze_domain)[0];
        $projectDir = hosting_clients_dir()."/{$subdomain}";

        if (! is_dir($projectDir)) {
            return back()->with('error', 'Direktori proyek tidak ditemukan.');
        }

        $zipFileName = $subdomain.'_backup_'.date('Y-m-d_H-i-s').'.zip';
        $zipFilePath = storage_path('app/backups/'.$zipFileName);

        if (! is_dir(storage_path('app/backups'))) {
            mkdir(storage_path('app/backups'), 0755, true);
        }

        $zip = new \ZipArchive;
        if ($zip->open($zipFilePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($projectDir),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($files as $name => $file) {
                if (! $file->isDir()) {
                    $filePath = $file->getRealPath();
                    $relativePath = substr($filePath, strlen($projectDir) + 1);
                    $zip->addFile($filePath, $relativePath);
                }
            }
            $zip->close();

            return response()->download($zipFilePath)->deleteFileAfterSend(true);
        } else {
            return back()->with('error', 'Gagal membuat file backup (ZIP).');
        }
    }

    public function uploadBackup(Request $request, $hashid)
    {
        $request->validate([
            'backup_file' => 'required|file|mimes:zip|max:512000', // Max 500MB
        ]);

        $project = $this->getValidProject($hashid);
        if ($denyWrite = $this->denyViewerWrite($project)) {
            return $denyWrite;
        }
        $subdomain = explode('.', $project->ryaze_domain)[0];
        $projectDir = hosting_clients_dir()."/{$subdomain}";

        if (! is_dir($projectDir)) {
            return back()->with('error', 'Direktori proyek tidak ditemukan.');
        }

        $zipFile = $request->file('backup_file');

        $zip = new \ZipArchive;
        if ($zip->open($zipFile->getRealPath()) === true) {
            // ── ANTIZIP-SLIP: pastikan setiap entry berada di dalam projectDir ──
            $baseDir = rtrim(str_replace('\\', '/', $projectDir), '/');
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = str_replace('\\', '/', $zip->getNameIndex($i));
                if (str_contains($entry, '..') || str_starts_with($entry, '/')) {
                    $zip->close();

                    return back()->with('error', 'Backup ditolak: ZIP mengandung path traversal.');
                }
                $dest = $baseDir.'/'.$entry;
                if ($entry !== '' && ! str_starts_with($dest, $baseDir.'/')) {
                    $zip->close();

                    return back()->with('error', 'Backup ditolak: ZIP berisi file di luar direktori project.');
                }
            }

            // Overwrite existing files
            $zip->extractTo($projectDir);
            $zip->close();

            return back()->with('success', 'Backup berhasil di-restore! File yang ada telah ditimpa.');
        } else {
            return back()->with('error', 'Gagal membuka file ZIP.');
        }
    }

    public function getServerStatus()
    {
        $status = ServerMonitorService::getStatus();

        return response()->json([
            'cpu' => [
                'load_1m' => $status['cpu']['load_1m'] ?? 0,
                'usage_percent' => $status['cpu']['usage_percent'] ?? 0,
            ],
            'ram' => [
                'percentage' => $status['ram']['percentage'] ?? 0,
            ],
            'status' => (($status['cpu']['load_1m'] ?? 0) > 80 || ($status['ram']['percentage'] ?? 0) > 90) ? 'heavy_load' : 'healthy',
        ]);
    }

    public function inviteTeamMember(Request $request, $hashid)
    {
        $project = HostingProject::findOrFail(Hashids::decode($hashid)[0]);

        if ($project->user_id !== Auth::id()) {
            return back()->with('error', 'Hanya pemilik project yang dapat mengundang anggota.');
        }

        $request->validate([
            'email' => 'required|email',
            'role' => 'required|in:viewer,editor',
        ]);

        $userToInvite = User::where('email', $request->email)->first();

        if (! $userToInvite) {
            return back()->with('error', 'Pengguna dengan email tersebut tidak terdaftar di Ryaze.');
        }

        if ($userToInvite->id === $project->user_id) {
            return back()->with('error', 'Anda tidak dapat mengundang diri sendiri.');
        }

        if ($project->teamMembers()->where('user_id', $userToInvite->id)->exists()) {
            return back()->with('error', 'Pengguna ini sudah menjadi anggota tim.');
        }

        $project->teamMembers()->attach($userToInvite->id, ['role' => $request->role]);

        return back()->with('success', 'Anggota tim berhasil ditambahkan.');
    }

    public function removeTeamMember($hashid, $userId)
    {
        $project = HostingProject::findOrFail(Hashids::decode($hashid)[0]);

        if ($project->user_id !== Auth::id()) {
            return back()->with('error', 'Hanya pemilik project yang dapat menghapus anggota.');
        }

        $project->teamMembers()->detach($userId);

        return back()->with('success', 'Akses anggota tim berhasil dicabut.');
    }

    private function getProjectRootDir($project)
    {
        $subdomain = explode('.', $project->ryaze_domain)[0];
        $baseDir = hosting_clients_dir()."/{$subdomain}";
        if (! is_dir($baseDir)) {
            @mkdir($baseDir, 0755, true);
            clearstatcache(true, $baseDir);
        }

        $real = realpath($baseDir);

        return $real !== false ? $real : $baseDir;
    }
}
