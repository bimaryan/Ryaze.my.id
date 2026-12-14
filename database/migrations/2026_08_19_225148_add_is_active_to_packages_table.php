<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Tabel `packages` tidak pernah dibuat oleh migration mana pun dan
     * tidak ada model Package di aplikasi (katalog paket hidup di tabel
     * settings). Dulu migration ini berisi closure kosong yang tetap
     * menjalankan ALTER terhadap tabel yang tidak ada pada instalasi
     * baru. Buat tabel minimal bila belum ada, atau tambah kolom bila
     * sudah ada — keduanya aman untuk instalasi baru maupun lama.
     */
    public function up(): void
    {
        if (! Schema::hasTable('packages')) {
            Schema::create('packages', function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });

            return;
        }

        if (! Schema::hasColumn('packages', 'is_active')) {
            Schema::table('packages', function (Blueprint $table) {
                $table->boolean('is_active')->default(true);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('packages') && Schema::hasColumn('packages', 'is_active')) {
            Schema::table('packages', function (Blueprint $table) {
                $table->dropColumn('is_active');
            });
        }
    }
};
