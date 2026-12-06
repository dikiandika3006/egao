<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kasir: piutang (jatuh tempo & catatan), kwitansi per pembayaran (cicilan), tautan pembayaran → kwitansi (multi alat bayar).
 * Semua kolom nullable/berdefault; data lama tidak diubah (kwitansi lama: amount null = total tagihan, is_final = true).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('invoices', 'receivable_at')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->timestamp('receivable_at')->nullable()->after('paid_at');
                $table->date('receivable_due')->nullable()->after('receivable_at');
                $table->string('receivable_note')->nullable()->after('receivable_due');
            });
        }

        if (! Schema::hasColumn('receipts', 'amount')) {
            Schema::table('receipts', function (Blueprint $table) {
                $table->unsignedBigInteger('amount')->nullable()->after('code');
                $table->boolean('is_final')->default(true)->after('amount');
            });
        }

        if (! Schema::hasColumn('payments', 'receipt_id')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->foreignId('receipt_id')->nullable()->after('invoice_id')->constrained()->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('receipt_id');
        });
        Schema::table('receipts', fn (Blueprint $t) => $t->dropColumn(['amount', 'is_final']));
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn(['receivable_at', 'receivable_due', 'receivable_note']));
    }
};
