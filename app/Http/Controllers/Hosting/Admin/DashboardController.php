<?php

namespace App\Http\Controllers\Hosting\Admin;

use App\Http\Controllers\Controller;
use App\Models\HostingDatabase;
use App\Models\HostingDeployment;
use App\Models\HostingPayment;
use App\Models\HostingProject;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Vinkla\Hashids\Facades\Hashids;

class DashboardController extends Controller
{
    public function index()
    {
        $stats = [
            'total_projects' => HostingProject::count(),
            'active_projects' => HostingProject::where('status', 'active')->count(),
            'total_clients' => User::whereHas('hostingProjects')->count(),
            'total_databases' => HostingDatabase::count(),
            'pending_billing' => HostingPayment::where('status', 'unpaid')->where('invoice_number', 'like', 'HST-INV-%')->count(),
            'building_now' => HostingProject::where('status', 'building')->count(),
            'action_required' => HostingProject::whereIn('status', ['unpaid', 'error', 'suspended'])->count(),
        ];
        // Charts Data
        // 1. Bar Chart: Proyek Baru (6 Bulan Terakhir)
        $months = [];
        $newProjects = [];
        for ($i = 5; $i >= 0; $i--) {
            $date = Carbon::now()->startOfMonth()->subMonths($i);
            $months[] = $date->translatedFormat('M Y');
            $newProjects[] = HostingProject::whereMonth('created_at', $date->month)->whereYear('created_at', $date->year)->count();
        }
        $chartNewProjects = [
            'labels' => $months,
            'series' => $newProjects,
        ];

        // 2. Pie Chart: Status Proyek
        $statusCount = HostingProject::selectRaw('status, count(*) as count')->groupBy('status')->pluck('count', 'status')->toArray();
        $chartProjectStatus = [
            'labels' => array_keys($statusCount),
            'series' => array_values($statusCount),
        ];

        // 3. Line Chart: Tren Tagihan Terbayar (6 Bulan Terakhir)
        $paidBillings = [];
        for ($i = 5; $i >= 0; $i--) {
            $date = Carbon::now()->startOfMonth()->subMonths($i);
            $paidBillings[] = HostingPayment::where('status', 'paid')
                ->whereMonth('paid_at', $date->month)
                ->whereYear('paid_at', $date->year)
                ->sum('amount');
        }
        $chartBillings = [
            'labels' => $months,
            'series' => $paidBillings,
        ];

        return view('pages.hosting.admin.index', compact('stats', 'chartNewProjects', 'chartProjectStatus', 'chartBillings'));
    }

    // 2. Halaman Membutuhkan Tindakan
    public function pending()
    {
        $projects = HostingProject::with(['client', 'billing', 'deployments' => fn ($q) => $q->latest()->limit(1)])
            ->whereIn('status', ['unpaid', 'error', 'suspended'])
            ->latest()
            ->paginate(15);

        return view('pages.hosting.admin.pending', compact('projects'));
    }

    // 3. Halaman Deploy Terbaru
    public function deployments()
    {
        $deployments = HostingDeployment::with('project.client')
            ->latest()
            ->paginate(20);

        return view('pages.hosting.admin.deployments', compact('deployments'));
    }

    // 4. Halaman Semua Project
    public function projects()
    {
        $projects = HostingProject::with(['client', 'billing'])
            ->latest()
            ->paginate(15);

        return view('pages.hosting.admin.projects', compact('projects'));
    }

