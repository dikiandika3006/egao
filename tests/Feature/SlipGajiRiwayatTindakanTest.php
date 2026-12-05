<?php

use App\Livewire\Modules\Gaji;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\User;
use App\Models\Visit;
use App\Support\BranchContext;
use App\Support\Payroll;
use App\Support\Settings;
use Carbon\Carbon;
use Livewire\Livewire;

/*
 * Slip gaji Owner (5 Des 2026): riwayat per tindakan — pasien, tindakan, dan pembagian fee dokter & asisten.
 */

beforeEach(function () {
    $this->seed();
    Settings::set('assistant_share_percent', '2');
    $this->batu = Branch::where('code', 'BTU')->firstOrFail();
    $this->clinicId = $this->batu->clinic_id;
    $this->month = Carbon::create(2026, 6, 1);
    $this->doctor = Doctor::create(['clinic_id' => $this->clinicId, 'primary_branch_id' => $this->batu->id, 'name' => 'drg. Slip Uji', 'base_salary' => 0, 'share_percent' => 40]);
    $this->asisten = Employee::create(['clinic_id' => $this->clinicId, 'primary_branch_id' => $this->batu->id, 'name' => 'Asisten Slip Uji', 'position' => 'Asisten dokter', 'base_salary' => 0]);
    $this->pasien = Patient::where('clinic_id', $this->clinicId)->whereNotNull('medical_record_number')->firstOrFail();
    $this->proc = Procedure::where('clinic_id', $this->clinicId)->firstOrFail();
    $this->proc->update(['assistant_fee_amount' => null, 'share_percent' => null, 'cost_amount' => 0]);
    $this->behel = Procedure::where('clinic_id', $this->clinicId)->where('id', '!=', $this->proc->id)->firstOrFail();
    $this->behel->update(['assistant_fee_amount' => 8_000, 'share_percent' => null, 'cost_amount' => 0]);
});

function slipKunjungan(Procedure $proc, string $name, int $amount, array $assistants): void
{
    $t = test();
    $visit = Visit::create([
        'patient_id' => $t->pasien->id, 'doctor_id' => $t->doctor->id, 'branch_id' => $t->batu->id,
        'assistant_id' => $assistants[0] ?? null, 'assistant2_id' => $assistants[1] ?? null,
        'visit_date' => $t->month->copy()->addDays(4), 'queue_number' => random_int(100, 9999), 'status' => 'selesai',
    ]);
    $invoice = Invoice::create([
        'visit_id' => $visit->id, 'branch_id' => $t->batu->id, 'subtotal' => $amount, 'total' => $amount,
        'paid' => $amount, 'status' => Invoice::STATUS_PAID, 'paid_at' => $t->month->copy()->addDays(4)->setTime(10, 0),
    ]);
    InvoiceItem::create([
        'invoice_id' => $invoice->id, 'procedure_id' => $proc->id, 'doctor_id' => $t->doctor->id,
        'name' => $name, 'quantity' => 1, 'unit_price' => $amount, 'amount' => $amount,
    ]);
}

function slipMasuk(string $role, string|int $branch): void
{
    $username = $role === 'owner' ? 'owner' : User::whereHas('doctor')->firstOrFail()->username;
    test()->actingAs(User::where('username', $username)->firstOrFail());
    session([BranchContext::SESSION_ROLE => $role, BranchContext::SESSION_BRANCH => $branch]);
}

it('baris gaji dokter memuat pasien, No. RM, dan bagian klinik per tindakan', function () {
    slipKunjungan($this->proc, 'Tambal Slip', 1_000_000, [$this->asisten->id]);

    $row = Payroll::forMonth($this->clinicId, $this->month)->first(fn ($r) => $r['doctor']->id === $this->doctor->id);
    $line = $row['lines']->first();

    expect($line['patient'])->toBe($this->pasien->name)
        ->and($line['rm'])->toBe($this->pasien->medical_record_number)
        ->and($line['net'])->toBe(1_000_000)
        ->and($line['share'])->toBe(400_000);
});

it('baris gaji asisten merinci tiap tindakan didampingi dan jumlahnya sama dengan fee asisten', function () {
    $kedua = Employee::create(['clinic_id' => $this->clinicId, 'primary_branch_id' => $this->batu->id, 'name' => 'Asisten Kedua Slip', 'position' => 'Asisten dokter', 'base_salary' => 0]);
    slipKunjungan($this->proc, 'Tambal Slip', 1_000_000, [$this->asisten->id, $kedua->id]);
    slipKunjungan($this->behel, 'Behel Slip', 3_000_000, [$kedua->id, $this->asisten->id]);

    foreach ([$this->asisten, $kedua] as $e) {
        $row = Payroll::employeesForMonth($this->clinicId, $this->month)->first(fn ($r) => $r['employee']->id === $e->id);
        expect($row['lines'])->toHaveCount(2)
            ->and($row['lines']->sum('fee'))->toBe($row['assistant_share'])
            ->and($row['assistant_share'])->toBe(28_000)
            ->and($row['lines']->pluck('rule')->sort()->values()->all())->toBe(['nominal', 'persen'])
            ->and($row['lines']->first()['patient'])->toBe($this->pasien->name)
            ->and($row['lines']->first()['doctor'])->toBe('drg. Slip Uji');
    }
});

it('slip PDF dokter dan asisten memuat riwayat pasien per tindakan', function () {
    slipKunjungan($this->proc, 'Tambal Slip', 1_000_000, [$this->asisten->id]);
    slipMasuk('owner', 'all');

    foreach (['doctor' => $this->doctor->id, 'employee' => $this->asisten->id] as $type => $id) {
        $this->get(route('gaji.slip', ['type' => $type, 'id' => $id, 'bulan' => '2026-06']))->assertOk();
    }

    $html = fn (string $type, array $row) => view('pdf.payslip', [
        'type' => $type, 'payee' => $type === 'doctor' ? $this->doctor : $this->asisten, 'row' => $row, 'month' => $this->month,
        'clinic' => $this->batu->clinic, 'branches' => Branch::where('clinic_id', $this->clinicId)->get()->keyBy('id'),
    ])->render();

    $doctorRow = Payroll::forMonth($this->clinicId, $this->month)->first(fn ($r) => $r['doctor']->id === $this->doctor->id);
    $employeeRow = Payroll::employeesForMonth($this->clinicId, $this->month)->first(fn ($r) => $r['employee']->id === $this->asisten->id);

    expect($html('doctor', $doctorRow))->toContain($this->pasien->name)->toContain('Tambal Slip')->toContain('Klinik')
        ->and($html('employee', $employeeRow))->toContain('Rincian tindakan didampingi')->toContain($this->pasien->name)->toContain('drg. Slip Uji');
});

it('rincian Gaji menampilkan riwayat per tindakan untuk Owner', function () {
    slipKunjungan($this->proc, 'Tambal Slip', 1_000_000, [$this->asisten->id]);
    slipMasuk('owner', 'all');

    Livewire::test(Gaji::class)
        ->set('month', '2026-06')
        ->call('toggle', 'doctor-'.$this->doctor->id)
        ->assertSee('Riwayat per tindakan')
        ->assertSee($this->pasien->name);
});

it('selain Owner tetap tidak bisa membuka slip', function () {
    slipMasuk('dokter', $this->batu->id);

    $this->get(route('gaji.slip', ['type' => 'doctor', 'id' => $this->doctor->id, 'bulan' => '2026-06']))->assertForbidden();
});
