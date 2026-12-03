<?php

namespace App\Support;

use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\Visit;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Laporan rekap kunjungan untuk analisis Owner: pasien baru vs lama, tren bulanan & perkiraan,
 * demografi (gender, umur, pekerjaan, perujuk), tindakan & diagnosis, operasional, dan retensi.
 * Hanya membaca data; dipakai tab Kunjungan di Laporan dan ekspor Excel-nya.
 *
 * Kunjungan = kunjungan yang tidak batal (pasien hadir). Pasien baru = pasien yang kunjungan pertamanya
 * (di cabang mana pun) jatuh di periode, tanpa riwayat kunjungan lama hasil impor sebelumnya, dan bukan
 * pasien lama hasil impor (pasien impor ditandai sudah bayar pendaftaran tanpa pernah ditagih pendaftaran).
 */
class VisitReport
{
    public const AGE_GROUPS = [
        '0–5' => [0, 5], '6–12' => [6, 12], '13–17' => [13, 17], '18–25' => [18, 25],
        '26–35' => [26, 35], '36–45' => [36, 45], '46–60' => [46, 60], '> 60' => [61, 200],
    ];

    public const UNKNOWN_AGE = 'Tidak diketahui';

    /** Pasien dianggap "lama tidak kembali" bila kunjungan terakhirnya 6–18 bulan lalu. */
    public const LAPSED_MIN_MONTHS = 6;

    public const LAPSED_MAX_MONTHS = 18;

    private int $clinicId;

    /** @var array<int,int> */
    private array $branchIds;

    /** @var Collection<int,array{date:Carbon,branch_id:int}>|null pasien baru: patient_id → kunjungan pertama */
    private ?Collection $newPatients = null;

    public function __construct(int $clinicId, Collection $branches)
    {
        $this->clinicId = $clinicId;
        $this->branchIds = $branches->keys()->map(fn ($id) => (int) $id)->all();
    }

    public static function build(int $clinicId, Collection $branches, Carbon $from, Carbon $to): array
    {
        return (new self($clinicId, $branches))->make($from, $to);
    }

    public function make(Carbon $from, Carbon $to): array
    {
        $visits = $this->visits($from, $to);
        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        [$prevFrom, $prevTo] = [$from->copy()->subDays($days)->startOfDay(), $from->copy()->subDay()->endOfDay()];

        $summary = $this->summary($visits, $from, $to, $days);
        $previous = $this->summary($this->visits($prevFrom, $prevTo), $prevFrom, $prevTo, $days);

        $patients = $visits->pluck('patient')->unique('id')->values();
        $newIds = $this->newIdsBetween($from, $to);

        return [
            'from' => $from, 'to' => $to, 'days' => $days,
            'prevFrom' => $prevFrom, 'prevTo' => $prevTo,
            'summary' => $summary,
            'previous' => $previous,
            'monthly' => $this->monthly($to),
            'forecast' => $this->forecast(),
            'gender' => $this->gender($patients, $newIds),
            'ages' => $this->ages($patients, $to),
            'occupations' => $this->topText($patients, 'occupation'),
            'referrers' => $this->topText($patients->filter(fn ($p) => $newIds->has($p->id)), 'referred_by', false),
            'procedures' => $this->procedures($from, $to),
            'categories' => $this->procedureCategories($from, $to),
            'diagnoses' => $this->diagnoses($from, $to),
            'doctors' => $this->doctors($visits, $newIds),
            'weekdays' => $this->weekdays($visits),
            'hours' => $this->hours($visits),
            'waiting' => $this->waiting($visits),
            'appointments' => $this->appointments($from, $to),
            'retention' => $this->retention($newIds),
            'lapsed' => $this->lapsed(),
        ];
    }

