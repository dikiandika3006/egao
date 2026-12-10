<?php

use App\Services\StockService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Koreksi data stok akibat bug batal/koreksi pembelian (10 Des 2026):
 *  1. Baris pembalik ('masuk' negatif) yang tercatat lebih awal dari baris masuk aslinya digeser ke waktu baris asli,
 *     agar Kartu stok tidak menampilkan saldo minus sesaat.
 *  2. HPP rata-rata (item_stocks.avg_cost) dihitung ulang dari buku stok dengan aturan baru: pembelian yang dibatalkan
 *     keluar dari rata-rata, stok habis → HPP 0. Hanya baris yang jumlah stoknya cocok dengan buku stok yang diubah.
 * Tidak ada data yang dihapus; jumlah stok tidak berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        $reversals = DB::table('stock_movements')->where('type', 'masuk')->where('quantity', '<', 0)->orderBy('id')->get();
        foreach ($reversals as $r) {
            $original = DB::table('stock_movements')
                ->where('type', 'masuk')->where('id', '<', $r->id)
                ->where(['item_id' => $r->item_id, 'branch_id' => $r->branch_id, 'quantity' => -$r->quantity, 'unit_cost' => $r->unit_cost])
                ->whereDate('occurred_at', substr((string) $r->occurred_at, 0, 10))
                ->where(fn ($q) => $r->purchase_id ? $q->where('purchase_id', $r->purchase_id) : $q->whereNull('purchase_id'))
                ->orderByDesc('id')->first();

            if ($original && $original->occurred_at > $r->occurred_at) {
                DB::table('stock_movements')->where('id', $r->id)->update(['occurred_at' => $original->occurred_at]);
            }
        }

        foreach (DB::table('item_stocks')->get() as $stock) {
            $qty = 0;
            $avg = 0;
            $moves = DB::table('stock_movements')->where(['item_id' => $stock->item_id, 'branch_id' => $stock->branch_id])
                ->orderBy('id')->get(['type', 'quantity', 'unit_cost']);

            foreach ($moves as $m) {
                $delta = (int) $m->quantity;
                if ($m->type === 'masuk' && $delta > 0) {
                    $base = max(0, $qty);
                    $avg = (int) round((($base * $avg) + ($delta * (int) $m->unit_cost)) / max(1, $base + $delta));
                } elseif ($m->type === 'masuk' && $delta < 0) {
                    $avg = StockService::avgAfterReversal($qty, $avg, $delta, (int) $m->unit_cost);
                }
                $qty += $delta;
            }

            if ($qty === (int) $stock->quantity && $avg !== (int) $stock->avg_cost) {
                DB::table('item_stocks')->where(['item_id' => $stock->item_id, 'branch_id' => $stock->branch_id])->update(['avg_cost' => $avg]);
            }
        }
    }

    public function down(): void
    {
        // Koreksi data; tidak dibalik.
    }
};
