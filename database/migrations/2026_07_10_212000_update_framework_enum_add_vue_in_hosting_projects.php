<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE hosting_projects MODIFY COLUMN framework ENUM('react', 'nextjs', 'python', 'html', 'laravel', 'node', 'php', 'vue', 'nuxtjs') NOT NULL");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            // Pindahkan row vue/nuxtjs ke html dulu agar ALTER enum tidak
            // gagal di strict mode dan tidak kehilangan data diam-diam.
            DB::table('hosting_projects')->whereIn('framework', ['vue', 'nuxtjs'])->update(['framework' => 'html']);
            DB::statement("ALTER TABLE hosting_projects MODIFY COLUMN framework ENUM('react', 'nextjs', 'python', 'html', 'laravel', 'node', 'php') NOT NULL");
        }
    }
};
