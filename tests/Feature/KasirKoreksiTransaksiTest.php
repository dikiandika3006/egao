<?php

use App\Enums\VisitStatus;
use App\Livewire\Modules\Kasir;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Payment;
use App\Models\Procedure;
use App\Models\Receipt;
use App\Models\User;
use App\Models\Visit;
use App\Services\StockService;
use App\Support\BranchContext;
use App\Support\Payroll;
use App\Support\Receipts;
use Livewire\Livewire;

/*
 * 15 Des 2026: Owner mengoreksi transaksi lunas langsung di Kasir (rincian, diskon, pembayaran).
 */

beforeEach(function () {
    $this->seed();
    $this->batu = Branch::where('code', 'BTU')->first();
    $this->visit = Visit::whereDate('visit_date', today())->whereHas('patient', fn ($q) => $q->where('name', 'Ahmad Fauzi'))->firstOrFail();
    $this->doctor = $this->visit->doctor;
    $this->invoice = $this->visit->invoice;
    $this->invoice->items()->delete();
    $this->invoice->payments()->delete();
    $this->invoice->receipts()->delete();

    $this->proc = Procedure::create(['clinic_id' => $this->doctor->clinic_id, 'code' => 'UJIKR', 'name' => 'Tindakan uji koreksi', 'is_active' => true]);
    $this->proc->prices()->create(['branch_id' => $this->visit->branch_id, 'price' => 200000]);
    $this->drug = Item::where('clinic_id', $this->doctor->clinic_id)->where('is_active', true)->whereNotNull('sell_price')->firstOrFail();
    app(StockService::class)->move($this->drug->id, $this->visit->branch_id, 10, 'masuk', ['unit_cost' => 1000]);

    $this->line = $this->invoice->items()->create(['procedure_id' => $this->proc->id, 'doctor_id' => $this->doctor->id, 'name' => $this->proc->name, 'quantity' => 1, 'unit_price' => 300000, 'standard_price' => 200000, 'amount' => 300000]);
    $this->drugLine = $this->invoice->items()->create(['item_id' => $this->drug->id, 'name' => $this->drug->name, 'quantity' => 2, 'unit_price' => 5000, 'amount' => 10000]);
    $this->invoice->recalculate();

    $this->receipt = Receipts::issue($this->invoice, 310000, true);
    $this->payment = $this->invoice->payments()->create(['receipt_id' => $this->receipt->id, 'amount' => 310000, 'method' => 'tunai', 'paid_at' => now()->subHour()]);
    $this->invoice->update(['status' => Invoice::STATUS_PAID, 'paid' => 310000, 'paid_at' => now()->subHour()]);
    $this->visit->update(['status' => VisitStatus::Selesai]);
    $this->record = $this->visit->medicalRecord()->firstOrCreate([], ['patient_id' => $this->visit->patient_id, 'doctor_id' => $this->doctor->id, 'branch_id' => $this->visit->branch_id]);
    $this->stokAwal = app(StockService::class)->available($this->drug->id, $this->visit->branch_id);
});

function koreksiLogin(string $username, string $role, Branch $branch): void
{
    test()->actingAs(User::where('username', $username)->firstOrFail());
    session([BranchContext::SESSION_ROLE => $role, BranchContext::SESSION_BRANCH => $branch->id]);
}

function koreksiStok(): int
{
    return app(StockService::class)->available(test()->drug->id, test()->visit->branch_id);
}

