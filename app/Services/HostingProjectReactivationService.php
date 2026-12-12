<?php

namespace App\Services;

use App\Jobs\AutoDeployProject;
use App\Models\HostingProject;
use App\Models\User;

class HostingProjectReactivationService
{
    /**
     * Activate suspended / unpaid projects after a successful hosting payment,
     * while respecting the project quota of the plan that was just purchased.
     *
     * A downgrade must NOT bring every previously suspended project back online:
     * only as many projects as the new plan allows are reactivated. The rest stay
     * suspended until the user upgrades, deletes a project, or activates it manually.
     *
     * @param  User   $user    Owner of the projects
     * @param  string $plan    Plan from the paid invoice (free|starter|pro|business)
     * @param  string $method  Payment method, used in deployment logs
     * @return array{reactivated: int, deferred: int} Counts of processed and skipped projects
     */
    public function reactivate(User $user, string $plan, string $method = 'Sistem'): array
    {
        $maxProjects = User::getPlanLimits($plan)['max_projects'] ?? 0;

        // Projects already running occupy a slot. 'building' is counted too because
        // the deploy job will flip it to 'active' shortly.
        $occupied = HostingProject::where('user_id', $user->id)
            ->whereIn('status', ['active', 'building'])
            ->count();

        // -1 means unlimited (business plan).
        $slots = $maxProjects === -1 ? PHP_INT_MAX : max(0, $maxProjects - $occupied);

        // Suspended projects are preferred over never-built ones, and older projects
        // win over newer ones. Ordering by id keeps the choice deterministic.
        $projects = HostingProject::where('user_id', $user->id)
            ->whereIn('status', ['unpaid', 'suspended'])
            ->orderByRaw("CASE WHEN status = 'suspended' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get();

        $reactivated = 0;

        foreach ($projects as $project) {
            if ($slots <= 0) {
                break;
            }

            if ($project->status === 'suspended') {
                $subdomain = explode('.', $project->ryaze_domain)[0];
                $suspendFile = hosting_clients_dir() . "/{$subdomain}/.suspended";
                if (file_exists($suspendFile)) {
                    @unlink($suspendFile);
                }

                $project->update(['status' => 'active']);
                $project->deployments()->create([
                    'status'    => 'ready',
                    'build_logs' => "> SISTEM: Project aktif kembali setelah pembayaran diterima via {$method}.",
                ]);
            } else {
                $isTemplate = $project->source_type === 'template';

                $project->update(['status' => 'building']);
                $project->deployments()->create([
                    'status'     => 'queued',
                    'build_logs' => $isTemplate
                        ? "> Pembayaran via {$method} diterima!\n> Memulai build pipeline...\n> Mengambil template starter code...\n> Menyiapkan environment " . strtoupper($project->framework) . '...'
                        : "> Pembayaran via {$method} diterima!\n> Memulai build pipeline...\n> Mengambil repository dari " . $project->repo_source . "\n> Branch: " . $project->branch . "\n> Menyiapkan environment " . strtoupper($project->framework) . '...',
                ]);

                AutoDeployProject::dispatch($project);
            }

            $slots--;
            $reactivated++;
        }

        return [
            'reactivated' => $reactivated,
            'deferred'    => $projects->count() - $reactivated,
        ];
    }
}