    /** Kunjungan hadir (tidak batal) di cabang & periode. */
    private function visits(Carbon $from, Carbon $to): Collection
    {
        return Visit::query()
            ->whereIn('branch_id', $this->branchIds)
            ->whereBetween('visit_date', [$from->toDateString(), $to->toDateString()])
            ->where('status', '!=', VisitStatus::Batal)
            ->whereHas('patient', fn ($q) => $q->where('clinic_id', $this->clinicId))
            ->with(['patient:id,clinic_id,gender,birth_date,occupation,referred_by', 'doctor:id,name'])
            ->get(['id', 'patient_id', 'doctor_id', 'branch_id', 'visit_date', 'status', 'created_at', 'called_at']);
    }

    private function summary(Collection $visits, Carbon $from, Carbon $to, int $days): array
    {
        $unique = $visits->pluck('patient_id')->unique()->count();
        $new = $this->newIdsBetween($from, $to)->count();
        $absent = Visit::query()->whereIn('branch_id', $this->branchIds)
            ->whereBetween('visit_date', [$from->toDateString(), $to->toDateString()])
            ->where('status', VisitStatus::Batal)->count();

        return [
            'visits' => $visits->count(),
            'patients' => $unique,
            'new' => $new,
            'old' => max(0, $unique - $new),
            'per_day' => $days ? round($visits->count() / $days, 1) : 0,
            'absent' => $absent,
        ];
    }

    /**
     * Semua pasien baru klinik: patient_id → tanggal & cabang kunjungan pertama.
     *
     * @return Collection<int,array{date:Carbon,branch_id:int}>
     */
    public function newPatients(): Collection
    {
        if ($this->newPatients !== null) {
            return $this->newPatients;
        }

        $first = DB::table('visits')
            ->join('patients', 'patients.id', '=', 'visits.patient_id')
            ->where('patients.clinic_id', $this->clinicId)
            ->where('visits.status', '!=', VisitStatus::Batal->value)
            ->orderBy('visits.visit_date')->orderBy('visits.id')
            ->get(['visits.patient_id', 'visits.visit_date', 'visits.branch_id', 'patients.registration_paid'])
            ->unique('patient_id');

        $legacy = DB::table('patient_legacy_visits')
            ->whereIn('patient_id', $first->pluck('patient_id'))
            ->groupBy('patient_id')
            ->selectRaw('patient_id, MIN(visit_date) as d')
            ->pluck('d', 'patient_id');

        $charged = $this->registrationCharged();

        return $this->newPatients = $first
            ->reject(fn ($v) => isset($legacy[$v->patient_id]) && $legacy[$v->patient_id] < $v->visit_date)
            ->reject(fn ($v) => $v->registration_paid && ! isset($charged[$v->patient_id]))
            ->mapWithKeys(fn ($v) => [(int) $v->patient_id => ['date' => Carbon::parse($v->visit_date), 'branch_id' => (int) $v->branch_id]]);
    }

    /** patient_id yang pernah ditagih biaya pendaftaran (tagihan tidak batal). */
    private function registrationCharged(): array
    {
        return DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->leftJoin('visits', 'visits.id', '=', 'invoices.visit_id')
            ->where('invoice_items.is_admin_fee', true)
            ->where('invoice_items.fee_kind', InvoiceItem::FEE_REGISTRATION)
            ->where('invoices.status', '!=', Invoice::STATUS_VOID)
            ->selectRaw('COALESCE(visits.patient_id, invoices.patient_id) as pid')
            ->pluck('pid')->filter()->flip()->all();
    }

    /** Pasien baru yang kunjungan pertamanya di cabang terpilih & rentang tanggal. */
    private function newIdsBetween(Carbon $from, Carbon $to): Collection
    {
        return $this->newPatients()->filter(fn ($n) => in_array($n['branch_id'], $this->branchIds, true)
            && $n['date']->between($from->copy()->startOfDay(), $to->copy()->endOfDay()));
    }

