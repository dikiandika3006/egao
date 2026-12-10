<?php

use App\Models\Branch;
use App\Models\Item;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;

/*
 * Bug 10 Des 2026: pembelian dibatalkan tetapi HPP rata-rata tidak di-reset, sehingga opname sesudahnya
 * memunculkan nilai persediaan dari harga pembelian yang sudah batal; baris batal juga tampil sebelum pembeliannya.
 */

beforeEach(function () {
    $this->seed();
    $this->batu = Branch::where('code', 'BTU')->firstOrFail();
    $this->actingAs(User::where('username', 'owner')->firstOrFail());
    $this->item = Item::create([
        'clinic_id' => $this->batu->clinic_id, 'code' => 'UJI-HPP', 'name' => 'Barang uji HPP', 'category' => 'bahan',
        'unit' => 'pcs', 'buy_price' => 0, 'min_stock' => 0, 'is_active' => true,
    ]);
    $this->stock = app(StockService::class);
    $this->avg = fn () => (int) DB::table('item_stocks')->where(['item_id' => $this->item->id, 'branch_id' => $this->batu->id])->value('avg_cost');
});

it('batal pembelian me-reset HPP sehingga opname sesudahnya bernilai nol', function () {
    $this->travelTo(now()->setTime(20, 18));
    $purchase = $this->stock->purchase($this->batu->clinic_id, $this->batu->id, now(), null, null,
        [['item_id' => $this->item->id, 'quantity' => 29, 'unit_cost' => 10000]]);
    expect(($this->avg)())->toBe(10000);

    $this->travelTo(now()->addDay()->setTime(7, 29));
    $this->stock->cancelPurchase($purchase, 'salah kolom');
    expect(($this->avg)())->toBe(0);

    $this->stock->move($this->item->id, $this->batu->id, 29, 'penyesuaian', ['note' => 'Opname: uji'], allowNegative: true);
    expect(($this->avg)())->toBe(0);
});

it('baris batal pembelian tidak tercatat lebih awal dari baris pembeliannya', function () {
    $this->travelTo(now()->setTime(20, 18));
    $purchase = $this->stock->purchase($this->batu->clinic_id, $this->batu->id, now(), null, null,
        [['item_id' => $this->item->id, 'quantity' => 29, 'unit_cost' => 10000]]);

    $this->travelTo(now()->addDay()->setTime(7, 29));
    $this->stock->cancelPurchase($purchase, 'salah kolom');

    [$in, $out] = StockMovement::where('item_id', $this->item->id)->orderBy('id')->get()->all();
    expect($out->quantity)->toBe(-29)
        ->and($out->occurred_at->gte($in->occurred_at))->toBeTrue();
});

it('batal sebagian pembelian mengeluarkan nilainya dari HPP rata-rata', function () {
    $this->stock->purchase($this->batu->clinic_id, $this->batu->id, now(), null, null,
        [['item_id' => $this->item->id, 'quantity' => 10, 'unit_cost' => 1000]]);
    $second = $this->stock->purchase($this->batu->clinic_id, $this->batu->id, now(), null, null,
        [['item_id' => $this->item->id, 'quantity' => 10, 'unit_cost' => 3000]]);
    expect(($this->avg)())->toBe(2000);

    $this->stock->cancelPurchase($second, 'dobel');
    expect(($this->avg)())->toBe(1000);
});

it('migrasi koreksi menghitung ulang HPP dan urutan baris batal yang sudah terlanjur salah', function () {
    $this->travelTo(now()->setTime(20, 18));
    $purchase = $this->stock->purchase($this->batu->clinic_id, $this->batu->id, now(), null, null,
        [['item_id' => $this->item->id, 'quantity' => 29, 'unit_cost' => 10000]]);
    $this->travelTo(now()->addDay()->setTime(7, 29));
    $this->stock->cancelPurchase($purchase, 'salah kolom');
    $this->stock->move($this->item->id, $this->batu->id, 29, 'penyesuaian', ['note' => 'Opname: uji'], allowNegative: true);

    // Tiru data lama (sebelum perbaikan): HPP tertinggal & baris batal jam 07.29 di tanggal pembelian.
    $key = ['item_id' => $this->item->id, 'branch_id' => $this->batu->id];
    DB::table('item_stocks')->where($key)->update(['avg_cost' => 10000]);
    $out = StockMovement::where($key)->where('quantity', -29)->firstOrFail();
    $out->update(['occurred_at' => now()->subDay()->setTime(7, 29)]);

    (require database_path('migrations/2026_12_10_000001_perbaiki_hpp_batal_pembelian.php'))->up();

    $in = StockMovement::where($key)->where('quantity', 29)->where('type', 'masuk')->firstOrFail();
    expect(($this->avg)())->toBe(0)
        ->and(DB::table('item_stocks')->where($key)->value('quantity'))->toBe(29)
        ->and($out->fresh()->occurred_at->eq($in->occurred_at))->toBeTrue();
});
