<?php

use App\Livewire\Modules\Pasien;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use App\Support\Access;
use App\Support\BranchContext;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * 1 Des 2026: pasien diberi penanda cabang asal (Batu/Malang) untuk filter.
 * Bukan batas akses — semua cabang tetap bisa mencari & membuka pasien mana pun.
 */

beforeEach(function () {
    $this->seed();
    $this->batu = Branch::where('code', 'BTU')->firstOrFail();
    $this->malang = Branch::where('code', '!=', 'BTU')->firstOrFail();
});

function cabangLogin(string $username, string $role, string|int $branch): void
{
    test()->actingAs(User::where('username', $username)->firstOrFail());
    session([BranchContext::SESSION_ROLE => $role, BranchContext::SESSION_BRANCH => $branch]);
    Access::flush();
}

function jalankanPenandaCabang(): void
{
    (require database_path('migrations/2026_12_01_000003_add_branch_id_to_patients.php'))->up();
}

it('mengisi cabang pasien baru dengan cabang aktif dan bisa diubah', function () {
    cabangLogin('admin.malang', 'admin', $this->malang->id);

    Livewire::test(Pasien::class)
        ->call('create')
        ->assertSet('patient.branch_id', $this->malang->id)
        ->set('patient.name', 'Pasien Penanda')
        ->call('save')
        ->assertHasNoErrors();

    $p = Patient::where('name', 'Pasien Penanda')->firstOrFail();
    expect($p->branch_id)->toBe($this->malang->id);

    Livewire::test(Pasien::class)
        ->call('edit', $p->id)
        ->set('patient.branch_id', $this->batu->id)
        ->call('save')
        ->assertHasNoErrors();

    expect($p->fresh()->branch_id)->toBe($this->batu->id);
});

it('menolak cabang milik klinik lain', function () {
    cabangLogin('owner', 'owner', $this->batu->id);
    $other = Clinic::create(['name' => 'Klinik Lain']);
    $asing = Branch::create(['clinic_id' => $other->id, 'code' => 'XYZ', 'name' => 'Cabang Asing']);

    Livewire::test(Pasien::class)
        ->call('create')
        ->set('patient.name', 'Pasien Asing')
        ->set('patient.branch_id', $asing->id)
        ->call('save')
        ->assertHasErrors('patient.branch_id');
});

it('memfilter daftar pasien per cabang tanpa membatasi akses cabang lain', function () {
    $pBatu = Patient::orderBy('id')->firstOrFail();
    $pMalang = Patient::orderBy('id')->skip(1)->firstOrFail();
    $pBatu->update(['name' => 'Penanda Batu Uji', 'branch_id' => $this->batu->id]);
    $pMalang->update(['name' => 'Penanda Malang Uji', 'branch_id' => $this->malang->id]);

    cabangLogin('admin.malang', 'admin', $this->malang->id);

    Livewire::test(Pasien::class)
        ->set('search', 'Penanda')
        ->set('branchFilter', (string) $this->batu->id)
        ->assertSee('Penanda Batu Uji')
        ->assertDontSee('Penanda Malang Uji')
        ->set('branchFilter', '')
        ->assertSee('Penanda Batu Uji')
        ->assertSee('Penanda Malang Uji')
        ->call('open', $pBatu->id)
        ->assertSet('selected', $pBatu->id);
});

it('mengisi cabang pasien hasil impor SQL tanpa branch_id saat Data pasien dibuka', function () {
    DB::table('patients')->insert([
        'clinic_id' => $this->batu->clinic_id, 'medical_record_number' => 'ZZ-998', 'name' => 'Impor SQL',
        'gender' => 'P', 'allergies' => 'Tidak ada', 'registration_paid' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    cabangLogin('admin.malang', 'admin', $this->malang->id);

    Livewire::test(Pasien::class);

    expect(Patient::where('name', 'Impor SQL')->value('branch_id'))->toBe($this->batu->id);
});

it('mengisi cabang pasien lama dari jejak kunjungan, sisanya Batu', function () {
    DB::table('patients')->update(['branch_id' => null]);
    $malangVisit = Visit::where('branch_id', $this->malang->id)->orderBy('visit_date')->firstOrFail();
    $hasEarlierBatu = Visit::where('patient_id', $malangVisit->patient_id)->where('branch_id', $this->batu->id)
        ->where('visit_date', '<', $malangVisit->visit_date)->exists();
    $tanpaJejak = Patient::create(['clinic_id' => $this->batu->clinic_id, 'medical_record_number' => 'ZZ-999', 'name' => 'Tanpa Jejak', 'gender' => 'L', 'allergies' => 'Tidak ada']);

    jalankanPenandaCabang();

    expect(Patient::whereNull('branch_id')->count())->toBe(0)
        ->and($tanpaJejak->fresh()->branch_id)->toBe($this->batu->id);
    if (! $hasEarlierBatu) {
        expect(Patient::find($malangVisit->patient_id)->branch_id)->toBe($this->malang->id);
    }
});
