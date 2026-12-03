<?php

/**
 * Menu Laporan kunjungan: pasien baru vs lama, demografi, tindakan, perkiraan bulan depan, ekspor Excel.
 */

use App\Enums\VisitStatus;
use App\Livewire\Modules\LaporanKunjungan;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use App\Support\BranchContext;
use App\Support\VisitReport;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed();
    $this->travelTo(now()->setDate(2026, 7, 20)->setTime(10, 0));
    $this->batu = Branch::where('code', 'BTU')->first();
    $this->malang = Branch::where('code', 'MLG')->first();
    $this->doctor = Doctor::first();
    $this->clinicId = $this->batu->clinic_id;
    $this->rm = 900;

    $this->patient = function (string $name, string $gender, ?string $birth, bool $registrationPaid = false, array $extra = []): Patient {
        return Patient::create([
            'clinic_id' => $this->clinicId, 'branch_id' => $this->batu->id,
            'medical_record_number' => 'Z-'.($this->rm++), 'name' => $name, 'gender' => $gender,
            'birth_date' => $birth, 'phone' => '081234567'.$this->rm, 'allergies' => 'Tidak ada',
            'registration_paid' => $registrationPaid,
        ] + $extra);
    };
    $this->visit = function (Patient $p, string $date, ?Branch $branch = null, VisitStatus $status = VisitStatus::Selesai): Visit {
        $branch ??= $this->batu;

        return Visit::create([
            'patient_id' => $p->id, 'doctor_id' => $this->doctor->id, 'branch_id' => $branch->id,
            'visit_date' => $date, 'queue_number' => Visit::nextQueueNumber($branch->id, $this->doctor->id, $date),
            'status' => $status,
        ]);
    };

    test()->actingAs(User::where('username', 'owner')->firstOrFail());
    session([BranchContext::SESSION_ROLE => 'owner', BranchContext::SESSION_BRANCH => BranchContext::ALL]);
});

function rekapMaret(?Branch $only = null): array
{
    $branches = Branch::query()->when($only, fn ($q) => $q->whereKey($only->id))->get()->keyBy('id');

    return VisitReport::build(test()->clinicId, $branches, now()->setDate(2026, 3, 1)->startOfDay(), now()->setDate(2026, 3, 31)->endOfDay());
}

it('membedakan pasien baru dan pasien lama di periode', function () {
    $baru = ($this->patient)('Baru Sekali', 'P', '1996-03-10');
    ($this->visit)($baru, '2026-03-05');
    ($this->visit)($baru, '2026-03-20'); // kunjungan kedua: tetap satu pasien baru

    $impor = ($this->patient)('Pasien Impor', 'L', '1980-01-01', true); // impor = sudah bayar pendaftaran, tak pernah ditagih
    ($this->visit)($impor, '2026-03-06');

    $riwayat = ($this->patient)('Ada Riwayat Lama', 'L', '2015-08-01');
    DB::table('patient_legacy_visits')->insert(['patient_id' => $riwayat->id, 'branch_id' => $this->batu->id, 'visit_date' => '2025-02-01', 'source' => 'uji', 'created_at' => now(), 'updated_at' => now()]);
    ($this->visit)($riwayat, '2026-03-07');

    $bulanLalu = ($this->patient)('Datang Februari', 'P', null);
    ($this->visit)($bulanLalu, '2026-02-25');
    ($this->visit)($bulanLalu, '2026-03-08');

    $tidakHadir = ($this->patient)('Tidak Hadir', 'P', '1990-01-01');
    ($this->visit)($tidakHadir, '2026-03-09', status: VisitStatus::Batal);

    $r = rekapMaret();

    expect($r['summary'])->toMatchArray(['visits' => 5, 'patients' => 4, 'new' => 1, 'old' => 3, 'absent' => 1])
        ->and($r['previous']['new'])->toBe(1) // pasien Februari
        ->and($r['retention'])->toMatchArray(['new' => 1, 'returned' => 1, 'rate' => 100])
        ->and($r['gender'])->toMatchArray(['L' => 2, 'P' => 2, 'total' => 4])
        ->and($r['gender']['new'])->toBe(['L' => 0, 'P' => 1]);

    $ages = $r['ages']->keyBy('label');
    expect($ages['26–35']['P'])->toBe(1)
        ->and($ages['46–60']['L'])->toBe(1)
        ->and($ages['6–12']['L'])->toBe(1)
        ->and($ages[VisitReport::UNKNOWN_AGE]['total'])->toBe(1);

    $maret = $r['monthly']->firstWhere('key', '2026-03');
    expect($maret['visits'])->toBe(5)->and($maret['new'])->toBe(1);
});

it('pasien baru dihitung di cabang kunjungan pertamanya', function () {
    $p = ($this->patient)('Pindah Cabang', 'L', '1999-01-01');
    ($this->visit)($p, '2026-03-03', $this->malang);
    ($this->visit)($p, '2026-03-10', $this->batu);

    expect(rekapMaret($this->malang)['summary']['new'])->toBe(1)
        ->and(rekapMaret($this->batu)['summary'])->toMatchArray(['new' => 0, 'old' => 1]);
});

it('perkiraan bulan depan memakai janji temu terjadwal dan rata-rata bulan sebelumnya', function () {
    $lama = ($this->patient)('Pasien Juni', 'P', '1990-01-01');
    ($this->visit)($lama, '2026-06-10');
    $calon = ($this->patient)('Calon Pasien', 'L', '2000-01-01');

    foreach ([$lama, $calon] as $p) {
        Appointment::create(['clinic_id' => $this->clinicId, 'patient_id' => $p->id, 'branch_id' => $this->batu->id,
            'doctor_id' => $this->doctor->id, 'date' => '2026-08-12', 'time' => '10:00', 'status' => Appointment::SCHEDULED]);
    }

    $f = rekapMaret()['forecast'];

    expect($f['month']->format('Y-m'))->toBe('2026-08')
        ->and($f['appointments'])->toBe(2)
        ->and($f['appointments_new'])->toBe(1)
        ->and($f['avg_new'])->not->toBeNull();
});

it('menampilkan menu Laporan kunjungan dan mengekspor Excel', function () {
    $p = ($this->patient)('Rina Rekap', 'P', '1995-05-05', false, ['occupation' => 'guru', 'referred_by' => 'drg. Sari']);
    ($this->visit)($p, '2026-03-05');

    Livewire::test(LaporanKunjungan::class)
        ->set('from', '2026-03-01')->set('to', '2026-03-31')
        ->assertSee('pasien baru per bulan')
        ->assertSee('Kelompok umur')
        ->assertSee('Guru')
        ->assertSee('Drg. Sari')
        ->assertSee('Lama tidak kembali')
        ->call('export')
        ->assertFileDownloaded('laporan-kunjungan-semua-cabang-20260301_20260331.xlsx');
});

it('menu Laporan kunjungan terpisah dan tertutup untuk Admin', function () {
    $this->get(route('laporan-kunjungan'))->assertOk()->assertSee('Laporan kunjungan');

    test()->actingAs(User::where('username', 'admin')->firstOrFail());
    session([BranchContext::SESSION_ROLE => 'admin', BranchContext::SESSION_BRANCH => $this->batu->id]);
    $this->get(route('laporan-kunjungan'))->assertForbidden();
});
