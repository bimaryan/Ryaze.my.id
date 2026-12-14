<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;


class HostingProject extends Model
{
    use \App\Traits\HasHashid;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_BUILDING = 'building';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_ERROR = 'error';
    public const STATUS_UNPAID = 'unpaid';

    protected $fillable = [
        'user_id', 'project_name', 'framework', 'repo_source',
        'branch', 'source_type', 'ryaze_domain', 'custom_domain', 'status', 'maintenance_mode', 'force_https', 'storage_limit_mb', 'is_under_attack', 'dev_mode', 'dev_port', 'dev_pid',
        'nginx_custom', 'nginx_status', 'nginx_error', 'nginx_applied_at',
    ];

    protected $casts = [
        'maintenance_mode' => 'boolean',
        'force_https' => 'boolean',
        'is_under_attack' => 'boolean',
        'dev_mode' => 'boolean',
    ];

    // Alias Hash ID untuk URL yang elegan
    

    // Pemilik Proyek
    public function client()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    // Riwayat Deploy
    public function deployments()
    {
        return $this->hasMany(HostingDeployment::class)->orderBy('created_at', 'desc');
    }

    // Aplikasi Node (framework 'node', dikelola panel via runtime container)
    public function nodeApp()
    {
        return $this->hasOne(\App\Models\NodeApp::class);
    }

    public function payments()
    {
        return $this->hasMany(HostingPayment::class)->orderBy('created_at', 'desc');
    }

    // Variabel .env
    public function environments()
    {
        return $this->hasMany(HostingEnvironment::class);
    }

    // Info Tagihan/Langganan (Sekarang per-akun, di-join lewat user_id)
    public function billing()
    {
        return $this->hasOne(HostingBilling::class, 'user_id', 'user_id')->latestOfMany();
    }

    public function domains()
    {
        return $this->hasMany(HostingDomain::class, 'project_id');
    }

    public function teamMembers()
    {
        return $this->belongsToMany(User::class, 'hosting_project_users', 'project_id', 'user_id')
                    ->withPivot('role')
                    ->withTimestamps();
    }

    public function crons()
    {
        return $this->hasMany(HostingCron::class, 'project_id');
    }

    /** Subdomain platform (bagian pertama ryaze_domain). */
    public function subdomain(): string
    {
        return explode('.', (string) $this->ryaze_domain)[0];
    }

    /** Direktori project di hosting_clients_dir. Satu-satunya sumber path ini. */
    public function projectDir(): string
    {
        return hosting_clients_dir() . '/' . $this->subdomain();
    }

    public function suspendFilePath(): string
    {
        return $this->projectDir() . '/.suspended';
    }

    /** Buat marker .suspended (Nginx membalas 503 selama marker ada). */
    public function markSuspendedOnDisk(): void
    {
        $dir = $this->projectDir();
        if (is_dir($dir)) {
            @touch($this->suspendFilePath());
            @chmod($this->suspendFilePath(), 0660);
        }
    }

    /** Hapus marker .suspended. */
    public function clearSuspendedFromDisk(): void
    {
        $file = $this->suspendFilePath();
        if (file_exists($file)) {
            @unlink($file);
        }
    }

    /** True bila $user hanya berhak melihat (role viewer) pada project ini — tidak boleh menulis. */
    public function isViewerOnlyFor(User $user): bool
    {
        if ($this->user_id === $user->id) {
            return false;
        }
        if (in_array($user->role, ['superadmin', 'admin_hosting'], true)) {
            return false;
        }

        $member = $this->teamMembers()->wherePivot('user_id', $user->id)->first();

        return $member && ($member->pivot->role ?? null) === 'viewer';
    }
}