    public function databases()
    {
        $usersWithDatabases = User::where(function ($q) {
            $q->has('hostingDatabases')
                ->orHas('hostingNosqlDatabases')
                ->orHas('hostingPgsqlDatabases');
        })
            ->with(['hostingDatabases', 'hostingNosqlDatabases', 'hostingPgsqlDatabases'])
            ->latest()
            ->paginate(15);

        $usersWithDatabases->getCollection()->transform(function ($user) {
            // Priority: MySQL > PgSQL > NoSQL to get the general credentials
            $firstDb = $user->hostingDatabases->first()
                    ?? $user->hostingPgsqlDatabases->first()
                    ?? $user->hostingNosqlDatabases->first();

            if ($firstDb) {
                $user->db_username = $firstDb->db_username;
                $user->db_host = $firstDb->host ?? 'localhost';
                $user->db_port = $firstDb->port ?? 3306;
                try {
                    $user->db_password_decrypted = Crypt::decryptString($firstDb->db_password);
                } catch (\Exception $e) {
                    $user->db_password_decrypted = $firstDb->db_password;
                }
            }

            return $user;
        });

        $users = User::select('id', 'name', 'email')->orderBy('name')->get();

        return view('pages.hosting.admin.databases', compact('usersWithDatabases', 'users'));
    }

    // 6. Halaman Storage (Penyimpanan Akun)
    public function storage()
    {
        $users = User::whereHas('hostingProjects')
            ->with(['hostingProjects.domains'])
            ->withCount('hostingProjects')
            ->orderBy('hosting_storage_limit_mb', 'desc')
            ->paginate(15);

        return view('pages.hosting.admin.storage', compact('users'));
    }

    public function updateStorage(Request $request, $hashid)
    {
        $request->validate([
            'storage_limit_mb' => 'required|integer|min:100',
        ]);

        $user = User::findOrFail(Hashids::decode($hashid)[0]);
        $user->update(['hosting_storage_limit_mb' => $request->storage_limit_mb]);

        return back()->with('success', "Limit penyimpanan klien '{$user->name}' berhasil diperbarui.");
    }

    public function storeDatabase(Request $request)
    {
        $user = User::findOrFail($request->user_id);
        $existingDb = HostingDatabase::where('user_id', $user->id)->first();

        if ($existingDb) {
            $request->validate([
                'user_id' => 'required|exists:users,id',
                'db_name' => 'required|string|alpha_dash|max:15',
            ]);

            $prefix = 'ryz_'.$user->id.'_';
            $cleanDbName = $prefix.strtolower(trim($request->db_name));
            $cleanUsername = $existingDb->db_username;
            try {
                $dbPassword = Crypt::decryptString($existingDb->db_password);
            } catch (\Exception $e) {
                return back()->with('error', 'Gagal mendekripsi password database lama. Silakan hapus database lama atau hubungi teknisi.');
            }
        } else {
            $request->validate([
                'user_id' => 'required|exists:users,id',
                'db_name' => 'required|string|alpha_dash|max:15',
                'db_username' => 'required|string|alpha_dash|max:15',
                'db_password' => 'required|string|max:32',
            ]);

            $prefix = 'ryz_'.$user->id.'_';
            $cleanDbName = $prefix.strtolower(trim($request->db_name));
            $cleanUsername = $prefix.strtolower(trim($request->db_username));
            $dbPassword = $prefix.trim($request->db_password);
        }

        if (HostingDatabase::where('db_name', $cleanDbName)->exists()) {
            return back()->with('error', 'Nama database "'.$cleanDbName.'" sudah digunakan.');
        }

        $rootPass = config('services.panel_mysql.root_password');
        $mysqlHost = config('services.panel_mysql.host');

        if (! $rootPass) {
            return back()->with('error', 'Konfigurasi Root MySQL belum diatur oleh Admin.');
        }

        try {
            $pdo = new \PDO("mysql:host={$mysqlHost};port=3306", 'root', $rootPass);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

            $pdo->exec("CREATE DATABASE IF NOT EXISTS `$cleanDbName`");
            $quotedPassword = $pdo->quote($dbPassword);
            $pdo->exec("CREATE USER IF NOT EXISTS '$cleanUsername'@'%' IDENTIFIED BY $quotedPassword");

            // Update password in case user already exists
            $pdo->exec("ALTER USER '$cleanUsername'@'%' IDENTIFIED BY $quotedPassword");

            $pdo->exec("GRANT ALL PRIVILEGES ON `$cleanDbName`.* TO '$cleanUsername'@'%'");
            $pdo->exec('FLUSH PRIVILEGES');
        } catch (\PDOException $e) {
            return back()->with('error', 'Gagal membuat database: '.$e->getMessage());
        }

        // Update password for other databases that might share this username
        HostingDatabase::where('db_username', $cleanUsername)->update([
            'db_password' => Crypt::encryptString($dbPassword),
        ]);

        HostingDatabase::create([
            'user_id' => $user->id,
            'db_name' => $cleanDbName,
            'db_username' => $cleanUsername,
            'db_password' => Crypt::encryptString($dbPassword),
            'host' => $mysqlHost,
        ]);

        return back()->with('success', 'Database '.$cleanDbName.' berhasil dibuat untuk klien!');
    }