    /** Tren 12 bulan sampai bulan tanggal akhir; bulan berjalan diberi proyeksi akhir bulan. */
    private function monthly(Carbon $to): Collection
    {
        $end = $to->copy()->startOfMonth();
        $start = $end->copy()->subMonthsNoOverflow(11);

        $counts = Visit::query()->whereIn('branch_id', $this->branchIds)
            ->whereBetween('visit_date', [$start->toDateString(), $end->copy()->endOfMonth()->toDateString()])
            ->where('status', '!=', VisitStatus::Batal)
            ->get(['visit_date', 'patient_id'])
            ->groupBy(fn ($v) => $v->visit_date->format('Y-m'));

        $new = $this->newPatients()
            ->filter(fn ($n) => in_array($n['branch_id'], $this->branchIds, true))
            ->countBy(fn ($n) => $n['date']->format('Y-m'));

        return collect(range(0, 11))->map(function (int $i) use ($start, $counts, $new) {
            $month = $start->copy()->addMonthsNoOverflow($i);
            $key = $month->format('Y-m');
            $rows = $counts->get($key, collect());
            $row = [
                'month' => $month, 'key' => $key,
                'visits' => $rows->count(),
                'patients' => $rows->pluck('patient_id')->unique()->count(),
                'new' => (int) ($new[$key] ?? 0),
                'projected_visits' => null, 'projected_new' => null,
            ];

            if ($month->isSameMonth(today())) {
                $elapsed = today()->day;
                $total = today()->daysInMonth;
                $row['projected_visits'] = (int) round($row['visits'] / $elapsed * $total);
                $row['projected_new'] = (int) round($row['new'] / $elapsed * $total);
            }

            return $row;
        });
    }

    /**
     * Perkiraan bulan depan: janji temu yang sudah terjadwal + rata-rata pasien baru 3 bulan penuh terakhir.
     */
    private function forecast(): array
    {
        $next = today()->addMonthNoOverflow()->startOfMonth();

        $appointments = Appointment::query()
            ->where('clinic_id', $this->clinicId)
            ->whereIn('branch_id', $this->branchIds)
            ->whereBetween('date', [$next->toDateString(), $next->copy()->endOfMonth()->toDateString()])
            ->where('status', Appointment::SCHEDULED)
            ->get(['id', 'patient_id']);

        $visited = DB::table('visits')->whereIn('patient_id', $appointments->pluck('patient_id'))
            ->where('status', '!=', VisitStatus::Batal->value)->distinct()->pluck('patient_id')->flip();
        $legacy = DB::table('patient_legacy_visits')->whereIn('patient_id', $appointments->pluck('patient_id'))
            ->distinct()->pluck('patient_id')->flip();

        $months = collect(range(1, 3))->map(fn ($i) => today()->subMonthsNoOverflow($i)->format('Y-m'));
        $past = $this->monthly(today()->subMonthNoOverflow())->whereIn('key', $months)->where('visits', '>', 0);

        return [
            'month' => $next,
            'appointments' => $appointments->count(),
            'appointments_new' => $appointments->pluck('patient_id')->unique()
                ->reject(fn ($id) => isset($visited[$id]) || isset($legacy[$id]))->count(),
            'avg_new' => $past->isNotEmpty() ? (int) round($past->avg('new')) : null,
            'avg_visits' => $past->isNotEmpty() ? (int) round($past->avg('visits')) : null,
            'basis_months' => $past->count(),
        ];
    }

    private function gender(Collection $patients, Collection $newIds): array
    {
        $count = fn (Collection $list, string $g) => $list->where('gender', $g)->count();
        $new = $patients->filter(fn ($p) => $newIds->has($p->id));
        $old = $patients->reject(fn ($p) => $newIds->has($p->id));

        return [
            'L' => $count($patients, 'L'), 'P' => $count($patients, 'P'),
            'new' => ['L' => $count($new, 'L'), 'P' => $count($new, 'P')],
            'old' => ['L' => $count($old, 'L'), 'P' => $count($old, 'P')],
            'total' => $patients->count(),
        ];
    }

