<?php

use App\Livewire\MedicalRecords\Exam;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Procedure;
use App\Models\User;
use App\Models\Visit;
use App\Services\ExamService;
use App\Services\StockService;
use App\Support\BranchContext;
use Livewire\Livewire;

/*
 * 15 Des 2026: setelah tagihan dibayar, khusus Owner boleh menambah/mengubah/menghapus obat resep dari stok
 * (mode koreksi) dengan konfirmasi. Stok, total, dan status tagihan menyesuaikan; tercatat di audit.
 */

beforeEach(function () {
    $this->seed();
    $this->visit = Visit::whereDate('visit_date', today())
        ->whereHas('patient', fn ($q) => $q->where('name', 'Siti Aminah'))->with('doctor.user')->firstOrFail();
    $proc = Procedure::with('prices')->get()
        ->first(fn (Procedure $p) => $p->priceFor($this->visit->branch_id) > 0 && $p->rangeFor($this->visit->branch_id)[1] === null && ! $p->price_locked);
    $this->drug = Item::where('category', 'obat')->where('is_active', true)->whereNotNull('sell_price')->where('sell_price', '>', 0)->firstOrFail();
    app(StockService::class)->move($this->drug->id, $this->visit->branch_id, 100, 'masuk', ['unit_cost' => 500]);

    obatLogin($this->visit->doctor->user->username, 'dokter');
    app(ExamService::class)->sendToCashier($this->visit, [
        'complaint' => 'Uji', 'anamnesis' => null, 'blood_pressure' => null, 'current_medication' => null, 'plan' => null,
        'follow_up_label' => null, 'follow_up_date' => null, 'allergy_confirmed' => true,
        'findings' => [], 'diagnoses' => [['code' => 'K02.1', 'primary' => true]],
        'prescriptions' => [['item_id' => $this->drug->id, 'drug_name' => $this->drug->name, 'dose' => '3×1', 'quantity' => null, 'item_quantity' => 2]],
        'procedures' => [['procedure_id' => $proc->id, 'quantity' => 1]],
    ]);

    // Kasir melunasi.
    $invoice = $this->visit->fresh()->invoice;
    $invoice->update(['paid' => $invoice->total, 'status' => Invoice::STATUS_PAID, 'paid_at' => now()]);
    $this->stokAwal = app(StockService::class)->available($this->drug->id, $this->visit->branch_id);
    $this->visit->refresh();
});

function obatLogin(string $username, string $role): void
{
    $ctx = [BranchContext::SESSION_ROLE => $role, BranchContext::SESSION_BRANCH => test()->visit->branch_id];
    test()->actingAs(User::where('username', $username)->firstOrFail())->withSession($ctx);
    session($ctx);
}

function stokObat(): int
{
    return app(StockService::class)->available(test()->drug->id, test()->visit->branch_id);
}

it('owner menambah jumlah obat setelah lunas: perlu konfirmasi, lalu stok berkurang dan tagihan jadi bayar sebagian', function () {
    obatLogin('owner', 'owner');
    $before = (int) $this->visit->invoice->total;

    $c = Livewire::test(Exam::class, ['visit' => $this->visit])
        ->assertSet('canEditPaidDrugs', true)
        ->set('prescriptions.0.item_quantity', 5)
        ->set('correctionReason', 'Obat kurang')
        ->call('saveCorrection')
        ->assertHasErrors('confirmPaidDrugs');

    expect(stokObat())->toBe($this->stokAwal);

    $c->set('confirmPaidDrugs', true)->call('saveCorrection')->assertHasNoErrors();

    $invoice = $this->visit->fresh()->invoice;
    expect(stokObat())->toBe($this->stokAwal - 3)
        ->and((int) $invoice->total)->toBe($before + 3 * (int) $this->drug->sell_price)
        ->and($invoice->status)->toBe(Invoice::STATUS_PARTIAL)
        ->and($invoice->outstanding())->toBe(3 * (int) $this->drug->sell_price)
        ->and(AuditLog::where('action', 'tagihan.obat_diubah_setelah_bayar')->exists())->toBeTrue();
});

it('owner menghapus obat setelah lunas: stok kembali, tagihan tetap lunas, kelebihan tercatat', function () {
    obatLogin('owner', 'owner');
    $before = (int) $this->visit->invoice->total;

    Livewire::test(Exam::class, ['visit' => $this->visit])
        ->call('removePrescription', 0)
        ->set('correctionReason', 'Obat tidak jadi')
        ->set('confirmPaidDrugs', true)
        ->call('saveCorrection')
        ->assertHasNoErrors();

    $invoice = $this->visit->fresh()->invoice;
    $log = AuditLog::where('action', 'tagihan.obat_diubah_setelah_bayar')->latest('id')->first();
    expect(stokObat())->toBe($this->stokAwal + 2)
        ->and((int) $invoice->total)->toBe($before - 2 * (int) $this->drug->sell_price)
        ->and($invoice->status)->toBe(Invoice::STATUS_PAID)
        ->and((int) $log->changes['kelebihan_bayar'])
        ->toBe(2 * (int) $this->drug->sell_price);
});

it('dokter pemeriksa tidak bisa mengubah obat stok setelah tagihan dibayar', function () {
    expect(app(ExamService::class)->canEditPaidDrugs($this->visit))->toBeFalse();
    Livewire::test(Exam::class, ['visit' => $this->visit])->assertSet('canEditPaidDrugs', false);
    expect(fn () => app(ExamService::class)->updatePaidDrugs($this->visit, []))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

it('koreksi tanpa mengubah obat tidak menyentuh tagihan lunas', function () {
    obatLogin('owner', 'owner');
    $before = (int) $this->visit->invoice->total;

    Livewire::test(Exam::class, ['visit' => $this->visit])
        ->set('plan', 'Kontrol')
        ->set('correctionReason', 'Rencana')
        ->call('saveCorrection')
        ->assertHasNoErrors();

    expect((int) $this->visit->fresh()->invoice->total)->toBe($before)
        ->and(stokObat())->toBe($this->stokAwal)
        ->and(AuditLog::where('action', 'tagihan.obat_diubah_setelah_bayar')->exists())->toBeFalse();
});