it('owner mengubah harga tindakan & pembayaran: total, bagi hasil, kwitansi ikut; tetap lunas dan tercatat', function () {
    koreksiLogin('owner', 'owner', $this->batu);
    $grossBefore = Payroll::forMonth($this->doctor->clinic_id, now())->firstWhere('doctor.id', $this->doctor->id)['gross'] ?? 0;
    $version = (int) $this->record->version;

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->assertSee('Edit transaksi')
        ->call('bukaKoreksi')
        ->set('koreksi.rows.0.unit_price', 250000)
        ->call('koreksiSamakan')
        ->assertSet('koreksi.payments.0.amount', 260000)
        ->set('koreksi.payments.0.method', 'qris')
        ->set('koreksi.reason', 'Harga salah input')
        ->call('simpanKoreksi')
        ->assertHasNoErrors()
        ->assertSet('koreksi', null);

    $invoice = $this->invoice->fresh();
    $grossAfter = Payroll::forMonth($this->doctor->clinic_id, now())->firstWhere('doctor.id', $this->doctor->id)['gross'] ?? 0;
    expect($invoice->total)->toBe(260000)
        ->and($invoice->paid)->toBe(260000)
        ->and($invoice->status)->toBe(Invoice::STATUS_PAID)
        ->and($this->line->fresh()->amount)->toBe(250000)
        ->and($this->payment->fresh()->method)->toBe('qris')
        ->and($this->receipt->fresh()->amount)->toBe(260000)
        ->and($grossBefore - $grossAfter)->toBe(50000)
        ->and((int) $this->record->fresh()->version)->toBe($version + 1)
        ->and(AuditLog::where('action', 'tagihan.dikoreksi_owner')->where('auditable_id', $invoice->id)->exists())->toBeTrue();
});

it('total pembayaran tidak sama dengan total baru: ditolak tanpa perubahan', function () {
    koreksiLogin('owner', 'owner', $this->batu);

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->call('bukaKoreksi')
        ->set('koreksi.rows.0.unit_price', 250000)
        ->set('koreksi.reason', 'Uji')
        ->call('simpanKoreksi')
        ->assertHasErrors('koreksi.payments');

    expect($this->invoice->fresh()->total)->toBe(310000)
        ->and($this->line->fresh()->amount)->toBe(300000);
});

it('alasan koreksi wajib diisi', function () {
    koreksiLogin('owner', 'owner', $this->batu);

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->call('bukaKoreksi')
        ->call('simpanKoreksi')
        ->assertHasErrors('koreksi.reason');
});

it('admin tidak bisa membuka atau menyimpan koreksi', function () {
    koreksiLogin('admin', 'admin', $this->batu);

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->assertDontSee('Edit transaksi')
        ->call('bukaKoreksi')
        ->assertForbidden();
});

it('tagihan yang belum lunas dan bukan piutang tidak bisa dikoreksi lewat fitur ini', function () {
    koreksiLogin('owner', 'owner', $this->batu);
    $this->invoice->update(['status' => Invoice::STATUS_PARTIAL]);

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->call('bukaKoreksi')
        ->assertForbidden();
});

it('ubah jumlah, hapus, dan tambah obat: stok bergerak sebesar selisih', function () {
    koreksiLogin('owner', 'owner', $this->batu);
    $this->invoice->forceFill(['stock_posted_at' => now()])->saveQuietly();

    // Jumlah obat 2 → 5: stok berkurang 3.
    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->call('bukaKoreksi')
        ->set('koreksi.rows.1.quantity', 5)
        ->call('koreksiSamakan')
        ->set('koreksi.reason', 'Obat kurang dicatat')
        ->call('simpanKoreksi')
        ->assertHasNoErrors();
    expect(koreksiStok())->toBe($this->stokAwal - 3)
        ->and($this->invoice->fresh()->total)->toBe(325000);

    // Hapus baris obat: stok kembali semua (5).
    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->call('bukaKoreksi')
        ->call('koreksiHapusBaris', 1)
        ->call('koreksiSamakan')
        ->set('koreksi.reason', 'Obat tidak jadi')
        ->call('simpanKoreksi')
        ->assertHasNoErrors();
    expect(koreksiStok())->toBe($this->stokAwal + 2)
        ->and($this->invoice->fresh()->items()->whereNotNull('item_id')->count())->toBe(0);
});

