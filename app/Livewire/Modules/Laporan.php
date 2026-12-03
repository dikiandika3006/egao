<?php

namespace App\Livewire\Modules;

use App\Exports\ArrayExport;
use App\Exports\SheetsExport;
use App\Livewire\Concerns\ModulePage;
use App\Models\ExpenseCategory;
use App\Support\BranchContext;
use App\Support\Report;
use App\Support\VisitReport;
use Livewire\Attributes\Url;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Laporan (FR-LAP-01 … 10): ringkasan kas, rincian pembayaran, dan pengeluaran per kategori.
 * Angka dihitung di App\Support\Report agar sama dengan ekspor Excel & PDF.
 */
class Laporan extends Component
{
    use ModulePage;

    public const MENU = 'laporan';

    /** Boleh tanpa izin Edit (lihat ModulePage). */
    public const READ_ACTIONS = ['preset', 'setTab', 'filterCategory', 'export'];

    #[Url(as: 'dari', except: '')]
    public string $from = '';

    #[Url(as: 'sampai', except: '')]
    public string $to = '';

    #[Url(except: 'ringkasan')]
    public string $tab = 'ringkasan';

    /** Filter kategori di tab Pengeluaran (mis. Listrik dan air, Lab gigi). */
    #[Url(as: 'kategori', except: null)]
    public ?int $category = null;

    public function mount(): void
    {
        $this->from = $this->from ?: now()->startOfMonth()->toDateString();
        $this->to = $this->to ?: today()->toDateString();
    }

    public function preset(string $key): void
    {
        [$from, $to] = match ($key) {
            'hari' => [today(), today()],
            'minggu' => [today()->subDays(6), today()],
            'bulan-lalu' => [now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth()],
            'tahun' => [now()->startOfYear(), today()],
            default => [now()->startOfMonth(), today()],
        };
        $this->from = $from->toDateString();
        $this->to = $to->toDateString();
    }

    public function setTab(string $tab): void
    {
        abort_unless(in_array($tab, ['ringkasan', 'pembayaran', 'pengeluaran', 'kunjungan'], true), 404);
        $this->tab = $tab;
    }

    public function filterCategory(?int $id): void
    {
        $this->category = $id ?: null;
        $this->tab = 'pengeluaran';
    }

    private function report(BranchContext $context): array
    {
        [$from, $to] = Report::range($this->from, $this->to);

        return Report::build($this->branches($context), $from, $to, $this->category);
    }

    /** Cabang yang dilaporkan (keyBy id): cabang aktif, atau semua cabang yang boleh diakses. */
    private function branches(BranchContext $context)
    {
        return $context->options()
            ->when($context->id(), fn ($c) => $c->where('id', $context->id()))
            ->keyBy('id');
    }

    /** Rekap kunjungan (tab Kunjungan), cabang & rentang sama dengan laporan keuangan. */
    private function visitReport(BranchContext $context): array
    {
        [$from, $to] = Report::range($this->from, $this->to);

        return VisitReport::build($this->clinicId(), $this->branches($context), $from, $to);
    }

    /** FR-LAP-06: ekspor Excel sesuai tab yang dibuka. */
    public function export(BranchContext $context)
    {
        if ($this->tab === 'kunjungan') {
            return $this->exportVisits($context);
        }

        $r = $this->report($context);
        $period = $r['from']->format('Ymd').'_'.$r['to']->format('Ymd');
        $slug = str($context->label())->slug();

        if ($this->tab === 'pembayaran') {
            $rows = $r['payments']->map(fn ($p) => [
                $p['paid_at']->format('Y-m-d H:i'), $r['branches']->get($p['branch_id'])?->shortName(),
                $p['patient']?->rmCode(), $p['buyer'], $p['doctor'], $p['receipt'], $p['method_label'], $p['amount'], $p['cashier'],
            ])->all();
            $rows[] = ['TOTAL', '', '', '', '', '', '', $r['in'], ''];

            return Excel::download(new ArrayExport(['Waktu', 'Cabang', 'No. RM', 'Pasien', 'Dokter', 'Kwitansi', 'Metode', 'Jumlah', 'Kasir'], $rows, 'Pembayaran'), "laporan-pembayaran-{$slug}-{$period}.xlsx");
        }

        if ($this->tab === 'pengeluaran') {
            $rows = $r['expenses']->map(fn ($e) => [
                $e->date->format('Y-m-d'), $r['branches']->get($e->branch_id)?->shortName(), $e->category->name, $e->description, (int) $e->amount,
            ])->all();
            $rows[] = ['TOTAL', '', '', '', (int) $r['expenses']->sum('amount')];
            $cat = $r['category'] ? '-'.str($r['category']->name)->slug() : '';

            return Excel::download(new ArrayExport(['Tanggal', 'Cabang', 'Kategori', 'Keterangan', 'Jumlah'], $rows, 'Pengeluaran'), "laporan-pengeluaran{$cat}-{$slug}-{$period}.xlsx");
        }

        $rows = $r['daily']->reverse()->map(fn ($d) => [$d['date']->format('Y-m-d'), $d['in'], $d['out'], $d['net']])->values()->all();
        $rows[] = ['TOTAL', $r['in'], $r['out'], $r['net']];

        return Excel::download(new ArrayExport(['Tanggal', 'Pemasukan', 'Pengeluaran', 'Selisih'], $rows, 'Harian'), "laporan-{$slug}-{$period}.xlsx");
    }