    /** Kelompok umur × gender (umur pada tanggal akhir laporan). */
    private function ages(Collection $patients, Carbon $at): Collection
    {
        $group = function (Patient $p) use ($at): string {
            if (! $p->birth_date || $p->birth_date->gt($at)) {
                return self::UNKNOWN_AGE;
            }
            $age = (int) $p->birth_date->diffInYears($at);
            foreach (self::AGE_GROUPS as $label => [$min, $max]) {
                if ($age >= $min && $age <= $max) {
                    return $label;
                }
            }

            return self::UNKNOWN_AGE;
        };

        $grouped = $patients->groupBy($group);

        return collect(array_keys(self::AGE_GROUPS))->push(self::UNKNOWN_AGE)->map(fn ($label) => [
            'label' => $label,
            'L' => $grouped->get($label, collect())->where('gender', 'L')->count(),
            'P' => $grouped->get($label, collect())->where('gender', 'P')->count(),
            'total' => $grouped->get($label, collect())->count(),
        ])->reject(fn ($r) => $r['label'] === self::UNKNOWN_AGE && $r['total'] === 0)->values();
    }

    /** 10 isian teks terbanyak (pekerjaan / perujuk), huruf besar-kecil disamakan. */
    private function topText(Collection $patients, string $field, bool $withEmpty = true): Collection
    {
        $rows = $patients->map(fn ($p) => trim((string) $p->{$field}))
            ->map(fn ($v) => in_array($v, ['', '-'], true) ? null : mb_convert_case($v, MB_CASE_TITLE));

        $top = $rows->filter()->countBy()->sortDesc()->take(10)
            ->map(fn ($c, $label) => ['label' => $label, 'count' => $c])->values();

        $empty = $rows->filter(fn ($v) => $v === null)->count();

        return $withEmpty && $empty ? $top->push(['label' => 'Tidak diisi', 'count' => $empty]) : $top;
    }

    /** Baris tindakan pada tagihan (tidak batal) dari kunjungan di periode. */
    private function procedureLines(Carbon $from, Carbon $to)
    {
        return DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->join('visits', 'visits.id', '=', 'invoices.visit_id')
            ->join('procedures', 'procedures.id', '=', 'invoice_items.procedure_id')
            ->where('procedures.clinic_id', $this->clinicId)
            ->whereIn('visits.branch_id', $this->branchIds)
            ->whereBetween('visits.visit_date', [$from->toDateString(), $to->toDateString()])
            ->where('invoices.status', '!=', Invoice::STATUS_VOID)
            ->where('invoice_items.is_admin_fee', false);
    }

    private function procedures(Carbon $from, Carbon $to): Collection
    {
        return $this->procedureLines($from, $to)
            ->groupBy('procedures.id', 'procedures.name', 'procedures.category')
            ->selectRaw('procedures.name, procedures.category, SUM(invoice_items.quantity) as qty, COUNT(DISTINCT visits.patient_id) as patients, SUM(invoice_items.amount) as total')
            ->orderByDesc('qty')->orderByDesc('total')
            ->limit(15)->get()
            ->map(fn ($r) => ['name' => $r->name, 'category' => $r->category, 'qty' => (int) $r->qty, 'patients' => (int) $r->patients, 'total' => (int) $r->total]);
    }

    private function procedureCategories(Carbon $from, Carbon $to): Collection
    {
        return $this->procedureLines($from, $to)
            ->groupBy('procedures.category')
            ->selectRaw('procedures.category, SUM(invoice_items.quantity) as qty, COUNT(DISTINCT visits.patient_id) as patients, SUM(invoice_items.amount) as total')
            ->orderByDesc('qty')->get()
            ->map(fn ($r) => ['category' => $r->category ?: 'Tanpa kategori', 'qty' => (int) $r->qty, 'patients' => (int) $r->patients, 'total' => (int) $r->total]);
    }

