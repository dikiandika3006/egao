<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Biaya pendaftaran & kartu" → "Biaya pendaftaran" (2 Des 2026).
 * Hanya baris di tagihan yang belum dibayar (draf/belum); kwitansi yang sudah dibayar dibiarkan sesuai aslinya.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('invoice_items')
            ->where('name', 'Biaya pendaftaran & kartu')
            ->whereIn('invoice_id', DB::table('invoices')->whereIn('status', ['draf', 'belum'])->select('id'))
            ->update(['name' => 'Biaya pendaftaran', 'updated_at' => now()]);
    }

    public function down(): void {}
};
