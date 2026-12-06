<?php

use App\Enums\VisitStatus;
use App\Livewire\Modules\Kasir;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Support\Access;
use App\Support\BranchContext;
use App\Support\Report;
use App\Support\Settings;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed();
    $this->batu = Branch::where('code', 'BTU')->first();
    Settings::set('payment_methods', 'tunai,transfer,qris');

    // Tagihan kunjungan hari ini yang belum dibayar sama sekali.
    $this->invoice = Invoice::where('branch_id', $this->batu->id)->where('status', Invoice::STATUS_UNPAID)
        ->whereNotNull('visit_id')->where('total', '>=', 3)->firstOrFail();
    $this->invoice->forceFill(['created_at' => now(), 'receivable_at' => null, 'paid' => 0])->saveQuietly();
    $this->invoice->visit->update(['status' => VisitStatus::MenungguPembayaran]);
});

function piutangLogin(string $role = 'admin'): void
{
    test()->actingAs(User::where('username', $role)->firstOrFail());
    session([BranchContext::SESSION_ROLE => $role, BranchContext::SESSION_BRANCH => test()->batu->id]);
    Access::flush();
}

it('multi alat bayar: tunai + QRIS sekaligus melunasi dengan satu kwitansi', function () {
    piutangLogin();
    $total = $this->invoice->total;
    $qris = intdiv($total, 3);

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->set('pay.method', 'tunai')->set('pay.amount', $total - $qris)
        ->call('addSplit')
        ->assertSet('pay.splits.0.amount', $qris)
        ->set('pay.splits.0.method', 'qris')->set('pay.splits.0.amount', $qris)
        ->set('pay.cash', $total)
        ->assertSee('Kembalian')
        ->call('submitPayment')
        ->assertHasNoErrors();

    $invoice = $this->invoice->fresh(['payments', 'receipts', 'visit']);
    expect($invoice->status)->toBe(Invoice::STATUS_PAID)
        ->and($invoice->payments)->toHaveCount(2)
        ->and($invoice->payments->pluck('method')->sort()->values()->all())->toBe(['qris', 'tunai'])
        ->and($invoice->receipts)->toHaveCount(1)
        ->and($invoice->receipts->first()->is_final)->toBeTrue()
        ->and($invoice->receipts->first()->amount)->toBe($total)
        ->and($invoice->payments->pluck('receipt_id')->unique()->all())->toBe([$invoice->receipts->first()->id])
        ->and($invoice->visit->status)->toBe(VisitStatus::Selesai);

    $html = view('pdf.receipt', ['receipt' => $invoice->receipts->first()->load('invoice.payments'), 'printedBy' => 'Uji'])->render();
    expect($html)->toContain('QRIS')->toContain('Tunai');
});

it('total multi alat bayar melebihi sisa tagihan ditolak', function () {
    piutangLogin();
    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->set('pay.amount', $this->invoice->total)
        ->call('addSplit')->set('pay.splits.0.method', 'qris')->set('pay.splits.0.amount', 1000)
        ->call('submitPayment')
        ->assertHasErrors('pay.amount');

    expect(Payment::where('invoice_id', $this->invoice->id)->count())->toBe(0);
});

it('metode bayar yang tidak aktif ditolak, juga pada baris tambahan', function () {
    piutangLogin();
    Settings::set('payment_methods', 'tunai');

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->set('pay.amount', 1)
        ->set('pay.splits', [['method' => 'kredit', 'amount' => 1]])
        ->call('submitPayment')
        ->assertHasErrors('pay.splits.0.method');
});

it('uang tunai kurang dari bagian tunai ditolak', function () {
    piutangLogin();
    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->set('pay.method', 'tunai')->set('pay.amount', $this->invoice->total)
        ->set('pay.cash', 1)
        ->call('submitPayment')
        ->assertHasErrors('pay.cash');
});

it('jadikan piutang tanpa bayar: kunjungan selesai, pindah ke tab Piutang, tanpa kwitansi', function () {
    piutangLogin();
    $due = today()->addDays(14)->toDateString();

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->set('pay.amount', 0)
        ->set('pay.due', $due)->set('pay.note', 'Cicilan behel bulanan')
        ->call('jadikanPiutang')
        ->assertHasNoErrors()
        ->assertSet('tab', 'piutang')
        ->assertSee('Cicilan behel bulanan');

    $invoice = $this->invoice->fresh(['visit', 'receipts']);
    expect($invoice->receivable_at)->not->toBeNull()
        ->and($invoice->receivable_due->toDateString())->toBe($due)
        ->and($invoice->status)->toBe(Invoice::STATUS_UNPAID)
        ->and($invoice->isReceivable())->toBeTrue()
        ->and($invoice->receipts)->toHaveCount(0)
        ->and($invoice->visit->status)->toBe(VisitStatus::Selesai);

    // Tidak lagi di Menunggu pembayaran.
    Livewire::test(Kasir::class)->assertViewHas('pending', fn ($p) => ! $p->contains('id', $invoice->id))
        ->assertViewHas('receivables', fn ($r) => $r->contains('id', $invoice->id));
});

