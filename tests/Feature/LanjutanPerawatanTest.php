<?php

use App\Enums\VisitStatus;
use App\Livewire\MedicalRecords\Exam;
use App\Livewire\Modules\Antrean;
use App\Livewire\Modules\Kasir;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Procedure;
use App\Models\User;
use App\Models\Visit;
use App\Services\ExamService;
use App\Support\BranchContext;
use App\Support\PatientDues;
use App\Support\Payroll;
use Livewire\Livewire;

/*
 * 15 Des 2026: tindakan dua kedatangan (mis. crown). Ditagih penuh di kedatangan pertama, sisanya piutang;
 * kedatangan kedua "Lanjutan perawatan" Rp0 dan sisa tagihan lama diingatkan di Antrean, Pemeriksaan, dan Kasir.
 */

beforeEach(function () {
    $this->seed();
    (require database_path('migrations/2026_12_15_000001_tindakan_lanjutan_perawatan.php'))->up();
    $this->lanjut = Procedure::with('prices')->where('code', Procedure::CODE_CONTINUATION)->firstOrFail();
    $this->visit = Visit::whereDate('visit_date', today())
        ->whereHas('patient', fn ($q) => $q->where('name', 'Siti Aminah'))->with('doctor.user', 'branch')->firstOrFail();

    // Kedatangan pertama 9 hari lalu: crown Rp1.500.000, baru dibayar Rp750.000.
    $crown = Procedure::create(['clinic_id' => $this->visit->branch->clinic_id, 'code' => 'UJICR', 'name' => 'Crown uji', 'is_active' => true]);
    $lama = Visit::create(['patient_id' => $this->visit->patient_id, 'doctor_id' => $this->visit->doctor_id, 'branch_id' => $this->visit->branch_id,
        'visit_date' => today()->subDays(9), 'queue_number' => 91, 'purpose' => 'Crown', 'status' => VisitStatus::Selesai]);
    $this->lama = Invoice::create(['visit_id' => $lama->id, 'branch_id' => $lama->branch_id, 'subtotal' => 1500000, 'total' => 1500000,
        'paid' => 750000, 'status' => Invoice::STATUS_PARTIAL, 'receivable_at' => now()->subDays(9)]);
    $this->lama->items()->create(['procedure_id' => $crown->id, 'doctor_id' => $lama->doctor_id, 'name' => 'Crown uji', 'tooth' => '46', 'quantity' => 1, 'unit_price' => 1500000, 'amount' => 1500000]);
    $this->lama->payments()->create(['amount' => 750000, 'method' => 'tunai', 'paid_at' => now()->subDays(9)]);
});

function lanjutanLogin(string $username, string $role, int $branchId): void
{
    test()->actingAs(User::where('username', $username)->firstOrFail());
    session([BranchContext::SESSION_ROLE => $role, BranchContext::SESSION_BRANCH => $branchId]);
}

function kirimLanjutan(): Invoice
{
    lanjutanLogin(test()->visit->doctor->user->username, 'dokter', test()->visit->branch_id);
    app(ExamService::class)->sendToCashier(test()->visit, [
        'complaint' => 'Pasang crown', 'anamnesis' => null, 'blood_pressure' => null, 'current_medication' => null, 'plan' => null,
        'follow_up_label' => null, 'follow_up_date' => null, 'allergy_confirmed' => true,
        'findings' => [], 'diagnoses' => [['code' => 'K02.1', 'primary' => true]], 'prescriptions' => [],
        'procedures' => [['procedure_id' => test()->lanjut->id, 'tooth' => '46', 'quantity' => 1, 'unit_price' => null]],
    ]);

    return test()->visit->fresh()->invoice;
}

it('migrasi membuat satu tindakan Lanjutan perawatan Rp0 terkunci tanpa fee dan aman diulang', function () {
    (require database_path('migrations/2026_12_15_000001_tindakan_lanjutan_perawatan.php'))->up();

    expect(Procedure::where('code', 'LANJUT')->count())->toBe(1)
        ->and($this->lanjut->price_locked)->toBeTrue()
        ->and((float) $this->lanjut->share_percent)->toBe(0.0)
        ->and($this->lanjut->assistant_fee_amount)->toBe(0)
        ->and($this->lanjut->prices)->not->toBeEmpty()
        ->and($this->lanjut->prices->every(fn ($p) => (int) $p->price === 0))->toBeTrue();
});