it('stok tidak cukup: koreksi gagal dan tidak ada yang berubah', function () {
    koreksiLogin('owner', 'owner', $this->batu);
    $this->invoice->forceFill(['stock_posted_at' => now()])->saveQuietly();

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->call('bukaKoreksi')
        ->set('koreksi.rows.1.quantity', 2 + $this->stokAwal + 1)
        ->call('koreksiSamakan')
        ->set('koreksi.reason', 'Uji')
        ->call('simpanKoreksi')
        ->assertHasErrors('stock');

    expect(koreksiStok())->toBe($this->stokAwal)
        ->and($this->drugLine->fresh()->quantity)->toBe(2)
        ->and($this->invoice->fresh()->total)->toBe(310000);
});

it('tambah tindakan baru: dokter kunjungan, tarif standar, dan diskon diubah', function () {
    koreksiLogin('owner', 'owner', $this->batu);

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->call('bukaKoreksi')
        ->set('koreksi.add.type', 'tindakan')
        ->set('koreksi.add.ref', $this->proc->id)
        ->call('koreksiTambahBaris')
        ->assertSet('koreksi.rows.2.unit_price', 200000)
        ->set('koreksi.discount', 10000)
        ->set('koreksi.discount_reason', 'Pasien lama')
        ->call('koreksiSamakan')
        ->set('koreksi.reason', 'Tindakan kedua lupa dicatat')
        ->call('simpanKoreksi')
        ->assertHasNoErrors();

    $invoice = $this->invoice->fresh();
    $new = $invoice->items()->whereNotNull('procedure_id')->latest('id')->first();
    expect($invoice->items()->whereNotNull('procedure_id')->count())->toBe(2)
        ->and($new->doctor_id)->toBe($this->doctor->id)
        ->and($new->standard_price)->toBe(200000)
        ->and($invoice->discount)->toBe(10000)
        ->and($invoice->total)->toBe(500000)
        ->and($invoice->paid)->toBe(500000);
});

it('pembayaran dipecah & tanggal diubah; kwitansi cicilan yang kosong dibatalkan', function () {
    koreksiLogin('owner', 'owner', $this->batu);
    // Kwitansi cicilan lama dengan pembayaran sendiri.
    $cicil = Receipts::issue($this->invoice, 10000, false);
    $this->payment->update(['amount' => 300000]);
    $p2 = $this->invoice->payments()->create(['receipt_id' => $cicil->id, 'amount' => 10000, 'method' => 'tunai', 'paid_at' => now()->subDays(2)]);
    $kemarin = now()->subDay()->format('Y-m-d\TH:i');

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->call('bukaKoreksi')
        ->call('koreksiHapusBayar', 1)
        ->set('koreksi.payments.0.amount', 200000)
        ->set('koreksi.payments.0.paid_at', $kemarin)
        ->call('koreksiTambahBayar')
        ->assertSet('koreksi.payments.1.amount', 110000)
        ->set('koreksi.payments.1.method', 'transfer')
        ->set('koreksi.reason', 'Sebagian bayar transfer')
        ->call('simpanKoreksi')
        ->assertHasNoErrors();

    $invoice = $this->invoice->fresh();
    expect(Payment::find($p2->id))->toBeNull()
        ->and($cicil->fresh()->voided_at)->not->toBeNull()
        ->and($invoice->payments()->where('method', 'transfer')->value('amount'))->toBe(110000)
        ->and($invoice->payments()->where('method', 'transfer')->value('receipt_id'))->toBe($this->receipt->id)
        ->and($this->receipt->fresh()->amount)->toBe(310000)
        ->and($this->payment->fresh()->paid_at->format('Y-m-d\TH:i'))->toBe($kemarin)
        ->and($invoice->status)->toBe(Invoice::STATUS_PAID);
});

