<?php

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Procedure;
use App\Models\StockMovement;
use App\Models\Visit;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->seed();
    $this->dir = storage_path('framework/testing/backup-hapus-'.getmypid());
    config(['backup.path' => $this->dir]);
    $this->batu = Branch::where('code', 'BTU')->first();
    $this->stock = app(StockService::class);

    // Kunjungan Ahmad Fauzi hari ini (seeder) + obat 10 + tindakan berbahan 0,5 tube.
    $this->visit = Visit::whereDate('visit_date', today())->whereHas('patient', fn ($q) => $q->where('name', 'Ahmad Fauzi'))->firstOrFail();
    $this->invoice = $this->visit->invoice;
    $this->drug = Item::where('code', 'AMX500')->first();
    $this->bahan = Item::create(['clinic_id' => $this->batu->clinic_id, 'code' => 'UJIHPS', 'name' => 'Bahan uji', 'category' => 'bahan', 'unit' => 'tube', 'buy_price' => 1000]);
    $this->stock->move($this->bahan->id, $this->batu->id, 5, 'masuk', ['unit_cost' => 1000]);
    $proc = Procedure::create(['clinic_id' => $this->batu->clinic_id, 'code' => 'UJIHPS', 'name' => 'Tindakan uji']);
    $proc->materials()->create(['item_id' => $this->bahan->id, 'quantity' => 1.5]);

    $this->invoice->items()->create(['item_id' => $this->drug->id, 'name' => 'Amoksisilin', 'quantity' => 10, 'unit_price' => 2000, 'amount' => 20000]);
    $this->invoice->items()->create(['procedure_id' => $proc->id, 'name' => 'Tindakan uji', 'quantity' => 1, 'unit_price' => 50000, 'amount' => 50000]);
    $this->invoice->recalculate();

    $this->drugBefore = $this->stock->available($this->drug->id, $this->batu->id);
    $this->invoice->payments()->create(['amount' => $this->invoice->total, 'method' => 'tunai', 'paid_at' => now()]);
    $this->invoice->update(['status' => Invoice::STATUS_PAID, 'paid' => $this->invoice->total, 'paid_at' => now()]);
    $this->stock->syncMaterials($this->invoice->fresh());
    $this->invoice->receipts()->create(['branch_id' => $this->batu->id, 'number' => 9001, 'code' => 'UJI/9001']);
    $this->visit->medicalRecord()->firstOrCreate([], ['patient_id' => $this->visit->patient_id, 'doctor_id' => $this->visit->doctor_id, 'branch_id' => $this->visit->branch_id]);
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('mode lihat saja tidak mengubah data', function () {
    $this->artisan('egao:hapus-transaksi', ['invoice' => $this->invoice->id])
        ->expectsOutputToContain('Mode lihat saja')
        ->assertSuccessful();

    expect(Invoice::find($this->invoice->id))->not->toBeNull()
        ->and(File::isDirectory($this->dir) ? File::files($this->dir) : [])->toBeEmpty();
});

it('menghapus tagihan, kunjungan, rekam medis, dan mengembalikan stok setelah backup', function () {
    expect($this->stock->available($this->drug->id, $this->batu->id))->toBe($this->drugBefore - 10)
        ->and($this->stock->available($this->bahan->id, $this->batu->id))->toBe(4);

    $this->artisan('egao:hapus-transaksi', ['--kwitansi' => 'UJI/9001', '--hapus' => true])
        ->expectsQuestion("Ketik ID tagihan ({$this->invoice->id}) untuk konfirmasi hapus", (string) $this->invoice->id)
        ->assertSuccessful();

    expect(Invoice::find($this->invoice->id))->toBeNull()
        ->and(DB::table('payments')->where('invoice_id', $this->invoice->id)->count())->toBe(0)
        ->and(DB::table('receipts')->where('code', 'UJI/9001')->count())->toBe(0)
        ->and(Visit::find($this->visit->id))->toBeNull()
        ->and(DB::table('medical_records')->where('visit_id', $this->visit->id)->count())->toBe(0)
        ->and($this->stock->available($this->drug->id, $this->batu->id))->toBe($this->drugBefore)
        ->and($this->stock->available($this->bahan->id, $this->batu->id))->toBe(5)
        ->and((float) DB::table('item_usage_balances')->where('item_id', $this->bahan->id)->value('pending'))->toBe(0.0)
        ->and(StockMovement::where('item_id', $this->drug->id)->whereIn('type', ['jual', 'batal_jual'])->whereNull('invoice_id')->count())->toBe(0)
        ->and(AuditLog::where('action', 'transaksi.hapus')->exists())->toBeTrue()
        ->and(File::files($this->dir))->toHaveCount(1);
});

it('batal bila konfirmasi tidak cocok', function () {
    $this->artisan('egao:hapus-transaksi', ['invoice' => $this->invoice->id, '--hapus' => true])
        ->expectsQuestion("Ketik ID tagihan ({$this->invoice->id}) untuk konfirmasi hapus", 'salah')
        ->assertFailed();

    expect(Invoice::find($this->invoice->id))->not->toBeNull();
});

it('penjualan langsung tanpa kunjungan juga bisa dihapus', function () {
    $sale = Invoice::create(['branch_id' => $this->batu->id, 'buyer_name' => 'Pembeli uji', 'subtotal' => 2000, 'discount' => 0, 'total' => 2000, 'paid' => 0, 'status' => Invoice::STATUS_UNPAID]);

    $this->artisan('egao:hapus-transaksi', ['invoice' => $sale->id, '--hapus' => true])
        ->expectsQuestion("Ketik ID tagihan ({$sale->id}) untuk konfirmasi hapus", (string) $sale->id)
        ->assertSuccessful();

    expect(Invoice::find($sale->id))->toBeNull()->and(Visit::find($this->visit->id))->not->toBeNull();
});

it('owner menghapus transaksi lewat tombol di Kasir', function () {
    $owner = \App\Models\User::where('username', 'owner')->firstOrFail();
    $this->actingAs($owner);
    session([\App\Support\BranchContext::SESSION_ROLE => 'owner', \App\Support\BranchContext::SESSION_BRANCH => $this->batu->id]);

    \Livewire\Livewire::test(\App\Livewire\Modules\Kasir::class)
        ->call('open', $this->invoice->id)
        ->assertSee('Hapus transaksi')
        ->call('hapusTransaksi', $this->invoice->id)
        ->assertSet('selected', null);

    expect(Invoice::find($this->invoice->id))->toBeNull()
        ->and(Visit::find($this->visit->id))->toBeNull()
        ->and($this->stock->available($this->drug->id, $this->batu->id))->toBe($this->drugBefore)
        ->and($this->stock->available($this->bahan->id, $this->batu->id))->toBe(5)
        ->and(File::files($this->dir))->toHaveCount(1);
});

it('admin tidak melihat dan tidak bisa memakai tombol hapus transaksi', function () {
    $admin = \App\Models\User::where('username', 'admin')->firstOrFail();
    $this->actingAs($admin);
    session([\App\Support\BranchContext::SESSION_ROLE => 'admin', \App\Support\BranchContext::SESSION_BRANCH => $this->batu->id]);

    \Livewire\Livewire::test(\App\Livewire\Modules\Kasir::class)
        ->call('open', $this->invoice->id)
        ->assertDontSee('Hapus transaksi')
        ->call('hapusTransaksi', $this->invoice->id)
        ->assertForbidden();

    expect(Invoice::find($this->invoice->id))->not->toBeNull();
});