    private function diagnoses(Carbon $from, Carbon $to): Collection
    {
        return DB::table('diagnoses')
            ->join('visits', 'visits.id', '=', 'diagnoses.visit_id')
            ->join('patients', 'patients.id', '=', 'visits.patient_id')
            ->join('icd10_codes', 'icd10_codes.code', '=', 'diagnoses.icd10_code')
            ->where('patients.clinic_id', $this->clinicId)
            ->whereIn('visits.branch_id', $this->branchIds)
            ->whereBetween('visits.visit_date', [$from->toDateString(), $to->toDateString()])
            ->where('visits.status', '!=', VisitStatus::Batal->value)
            ->groupBy('icd10_codes.code', 'icd10_codes.name_id', 'icd10_codes.name_en')
            ->selectRaw('icd10_codes.code, COALESCE(icd10_codes.name_id, icd10_codes.name_en) as name, COUNT(*) as c')
            ->orderByDesc('c')->limit(10)->get()
            ->map(fn ($r) => ['code' => $r->code, 'name' => $r->name, 'count' => (int) $r->c]);
    }

    private function doctors(Collection $visits, Collection $newIds): Collection
    {
        return $visits->groupBy('doctor_id')->map(fn (Collection $g) => [
            'name' => $g->first()->doctor?->name ?? '—',
            'visits' => $g->count(),
            'patients' => $g->pluck('patient_id')->unique()->count(),
            'new' => $g->filter(fn ($v) => ($n = $newIds->get($v->patient_id)) && $n['date']->isSameDay($v->visit_date))
                ->pluck('patient_id')->unique()->count(),
        ])->sortByDesc('visits')->values();
    }

