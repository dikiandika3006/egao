<?php

use App\Livewire\Modules\Stok;
use App\Models\Branch;
use App\Models\Item;
use App\Models\User;
use App\Services\StockService;
use App\Support\Access;
use App\Support\BranchContext;
use Livewire\Livewire;

/* Master barang: tombol Hapus; barang yang sudah dipakai hanya diberi peringatan dan tidak bisa dihapus. */

beforeEach(function () {
    $this->seed();
    $this->batu = Branch::where('code', 'BTU')->firstOrFail();
    $ctx = [BranchContext::SESSION_ROLE => 'owner', BranchContext::SESSION_BRANCH => $this->batu->id];
    $this->actingAs(User::where('username', 'owner')->firstOrFail())->withSession($ctx);
    session($ctx);
    Access::flush();
    $this->baru = Item::create(['clinic_id' => $this->batu->clinic_id, 'code' => 'UJIHPS', 'name' => 'Barang uji hapus',
        'category' => 'bahan', 'unit' => 'pcs', 'buy_price' => 0, 'min_stock' => 0, 'is_active' => true]);
});

it('barang yang belum dipakai bisa dihapus', function () {
    Livewire::test(Stok::class)
        ->assertSee('Hapus')
        ->call('askDeleteItem', $this->baru->id)
        ->assertSee('Hapus permanen?')
        ->call('deleteItem')
        ->assertHasNoErrors();

    expect(Item::find($this->baru->id))->toBeNull();
});

it('barang yang sudah dipakai menampilkan peringatan dan tidak terhapus', function () {
    app(StockService::class)->move($this->baru->id, $this->batu->id, 3, 'penyesuaian', ['note' => 'Uji'], allowNegative: true);

    expect(Stok::itemUsages($this->baru))->toContain('Stok masih ada di 1 cabang', '1 mutasi stok (kartu stok)');

    Livewire::test(Stok::class)
        ->call('askDeleteItem', $this->baru->id)
        ->assertSee('tidak boleh dihapus karena sudah dipakai')
        ->assertDontSee('Hapus permanen?')
        ->call('deleteItem')
        ->assertHasErrors('deleteItem');

    expect(Item::find($this->baru->id))->not->toBeNull();
});