it('antrean menandai pasien yang masih punya sisa tagihan lama', function () {
    lanjutanLogin('owner', 'owner', $this->visit->branch_id);

    Livewire::test(Antrean::class)
        ->set('filter', $this->visit->status->queueGroup())
        ->assertSee('Sisa Rp750.000')
        ->assertSee('Crown uji gigi 46');
});

it('pemeriksaan mengingatkan sisa tagihan dan mencatat lanjutan Rp0 sekali klik', function () {
    $this->visit->invoice()->delete();
    $this->visit->update(['status' => VisitStatus::Diperiksa]);
    lanjutanLogin($this->visit->doctor->user->username, 'dokter', $this->visit->branch_id);

    $test = Livewire::test(Exam::class, ['visit' => $this->visit->fresh()])
        ->assertSee('Pasien masih punya sisa tagihan')
        ->assertSee('Crown uji gigi 46')
        ->call('tambahLanjutan', $this->lama->id)
        ->call('tambahLanjutan', $this->lama->id)
        ->assertDontSee('Catat sebagai lanjutan');

    expect($test->get('procedures'))->toHaveCount(1)
        ->and($test->get('procedures')[0]['procedure_id'])->toBe($this->lanjut->id)
        ->and($test->get('procedures')[0]['tooth'])->toBe('46');
});

it('alur penuh: lanjutan Rp0 lunas sendiri, sisa lama muncul di Kasir, dilunasi, lalu hilang', function () {
    $this->visit->invoice()->delete();
    $this->visit->update(['status' => VisitStatus::Diperiksa]);
    $invoice = kirimLanjutan();

    expect($invoice->status)->toBe(Invoice::STATUS_PAID)
        ->and($invoice->total)->toBe(0)
        ->and($invoice->items()->where('is_admin_fee', true)->exists())->toBeFalse()
        ->and(Payroll::netAmount($invoice->items()->first()))->toBe(0);

    lanjutanLogin('owner', 'owner', $this->visit->branch_id);
    Livewire::test(Kasir::class)
        ->assertSee('Datang hari ini, masih punya sisa tagihan')
        ->assertSee('Lunasi sisa')
        ->call('open', $this->lama->id)
        ->assertSet('pay.amount', 750000)
        ->call('submitPayment')
        ->assertHasNoErrors()
        ->assertDontSee('Datang hari ini, masih punya sisa tagihan');

    expect($this->lama->fresh()->status)->toBe(Invoice::STATUS_PAID);
});

it('pasien yang belum selesai diperiksa belum muncul di daftar sisa tagihan Kasir', function () {
    $this->visit->update(['status' => VisitStatus::Menunggu]);
    lanjutanLogin('owner', 'owner', $this->visit->branch_id);

    Livewire::test(Kasir::class)->assertDontSee('Datang hari ini, masih punya sisa tagihan');
});

it('sisa tagihan cabang lain ditampilkan tanpa tombol bayar', function () {
    $lain = Branch::where('clinic_id', $this->visit->branch->clinic_id)->whereKeyNot($this->visit->branch_id)->firstOrFail();
    $this->lama->update(['branch_id' => $lain->id]);
    $this->visit->update(['status' => VisitStatus::Selesai]);
    lanjutanLogin('owner', 'owner', $this->visit->branch_id);

    Livewire::test(Kasir::class)
        ->assertSee('Tagihan cabang '.$lain->shortName())
        ->assertDontSee('Lunasi sisa');
});

it('tagihan lunas, batal, dan tagihan kunjungan yang sedang dibuka tidak dihitung sisa', function () {
    $clinic = $this->visit->branch->clinic_id;
    expect(PatientDues::forPatient($clinic, $this->visit->patient_id))->toHaveCount(1)
        ->and(PatientDues::forPatient($clinic, $this->visit->patient_id, $this->lama->visit_id))->toHaveCount(0);

    $this->lama->update(['status' => Invoice::STATUS_VOID]);
    expect(PatientDues::forPatient($clinic, $this->visit->patient_id))->toHaveCount(0);
});
