<?php

namespace App\Services;

use App\Models\Setting;

/**
 * Katalog paket hosting (harga, storage, kuota project, fitur).
 * Diekstrak dari App\Models\User agar model tidak menanggung
 * konfigurasi katalog; User tetap mengekspos delegasi statis
 * (User::hostingPlans() dst) untuk kompatibilitas pemanggil lama.
 */
class PlanCatalog
{
    /**
     * Katalog fitur bawaan yang bisa dicentang per paket (checkbox di admin).
     *
     * Baris Storage dan Maks. Project TIDAK ada di sini karena dibuat otomatis
     * dari field `plan_*_storage` dan `plan_*_max_projects`.
     *
     * @return array<string, array<int, string>> grup => daftar label fitur
     */
    public static function planFeatureCatalog(): array
    {
        return [
            'Database' => [
                '1 MySQL Database',
                'MySQL & PostgreSQL',
                'MySQL, PostgreSQL & Redis',
                'Semua Database',
            ],
            'Domain' => [
                'Subdomain Bawaan',
                'Custom Domain & Subdomain',
            ],
            'Lainnya' => [
                'Prioritas Support',
            ],
        ];
    }

    /**
     * Semua opsi fitur dalam satu flat list, urut sesuai katalog.
     *
     * @return array<int, string>
     */
    public static function planFeatureOptions(): array
    {
        $groups = array_values(static::planFeatureCatalog());

        return $groups ? array_values(array_merge(...$groups)) : [];
    }

    /**
     * Label baris Storage yang dibuat otomatis dari kapasitas dalam MB.
     */
    public static function storageLabel(int $storageMb): string
    {
        if ($storageMb < 1024) {
            return $storageMb.' MB Storage';
        }

        $gb = $storageMb / 1024;
        $label = floor($gb) == $gb
            ? (string) (int) $gb
            : rtrim(rtrim(number_format($gb, 2, '.', ''), '0'), '.');

        return $label.' GB Storage';
    }

    /**
     * Label baris Maks. Project yang dibuat otomatis (-1 = unlimited).
     */
    public static function projectLabel(int $maxProjects): string
    {
        return $maxProjects < 0 ? 'Project Unlimited' : 'Maks. '.$maxProjects.' Project';
    }

    /**
     * Deteksi baris fitur lama yang sudah diwakili field Storage / Maks. Project
     * supaya tidak ikut tersimpan lagi sebagai teks bebas.
     */
    public static function isAutoManagedFeature(string $line): bool
    {
        return (bool) preg_match('/\bstorage\b|^\d+(\.\d+)?\s*(mb|gb)\b/i', $line)
            || (bool) preg_match('/^maks\.?\s*\d+\s*projects?\b/i', $line)
            || (bool) preg_match('/\bproject unlimited\b|\bunlimited project\b/i', $line);
    }

    /**
     * Susun daftar fitur final sebuah paket:
     * [Storage otomatis] + [Maks. Project otomatis] + [fitur tercentang] + [teks custom lama].
     *
     * @return array<int, string>
     */
    public static function buildPlanFeatures(int $storageMb, int $maxProjects, mixed $stored): array
    {
        $lines = array_filter(
            array_map('trim', explode("\n", (string) $stored)),
            fn (string $line) => $line !== ''
        );

        $selected = [];
        foreach ($lines as $line) {
            if (! static::isAutoManagedFeature($line)) {
                $selected[] = $line;
            }
        }

        $catalog = static::planFeatureOptions();
        $ordered = array_values(array_intersect($catalog, $selected));
        $custom = array_values(array_diff($selected, $catalog));

        return array_values(array_filter(array_merge(
            [static::storageLabel($storageMb), static::projectLabel($maxProjects)],
            $ordered,
            $custom,
        )));
    }

