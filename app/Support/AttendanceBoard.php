<?php

namespace App\Support;

use App\Models\Doctor;
use App\Models\DoctorShiftAttendance;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\EmployeeShiftAttendance;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Data menu Kontrol absen: jadwal dokter & asisten pada satu tanggal dibandingkan dengan absen shift-nya.
 * Jadwal dokter dari Doctor::scheduleOn() (termasuk pindah/libur), asisten dari EmployeeSchedule.
 * Sesi jadwal masuk shift pagi/sore menurut jam mulainya terhadap batas shift cabang (sama dengan absen).
 */
class AttendanceBoard
{
    public const STATUSES = [
        'hadir' => ['Hadir', 'bg-leaf-100 text-brand-700'],
        'bekerja' => ['Masih bekerja', 'bg-sky-soft text-sky-ink'],
        'lupa_pulang' => ['Belum clock out', 'bg-amber-soft text-amber-ink'],
        'belum_waktunya' => ['Belum waktunya', 'bg-mist text-muted'],
        'belum_datang' => ['Belum datang', 'bg-orange-soft text-orange-ink'],
        'tidak_hadir' => ['Tidak hadir', 'bg-rose-soft text-rose-ink'],
    ];

    /**
     * @param  Collection  $branches  cabang yang ditampilkan, keyBy id
     * @return array{date:Carbon, hourly:bool, branches:Collection, summary:array<string,int>}
     */
    public static function forDate(int $clinicId, Collection $branches, Carbon $date, ?Carbon $now = null): array
    {
        $now ??= now();
        $date = $date->copy()->startOfDay();
        $service = app(AttendanceService::class);
        $ids = $branches->keys()->all();
        $hourly = Settings::assistantHourly($date);
        $rate = Settings::int('assistant_hourly_rate');

        $doctorRecords = DoctorShiftAttendance::with('doctor', 'branch')
            ->whereHas('doctor', fn ($q) => $q->where('clinic_id', $clinicId))
            ->whereIn('branch_id', $ids)->whereDate('date', $date)->get();
        $employeeRecords = EmployeeShiftAttendance::with('employee', 'branch')
            ->whereHas('employee', fn ($q) => $q->where('clinic_id', $clinicId))
            ->whereIn('branch_id', $ids)->whereDate('date', $date)->get();

        // Jadwal → [branch_id][shift][] = ['type','person','start','end']
        $plans = [];
        $doctors = Doctor::where('clinic_id', $clinicId)->where('is_active', true)
            ->with(['schedules', 'overrides' => fn ($q) => $q->whereDate('date', $date)])->get();
        foreach ($doctors as $d) {
            $slot = $d->scheduleOn($date);
            if (! $slot || ! $branches->has($slot['branch_id'])) {
                continue;
            }
            foreach (static::byShift($slot['sessions'], $service->shiftBoundary($branches[$slot['branch_id']], $date)) as $shift => $s) {
                $plans[$slot['branch_id']][$shift][] = ['type' => 'doctor', 'person' => $d] + $s;
            }
        }

        $assistants = Employee::where('clinic_id', $clinicId)->where('is_active', true)->where('position', 'Asisten dokter')->get();
        $schedules = EmployeeSchedule::whereIn('employee_id', $assistants->pluck('id')->merge($employeeRecords->pluck('employee_id'))->unique())
            ->get()->groupBy('employee_id');
        foreach ($assistants as $e) {
            $today = ($schedules->get($e->id) ?? collect())->filter(fn (EmployeeSchedule $s) => $s->appliesOn($date) && $branches->has($s->branch_id));
            foreach ($today->groupBy('branch_id') as $branchId => $rows) {
                $sessions = $rows->map(fn ($s) => ['starts_at' => $s->starts_at, 'ends_at' => $s->ends_at])->all();
                foreach (static::byShift($sessions, $service->shiftBoundary($branches[$branchId], $date)) as $shift => $s) {
                    $plans[$branchId][$shift][] = ['type' => 'employee', 'person' => $e] + $s;
                }
            }
        }

        $at = fn (?string $time) => $time ? $date->copy()->setTimeFromTimeString($time) : null;

        $entry = function (string $type, Model $person, ?array $plan, ?Model $record, int $shift, $branch) use ($at, $now, $date, $hourly, $rate, $service, $schedules) {
            $start = $at($plan['start'] ?? null);
            $end = $at($plan['end'] ?? null) ?? $at($service->windows($branch, $date)[$shift][1] ?? null);

            if ($record) {
                $status = match (true) {
                    ! $record->check_in_at || (bool) $record->check_out_at => 'hadir',
                    $end && $now->lt($end) => 'bekerja',
                    default => 'lupa_pulang',
                };
            } else {
                $status = match (true) {
                    $start && $now->lt($start) => 'belum_waktunya',
                    $end && $now->lt($end) => 'belum_datang',
                    default => 'tidak_hadir',
                };
            }

            $late = $record?->check_in_at && $start && $record->check_in_at->gt($start)
                ? (int) $start->diffInMinutes($record->check_in_at) : 0;

            $pay = null;
            if ($type === 'employee' && $record instanceof EmployeeShiftAttendance && $hourly) {
                $paid = $service->assistantPaidMinutes($record, $schedules->get($person->id) ?? collect());
                $hourRate = $person->hourly_rate ?? $rate;
                $pay = $paid + ['rate' => $hourRate, 'amount' => (int) round($paid['minutes'] * $hourRate / 60)];
            }

            return [
                'key' => $type.'-'.$person->id.'-'.$branch->id.'-'.$shift,
                'type' => $type,
                'name' => $person->name,
                'role' => $type === 'doctor' ? 'Dokter' : $person->position,
                'plan' => $plan ? Format::jam($plan['start']).'–'.Format::jam($plan['end']) : null,
                'scheduled' => (bool) $plan,
                'record' => $record,
                'status' => $status,
                'late' => $late,
                'manual' => $record && $record->source === DoctorShiftAttendance::SOURCE_MANUAL,
                'overtime' => $record instanceof EmployeeShiftAttendance ? (int) $record->overtime_minutes : 0,
                'pay' => $pay,
            ];
        };

        $board = $branches->map(function ($branch) use ($plans, $doctorRecords, $employeeRecords, $entry) {
            $shifts = collect([1, 2])->mapWithKeys(function (int $shift) use ($branch, $plans, $doctorRecords, $employeeRecords, $entry) {
                $rows = collect();
                $seen = [];
                foreach ($plans[$branch->id][$shift] ?? [] as $plan) {
                    $records = $plan['type'] === 'doctor' ? $doctorRecords->where('doctor_id', $plan['person']->id) : $employeeRecords->where('employee_id', $plan['person']->id);
                    $record = $records->where('branch_id', $branch->id)->firstWhere('shift', $shift);
                    $seen[$plan['type'].'-'.$plan['person']->id] = true;
                    $rows->push($entry($plan['type'], $plan['person'], $plan, $record, $shift, $branch));
                }
                // Absen tanpa jadwal (pengganti, tukar dadakan).
                foreach ([['doctor', $doctorRecords, 'doctor'], ['employee', $employeeRecords, 'employee']] as [$type, $records, $rel]) {
                    foreach ($records->where('branch_id', $branch->id)->where('shift', $shift) as $record) {
                        if (! isset($seen[$type.'-'.$record->{$rel}->id])) {
                            $rows->push($entry($type, $record->{$rel}, null, $record, $shift, $branch));
                        }
                    }
                }

                return [$shift => $rows->sortBy([fn ($a, $b) => $a['type'] <=> $b['type'], fn ($a, $b) => $a['name'] <=> $b['name']])->values()];
            });

            return ['branch' => $branch, 'shifts' => $shifts];
        })->values();

        $all = $board->flatMap(fn ($b) => $b['shifts']->flatten(1));

        return [
            'date' => $date,
            'hourly' => $hourly,
            'branches' => $board,
            'summary' => [
                'scheduled' => $all->where('scheduled', true)->count(),
                'present' => $all->whereNotNull('record')->count(),
                'late' => $all->where('late', '>', 0)->count(),
                'absent' => $all->whereIn('status', ['tidak_hadir', 'belum_datang'])->count(),
                'open' => $all->where('status', 'lupa_pulang')->count(),
                'unscheduled' => $all->where('scheduled', false)->count(),
            ],
        ];
    }

    /**
     * Gabungkan sesi jadwal per shift: [shift => ['start' => H:i, 'end' => H:i]] (sesi pertama s.d. sesi terakhir).
     *
     * @param  array<int, array{starts_at:string, ends_at:string}>  $sessions
     */
    public static function byShift(array $sessions, string $boundary): array
    {
        $out = [];
        foreach (collect($sessions)->sortBy('starts_at') as $s) {
            $start = substr((string) $s['starts_at'], 0, 5);
            $end = substr((string) $s['ends_at'], 0, 5);
            $shift = $start < $boundary ? 1 : 2;
            $out[$shift] = isset($out[$shift])
                ? ['start' => min($out[$shift]['start'], $start), 'end' => max($out[$shift]['end'], $end)]
                : ['start' => $start, 'end' => $end];
        }
        ksort($out);

        return $out;
    }
}
