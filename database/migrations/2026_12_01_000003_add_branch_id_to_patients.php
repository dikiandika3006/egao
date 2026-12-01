<?php

use App\Support\PatientBranch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda cabang asal pasien (Batu/Malang) — hanya penanda & filter, bukan batas akses (data pasien tetap lintas cabang).
 * Kolom nullable: INSERT lama tanpa branch_id (mis. file SQL impor) tetap jalan; pasien tanpa penanda diisi
 * lewat PatientBranch::fillMissing() di sini dan saat halaman Data pasien dibuka.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('patients', 'branch_id')) {
            Schema::table('patients', function (Blueprint $table) {
                $table->foreignId('branch_id')->nullable()->after('clinic_id')->constrained()->nullOnDelete();
            });
        }

        PatientBranch::fillMissing();
    }

    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
        });
    }
};
