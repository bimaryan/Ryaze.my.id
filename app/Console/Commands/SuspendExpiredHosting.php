<?php

namespace App\Console\Commands;

use App\Models\HostingBilling;
use App\Models\HostingPayment;
use App\Models\HostingProject;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SuspendExpiredHosting extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hosting:suspend-expired
                            {--dry-run : Pratinjau tanpa men-suspend atau mengubah database}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Suspend hosting projects that have passed their due date';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $now = Carbon::now();

        $this->info(($dryRun ? '[DRY-RUN] ' : '').'Memulai pengecekan hosting expired...');

        // Status enum hosting_billings: active | past_due | canceled.
        // Urutkan dari next_due_date terbaru agar invoice unpaid memakai paket terakhir user.
        $expiredBillings = HostingBilling::with('user')
            ->where('next_due_date', '<=', $now)
            ->whereIn('status', ['active', 'past_due'])
            ->orderByDesc('next_due_date')
            ->orderByDesc('id')
            ->get();

        $count = 0;
        $processedUsers = [];

        foreach ($expiredBillings as $billing) {
            $user = $billing->user;
            if (! $user) {
                continue;
            }

            // Superadmin & admin_hosting tidak boleh disuspend
            if (in_array($user->role, ['superadmin', 'admin_hosting'], true)) {
                continue;
            }

            // Cek apakah user memiliki langganan lain yang masih aktif & belum jatuh tempo
            $hasActiveBilling = HostingBilling::where('user_id', $user->id)
                ->where('id', '!=', $billing->id)
                ->where('status', 'active')
                ->where('next_due_date', '>', $now)
                ->exists();

            if ($hasActiveBilling) {
                // Tandai billing lama yang sudah tertimpa sebagai past_due saja tanpa suspend project aktif
                if (! $dryRun && $billing->status !== 'past_due') {
                    $billing->update(['status' => 'past_due']);
                }

                continue;
            }

            // Tandai tagihan yang jatuh tempo sebagai past_due
            if ($billing->status !== 'past_due') {
                if ($dryRun) {
                    $this->line("  [DRY-RUN] Billing #{$billing->id} ({$user->email}, plan={$billing->plan}, due={$billing->next_due_date}) -> past_due");
                } else {
                    $billing->update(['status' => 'past_due']);
                }

                // Generate tagihan baru jika bukan paket free (hanya sekali per user)
                if (! isset($processedUsers[$user->id]) && strtolower($billing->plan) !== 'free') {
                    $planPrice = User::getPlanPrice($billing->plan);
                    if ($planPrice > 0) {
                        $existingUnpaid = HostingPayment::where('user_id', $user->id)
                            ->where('status', 'unpaid')
                            ->exists();

                        if (! $existingUnpaid) {
                            if ($dryRun) {
                                $this->line("  [DRY-RUN] Buat invoice unpaid untuk {$user->email} (plan={$billing->plan}, amount={$planPrice})");
                            } else {
                                HostingPayment::create([
                                    'user_id' => $user->id,
                                    'hosting_project_id' => null,
                                    'invoice_number' => 'HST-INV-'.strtoupper(uniqid()),
                                    'amount' => $planPrice,
                                    'status' => 'unpaid',
                                    'notes' => $billing->plan,
                                ]);
                            }
                        }
                    }
                }
            }

            // Hindari memproses suspend project user yang sama dua kali dalam satu run
            if (isset($processedUsers[$user->id])) {
                continue;
            }
            $processedUsers[$user->id] = true;

            $projects = HostingProject::where('user_id', $user->id)
                ->where('status', 'active')
                ->get();

            foreach ($projects as $project) {
                if ($dryRun) {
                    $this->line("  [DRY-RUN] Project {$project->project_name} ({$project->ryaze_domain}, user={$user->email}) akan disuspend.");
                    $count++;

                    continue;
                }

                // Ubah status ke suspended
                $project->status = 'suspended';
                $project->save();

                // Buat file .suspended di root directory (Nginx akan mendeteksinya)
                $subdomain = explode('.', $project->ryaze_domain)[0];
                $projectDir = hosting_clients_dir()."/{$subdomain}";
                if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                    $projectDir = substr(base_path(), 0, 2).str_replace('/', '\\', $projectDir);
                }
                $suspendFile = "{$projectDir}/.suspended";

                if (is_dir($projectDir)) {
                    @touch($suspendFile);
                    @chmod($suspendFile, 0660);
                }

                // Stop proses runtime untuk framework Node-based
                if (in_array($project->framework, ['react', 'nextjs', 'vue', 'node'], true)) {
                    // Framework 'node'/'nextjs' (runtime container terpisah): stop via agent.
                    if (in_array($project->framework, ['node', 'nextjs'], true) && ($nodeApp = $project->nodeApp)) {
                        try {
                            app(\App\Services\NodeAppService::class)->stop($nodeApp);
                        } catch (\Throwable $e) {
                            Log::warning("[SuspendExpiredHosting] Gagal menghentikan NodeApp untuk project #{$project->id}: ".$e->getMessage());
                        }
                    }

                    // Legacy PM2 dev/prod process (react/vue, atau nextjs lama belum dimigrasi)
                    if (in_array($project->framework, ['react', 'vue'], true) || ! $project->nodeApp) {
                        $pm2Name = 'prod_' . (int) $project->id;
                        exec('pm2 delete ' . escapeshellarg($pm2Name) . ' 2>/dev/null || true');

                        if (! empty($project->dev_pid)) {
                            exec('pm2 delete ' . escapeshellarg((string) $project->dev_pid) . ' 2>/dev/null || true');
                        }

                        $project->update(['dev_pid' => null]);
                    }
                }

                // Catat log deployment & aplikasi
                $project->deployments()->create([
                    'status' => 'failed',
                    'build_logs' => '> SISTEM: Hosting disuspend otomatis karena tagihan langganan akun melewati batas waktu pembayaran.',
                ]);

                Log::info("[SuspendExpiredHosting] Project disuspend: {$project->project_name} ({$project->ryaze_domain})", [
                    'project_id' => $project->id,
                    'user_id' => $user->id,
                    'billing_id' => $billing->id,
                ]);

                $count++;
                $this->info("Project {$project->project_name} disuspend.");
            }
        }

        $this->info(($dryRun ? '[DRY-RUN] ' : '')."Selesai. Total {$count} project disuspend.");

        return 0;
    }
}
