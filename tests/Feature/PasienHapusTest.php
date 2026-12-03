<?php

use App\Livewire\Modules\Pasien;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use App\Support\Access;
use App\Support\BranchContext;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Hapus data pasien (3 Des 2026): khusus Owner, hanya pasien tanpa riwayat/transaksi apa pun.
 */

beforeEach(function () {
    $this->seed();
    $this->batu = Branch::where('code', 'BTU')->firstOrFail();
    $this->kosong = Patient::create(['clinic_id' => $this->batu->clinic_id, 'branch_id' => $this->batu->id,
        'medical_record_number' => 'ZZ-901', 'name' => 'Pasien Salah Input', 'gender' => 'L', 'allergies' => 'Tidak ada']);
});

function hapusPasienLogin(string $username, string $role, string|int $branch): void
{
    $ctx = [BranchContext::SESSION_ROLE => $role, BranchContext::SESSION_BRANCH => $branch];
    test()->actingAs(User::where('username', $username)->firstOrFail())->withSession($ctx);
    session($ctx);
    Access::flush();
}

it('Owner menghapus pasien yang belum punya riwayat, tercatat di audit', function () {
    hapusPasienLogin('owner', 'owner', 'all');

    Livewire::test(Pasien::class)
        ->set('search', 'Salah Input')
        ->assertSeeHtml('askDelete('.$this->kosong->id.')')
        ->call('askDelete', $this->kosong->id)
        ->assertSee('Hapus permanen')
        ->call('confirmDelete')
        ->assertSet('deletingId', null);

    expect(Patient::find($this->kosong->id))->toBeNull()
        ->and(AuditLog::where('action', 'pasien.hapus')->latest('id')->first()->changes['no_rm'] ?? null)->toBe('ZZ-901');
});

function antreanPasien(Patient $p, string $status): Visit
{
    return Visit::create(['patient_id' => $p->id, 'doctor_id' => Doctor::orderBy('id')->value('id'), 'branch_id' => $p->branch_id,
        'visit_date' => today()->toDateString(), 'queue_number' => 900 + Visit::count(), 'purpose' => 'Periksa', 'status' => $status]);
}

it('pasien yang baru di antrean (belum diperiksa) bisa dihapus, antreannya ikut terhapus', function () {
    hapusPasienLogin('owner', 'owner', 'all');
    $a = antreanPasien($this->kosong, 'menunggu');
    $b = antreanPasien($this->kosong, 'batal');

    expect($this->kosong->hasHistory())->toBeFalse();

    Livewire::test(Pasien::class)
        ->set('search', 'Salah Input')
        ->assertSeeHtml('askDelete('.$this->kosong->id.')')
        ->call('askDelete', $this->kosong->id)->call('confirmDelete');

    expect(Patient::find($this->kosong->id))->toBeNull()
        ->and(Visit::whereKey([$a->id, $b->id])->count())->toBe(0)
        ->and(AuditLog::where('action', 'pasien.hapus')->latest('id')->first()->changes['antrean_dihapus'])->toHaveCount(2);
});

it('pasien yang hanya punya janji temu bisa dihapus setelah konfirmasi, janjinya ikut terhapus', function () {
    hapusPasienLogin('owner', 'owner', 'all');
    $janji = Appointment::create(['clinic_id' => $this->kosong->clinic_id, 'patient_id' => $this->kosong->id, 'branch_id' => $this->batu->id,
        'date' => today()->addDays(3)->toDateString(), 'time' => '09:30', 'purpose' => 'Kontrol']);

    expect($this->kosong->hasHistory())->toBeFalse()
        ->and($this->kosong->historyReasons())->toBe([]);

    Livewire::test(Pasien::class)
        ->call('askDelete', $this->kosong->id)
        ->assertSee('1 janji temu')
        ->assertSee('Hapus permanen')
        ->call('confirmDelete');

    expect(Patient::find($this->kosong->id))->toBeNull()
        ->and(Appointment::find($janji->id))->toBeNull();
});

it('pasien yang antreannya sudah diperiksa tidak bisa dihapus', function () {
    hapusPasienLogin('owner', 'owner', 'all');
    antreanPasien($this->kosong, 'diperiksa');

    expect($this->kosong->hasHistory())->toBeTrue();

    Livewire::test(Pasien::class)->call('askDelete', $this->kosong->id)->call('confirmDelete');

    expect(Patient::find($this->kosong->id))->not->toBeNull();
});

it('pasien yang sudah punya rekam medis tidak bisa dihapus dan tombolnya tidak tampil', function () {
    hapusPasienLogin('owner', 'owner', 'all');
    $lama = Patient::whereIn('id', DB::table('medical_records')->select('patient_id'))->firstOrFail();

    Livewire::test(Pasien::class)
        ->set('search', $lama->medical_record_number)
        ->assertSeeHtml('askDelete('.$lama->id.')')
        ->call('askDelete', $lama->id)
        ->assertSee('Pasien tidak bisa dihapus')
        ->assertSee('sudah ada rekam medis / tindakan')
        ->assertDontSee('Hapus permanen')
        ->call('confirmDelete');

    expect(Patient::find($lama->id))->not->toBeNull();
});

it('riwayat impor Assist.id juga menghalangi penghapusan', function () {
    hapusPasienLogin('owner', 'owner', 'all');
    DB::table('patient_legacy_visits')->insert(['patient_id' => $this->kosong->id, 'branch_id' => $this->batu->id,
        'visit_date' => '2024-01-02', 'source' => 'excel', 'created_at' => now(), 'updated_at' => now()]);

    expect($this->kosong->hasHistory())->toBeTrue();

    Livewire::test(Pasien::class)->call('askDelete', $this->kosong->id)->call('confirmDelete');

    expect(Patient::find($this->kosong->id))->not->toBeNull();
});

it('Admin tidak bisa menghapus pasien', function () {
    hapusPasienLogin('admin', 'admin', $this->batu->id);

    Livewire::test(Pasien::class)
        ->assertDontSeeHtml('askDelete(')
        ->call('askDelete', $this->kosong->id)->assertForbidden();

    expect(Patient::find($this->kosong->id))->not->toBeNull();
});
