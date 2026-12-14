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
            DB::statement("ALTER TABLE hosting_projects MODIFY COLUMN status ENUM('active', 'building', 'suspended', 'error', 'unpaid') DEFAULT 'unpaid'");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            // Row 'unpaid' harus dipindah dulu agar tidak di luar enum baru.
            DB::table('hosting_projects')->where('status', 'unpaid')->update(['status' => 'building']);
            DB::statement("ALTER TABLE hosting_projects MODIFY COLUMN status ENUM('active', 'building', 'suspended', 'error') DEFAULT 'building'");
        }
    }
};
