<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ArticleCategory;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class SettingController extends Controller
{
    public function index()
    {
        $settings = Setting::all()->pluck('value', 'key')->toArray();
        $articleCategories = ArticleCategory::orderBy('name')->get();

        return view('pages.admin.settings.index', compact('settings', 'articleCategories'));
    }

    /**
     * Kunci settings yang boleh ditulis lewat form admin. Key di luar daftar
     * ini (dan di luar key yang sudah ada di DB) diabaikan, supaya request
     * tidak bisa menyuntikkan setting arbitrer.
     */
    private const ALLOWED_KEYS = [
        '1panel_api_key', '1panel_url', 'admin_fee_percentage', 'available_frameworks',
        'blog_ai_auto_publish', 'blog_ai_category_id', 'blog_ai_enabled', 'blog_ai_frequency', 'blog_ai_topics',
        'contact_email', 'contact_whatsapp', 'enable_registration', 'google_analytics_id', 'maintenance_mode',
        'pakasir_server_key', 'payment_dana',
        'plan_business_active', 'plan_business_features', 'plan_business_max_projects', 'plan_business_price',
        'plan_business_price_yearly', 'plan_business_promo', 'plan_business_promo_yearly', 'plan_business_storage',
        'plan_free_active', 'plan_free_features', 'plan_free_max_projects', 'plan_free_storage',
        'plan_pro_active', 'plan_pro_features', 'plan_pro_max_projects', 'plan_pro_price', 'plan_pro_price_yearly',
        'plan_pro_promo', 'plan_pro_promo_yearly', 'plan_pro_storage',
        'plan_starter_active', 'plan_starter_features', 'plan_starter_max_projects', 'plan_starter_price',
        'plan_starter_price_yearly', 'plan_starter_promo', 'plan_starter_promo_yearly', 'plan_starter_storage',
        'profile_avatar', 'profile_bio', 'profile_location', 'profile_name', 'profile_title',
        'site_description', 'site_favicon', 'site_logo', 'site_name',
        'social_github', 'social_instagram', 'social_linkedin', 'wa_api_endpoint', 'wa_api_token',
    ];

    public function update(Request $request)
    {
        $request->validate([
            'site_logo'       => 'nullable|image|mimes:jpeg,png,jpg,webp,svg|max:2048',
            'site_favicon'    => 'nullable|image|mimes:jpeg,png,jpg,webp,svg,ico|max:2048',
            'profile_avatar'  => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $allowedKeys = array_unique(array_merge(
            self::ALLOWED_KEYS,
            Setting::pluck('key')->all()
        ));

        $data = collect($request->except(['_token', '_method']))
            ->only($allowedKeys)
            ->reject(fn ($value) => $value instanceof \Illuminate\Http\UploadedFile)
            ->all();

        // Handle file uploads
        foreach (['site_logo', 'site_favicon', 'profile_avatar'] as $fileField) {
            if ($request->hasFile($fileField)) {
                $data[$fileField] = $request->file($fileField)->store('settings', 'public');
            }
        }

        foreach ($data as $key => $value) {
            // Input checkbox dikirim sebagai array -> simpan sebagai teks satu baris.
            if (is_array($value)) {
                $value = collect($value)
                    ->filter(fn ($item) => is_scalar($item))
                    ->map(fn ($item) => trim((string) $item))
                    ->reject(fn ($item) => $item === '')
                    ->values()
                    ->implode("\n");
            }

            // Baris Storage & Maks. Project dibuat otomatis, jadi jangan disimpan lagi.
            if (is_string($value) && str_ends_with($key, '_features')) {
                $value = collect(explode("\n", $value))
                    ->map(fn ($line) => trim($line))
                    ->reject(fn ($line) => $line === '' || \App\Models\User::isAutoManagedFeature($line))
                    ->values()
                    ->implode("\n");
            }

            $data[$key] = $value;
        }

        foreach ($data as $key => $value) {
            Setting::updateOrCreate(
                ['key' => $key],
                ['value' => $value]
            );
            Cache::forget('setting_'.$key);
        }

        // Suspend projects for inactive plans
        $inactivePlans = [];
        $plans = ['free', 'starter', 'pro', 'business'];
        foreach ($plans as $plan) {
            $key = "plan_{$plan}_active";
            if (isset($data[$key]) && $data[$key] == '0') {
                $inactivePlans[] = $plan;
            }
        }

        if (! empty($inactivePlans)) {
            // Find users who have an active billing for an inactive plan
            $userIdsWithInactiveBilling = \App\Models\HostingBilling::whereIn('plan', $inactivePlans)
                ->where('status', 'active')
                ->pluck('user_id')
                ->toArray();

            // Find all users who now have NO active plan (e.g. they relied on the 'free' plan which is now disabled)
            $usersWithNoPlan = \App\Models\User::whereIn('role', ['user_hosting'])->get()->filter(function ($user) {
                return $user->getActivePlan() === null;
            })->pluck('id')->toArray();

            $userIdsToSuspend = array_unique(array_merge($userIdsWithInactiveBilling, $usersWithNoPlan));

            if (!empty($userIdsToSuspend)) {
                $projects = \App\Models\HostingProject::whereIn('user_id', $userIdsToSuspend)
                    ->whereIn('status', ['active', 'building'])
                    ->get();

                foreach ($projects as $project) {
                    $project->status = 'suspended';
                    $project->save();

                    $subdomain = explode('.', $project->ryaze_domain)[0];
                    $projectDir = function_exists('hosting_clients_dir') ? hosting_clients_dir()."/{$subdomain}" : storage_path("app/hosting_clients/{$subdomain}");
                    $suspendFile = "{$projectDir}/.suspended";

                    if (is_dir($projectDir)) {
                        @touch($suspendFile);
                        @chmod($suspendFile, 0660);
                    }

                    // Stop PM2 process untuk framework Node-based
                    if (in_array($project->framework, ['react', 'nextjs', 'vue', 'node'])) {
                        // Framework 'node'/'nextjs' (runtime container terpisah): stop via agent.
                        // 'nextjs' SSR sekarang juga berjalan sebagai NodeApp runtime.
                        if (in_array($project->framework, ['node', 'nextjs'], true) && ($nodeApp = $project->nodeApp)) {
                            app(\App\Services\NodeAppService::class)->stop($nodeApp);
                        } else {
                            $pm2Name = "prod_{$project->id}";
                            exec('pm2 delete ' . escapeshellarg($pm2Name) . ' 2>/dev/null || true');

                            if (! empty($project->dev_pid)) {
                                exec('pm2 delete ' . escapeshellarg((string) $project->dev_pid) . ' 2>/dev/null || true');
                            }

                            $project->update(['dev_pid' => null]);
                        }
                    }

                    $project->deployments()->create([
                        'status' => 'failed',
                        'build_logs' => '> SISTEM: Hosting disuspend otomatis karena paket langganan saat ini telah dinonaktifkan oleh administrator. Silakan upgrade ke paket yang tersedia.',
                    ]);
                }
            }
        }

        return redirect()->back()->with('success', 'Pengaturan berhasil diperbarui!');
    }
}