    private function weekdays(Collection $visits): Collection
    {
        $names = [1 => 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
        $counts = $visits->countBy(fn ($v) => $v->visit_date->dayOfWeekIso);
        // Rata-rata per hari: jumlah tanggal berbeda yang jatuh di hari itu.
        $dates = $visits->pluck('visit_date')->map->toDateString()->unique()
            ->countBy(fn ($d) => Carbon::parse($d)->dayOfWeekIso);

        return collect($names)->map(fn ($name, $iso) => [
            'label' => $name,
            'count' => (int) ($counts[$iso] ?? 0),
            'avg' => isset($dates[$iso]) ? round(($counts[$iso] ?? 0) / $dates[$iso], 1) : 0,
        ])->values();
    }

    /** Jam kedatangan (jam pendaftaran ke antrean). */
    private function hours(Collection $visits): Collection
    {
        $counts = $visits->filter(fn ($v) => $v->created_at)->countBy(fn ($v) => (int) $v->created_at->format('G'));
        if ($counts->isEmpty()) {
            return collect();
        }

        return collect(range(max(7, $counts->keys()->min()), min(22, max(7, $counts->keys()->max()))))
            ->map(fn ($h) => ['label' => sprintf('%02d.00', $h), 'count' => (int) ($counts[$h] ?? 0)]);
    }

    /** Lama tunggu: daftar antrean → dipanggil dokter, dalam menit (hari yang sama, maks. 8 jam). */
    private function waiting(Collection $visits): array
    {
        $minutes = $visits->filter(fn ($v) => $v->called_at && $v->created_at && $v->called_at->isSameDay($v->created_at))
            ->map(fn ($v) => (int) $v->created_at->diffInMinutes($v->called_at, false))
            ->filter(fn ($m) => $m >= 0 && $m <= 480)->sort()->values();

        return [
            'count' => $minutes->count(),
            'avg' => $minutes->isNotEmpty() ? (int) round($minutes->avg()) : null,
            'median' => $minutes->isNotEmpty() ? (int) $minutes->median() : null,
        ];
    }

    private function appointments(Carbon $from, Carbon $to): array
    {
        $rows = Appointment::query()
            ->where('clinic_id', $this->clinicId)
            ->whereIn('branch_id', $this->branchIds)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get(['status', 'source']);

        $status = collect(Appointment::STATUSES)->map(fn ($s, $key) => [
            'label' => $s[0], 'count' => $rows->where('status', $key)->count(),
        ]);
        $closed = $rows->whereIn('status', [Appointment::ARRIVED, Appointment::NO_SHOW])->count();
        $control = $rows->where('source', 'kontrol');
        $controlClosed = $control->whereIn('status', [Appointment::ARRIVED, Appointment::NO_SHOW])->count();

        return [
            'total' => $rows->count(),
            'status' => $status->values(),
            'arrival_rate' => $closed ? (int) round($rows->where('status', Appointment::ARRIVED)->count() / $closed * 100) : null,
            'control_total' => $control->count(),
            'control_arrived' => $control->where('status', Appointment::ARRIVED)->count(),
            'control_rate' => $controlClosed ? (int) round($control->where('status', Appointment::ARRIVED)->count() / $controlClosed * 100) : null,
        ];
    }

    /** Pasien baru di periode yang sudah datang lagi (kunjungan kedua di cabang mana pun). */
    private function retention(Collection $newIds): array
    {
        if ($newIds->isEmpty()) {
            return ['new' => 0, 'returned' => 0, 'rate' => null];
        }

        $counts = DB::table('visits')->whereIn('patient_id', $newIds->keys())
            ->where('status', '!=', VisitStatus::Batal->value)
            ->groupBy('patient_id')->selectRaw('patient_id, COUNT(DISTINCT visit_date) as c')
            ->pluck('c', 'patient_id');
        $returned = $counts->filter(fn ($c) => $c > 1)->count();

        return ['new' => $newIds->count(), 'returned' => $returned, 'rate' => (int) round($returned / $newIds->count() * 100)];
    }

    /**
     * Pasien yang lama tidak kembali (kunjungan terakhir 6–18 bulan lalu, termasuk riwayat impor),
     * menurut cabang asal pasien. Tidak bergantung rentang tanggal laporan.
     */
    private function lapsed(): array
    {
        $last = DB::table('visits')
            ->join('patients', 'patients.id', '=', 'visits.patient_id')
            ->where('patients.clinic_id', $this->clinicId)
            ->where('visits.status', '!=', VisitStatus::Batal->value)
            ->groupBy('visits.patient_id')->selectRaw('visits.patient_id, MAX(visits.visit_date) as d, COUNT(*) as c')
            ->get()->keyBy('patient_id');
        $legacy = DB::table('patient_legacy_visits')
            ->join('patients', 'patients.id', '=', 'patient_legacy_visits.patient_id')
            ->where('patients.clinic_id', $this->clinicId)
            ->groupBy('patient_legacy_visits.patient_id')
            ->selectRaw('patient_legacy_visits.patient_id, MAX(patient_legacy_visits.visit_date) as d, COUNT(*) as c')
            ->get()->keyBy('patient_id');

        $min = today()->subMonthsNoOverflow(self::LAPSED_MAX_MONTHS)->toDateString();
        $max = today()->subMonthsNoOverflow(self::LAPSED_MIN_MONTHS)->toDateString();

        $candidates = $last->keys()->merge($legacy->keys())->unique()
            ->mapWithKeys(fn ($id) => [$id => [
                'last' => max($last[$id]->d ?? '0000-00-00', $legacy[$id]->d ?? '0000-00-00'),
                'count' => (int) ($last[$id]->c ?? 0) + (int) ($legacy[$id]->c ?? 0),
            ]])
            ->filter(fn ($r) => $r['last'] >= $min && $r['last'] < $max);

        $patients = Patient::query()->whereIn('id', $candidates->keys())
            ->where(fn ($q) => $q->whereIn('branch_id', $this->branchIds)->orWhereNull('branch_id'))
            ->get(['id', 'clinic_id', 'branch_id', 'medical_record_number', 'name', 'phone', 'gender', 'birth_date']);

        $rows = $patients->map(fn (Patient $p) => [
            'patient' => $p,
            'last' => Carbon::parse($candidates[$p->id]['last']),
            'count' => $candidates[$p->id]['count'],
        ])->sortByDesc(fn ($r) => [$r['count'], $r['last']->timestamp])->values();

        return ['total' => $rows->count(), 'rows' => $rows->take(50)->values(), 'all' => $rows];
    }
}
