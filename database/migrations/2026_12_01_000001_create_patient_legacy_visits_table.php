<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catatan tanggal kunjungan sebelum aplikasi dipakai (mis. dari Excel rekam medis lama).
 * Hanya tanggal + cabang; tidak ada tindakan/tagihan, jadi tidak ikut laporan, kasir, atau gaji.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_legacy_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->date('visit_date');
            $table->string('source', 50);
            $table->timestamps();

            $table->unique(['patient_id', 'visit_date', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_legacy_visits');
    }
};
