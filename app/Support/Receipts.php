<?php

namespace App\Support;

use App\Models\Invoice;
use App\Models\Receipt;

/** Format nomor kwitansi: PREFIX/KODECABANG/YYYYMM/00001 (prefix kosong = tanpa prefix). */
class Receipts
{
    public static function code(string $branchCode, int $number, ?string $prefix = null, ?\DateTimeInterface $at = null): string
    {
        $prefix = strtoupper(trim($prefix ?? (string) Settings::get('receipt_prefix')));
        $parts = array_filter([$prefix, $branchCode, ($at ?? now())->format('Ym'), sprintf('%05d', $number)], 'strlen');

        return implode('/', $parts);
    }

    public static function preview(string $prefix, string $branchCode): string
    {
        return static::code($branchCode, 1, preg_replace('/[^A-Za-z]/', '', $prefix));
    }

    /**
     * FR-CTK-02: nomor kwitansi berurutan per cabang, mulai dari angka di pengaturan cabang (panggil di dalam transaksi).
     * Satu kwitansi per penerimaan pembayaran: $amount = nominal yang dibayar, $final = tagihan lunas.
     */
    public static function issue(Invoice $invoice, int $amount, bool $final): Receipt
    {
        $branch = $invoice->branch()->lockForUpdate()->first();
        $last = (int) Receipt::where('branch_id', $branch->id)->max('number');
        $number = max($last + 1, (int) $branch->receipt_start_number);

        return Receipt::create([
            'invoice_id' => $invoice->id,
            'branch_id' => $branch->id,
            'number' => $number,
            'code' => static::code($branch->code, $number),
            'amount' => $amount,
            'is_final' => $final,
        ]);
    }
}
