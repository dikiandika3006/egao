<?php

use App\Enums\VisitStatus;
use App\Livewire\Modules\Antrean;
use App\Livewire\Modules\Kasir;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Procedure;
use App\Models\User;
use App\Models\Visit;
use App\Support\BranchContext;
use App\Support\Payroll;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed();
    $this->batu = Branch::where('code', 'BTU')->first();

    // Kunjungan Ahmad Fauzi hari ini (seeder): tagihan lunas berisi 1 tindakan + obat + biaya admin, rekam medis, janji kontrol.
    $this->visit = Visit::whereDate('visit_date', today())->whereHas('patient', fn ($q) => $q->where('name', 'Ahmad Fauzi'))->firstOrFail();
    $this->from = $this->visit->doctor;
    $this->to = Doctor::where('clinic_id', $this->from->clinic_id)->where('is_active', true)->whereKeyNot($this->from->id)->firstOrFail();
    $this->invoice = $this->visit->invoice;
    $this->invoice->items()->delete();

    $proc = Procedure::create(['clinic_id' => $this->from->clinic_id, 'code' => 'UJIGD', 'name' => 'Tindakan uji ganti dokter']);
    $this->invoice->items()->create(['procedure_id' => $proc->id, 'doctor_id' => $this->from->id, 'name' => $proc->name, 'quantity' => 1, 'unit_price' => 300000, 'amount' => 300000]);
    $this->invoice->items()->create(['item_id' => Item::first()->id, 'name' => 'Obat', 'quantity' => 1, 'unit_price' => 5000, 'amount' => 5000]);
    $this->invoice->items()->create(['is_admin_fee' => true, 'fee_kind' => InvoiceItem::FEE_ADMIN, 'name' => 'Biaya admin', 'quantity' => 1, 'unit_price' => 10000, 'amount' => 10000]);
    $this->invoice->recalculate();
    $this->invoice->payments()->create(['amount' => $this->invoice->total, 'method' => 'tunai', 'paid_at' => now()]);
    $this->invoice->update(['status' => Invoice::STATUS_PAID, 'paid' => $this->invoice->total, 'paid_at' => now()]);
    $this->visit->update(['status' => VisitStatus::Selesai]);
    $this->record = $this->visit->medicalRecord()->firstOrCreate([], ['patient_id' => $this->visit->patient_id, 'doctor_id' => $this->from->id, 'branch_id' => $this->visit->branch_id]);
    $this->kontrol = Appointment::create([
        'clinic_id' => $this->from->clinic_id, 'patient_id' => $this->visit->patient_id, 'branch_id' => $this->visit->branch_id,
        'doctor_id' => $this->from->id, 'date' => today()->addWeek(), 'purpose' => 'Kontrol', 'status' => Appointment::SCHEDULED,
        'source' => 'kontrol', 'source_visit_id' => $this->visit->id,
    ]);
});

function sebagai(string $username, string $role, Branch $branch): void
{
    test()->actingAs(User::where('username', $username)->firstOrFail());
    session([BranchContext::SESSION_ROLE => $role, BranchContext::SESSION_BRANCH => $branch->id]);
}

it('owner mengganti dokter kunjungan lunas: kunjungan, rekam medis, tindakan, kontrol, dan gaji ikut pindah', function () {
    sebagai('owner', 'owner', $this->batu);
    $total = $this->invoice->fresh()->total;
    $version = (int) $this->record->version;
    $feeBefore = Payroll::forMonth($this->from->clinic_id, now())->firstWhere('doctor.id', $this->from->id)['gross'] ?? 0;

    Livewire::test(Kasir::class)
        ->call('open', $this->invoice->id)
        ->assertSee('Ganti dokter')
        ->call('bukaGantiDokter', $this->visit->id)
        ->set('gantiDokter.doctor_id', $this->to->id)
        ->set('gantiDokter.reason', 'Salah input admin')
        ->call('simpanGantiDokter')
        ->assertHasNoErrors()
        ->assertSet('gantiDokter', []);

    $invoice = $this->invoice->fresh();
    expect($this->visit->fresh()->doctor_id)->toBe($this->to->id)
        ->and($this->record->fresh()->doctor_id)->toBe($this->to->id)
        ->and((int) $this->record->fresh()->version)->toBe($version + 1)
        ->and($this->record->versions()->latest('version')->value('reason'))->toContain('Ganti dokter')
        ->and($invoice->items()->whereNotNull('procedure_id')->value('doctor_id'))->toBe($this->to->id)
        ->and($invoice->items()->whereNull('procedure_id')->whereNotNull('doctor_id')->count())->toBe(0)
        ->and($invoice->total)->toBe($total)
        ->and($invoice->status)->toBe(Invoice::STATUS_PAID)
        ->and($this->kontrol->fresh()->doctor_id)->toBe($this->to->id)
        ->and(AuditLog::where('action', 'visit.ganti_dokter')->exists())->toBeTrue();

    $payroll = Payroll::forMonth($this->from->clinic_id, now());
    expect($payroll->firstWhere('doctor.id', $this->to->id)['gross'] ?? 0)->toBeGreaterThanOrEqual(300000)
        ->and($payroll->firstWhere('doctor.id', $this->from->id)['gross'] ?? 0)->toBe($feeBefore - 300000);
});

