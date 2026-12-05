<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Upah per jam per asisten (permintaan Owner 4 Des 2026: gaji asisten per jam mulai Desember 2026).
 * Nullable: kosong = tarif umum per jam di Pengaturan › Gaji. Tidak mengubah data yang ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('employees', 'hourly_rate')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->unsignedInteger('hourly_rate')->nullable()->after('evening_shift_rate');
            });
        }
    }

    public function down(): void
    {
        Schema::table('employees', fn (Blueprint $t) => $t->dropColumn('hourly_rate'));
    }
};