    /** Ekspor rekap kunjungan: satu lembar per bagian laporan. Telepon tetap disamarkan. */
    private function exportVisits(BranchContext $context)
    {
        $v = $this->visitReport($context);
        $period = $v['from']->format('Ymd').'_'.$v['to']->format('Ymd');
        $slug = str($context->label())->slug();
        [$s, $p] = [$v['summary'], $v['previous']];
        $list = fn ($rows, callable $map) => $rows->map($map)->values()->all();

        $sheets = [
            new ArrayExport(['Ukuran', 'Periode ini', 'Periode sebelumnya'], [
                ['Kunjungan (hadir)', $s['visits'], $p['visits']],
                ['Pasien unik', $s['patients'], $p['patients']],
                ['Pasien baru', $s['new'], $p['new']],
                ['Pasien lama', $s['old'], $p['old']],
                ['Rata-rata kunjungan per hari', $s['per_day'], $p['per_day']],
                ['Tidak hadir', $s['absent'], $p['absent']],
                ['Pasien baru yang sudah datang lagi', $v['retention']['returned'], ''],
                ['Rata-rata tunggu dipanggil (menit)', $v['waiting']['avg'] ?? '', ''],
                ['Janji temu', $v['appointments']['total'], ''],
                ['Janji temu datang (%)', $v['appointments']['arrival_rate'] ?? '', ''],
                ['Kontrol datang (%)', $v['appointments']['control_rate'] ?? '', ''],
            ], 'Ringkasan'),
            new ArrayExport(['Bulan', 'Kunjungan', 'Pasien unik', 'Pasien baru', 'Proyeksi kunjungan', 'Proyeksi pasien baru'],
                $list($v['monthly'], fn ($m) => [$m['month']->translatedFormat('M Y'), $m['visits'], $m['patients'], $m['new'], $m['projected_visits'] ?? '', $m['projected_new'] ?? '']), 'Bulanan'),
            new ArrayExport(['Kelompok umur', 'Laki-laki', 'Perempuan', 'Total'],
                [...$list($v['ages'], fn ($a) => [$a['label'], $a['L'], $a['P'], $a['total']]), ['TOTAL', $v['gender']['L'], $v['gender']['P'], $v['gender']['total']]], 'Umur & gender'),
            new ArrayExport(['Pekerjaan', 'Pasien'], $list($v['occupations'], fn ($o) => [$o['label'], $o['count']]), 'Pekerjaan'),
            new ArrayExport(['Perujuk pasien baru', 'Pasien'], $list($v['referrers'], fn ($o) => [$o['label'], $o['count']]), 'Perujuk'),
            new ArrayExport(['Kategori', 'Jumlah', 'Pasien', 'Nilai'], $list($v['categories'], fn ($c) => [$c['category'], $c['qty'], $c['patients'], $c['total']]), 'Kategori tindakan'),
            new ArrayExport(['Tindakan', 'Kategori', 'Jumlah', 'Pasien', 'Nilai'], $list($v['procedures'], fn ($r) => [$r['name'], $r['category'], $r['qty'], $r['patients'], $r['total']]), 'Tindakan'),
            new ArrayExport(['Kode ICD-10', 'Diagnosis', 'Jumlah'], $list($v['diagnoses'], fn ($d) => [$d['code'], $d['name'], $d['count']]), 'Diagnosis'),
            new ArrayExport(['Dokter', 'Kunjungan', 'Pasien unik', 'Pasien baru'], $list($v['doctors'], fn ($d) => [$d['name'], $d['visits'], $d['patients'], $d['new']]), 'Dokter'),
            new ArrayExport(['Hari', 'Kunjungan', 'Rata-rata per hari buka'], $list($v['weekdays'], fn ($d) => [$d['label'], $d['count'], $d['avg']]), 'Hari'),
            new ArrayExport(['No. RM', 'Pasien', 'Telepon', 'Kunjungan terakhir', 'Jumlah kunjungan'],
                $list($v['lapsed']['all'], fn ($r) => [$r['patient']->rmCode(), $r['patient']->name, $r['patient']->maskedPhone(), $r['last']->format('Y-m-d'), $r['count']]), 'Tidak kembali'),
        ];

        return Excel::download(new SheetsExport($sheets), "laporan-kunjungan-{$slug}-{$period}.xlsx");
    }

    public function render(BranchContext $context)
    {
        $report = $this->report($context);

        return $this->page('laporan', 'livewire.modules.laporan', [
            'context' => $context,
            'r' => $report,
            'maxDaily' => max(1, $report['daily']->max('in') ?? 0, $report['daily']->max('out') ?? 0),
            'v' => $this->tab === 'kunjungan' ? $this->visitReport($context) : null,
            'categoryOptions' => ExpenseCategory::where('clinic_id', $this->clinicId())->orderBy('name')->get(),
            'pdfUrl' => route('laporan.pdf', array_filter([
                'dari' => $report['from']->toDateString(), 'sampai' => $report['to']->toDateString(), 'kategori' => $this->category,
            ])),
        ]);
    }
}
