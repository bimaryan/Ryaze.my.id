<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;

return new class extends Migration
{
    private const OFFICIAL_BASE = 'https://pddikti.kemdiktisaintek.go.id';

    /** Mirror komunitas yang sudah mati diganti situs resmi PDDIKTI. */
    public function up(): void
    {
        $current = Setting::where('key', 'pddikti_api_base')->value('value');

        if ($current === null || str_contains((string) $current, 'pddikti.rone.dev') || str_contains((string) $current, 'fastapicloud.dev')) {
            Setting::setVal('pddikti_api_base', self::OFFICIAL_BASE);
        }
    }

    public function down(): void
    {
        // Nilai lama (mirror komunitas) tidak dapat dipulihkan secara
        // deterministik dari instance migration ini (rollback berjalan
        // pada instance baru, property tidak terbawa). Rollback berarti:
        // hapus override setting sehingga kembali ke default kode
        // (situs resmi).
        Setting::where('key', 'pddikti_api_base')->delete();
        Cache::forget('setting_pddikti_api_base');
    }
};
