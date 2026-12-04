<?php

namespace App\Support;

use App\Enums\VisitStatus;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Visit;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Data menu Laporan analisa (grafik): pemasukan per minggu/bulan/tahun per cabang, top 10 tindakan,
 * pemasukan vs pengeluaran, metode bayar, pemasukan per dokter, rata-rata per kunjungan.
 * Sumber angka sama dengan App\Support\Report: pemasukan = pembayaran per tanggal bayar (basis kas),
 * tindakan = item tindakan pada tagihan lunas per tanggal lunas.
 */
class AnalyticsReport
{
    public const SCALES = ['minggu' => 'Mingguan', 'bulan' => 'Bulanan', 'tahun' => 'Tahunan'];

    public const MAX_YEARS = 5;

    /** Warna tetap per urutan cabang (warna ikut cabang, bukan peringkat). */
    public const BRANCH_COLORS = ['#257de0', '#f47230', '#00b894'];

    /** @return array{0:Carbon,1:Carbon} rentang aman (default 12 bulan terakhir, maks. 5 tahun) */
    public static function range(?string $from, ?string $to): array
    {
        $default = now()->subMonthsNoOverflow(11)->startOfMonth();
        $from = rescue(fn () => Carbon::parse($from ?: $default)->startOfDay(), $default, false);
        $to = rescue(fn () => Carbon::parse($to ?: today())->endOfDay(), today()->endOfDay(), false);

        if ($to->lt($from)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        return [$from, $to->min($from->copy()->addYears(self::MAX_YEARS)->subDay()->endOfDay())];
    }

    public static function scale(?string $scale): string
    {
        return array_key_exists((string) $scale, self::SCALES) ? $scale : 'bulan';
    }

    /** Kunci kelompok untuk satu tanggal: minggu = Senin (minggu ISO), bulan = Y-m, tahun = Y. */
    public static function keyOf(Carbon $date, string $scale): string
    {
        return match ($scale) {
            'minggu' => $date->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
            'tahun' => $date->format('Y'),
            default => $date->format('Y-m'),
        };
    }

    /** @return Collection<string, array{key:string,start:Carbon,label:string,long:string}> semua kelompok di rentang, termasuk yang kosong */
    public static function buckets(Carbon $from, Carbon $to, string $scale): Collection
    {
        $buckets = collect();
        $cursor = match ($scale) {
            'minggu' => $from->copy()->startOfWeek(Carbon::MONDAY),
            'tahun' => $from->copy()->startOfYear(),
            default => $from->copy()->startOfMonth(),
        };

        while ($cursor->lte($to)) {
            $key = self::keyOf($cursor, $scale);
            $buckets[$key] = [
                'key' => $key,
                'start' => $cursor->copy(),
                'label' => match ($scale) {
                    'minggu' => $cursor->translatedFormat('j M'),
                    'tahun' => $cursor->format('Y'),
                    default => $cursor->translatedFormat('M y'),
                },
                'long' => match ($scale) {
                    'minggu' => 'Minggu '.$cursor->translatedFormat('j M').' – '.$cursor->copy()->addDays(6)->translatedFormat('j M Y'),
                    'tahun' => 'Tahun '.$cursor->format('Y'),
                    default => $cursor->translatedFormat('F Y'),
                },
            ];
            $cursor = match ($scale) {
                'minggu' => $cursor->addWeek(),
                'tahun' => $cursor->addYear(),
                default => $cursor->addMonthNoOverflow(),
            };
        }

        return $buckets;
    }

    /**
     * @param  Collection  $branches  cabang yang dilaporkan, keyBy id
     */
    public static function build(Collection $branches, Carbon $from, Carbon $to, string $scale): array
    {
        $ids = $branches->keys()->all();
        $buckets = self::buckets($from, $to, $scale);
        $zero = $buckets->map(fn () => 0)->all();

        // Pembayaran per hari, cabang, dan metode.
        $payments = Payment::query()
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->whereIn('invoices.branch_id', $ids)
            ->whereBetween('payments.paid_at', [$from, $to])
            ->selectRaw('DATE(payments.paid_at) as d, invoices.branch_id as b, payments.method as m, SUM(payments.amount) as s')
            ->groupByRaw('DATE(payments.paid_at), invoices.branch_id, payments.method')
            ->get();

        $expenses = Expense::query()
            ->whereIn('branch_id', $ids)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('DATE(date) as d, SUM(amount) as s')
            ->groupByRaw('DATE(date)')
            ->get();

        $visits = Visit::query()
            ->whereIn('branch_id', $ids)
            ->whereBetween('visit_date', [$from->toDateString(), $to->toDateString()])
            ->where('status', VisitStatus::Selesai)
            ->selectRaw('DATE(visit_date) as d, COUNT(*) as c')
            ->groupByRaw('DATE(visit_date)')
            ->get();

        $sumBy = function (Collection $rows, string $field) use ($zero, $scale): array {
            $out = $zero;
            foreach ($rows as $r) {
                $key = self::keyOf(Carbon::parse($r->d), $scale);
                if (array_key_exists($key, $out)) {
                    $out[$key] += (int) $r->{$field};
                }
            }

            return $out;
        };

        // Warna ikut urutan cabang di klinik, jadi cabang yang sama selalu berwarna sama.
        $order = Branch::query()->whereIn('clinic_id', $branches->pluck('clinic_id')->unique())->orderBy('id')->pluck('id')->values();
        $perBranch = $branches->values()->map(fn ($b) => [
            'id' => $b->id,
            'name' => $b->name,
            'color' => self::BRANCH_COLORS[((int) $order->search($b->id)) % count(self::BRANCH_COLORS)],
            'values' => $sumBy($payments->where('b', $b->id), 's'),
        ]);

        $income = $sumBy($payments, 's');
        $out = $sumBy($expenses, 's');
        $visitCount = $sumBy($visits, 'c');

        $series = $buckets->map(fn ($bucket, $key) => $bucket + [
            'in' => $income[$key],
            'out' => $out[$key],
            'net' => $income[$key] - $out[$key],
            'visits' => $visitCount[$key],
            'per_visit' => $visitCount[$key] ? (int) round($income[$key] / $visitCount[$key]) : null,
            'branches' => $perBranch->mapWithKeys(fn ($b) => [$b['id'] => $b['values'][$key]])->all(),
        ])->values();

        $totalIn = array_sum($income);

        // Periode sebelumnya dengan panjang yang sama, untuk persentase naik/turun.
        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        $prevFrom = $from->copy()->subDays($days)->startOfDay();
        $prevTo = $from->copy()->subDay()->endOfDay();
        $prevIn = (int) Payment::query()
            ->whereHas('invoice', fn ($q) => $q->whereIn('branch_id', $ids))
            ->whereBetween('paid_at', [$prevFrom, $prevTo])
            ->sum('amount');

        $best = $series->sortByDesc('in')->first();

        // Item tindakan pada tagihan lunas di rentang (sama dengan Report::build()['procedures']).
        $items = fn (): Builder => InvoiceItem::query()
            ->whereHas('invoice', fn ($q) => $q->whereIn('branch_id', $ids)->where('status', Invoice::STATUS_PAID)->whereBetween('paid_at', [$from, $to]))
            ->whereNull('item_id')
            ->where('is_admin_fee', false);

        $procedures = $items()
            ->selectRaw('name, SUM(quantity) as qty, SUM(amount) as total')
            ->groupBy('name')
            ->orderByDesc('total')
            ->get();
        $procedureTotal = (int) $procedures->sum('total');

        $doctorRows = $items()
            ->whereNotNull('doctor_id')
            ->selectRaw('doctor_id, SUM(quantity) as qty, SUM(amount) as total')
            ->groupBy('doctor_id')
            ->orderByDesc('total')
            ->limit(10)
            ->get();
        $doctorNames = Doctor::query()->whereIn('id', $doctorRows->pluck('doctor_id'))->pluck('name', 'id');

        // Metode bayar: urutan & warna tetap mengikuti Payment::METHODS.
        $methodKeys = array_keys(Payment::METHODS);
        $methods = $payments->groupBy('m')
            ->map(fn (Collection $g, $m) => [
                'key' => $m,
                'label' => Payment::METHODS[$m] ?? $m,
                'total' => (int) $g->sum('s'),
                'order' => ($i = array_search($m, $methodKeys, true)) === false ? 99 : $i,
            ])
            ->filter(fn ($m) => $m['total'] > 0)
            ->sortBy('order')->values();

        return [
            'from' => $from, 'to' => $to, 'scale' => $scale, 'branches' => $perBranch,
            'series' => $series,
            'kpi' => [
                'in' => $totalIn,
                'prev_in' => $prevIn,
                'prev_from' => $prevFrom, 'prev_to' => $prevTo,
                'change' => $prevIn ? round(($totalIn - $prevIn) / $prevIn * 100, 1) : null,
                'avg' => $series->count() ? (int) round($totalIn / $series->count()) : 0,
                'best' => $best && $best['in'] > 0 ? $best : null,
                'out' => array_sum($out),
                'net' => $totalIn - array_sum($out),
                'visits' => array_sum($visitCount),
                'per_visit' => array_sum($visitCount) ? (int) round($totalIn / array_sum($visitCount)) : null,
            ],
            'procedures' => $procedures->take(10)->map(fn ($p) => [
                'name' => $p->name,
                'qty' => (int) $p->qty,
                'total' => (int) $p->total,
                'share' => $procedureTotal ? round($p->total / $procedureTotal * 100, 1) : 0,
            ])->values(),
            'procedure_total' => $procedureTotal,
            'procedure_kinds' => $procedures->count(),
            'doctors' => $doctorRows->map(fn ($d) => [
                'name' => $doctorNames[$d->doctor_id] ?? 'Dokter #'.$d->doctor_id,
                'qty' => (int) $d->qty,
                'total' => (int) $d->total,
            ])->values(),
            'methods' => $methods,
        ];
    }

    /** Skala sumbu Y "bulat": [min, max, ticks]. */
    public static function axis(float $max, float $min = 0, int $steps = 4): array
    {
        $min = min(0, $min);
        $span = max($max - $min, 1);
        $step = 10 ** floor(log10($span / $steps));
        foreach ([1, 2, 2.5, 5, 10] as $m) {
            if ($step * $m * $steps >= $span) {
                $step *= $m;
                break;
            }
        }
        $lo = floor($min / $step) * $step;
        $hi = ceil(max($max, 1) / $step) * $step;
        $ticks = [];
        for ($t = $lo; $t <= $hi + $step / 2; $t += $step) {
            $ticks[] = $t;
        }

        return [$lo, $hi, $ticks];
    }

    /** Rp singkat untuk sumbu: 1,5 jt · 750 rb · 2,1 M. */
    public static function short(float $amount): string
    {
        $abs = abs($amount);
        $sign = $amount < 0 ? '−' : '';
        [$v, $unit] = match (true) {
            $abs >= 1e9 => [$abs / 1e9, ' M'],
            $abs >= 1e6 => [$abs / 1e6, ' jt'],
            $abs >= 1e3 => [$abs / 1e3, ' rb'],
            default => [$abs, ''],
        };

        return $sign.rtrim(rtrim(number_format($v, 1, ',', '.'), '0'), ',').$unit;
    }
}
