<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE hosting_billings MODIFY COLUMN plan ENUM('free', 'starter', 'pro', 'business') NOT NULL DEFAULT 'free'");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            // Row 'free' harus dipindah dulu agar tidak di luar enum lama.
            DB::table('hosting_billings')->where('plan', 'free')->update(['plan' => 'starter']);
            DB::statement("ALTER TABLE hosting_billings MODIFY COLUMN plan ENUM('starter', 'pro', 'business') NOT NULL DEFAULT 'starter'");
        }
    }
};
