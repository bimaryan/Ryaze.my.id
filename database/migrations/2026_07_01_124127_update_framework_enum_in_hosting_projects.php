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
            DB::statement("ALTER TABLE hosting_projects MODIFY COLUMN framework ENUM('react', 'nextjs', 'python', 'html', 'laravel', 'node', 'php') NOT NULL");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            // Pindahkan row 'php' dulu agar ALTER tidak gagal/hilang data.
            DB::table('hosting_projects')->where('framework', 'php')->update(['framework' => 'html']);
            DB::statement("ALTER TABLE hosting_projects MODIFY COLUMN framework ENUM('react', 'nextjs', 'python', 'html', 'laravel', 'node') NOT NULL");
        }
    }
};