it('penjualan langsung: tidak bisa menambah tindakan', function () {
    koreksiLogin('owner', 'owner', $this->batu);
    $sale = Invoice::create(['branch_id' => $this->visit->branch_id, 'buyer_name' => 'Pembeli uji', 'subtotal' => 5000, 'total' => 5000, 'paid' => 5000, 'status' => Invoice::STATUS_PAID, 'paid_at' => now()]);
    $sale->items()->create(['item_id' => $this->drug->id, 'name' => $this->drug->name, 'quantity' => 1, 'unit_price' => 5000, 'amount' => 5000]);
    $r = Receipts::issue($sale, 5000, true);
    $sale->payments()->create(['receipt_id' => $r->id, 'amount' => 5000, 'method' => 'tunai', 'paid_at' => now()]);

    Livewire::test(Kasir::class)
        ->call('open', $sale->id)
        ->call('bukaKoreksi')
        ->set('koreksi.add.type', 'tindakan')
        ->set('koreksi.add.ref', $this->proc->id)
        ->call('koreksiTambahBaris')
        ->assertHasErrors('koreksi.add.ref');
});

it('owner mengganti asisten kunjungan lewat Edit transaksi', function () {
    koreksiLogin('owner', 'owner', $this->batu);
    $mk = fn ($n) => \App\Models\Employee::create(['clinic_id' => $this->doctor->clinic_id, 'primary_branch_id' => $this->visit->branch_id, 'name' => $n, 'position' => 'Asisten dokter', 'is_active' => true])->id;
    [$a, $b] = [$mk('Asisten Uji A'), $mk('Asisten Uji B')];
    $this->visit->update(['assistant_id' => $a, 'assistant2_id' => null]);

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->call('bukaKoreksi')
        ->assertSet('koreksi.assistant_id', $a)
        ->set('koreksi.assistant_id', $b)
        ->set('koreksi.assistant2_id', $a)
        ->set('koreksi.reason', 'Asisten salah input')
        ->call('simpanKoreksi')
        ->assertHasNoErrors();

    expect($this->visit->fresh()->assistant_id)->toBe($b)
        ->and($this->visit->fresh()->assistant2_id)->toBe($a);

    // Asisten 1 dan 2 tidak boleh sama.
    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->call('bukaKoreksi')
        ->set('koreksi.assistant2_id', $b)
        ->set('koreksi.reason', 'Uji')
        ->call('simpanKoreksi')
        ->assertHasErrors('koreksi.assistant2_id');
});

function koreksiJadiPiutang(): void
{
    Livewire::test(Kasir::class)
        ->call('open', test()->invoice->id)
        ->call('bukaKoreksi')
        ->set('koreksi.payments.0.amount', 110000)
        ->assertSee('Jadikan piutang')
        ->set('koreksi.piutang', true)
        ->assertSee('jadi piutang')
        ->set('koreksi.due', today()->addMonth()->toDateString())
        ->set('koreksi.note', 'Dilunasi saat kontrol')
        ->set('koreksi.reason', 'Sisa piutang')
        ->call('simpanKoreksi')
        ->assertHasNoErrors()
        ->assertSet('koreksi', null)
        ->assertSet('tab', 'piutang')
        ->assertSet('pay.amount', 200000);
}

it('sisa pembayaran dijadikan piutang, lalu dilunasi: kwitansi benar dan stok tidak terpotong dua kali', function () {
    koreksiLogin('owner', 'owner', $this->batu);
    $this->invoice->forceFill(['stock_posted_at' => now()])->saveQuietly();
    $stok = koreksiStok();
    koreksiJadiPiutang();

    $invoice = $this->invoice->fresh();
    expect($invoice->status)->toBe(Invoice::STATUS_PARTIAL)
        ->and($invoice->isReceivable())->toBeTrue()
        ->and($invoice->outstanding())->toBe(200000)
        ->and($invoice->paid_at)->toBeNull()
        ->and($invoice->receivable_due->toDateString())->toBe(today()->addMonth()->toDateString())
        ->and($invoice->receivable_note)->toBe('Dilunasi saat kontrol')
        ->and($this->receipt->fresh()->amount)->toBe(110000)
        ->and($this->receipt->fresh()->is_final)->toBeFalse();

    Livewire::test(Kasir::class)->call('open', $invoice->id)->call('submitPayment')->assertHasNoErrors();

    expect($invoice->fresh()->status)->toBe(Invoice::STATUS_PAID)
        ->and(Receipt::where('invoice_id', $invoice->id)->where('is_final', true)->sole()->amount)->toBe(200000)
        ->and(koreksiStok())->toBe($stok);
});