    public function destroyDatabase($hashid)
    {
        $decoded = Hashids::decode($hashid);
        if (empty($decoded)) {
            abort(404);
        }

        $database = HostingDatabase::findOrFail($decoded[0]);

        $rootPass = config('services.panel_mysql.root_password');
        $mysqlHost = config('services.panel_mysql.host', '1Panel-mysql-KZAi');

        if (! $rootPass) {
            return back()->with('error', 'Konfigurasi MySQL panel belum diatur, database tidak dapat dihapus dari server.');
        }

        try {
            $pdo = new \PDO("mysql:host={$mysqlHost};port=3306", 'root', $rootPass);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

            $pdo->exec("DROP DATABASE IF EXISTS `$database->db_name`");

            // Check if there are other databases using this username
            $otherDatabasesUsingSameUsername = HostingDatabase::where('db_username', $database->db_username)
                ->where('id', '!=', $database->id)
                ->exists();

            if (! $otherDatabasesUsingSameUsername) {
                $pdo->exec("DROP USER IF EXISTS '$database->db_username'@'%'");
            }

            $pdo->exec('FLUSH PRIVILEGES');
        } catch (\PDOException $e) {
            \Log::error('Gagal hapus DB di server MySQL: '.$e->getMessage());

            return back()->with('error', 'Database gagal dihapus di server. Silakan coba lagi.');
        }

        $database->delete();

        return back()->with('success', 'Database berhasil dihapus!');
    }

    public function suspendProject(Request $request, $hashid)
    {
        $project = HostingProject::findOrFail(Hashids::decode($hashid)[0]);
        $project->update(['status' => 'suspended']);

        $subdomain = explode('.', $project->ryaze_domain)[0];
        $projectDir = hosting_clients_dir()."/{$subdomain}";

        // Buat file marker agar Nginx 503
        $filePath = "{$projectDir}/.suspended";
        @touch($filePath);
        @chmod($filePath, 0660);

        // Stop PM2 process untuk framework Node-based (React, Vue, Next.js, Node)
        if (in_array($project->framework, ['react', 'nextjs', 'vue', 'node'])) {
            // Framework 'node'/'nextjs' (runtime container terpisah): stop via agent.
            // 'nextjs' SSR sekarang berjalan sebagai NodeApp runtime.
            if (in_array($project->framework, ['node', 'nextjs'], true) && ($nodeApp = $project->nodeApp)) {
                app(\App\Services\NodeAppService::class)->stop($nodeApp);
            } else {
                $pm2Name = 'prod_' . (int) $project->id;
                $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';

                if ($isWindows) {
                    exec('pm2 delete ' . escapeshellarg($pm2Name) . ' 2>nul');
                } else {
                    exec("docker exec -u root 1Panel-php8-aJQI sh -c 'pm2 delete {$pm2Name} 2>/dev/null || true'");
                }

                if (! empty($project->dev_pid) && preg_match('/^[A-Za-z0-9._-]+$/', (string) $project->dev_pid)) {
                    if ($isWindows) {
                        exec('pm2 delete ' . escapeshellarg((string) $project->dev_pid) . ' 2>nul');
                    } else {
                        exec("docker exec -u root 1Panel-php8-aJQI sh -c 'pm2 delete {$project->dev_pid} 2>/dev/null || true'");
                    }
                }

                $project->update(['dev_pid' => null]);
            }
        }

        return back()->with('success', "Project '{$project->project_name}' telah disuspend.");
    }

