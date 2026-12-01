<?php

use App\Models\Branch;
use App\Models\Item;
use App\Models\Procedure;

/*
 * Daftar Harga Perawatan Egao (1 Des 2026): tindakan lama diperbarui, yang baru ditambah,
 * yang tidak ada di daftar dinonaktifkan, kelompok Lain-lain masuk stok barang. Tarif sama di semua cabang.
 */

function jalankanDaftarHarga(): void
{
    (require database_path('migrations/2026_12_01_000002_daftar_harga_egao_2026.php'))->up();
}

beforeEach(function () {
    $this->seed();
    $this->clinicId = Branch::first()->clinic_id;
    $this->branches = Branch::where('clinic_id', $this->clinicId)->pluck('id');
    foreach (['KONS' => 'konsultasi', 'TAKG' => 'Tambal Anak komposit/GIC', 'FRPPG' => 'Foto rontgen', 'OA' => 'Obat Analgesik'] as $code => $name) {
        Procedure::firstOrCreate(['clinic_id' => $this->clinicId, 'code' => $code], ['name' => $name, 'is_active' => true]);
    }
});

it('memperbarui tindakan lama, menambah yang baru, dan tarifnya sama di semua cabang', function () {
    $takgId = Procedure::where('code', 'TAKG')->value('id');

    jalankanDaftarHarga();

    $takg = Procedure::with('prices')->where('clinic_id', $this->clinicId)->where('code', 'TAKG')->first();
    expect($takg->id)->toBe($takgId)
        ->and($takg->name)->toBe('Tambal komposit anak (per gigi)')
        ->and($takg->category)->toBe('Pedodonsia');
    foreach ($this->branches as $branchId) {
        expect($takg->rangeFor($branchId))->toBe([150_000, 500_000]);
    }

    $kons = Procedure::with('prices')->where('clinic_id', $this->clinicId)->where('code', 'KONS')->first();
    expect($kons->name)->toBe('Konsultasi')->and($kons->rangeFor($this->branches->first()))->toBe([35_000, null]);

    $baru = Procedure::with('prices')->where('clinic_id', $this->clinicId)->where('code', 'MTAG')->first();
    expect($baru)->not->toBeNull()->and($baru->is_active)->toBeTrue()
        ->and($baru->prices)->toHaveCount($this->branches->count())
        ->and($baru->rangeFor($this->branches->last()))->toBe([200_000, 300_000]);
});

it('menonaktifkan tindakan yang tidak ada di daftar tanpa menghapusnya', function () {
    jalankanDaftarHarga();

    foreach (['FRPPG', 'OA'] as $code) {
        $p = Procedure::where('clinic_id', $this->clinicId)->where('code', $code)->first();
        expect($p)->not->toBeNull()->and($p->is_active)->toBeFalse();
    }
});

it('memasukkan kelompok Lain-lain ke stok barang dengan harga jual', function () {
    jalankanDaftarHarga();

    $amox = Item::where('clinic_id', $this->clinicId)->where('code', 'AMOX')->first();
    expect($amox->category)->toBe('obat')->and($amox->sell_price)->toBe(2_000);

    $floss = Item::where('clinic_id', $this->clinicId)->where('code', 'FLOSO')->first();
    expect($floss->category)->toBe('barang')->and($floss->sell_price)->toBe(75_000);
});

it('aman dijalankan dua kali tanpa duplikat', function () {
    jalankanDaftarHarga();
    $procedures = Procedure::count();
    $prices = \App\Models\ProcedurePrice::count();
    $items = Item::count();

    jalankanDaftarHarga();

    expect(Procedure::count())->toBe($procedures)
        ->and(\App\Models\ProcedurePrice::count())->toBe($prices)
        ->and(Item::count())->toBe($items);
});