it('bayar sebagian lalu jadikan piutang, dicicil sampai lunas dengan kwitansi tiap pembayaran', function () {
    piutangLogin();
    $total = $this->invoice->total;
    $first = intdiv($total, 3);

    $kasir = Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->set('pay.method', 'transfer')->set('pay.amount', $first)
        ->call('jadikanPiutang')
        ->assertHasNoErrors();

    $invoice = $this->invoice->fresh('receipts');
    expect($invoice->status)->toBe(Invoice::STATUS_PARTIAL)
        ->and($invoice->paid)->toBe($first)
        ->and($invoice->receipts)->toHaveCount(1)
        ->and($invoice->receipts->first()->is_final)->toBeFalse()
        ->and($invoice->receipts->first()->amount)->toBe($first);

    $partialHtml = view('pdf.receipt', ['receipt' => $invoice->receipts->first()->load('invoice.payments'), 'printedBy' => 'Uji'])->render();
    expect($partialHtml)->toContain('PEMBAYARAN SEBAGIAN')->toContain('Sisa tagihan (piutang)');
    $this->get(route('kasir.kwitansi', $invoice->receipts->first()))->assertOk();

    // Cicilan kedua: belum lunas → kwitansi cicilan lagi.
    $kasir->call('open', $invoice->id)->set('pay.method', 'tunai')->set('pay.amount', $first)->call('submitPayment')->assertHasNoErrors();
    expect($invoice->fresh()->status)->toBe(Invoice::STATUS_PARTIAL);

    // Pelunasan.
    $kasir->call('open', $invoice->id)->assertSet('pay.amount', $total - 2 * $first)->call('submitPayment')->assertHasNoErrors();

    $invoice = $invoice->fresh(['receipts', 'payments']);
    expect($invoice->status)->toBe(Invoice::STATUS_PAID)
        ->and($invoice->receipts)->toHaveCount(3)
        ->and($invoice->receipts->where('is_final', true))->toHaveCount(1)
        ->and($invoice->mainReceipt()->is_final)->toBeTrue()
        ->and((int) $invoice->receipts->sum('amount'))->toBe($total);

    // Laporan: kode kwitansi per pembayaran.
    $report = Report::build(collect([$this->batu->id => $this->batu]), today()->startOfDay(), today()->endOfDay());
    $codes = $report['payments']->where('buyer', $invoice->payerName())->pluck('receipt')->unique();
    expect($codes)->toHaveCount(3);
});

it('jadikan piutang ditolak bila pembayaran sudah melunasi', function () {
    piutangLogin();
    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->call('jadikanPiutang')
        ->assertHasErrors('pay.amount');

    expect($this->invoice->fresh()->receivable_at)->toBeNull();
});

it('jatuh tempo piutang tidak boleh sebelum hari ini', function () {
    piutangLogin();
    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->set('pay.amount', 0)->set('pay.due', today()->subDay()->toDateString())
        ->call('jadikanPiutang')
        ->assertHasErrors('pay.due');
});

it('piutang lewat jatuh tempo ditandai, dan catatannya bisa diubah', function () {
    piutangLogin();
    $this->invoice->forceFill(['receivable_at' => now()->subMonth(), 'receivable_due' => today()->subDay()])->saveQuietly();
    expect($this->invoice->fresh()->isOverdue())->toBeTrue();

    Livewire::test(Kasir::class)->set('tab', 'piutang')
        ->assertSee('Lewat jatuh tempo')
        ->call('open', $this->invoice->id)
        ->set('pay.due', today()->addWeek()->toDateString())->set('pay.note', 'Janji bayar minggu depan')
        ->call('ubahPiutang')->assertHasNoErrors();

    $invoice = $this->invoice->fresh();
    expect($invoice->isOverdue())->toBeFalse()->and($invoice->receivable_note)->toBe('Janji bayar minggu depan');
});

it('tanpa izin Edit kasir tidak bisa menjadikan piutang', function () {
    piutangLogin();
    $matrix = Access::matrix();
    $matrix['admin']['kasir'] = ['lihat' => true, 'edit' => false, 'keuangan' => true];
    Access::save($matrix);

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->set('pay.amount', 0)
        ->call('jadikanPiutang')
        ->assertForbidden();

    expect($this->invoice->fresh()->receivable_at)->toBeNull();
});