it('tagihan piutang bisa diedit: pilihan terisi, dan menjadi lunas bila pembayaran pas', function () {
    koreksiLogin('owner', 'owner', $this->batu);
    koreksiJadiPiutang();

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->assertSee('Edit transaksi')
        ->call('bukaKoreksi')
        ->assertSet('koreksi.piutang', true)
        ->assertSet('koreksi.note', 'Dilunasi saat kontrol')
        ->call('koreksiSamakan')
        ->set('koreksi.reason', 'Ternyata sudah lunas')
        ->call('simpanKoreksi')
        ->assertHasNoErrors();

    expect($this->invoice->fresh()->status)->toBe(Invoice::STATUS_PAID)
        ->and($this->invoice->fresh()->paid_at)->not->toBeNull()
        ->and($this->receipt->fresh()->is_final)->toBeTrue()
        ->and($this->receipt->fresh()->amount)->toBe(310000);
});

it('semua pembayaran dihapus dan jadi piutang: kwitansi dibatalkan', function () {
    koreksiLogin('owner', 'owner', $this->batu);

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->call('bukaKoreksi')
        ->call('koreksiHapusBayar', 0)
        ->set('koreksi.piutang', true)
        ->set('koreksi.reason', 'Belum bayar sama sekali')
        ->call('simpanKoreksi')
        ->assertHasNoErrors();

    expect($this->invoice->fresh()->status)->toBe(Invoice::STATUS_UNPAID)
        ->and($this->invoice->fresh()->isReceivable())->toBeTrue()
        ->and($this->receipt->fresh()->voided_at)->not->toBeNull();

    // Kwitansi batal: satu tombol lihat arsip, tanpa Cetak/PDF/Kirim WA.
    Livewire::test(Kasir::class)->call('open', $this->invoice->id)
        ->assertSee('Lihat PDF lama')
        ->assertDontSee('Cetak kwitansi '.$this->receipt->code)
        ->assertDontSee('Kirim link kwitansi');
});

it('kwitansi lama tanpa nominal menampilkan jumlah yang dibayar setelah sisanya jadi piutang', function () {
    koreksiLogin('owner', 'owner', $this->batu);
    $this->receipt->update(['amount' => null]);
    $this->payment->update(['receipt_id' => null]);
    koreksiJadiPiutang();

    expect($this->receipt->fresh()->paidAmount())->toBe(110000)
        ->and($this->payment->fresh()->receipt_id)->toBe($this->receipt->id);
});

it('pembayaran berlebih ditolak walau piutang dicentang', function () {
    koreksiLogin('owner', 'owner', $this->batu);

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->call('bukaKoreksi')
        ->set('koreksi.payments.0.amount', 400000)
        ->set('koreksi.piutang', true)
        ->set('koreksi.reason', 'Uji')
        ->call('simpanKoreksi')
        ->assertHasErrors('koreksi.payments');
});

it('cicilan yang masuk saat form koreksi terbuka tidak tertimpa', function () {
    koreksiLogin('owner', 'owner', $this->batu);
    koreksiJadiPiutang();

    $form = Livewire::test(Kasir::class)->call('open', $this->invoice->id)->call('bukaKoreksi')->set('koreksi.reason', 'Uji');
    Livewire::test(Kasir::class)->call('open', $this->invoice->id)->set('pay.amount', 50000)->call('submitPayment')->assertHasNoErrors();
    $form->call('simpanKoreksi')->assertHasErrors('koreksi.payments');

    expect($this->invoice->fresh()->paid)->toBe(160000)
        ->and(Payment::where('invoice_id', $this->invoice->id)->count())->toBe(2);
});
