<?php

use App\Livewire\Modules\KontrolAbsen;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\EmployeeShiftAttendance;
use App\Models\ScheduleOverride;
use App\Models\User;
use App\Support\AttendanceBoard;
use App\Support\BranchContext;
use App\Support\Settings;
use Carbon\Carbon;
use Livewire\Livewire;

/*
 * Menu Kontrol absen: jadwal dokter & asisten vs absen per shift pada satu tanggal.
 */

beforeEach(function () {
    $this->seed();
    $this->travelTo(Carbon::create(2026, 12, 7, 11, 0)); // Senin
    $this->batu = Branch::where('code', 'BTU')->firstOrFail();
    $this->batu->update(['operating_hours' => array_fill_keys(range(1, 7), [['09:00', '14:00'], ['16:00', '21:00']])]);
    $this->clinicId = $this->batu->clinic_id;
    Settings::set('assistant_hourly_rate', '10000');

    $this->asisten = function (string $name, ?array $schedule = null): Employee {
        $e = Employee::create(['clinic_id' => $this->clinicId, 'primary_branch_id' => $this->batu->id, 'name' => $name, 'position' => 'Asisten dokter', 'base_salary' => 0]);
        if ($schedule) {
            EmployeeSchedule::create(['employee_id' => $e->id, 'branch_id' => $this->batu->id, 'day_of_week' => 1, 'starts_at' => $schedule[0], 'ends_at' => $schedule[1]]);
        }

        return $e;
    };
    $this->absen = fn (Employee $e, int $shift, string $in, ?string $out = null) => EmployeeShiftAttendance::create([
        'employee_id' => $e->id, 'branch_id' => $this->batu->id, 'date' => '2026-12-07', 'shift' => $shift,
        'check_in_at' => '2026-12-07 '.$in, 'check_out_at' => $out ? '2026-12-07 '.$out : null, 'source' => 'lokasi',
    ]);

    test()->actingAs(User::where('username', 'owner')->firstOrFail());
    session([BranchContext::SESSION_ROLE => 'owner', BranchContext::SESSION_BRANCH => BranchContext::ALL]);
});

function papanAbsen(): \Illuminate\Support\Collection
{
    $board = AttendanceBoard::forDate(test()->clinicId, Branch::whereKey(test()->batu->id)->get()->keyBy('id'), Carbon::parse('2026-12-07'));

    return $board['branches'][0]['shifts']->flatten(1)->keyBy('name');
}

it('menandai hadir, terlambat, masih bekerja, belum clock out, tidak hadir, belum waktunya, dan di luar jadwal', function () {
    ($this->absen)(($this->asisten)('A Terlambat', ['09:00', '13:00']), 1, '09:20');
    ($this->asisten)('B Bolos', ['09:00', '10:30']);
    ($this->asisten)('C Sore', ['16:00', '20:00']);
    ($this->absen)(($this->asisten)('D Pengganti'), 1, '09:00');
    ($this->absen)(($this->asisten)('E Lupa', ['08:00', '10:00']), 1, '08:00');
    ($this->absen)(($this->asisten)('F Lengkap', ['09:00', '10:00']), 1, '08:55', '10:05');

    $rows = papanAbsen();

    expect($rows['A Terlambat']['status'])->toBe('bekerja')
        ->and($rows['A Terlambat']['late'])->toBe(20)
        ->and($rows['B Bolos']['status'])->toBe('tidak_hadir')
        ->and($rows['C Sore']['status'])->toBe('belum_waktunya')
        ->and($rows['D Pengganti']['scheduled'])->toBeFalse()
        ->and($rows['E Lupa']['status'])->toBe('lupa_pulang')
        ->and($rows['F Lengkap']['status'])->toBe('hadir')
        ->and($rows['F Lengkap']['late'])->toBe(0)
        // 70 menit → dibulatkan 60 menit × Rp10.000
        ->and($rows['F Lengkap']['pay']['minutes'])->toBe(60)
        ->and($rows['F Lengkap']['pay']['amount'])->toBe(10000);
});

it('dokter yang libur lewat perubahan jadwal tidak dihitung terjadwal', function () {
    $doctor = Doctor::create(['clinic_id' => $this->clinicId, 'primary_branch_id' => $this->batu->id, 'name' => 'drg. Libur Uji', 'base_salary' => 0]);
    DoctorSchedule::create(['doctor_id' => $doctor->id, 'branch_id' => $this->batu->id, 'day_of_week' => 1, 'starts_at' => '09:00', 'ends_at' => '13:00']);
    $other = Doctor::create(['clinic_id' => $this->clinicId, 'primary_branch_id' => $this->batu->id, 'name' => 'drg. Praktik Uji', 'base_salary' => 0]);
    DoctorSchedule::create(['doctor_id' => $other->id, 'branch_id' => $this->batu->id, 'day_of_week' => 1, 'starts_at' => '16:00', 'ends_at' => '20:00']);

    expect(papanAbsen()->has('drg. Libur Uji'))->toBeTrue();

    ScheduleOverride::create(['doctor_id' => $doctor->id, 'date' => '2026-12-07', 'type' => ScheduleOverride::TYPE_OFF]);
    $rows = papanAbsen();

    expect($rows->has('drg. Libur Uji'))->toBeFalse()
        ->and($rows['drg. Praktik Uji']['status'])->toBe('belum_waktunya')
        ->and($rows['drg. Praktik Uji']['plan'])->toBe('16.00–20.00');
});

it('menampilkan menu Kontrol absen untuk Owner dan berpindah tanggal', function () {
    ($this->asisten)('A Terlambat', ['09:00', '13:00']);

    $this->get(route('kontrol-absen'))->assertOk()->assertSee('Kontrol absen harian')->assertSee('A Terlambat');

    Livewire::test(KontrolAbsen::class)
        ->assertSet('date', '2026-12-07')
        ->call('shiftDay', -1)->assertSet('date', '2026-12-06')
        ->call('goToday')->assertSet('date', '2026-12-07')
        ->set('date', 'ngawur')->assertOk();
});

it('menu Kontrol absen tertutup untuk Admin', function () {
    test()->actingAs(User::where('username', 'admin')->firstOrFail());
    session([BranchContext::SESSION_ROLE => 'admin', BranchContext::SESSION_BRANCH => $this->batu->id]);

    $this->get(route('kontrol-absen'))->assertForbidden();
});
