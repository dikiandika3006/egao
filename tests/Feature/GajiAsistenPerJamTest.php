<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\EmployeeShiftAttendance;
use App\Support\Payroll;
use App\Support\Settings;
use Carbon\Carbon;

/*
 * Gaji asisten per jam (Owner 4 Des 2026, mulai Desember 2026): jam per absen = pulang − masuk − lembur,
 * dibulatkan turun (bawaan 30 menit) × tarif per jam (per asisten, kosong = umum); lembur terpisah;
 * jam kosong memakai jadwal (perkiraan). Bulan sebelum Desember tetap upah per shift.
 */

beforeEach(function () {
    $this->seed();
    $this->batu = Branch::where('code', 'BTU')->firstOrFail();
    $this->batu->update(['operating_hours' => array_fill_keys(range(1, 7), [['09:00', '14:00'], ['16:00', '21:00']])]);
    $this->clinicId = $this->batu->clinic_id;
    Settings::set('assistant_morning_rate', '15000');
    Settings::set('assistant_evening_rate', '20000');
    Settings::set('assistant_overtime_rate', '5000');
    Settings::set('assistant_hourly_rate', '10000');
    $this->asisten = Employee::create([
        'clinic_id' => $this->clinicId, 'primary_branch_id' => $this->batu->id, 'name' => 'Asisten Per Jam',
        'position' => 'Asisten dokter', 'base_salary' => 0,
    ]);
});

function absenJam(string $date, int $shift, ?string $in, ?string $out, int $overtime = 0): EmployeeShiftAttendance
{
    return EmployeeShiftAttendance::create([
        'employee_id' => test()->asisten->id, 'branch_id' => test()->batu->id, 'date' => $date, 'shift' => $shift,
        'check_in_at' => $in ? $date.' '.$in : null, 'check_out_at' => $out ? $date.' '.$out : null,
        'overtime_minutes' => $overtime, 'source' => $in ? 'lokasi' : 'manual',
    ]);
}

function gajiPerJam(string $month = '2026-12-01'): array
{
    return Payroll::employeesForMonth(test()->clinicId, Carbon::parse($month))
        ->first(fn ($r) => $r['employee']->id === test()->asisten->id);
}

it('jam kerja dibulatkan turun ke 30 menit lalu dikali tarif umum per jam', function () {
    absenJam('2026-12-07', 1, '09:00', '16:40'); // 7 jam 40 menit → 7,5 jam

    $row = gajiPerJam();
    expect($row['pay_mode'])->toBe('jam')
        ->and($row['paid_hours'])->toEqual(7.5)
        ->and($row['hourly_rate'])->toBe(10000)
        ->and($row['ud'])->toBe(75000)
        ->and($row['total'])->toBe(75000);
});

it('lembur dibayar terpisah dan tidak dihitung ganda di upah per jam', function () {
    absenJam('2026-12-07', 1, '09:00', '15:10', 60); // 370 − 60 = 310 menit → 5 jam

    $row = gajiPerJam();
    expect($row['paid_hours'])->toEqual(5.0)
        ->and($row['ud'])->toBe(50000)
        ->and($row['overtime'])->toBe(5000)
        ->and($row['total'])->toBe(55000);
});

it('tarif per jam per asisten mengalahkan tarif umum', function () {
    $this->asisten->update(['hourly_rate' => 12000]);
    absenJam('2026-12-07', 1, '09:00', '13:00');

    expect(gajiPerJam()['ud'])->toBe(48000);
});

it('absen tanpa jam pulang atau tanpa jam sama sekali memakai jadwal sebagai perkiraan', function () {
    // Senin 7 Des: jadwal 09.00–13.00, lupa clock out → 4 jam.
    EmployeeSchedule::create(['employee_id' => $this->asisten->id, 'branch_id' => $this->batu->id, 'day_of_week' => 1, 'starts_at' => '09:00', 'ends_at' => '13:00']);
    absenJam('2026-12-07', 1, '09:00', null);
    // Selasa 8 Des: dicentang Owner tanpa jam & tanpa jadwal → jam shift pagi cabang 09.00–14.00 = 5 jam.
    absenJam('2026-12-08', 1, null, null);

    $row = gajiPerJam();
    expect($row['paid_hours'])->toEqual(9.0)
        ->and($row['estimated_count'])->toBe(2)
        ->and($row['ud'])->toBe(90000);
});

it('pembulatan bisa diubah di Pengaturan', function () {
    absenJam('2026-12-07', 1, '09:00', '16:40'); // 460 menit

    Settings::set('assistant_hour_rounding', '60');
    expect(gajiPerJam()['paid_hours'])->toEqual(7.0);

    Settings::set('assistant_hour_rounding', '1');
    expect(gajiPerJam()['ud'])->toBe((int) round(460 * 10000 / 60));
});

it('bulan sebelum Desember 2026 tetap upah per shift', function () {
    absenJam('2026-11-09', 1, '09:00', '16:40');

    $row = gajiPerJam('2026-11-01');
    expect($row['pay_mode'])->toBe('shift')
        ->and($row['ud'])->toBe(15000);
});

it('owner mengisi upah per jam asisten lewat form karyawan', function () {
    test()->actingAs(\App\Models\User::where('username', 'owner')->firstOrFail());
    session([\App\Support\BranchContext::SESSION_ROLE => 'owner', \App\Support\BranchContext::SESSION_BRANCH => \App\Support\BranchContext::ALL]);

    \Livewire\Livewire::test(\App\Livewire\Modules\Gaji::class)
        ->call('editEmployee', $this->asisten->id)
        ->set('employee.hourly_rate', '13000')
        ->call('saveEmployee')
        ->assertHasNoErrors();

    expect($this->asisten->fresh()->hourly_rate)->toBe(13000);
});