it('nomor antrean baru tidak bentrok dengan antrean dokter tujuan', function () {
    sebagai('owner', 'owner', $this->batu);
    Visit::create([
        'patient_id' => $this->visit->patient_id, 'doctor_id' => $this->to->id, 'branch_id' => $this->visit->branch_id,
        'visit_date' => $this->visit->visit_date, 'queue_number' => $this->visit->queue_number, 'status' => VisitStatus::Batal,
    ]);

    Livewire::test(Antrean::class)
        ->call('bukaGantiDokter', $this->visit->id)
        ->set('gantiDokter.doctor_id', $this->to->id)
        ->set('gantiDokter.reason', 'Salah input')
        ->call('simpanGantiDokter')
        ->assertHasNoErrors();

    $visit = $this->visit->fresh();
    expect($visit->doctor_id)->toBe($this->to->id)
        ->and($visit->queue_number)->toBe(Visit::where(['branch_id' => $visit->branch_id, 'doctor_id' => $this->to->id])->whereDate('visit_date', $visit->visit_date)->max('queue_number'));
});

it('admin hanya boleh mengganti dokter sebelum pasien diperiksa', function () {
    sebagai('admin', 'admin', $this->batu);

    // Sudah diperiksa & lunas → ditolak.
    Livewire::test(Kasir::class)->call('open', $this->invoice->id)->assertDontSee('bukaGantiDokter');
    Livewire::test(Antrean::class)->call('bukaGantiDokter', $this->visit->id)->assertForbidden();

    // Belum diperiksa → boleh.
    $waiting = Visit::where('branch_id', $this->batu->id)->whereDate('visit_date', today())
        ->where('status', VisitStatus::Menunggu)->whereDoesntHave('invoice')->whereDoesntHave('medicalRecord')->firstOrFail();
    $target = Doctor::where('clinic_id', $this->from->clinic_id)->where('is_active', true)->whereKeyNot($waiting->doctor_id)->firstOrFail();

    Livewire::test(Antrean::class)
        ->call('bukaGantiDokter', $waiting->id)
        ->set('gantiDokter.doctor_id', $target->id)
        ->set('gantiDokter.reason', 'Salah pilih dokter')
        ->call('simpanGantiDokter')
        ->assertHasNoErrors();

    expect($waiting->fresh()->doctor_id)->toBe($target->id);
});

it('menolak dokter sama, dokter nonaktif, alasan kosong, dan kunjungan batal', function () {
    sebagai('owner', 'owner', $this->batu);
    $inactive = Doctor::create(['clinic_id' => $this->from->clinic_id, 'name' => 'drg. Nonaktif', 'is_active' => false]);

    $c = Livewire::test(Antrean::class)->call('bukaGantiDokter', $this->visit->id);
    $c->set('gantiDokter.doctor_id', $this->from->id)->set('gantiDokter.reason', 'x')->call('simpanGantiDokter')->assertHasErrors('gantiDokter.doctor_id');
    $c->set('gantiDokter.doctor_id', $inactive->id)->call('simpanGantiDokter')->assertHasErrors('gantiDokter.doctor_id');
    $c->set('gantiDokter.doctor_id', $this->to->id)->set('gantiDokter.reason', '')->call('simpanGantiDokter')->assertHasErrors('gantiDokter.reason');
    expect($this->visit->fresh()->doctor_id)->toBe($this->from->id);

    $this->visit->update(['status' => VisitStatus::Batal]);
    Livewire::test(Antrean::class)->call('bukaGantiDokter', $this->visit->id)->assertForbidden();
});

it('tidak bisa mengganti kunjungan di cabang yang tidak boleh diakses', function () {
    sebagai('admin.malang', 'admin', Branch::where('code', '!=', 'BTU')->firstOrFail());
    $waiting = Visit::where('branch_id', $this->batu->id)->where('status', VisitStatus::Menunggu)->firstOrFail();

    Livewire::test(Antrean::class)->call('bukaGantiDokter', $waiting->id);
})->throws(Illuminate\Database\Eloquent\ModelNotFoundException::class);

it('mengingatkan bila gaji bulan itu sudah dicatat ke pengeluaran', function () {
    sebagai('owner', 'owner', $this->batu);
    $cat = ExpenseCategory::firstOrCreate(['clinic_id' => $this->from->clinic_id, 'is_system' => true], ['name' => 'Gaji dan bagi hasil']);
    Expense::create(['branch_id' => $this->batu->id, 'expense_category_id' => $cat->id, 'date' => today(), 'amount' => 1000, 'description' => '[GJI '.today()->format('Y-m').'] '.$this->from->name]);

    Livewire::test(Kasir::class)
        ->call('bukaGantiDokter', $this->visit->id)
        ->set('gantiDokter.doctor_id', $this->to->id)
        ->set('gantiDokter.reason', 'Salah input')
        ->call('simpanGantiDokter')
        ->assertDispatched('toast', fn ($name, $params) => str_contains($params['message'], 'Catat ke pengeluaran'));
});
