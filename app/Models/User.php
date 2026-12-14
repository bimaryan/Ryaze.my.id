<?php

namespace App\Models;

use App\Notifications\CustomResetPassword;
use App\Notifications\CustomVerifyEmail;
use App\Traits\HasHashid;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'phone', 'password', 'role', 'status', 'login_attempts', 'locked_until', 'last_login_ip', 'last_login_at', 'hosting_storage_limit_mb', 'referral_code', 'referred_by', 'provider', 'google_id', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    use HasHashid;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_recovery_codes' => 'array',
        ];
    }

    // Relasi untuk melihat riwayat pesanan klien
    public function clientOrders()
    {
        return $this->hasMany(JokiOrder::class, 'client_id');
    }

    // Relasi untuk melihat proyek apa saja yang sedang dikerjakan admin/dev
    public function workerOrders()
    {
        return $this->hasMany(JokiOrder::class, 'worker_id');
    }

    public function hostingProjects()
    {
        return $this->hasMany(HostingProject::class, 'user_id');
    }

    public function sharedHostingProjects()
    {
        return $this->belongsToMany(HostingProject::class, 'hosting_project_users', 'user_id', 'project_id')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function hostingBillings()
    {
        return $this->hasMany(HostingBilling::class, 'user_id');
    }

    public function studentVerification()
    {
        return $this->hasOne(StudentVerification::class, 'user_id');
    }

    public function hostingDatabases()
    {
        return $this->hasMany(HostingDatabase::class, 'user_id');
    }

    public function hostingNosqlDatabases()
    {
        return $this->hasMany(HostingNosqlDatabase::class, 'user_id');
    }

    public function hostingPgsqlDatabases()
    {
        return $this->hasMany(HostingPgsqlDatabase::class, 'user_id');
    }

    public function hasActiveHostingSubscription()
    {
        return $this->getActivePlan() !== null;
    }

    public function hasActiveJokiSubscription()
    {
        // ... (bisa disesuaikan logicnya nanti jika ada langganan Joki)
        return false;
    }

    /**
     * Send the password reset notification.
     *
     * @param  string  $token
     * @return void
     */
    public function sendPasswordResetNotification($token)
    {
        $this->notify(new CustomResetPassword($token));
    }

    /**
     * Send the email verification notification.
     *
     * @return void
     */
    public function sendEmailVerificationNotification()
    {
        $this->notify(new CustomVerifyEmail);
    }

    public function articles()
    {
        return $this->hasMany(Article::class);
    }

    public function wallet()
    {
        return $this->hasOne(Wallet::class);
    }

    public function referrer()
    {
        return $this->belongsTo(User::class, 'referred_by');
    }

    public function referrals()
    {
        return $this->hasMany(User::class, 'referred_by');
    }

    public function affiliateCommissions()
    {
        return $this->hasMany(AffiliateCommission::class, 'user_id');
    }

    public static function planFeatureCatalog(): array
    {
        return \App\Services\PlanCatalog::planFeatureCatalog();
    }

    public static function planFeatureOptions(): array
    {
        return \App\Services\PlanCatalog::planFeatureOptions();
    }

    public static function storageLabel(int $storageMb): string
    {
        return \App\Services\PlanCatalog::storageLabel($storageMb);
    }

    public static function projectLabel(int $maxProjects): string
    {
        return \App\Services\PlanCatalog::projectLabel($maxProjects);
    }

    public static function isAutoManagedFeature(string $line): bool
    {
        return \App\Services\PlanCatalog::isAutoManagedFeature($line);
    }

    public static function buildPlanFeatures(int $storageMb, int $maxProjects, mixed $stored): array
    {
        return \App\Services\PlanCatalog::buildPlanFeatures($storageMb, $maxProjects, $stored);
    }

    public static function hostingPlans(): array
    {
        return \App\Services\PlanCatalog::hostingPlans();
    }

    public static function getPlanLimits(string $plan): array
    {
        return \App\Services\PlanCatalog::getPlanLimits($plan);
    }

    /**
     * Sinkronkan hosting_storage_limit_mb ke paket baru, mempertahankan
     * storage ekstra yang dibeli user (di luar base paket lama).
     * Satu-satunya tempat rumus ini hidup.
     */
    public function syncStorageLimitToPlan(string $plan, ?string $previousPlan = null): void
    {
        $oldBase = $previousPlan
            ? (static::getPlanLimits($previousPlan)['storage_mb'] ?? 1024)
            : 1024;
        $currentLimit = $this->hosting_storage_limit_mb ?? 1024;
        $extraStorage = max(0, $currentLimit - $oldBase);
        $newBase = static::getPlanLimits($plan)['storage_mb'] ?? 1024;

        $this->update(['hosting_storage_limit_mb' => $newBase + $extraStorage]);
    }

    public static function getPlanPricing(string $plan, string $billingCycle = 'monthly'): array
    {
        return \App\Services\PlanCatalog::getPlanPricing($plan, $billingCycle);
    }

    public static function getPlanPrice(string $plan, string $billingCycle = 'monthly'): int
    {
        return \App\Services\PlanCatalog::getPlanPrice($plan, $billingCycle);
    }
    /**
     * Get the currently active plan for the user.
     * Returns null if no active billing and the free plan is disabled.
     */
    public function getActivePlan(): ?string
    {
        if (in_array($this->role, ['superadmin', 'admin_hosting'])) {
            return 'business'; // Full access
        }

        $activeBilling = $this->hostingBillings()
            ->where('status', 'active')
            ->where('next_due_date', '>', now())
            ->latest()
            ->first();

        if ($activeBilling) {
            return $activeBilling->plan;
        }

        $freePlanActive = static::hostingPlans()['free']['is_active'] ?? false;
        return $freePlanActive ? 'free' : null;
    }

    /**
     * Get the max project count for the current user's plan.
     * Returns 0 if no active plan, -1 for unlimited.
     */
    public function getMaxProjects(): int
    {
        $plan = $this->getActivePlan();
        if ($plan === null) {
            return 0; // No active plan and free plan is disabled
        }

        return static::getPlanLimits($plan)['max_projects'] ?? 0;
    }

    /**
     * Check if user can create more projects.
     */
    public function canCreateMoreProjects(): bool
    {
        $max = $this->getMaxProjects();
        if ($max === -1) {
            return true;
        }

        return $this->hostingProjects()->count() < $max;
    }

    /**
     * Custom domain (tokoanda.com) dan subdomain dari domain sendiri
     * (blog.tokoanda.com) hanya untuk paket Pro & Business.
     *
     * Yang dikunci HANYA pembuatan hostname baru. Domain yang sudah ada tetap
     * bisa disambungkan, dilepas, dan dilayani supaya situs customer yang
     * sedang jalan tidak ikut mati kalau paketnya turun.
     */
    public function canManageCustomDomain(): array
    {
        $currentPlan = $this->getActivePlan();

        if ($currentPlan === null) {
            return [
                'allowed' => false,
                'message' => 'Anda tidak memiliki paket berlangganan aktif.',
            ];
        }

        if (in_array($currentPlan, static::customDomainPlans(), true)) {
            return ['allowed' => true, 'message' => ''];
        }

        $labels = collect(static::hostingPlans())
            ->only(static::customDomainPlans())
            ->map(fn ($plan) => $plan['label'])
            ->join(' atau ');

        return [
            'allowed' => false,
            'message' => 'Custom domain & subdomain hanya tersedia di paket '.$labels
                .'. Paket Anda saat ini belum mendukung, silakan upgrade.',
        ];
    }

    /** Paket yang boleh memakai custom domain & subdomain. */
    public static function customDomainPlans(): array
    {
        return [\App\Enums\HostingPlan::Pro->value, \App\Enums\HostingPlan::Business->value];
    }

    public function canCreateDatabase(string $type = 'mysql'): array
    {
        $currentPlan = $this->getActivePlan();

        if ($currentPlan === null) {
            return ['allowed' => false, 'message' => 'Anda tidak memiliki paket berlangganan aktif.'];
        }

        if ($currentPlan === 'free') {
            if ($type !== 'mysql') {
                return ['allowed' => false, 'message' => 'Paket Free hanya mendukung MySQL Database. Silakan upgrade ke Starter/Pro/Business untuk menggunakan '.strtoupper($type).'.'];
            }
            // Hanya cabang ini yang butuh hitungan — satu query exists().
            if (HostingDatabase::where('user_id', $this->id)->exists()) {
                return ['allowed' => false, 'message' => 'Paket Free hanya mengizinkan maksimal 1 MySQL Database. Silakan upgrade paket untuk membuat database lebih banyak.'];
            }
        }

        if ($currentPlan === 'starter') {
            if ($type === 'redis' || $type === 'nosql') {
                return ['allowed' => false, 'message' => 'Paket Starter tidak mendukung Redis/NoSQL Database. Silakan upgrade ke Pro atau Business.'];
            }
        }

        return ['allowed' => true, 'message' => ''];
    }
}