    /**
     * Hosting Plan Definitions.
     * Reads storage, max_projects, features, and pricing from settings table.
     * Falls back to hardcoded defaults if settings don't exist yet.
     */
    public static function hostingPlans(): array
    {
        $s = fn (string $key, $default) => Setting::val($key, $default);

        return [
            'free' => [
                'label' => 'Free',
                'storage_mb' => (int) $s('plan_free_storage', 256),
                'max_projects' => (int) $s('plan_free_max_projects', 1),
                'price_key' => 'plan_free_price',
                'promo_key' => 'plan_free_promo',
                'price_yearly_key' => null,
                'promo_yearly_key' => null,
                'default_price' => 0,
                'default_price_yearly' => 0,
                'color' => 'slate',
                'features' => static::buildPlanFeatures((int) $s('plan_free_storage', 256), (int) $s('plan_free_max_projects', 1), $s('plan_free_features', "256 MB Storage\nMaks. 1 Project\n1 MySQL Database\nSubdomain Bawaan\nPrioritas Support")),
                'is_active' => $s('plan_free_active', '1') == '1',
            ],
            'starter' => [
                'label' => 'Starter',
                'storage_mb' => (int) $s('plan_starter_storage', 1024),
                'max_projects' => (int) $s('plan_starter_max_projects', 3),
                'price_key' => 'plan_starter_price',
                'promo_key' => 'plan_starter_promo',
                'price_yearly_key' => 'plan_starter_price_yearly',
                'promo_yearly_key' => 'plan_starter_promo_yearly',
                'default_price' => 15000,
                'default_price_yearly' => 150000,
                'color' => 'indigo',
                'features' => static::buildPlanFeatures((int) $s('plan_starter_storage', 1024), (int) $s('plan_starter_max_projects', 3), $s('plan_starter_features', "1 GB Storage\nMaks. 3 Project\nMySQL & PostgreSQL\nSubdomain Bawaan\nPrioritas Support")),
                'is_active' => $s('plan_starter_active', '1') == '1',
            ],
            'pro' => [
                'label' => 'Pro',
                'storage_mb' => (int) $s('plan_pro_storage', 3072),
                'max_projects' => (int) $s('plan_pro_max_projects', 10),
                'price_key' => 'plan_pro_price',
                'promo_key' => 'plan_pro_promo',
                'price_yearly_key' => 'plan_pro_price_yearly',
                'promo_yearly_key' => 'plan_pro_promo_yearly',
                'default_price' => 30000,
                'default_price_yearly' => 300000,
                'color' => 'violet',
                'features' => static::buildPlanFeatures((int) $s('plan_pro_storage', 3072), (int) $s('plan_pro_max_projects', 10), $s('plan_pro_features', "3 GB Storage\nMaks. 10 Project\nMySQL, PostgreSQL & Redis\nCustom Domain & Subdomain\nPrioritas Support")),
                'is_active' => $s('plan_pro_active', '1') == '1',
            ],
            'business' => [
                'label' => 'Business',
                'storage_mb' => (int) $s('plan_business_storage', 10240),
                'max_projects' => (int) $s('plan_business_max_projects', -1),
                'price_key' => 'plan_business_price',
                'promo_key' => 'plan_business_promo',
                'price_yearly_key' => 'plan_business_price_yearly',
                'promo_yearly_key' => 'plan_business_promo_yearly',
                'default_price' => 75000,
                'default_price_yearly' => 750000,
                'color' => 'amber',
                'features' => static::buildPlanFeatures((int) $s('plan_business_storage', 10240), (int) $s('plan_business_max_projects', -1), $s('plan_business_features', "10 GB Storage\nProject Unlimited\nSemua Database\nCustom Domain & Subdomain\nPrioritas Support")),
                'is_active' => $s('plan_business_active', '1') == '1',
            ],
        ];
    }

    /**
     * Get the limits for a specific plan.
     */
    public static function getPlanLimits(string $plan): array
    {
        return static::hostingPlans()[$plan] ?? static::hostingPlans()['free'];
    }

    public static function getPlanPricing(string $plan, string $billingCycle = 'monthly'): array
    {
        $plans = static::hostingPlans();
        if (! isset($plans[$plan])) {
            return ['normal' => 0, 'promo' => null, 'active' => 0];
        }

        $p = $plans[$plan];
        
        if ($billingCycle === 'yearly') {
            $normal_price = isset($p['price_yearly_key'])
                ? (int) Setting::val($p['price_yearly_key'], $p['default_price_yearly'] ?? 0)
                : ($p['default_price_yearly'] ?? 0);

            $promo_price = null;
            if (isset($p['promo_yearly_key'])) {
                $promo = Setting::val($p['promo_yearly_key'], null);
                if ($promo !== null && $promo !== '') {
                    $promo_price = (int) $promo;
                }
            }
        } else {
            $normal_price = isset($p['price_key'])
                ? (int) Setting::val($p['price_key'], $p['default_price'] ?? 0)
                : ($p['default_price'] ?? 0);

            $promo_price = null;
            if (isset($p['promo_key'])) {
                $promo = Setting::val($p['promo_key'], null);
                if ($promo !== null && $promo !== '') {
                    $promo_price = (int) $promo;
                }
            }
        }

        return [
            'normal' => $normal_price,
            'promo' => $promo_price,
            'active' => $promo_price !== null ? $promo_price : $normal_price,
        ];
    }

    /**
     * Get the price for a specific plan (reads from Settings, falls back to default).
     */
    public static function getPlanPrice(string $plan, string $billingCycle = 'monthly'): int
    {
        return static::getPlanPricing($plan, $billingCycle)['active'];
    }

}
