<?php

use App\Enums\VisitStatus;
use App\Livewire\Modules\Kasir;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Procedure;
use App\Models\Receipt;
use App\Models\User;
use App\Models\Visit;
use App\Services\ExamService;
use App\Services\StockService;
use App\Support\Access;
use App\Support\BranchContext;
use App\Support\Payroll;
use Livewire\Livewire;

/*
 * Tindakan "Garansi perawatan" (7 Des 2026): Rp0 terkunci, tanpa fee dokter & asisten, tanpa biaya admin.
 * Tagihan kunjungan bertotal Rp0 langsung lunas dengan kwitansi Rp0 (tidak macet di Kasir / jadi piutang Rp0).
 */

beforeEach(function () {
    $this->seed();
    (require database_path('migrations/2026_12_07_000001_tindakan_garansi_perawatan.php'))->up();
    $this->grs = Procedure::with('prices')->where('code', 'GRS')->firstOrFail();
    $this->visit = Visit::whereDate('visit_date', today())
        ->whereHas('patient', fn ($q) => $q->where('name', 'Siti Aminah'))->with('doctor.user')->firstOrFail();

    $ctx = [BranchContext::SESSION_ROLE => 'dokter', BranchContext::SESSION_BRANCH => $this->visit->branch_id];
    $this->actingAs(User::where('username', $this->visit->doctor->user->username)->firstOrFail())->withSession($ctx);
    session($ctx);
});

function kirimGaransi(array $extra = []): Invoice
{
    app(ExamService::class)->sendToCashier(test()->visit, [
        'complaint' => 'Tambalan lepas', 'anamnesis' => null, 'blood_pressure' => null, 'current_medication' => null, 'plan' => null,
        'follow_up_label' => null, 'follow_up_date' => null, 'allergy_confirmed' => true,
        'findings' => [], 'diagnoses' => [['code' => 'K02.1', 'primary' => true]], 'prescriptions' => [],
        'procedures' => [['procedure_id' => test()->grs->id, 'quantity' => 1, 'unit_price' => 150_000]],
    ] + $extra);

    return test()->visit->fresh()->invoice;
}

it('migrasi membuat satu tindakan Garansi perawatan Rp0 terkunci tanpa fee di semua cabang', function () {
    expect(Procedure::where('code', 'GRS')->count())->toBe(1)
        ->and($this->grs->name)->toBe('Garansi perawatan')
        ->and($this->grs->price_locked)->toBeTrue()
        ->and((float) $this->grs->share_percent)->toBe(0.0)
        ->and($this->grs->assistant_fee_amount)->toBe(0)
        ->and($this->grs->prices)->not->toBeEmpty()
        ->and($this->grs->prices->every(fn ($p) => (int) $p->price === 0 && $p->max_price === null))->toBeTrue();

    // Idempotent: dijalankan ulang tidak menggandakan.
    (require database_path('migrations/2026_12_07_000001_tindakan_garansi_perawatan.php'))->up();
    expect(Procedure::where('code', 'GRS')->count())->toBe(1);
});

it('tagihan hanya garansi langsung lunas dengan kwitansi Rp0, tanpa biaya admin, dan kunjungan selesai', function () {
    $invoice = kirimGaransi();

    $line = $invoice->items()->where('procedure_id', $this->grs->id)->first();
    expect($line->unit_price)->toBe(0) // harga terkunci, isian dokter diabaikan
        ->and($invoice->items()->where('is_admin_fee', true)->exists())->toBeFalse()
        ->and($invoice->status)->toBe(Invoice::STATUS_PAID)
        ->and($invoice->total)->toBe(0)
        ->and($invoice->paid_at)->not->toBeNull()
        ->and($invoice->isReceivable())->toBeFalse()
        ->and(Receipt::where('invoice_id', $invoice->id)->where('is_final', true)->where('amount', 0)->exists())->toBeTrue()
        ->and($this->visit->fresh()->status)->toBe(VisitStatus::Selesai)
        ->and(AuditLog::where('action', 'tagihan.lunas_rp0')->exists())->toBeTrue()
        ->and(Payroll::netAmount($line))->toBe(0);
});

it('garansi + barang: barang ditagih biasa; kasir menghapus barang sampai Rp0 → langsung lunas', function () {
    $branch = $this->visit->branch_id;
    $odol = Item::create([
        'clinic_id' => $this->visit->doctor->clinic_id, 'code' => 'ODOL', 'name' => 'Odol sensitif', 'category' => 'barang',
        'unit' => 'pcs', 'buy_price' => 15_000, 'sell_price' => 25_000, 'min_stock' => 0,
    ]);
    app(StockService::class)->move($odol->id, $branch, 5, 'masuk', ['note' => 'stok awal test']);

    $invoice = kirimGaransi(['goods' => [['item_id' => $odol->id, 'quantity' => 1]]]);
    expect($invoice->status)->toBe(Invoice::STATUS_UNPAID)
        ->and($invoice->total)->toBe(25_000)
        ->and($invoice->items()->where('is_admin_fee', true)->exists())->toBeFalse();

    $ctx = [BranchContext::SESSION_ROLE => 'admin', BranchContext::SESSION_BRANCH => $branch];
    $this->actingAs(User::where('username', 'admin')->firstOrFail());
    session($ctx);
    Access::flush();

    $goodsLine = $invoice->items()->whereNotNull('item_id')->first();
    Livewire::test(Kasir::class)
        ->call('open', $invoice->id)
        ->call('removeGoods', $goodsLine->id)
        ->assertHasNoErrors();

    $invoice->refresh();
    expect($invoice->status)->toBe(Invoice::STATUS_PAID)
        ->and($invoice->receipts()->where('amount', 0)->where('is_final', true)->exists())->toBeTrue();
});

it('penjualan langsung kosong (Rp0) tidak dilunasi otomatis', function () {
    $invoice = Invoice::create([
        'branch_id' => $this->visit->branch_id, 'patient_id' => $this->visit->patient_id,
        'subtotal' => 0, 'total' => 0, 'paid' => 0, 'status' => Invoice::STATUS_UNPAID,
    ]);

    expect($invoice->settleIfZero())->toBeNull()
        ->and($invoice->fresh()->status)->toBe(Invoice::STATUS_UNPAID);
});