    public function activateProject(Request $request, $hashid)
    {
        $project = HostingProject::findOrFail(Hashids::decode($hashid)[0]);
        $project->update(['status' => 'active']);

        $subdomain = explode('.', $project->ryaze_domain)[0];
        $projectDir = hosting_clients_dir()."/{$subdomain}";
        $filePath = "{$projectDir}/.suspended";

        // Hapus file marker agar Nginx kembali normal
        if (file_exists($filePath)) {
            @chmod($filePath, 0666);
            @unlink($filePath);
        }

        // Restart PM2 process untuk framework Node-based
        if (in_array($project->framework, ['react', 'nextjs', 'vue', 'node']) && is_dir($projectDir)) {
            // Framework 'node'/'nextjs' (runtime container terpisah): start via agent.
            // 'nextjs' SSR sekarang berjalan sebagai NodeApp runtime.
            if (in_array($project->framework, ['node', 'nextjs'], true) && ($nodeApp = $project->nodeApp)) {
                app(\App\Services\NodeAppService::class)->start($nodeApp);
            } else {
                $pm2Name = "prod_{$project->id}";
                $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
                $port = (int) ($project->settings['port'] ?? 3000);

                // Cari file .port untuk ambil port yang tersimpan
                $portFile = "{$projectDir}/.port";
                if (file_exists($portFile)) {
                    $port = (int) trim(file_get_contents($portFile));
                }

                if ($isWindows) {
                    $ecosystemFile = "{$projectDir}/.ryaze-pm2.js";
                    if (file_exists($ecosystemFile)) {
                        exec('cd /D ' . escapeshellarg($projectDir) . ' && npx pm2 start .ryaze-pm2.js');
                    }
                } else {
                    $ecosystemFile = "{$projectDir}/.ryaze-pm2.js";
                    // Subdomain hanya boleh berisi huruf/angka/- sebelum masuk shell.
                    if (file_exists($ecosystemFile) && preg_match('/^[a-z0-9-]+$/', $subdomain)) {
                        exec("docker exec -u root 1Panel-php8-aJQI sh -c 'cd /clients/{$subdomain} && pm2 start .ryaze-pm2.js'");
                    }
                }
            }
        }

        return back()->with('success', "Project '{$project->project_name}' berhasil diaktifkan.");
    }

    /**
     * Hapus project beserta relasi (cascade dari DB).
     */
    public function destroyProject(Request $request, $hashid)
    {
        $decoded = Hashids::decode($hashid);
        if (empty($decoded)) {
            abort(404);
        }

        $project = HostingProject::findOrFail($decoded[0]);
        $projectName = $project->project_name;

        // Hapus Record DNS Cloudflare
        $this->deleteCloudflareDNS($project->ryaze_domain);

        // Cabut akses SSH klien (container + port-forward) sebelum folder dihapus.
        app(\App\Services\SshClientService::class)->revokeByProject($project);

        // Hapus folder server (opsional, sesuaikan path)
        $subdomain = explode('.', $project->ryaze_domain)[0];
        $projectDir = hosting_clients_dir()."/{$subdomain}";
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $projectDir = substr(base_path(), 0, 2).str_replace('/', '\\', $projectDir);
        }
        if (is_dir($projectDir)) {
            File::deleteDirectory($projectDir);
        }

        $project->delete();

        return back()->with('success', "Project '{$projectName}' berhasil dihapus.");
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
}
