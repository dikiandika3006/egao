<?php

namespace App\Livewire\Modules;

use App\Exports\ArrayExport;
use App\Exports\SheetsExport;
use App\Livewire\Concerns\ModulePage;
use App\Support\BranchContext;
use App\Support\Report;
use App\Support\VisitReport;
use Livewire\Attributes\Url;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Laporan kunjungan untuk analisis Owner: pasien baru vs lama, tren & perkiraan, demografi,
 * tindakan & diagnosis, operasional, dan retensi. Angka dihitung di App\Support\VisitReport.
 */
class LaporanKunjungan extends Component
{
    use ModulePage;

    public const MENU = 'laporan-kunjungan';

    /** Boleh tanpa izin Edit (lihat ModulePage). */
    public const READ_ACTIONS = ['preset', 'export'];

    #[Url(as: 'dari', except: '')]
    public string $from = '';

    #[Url(as: 'sampai', except: '')]
    public string $to = '';

    public function mount(): void
    {
        $this->from = $this->from ?: now()->startOfMonth()->toDateString();
        $this->to = $this->to ?: today()->toDateString();
    }

    public function preset(string $key): void
    {
        [$from, $to] = match ($key) {
            'bulan-lalu' => [now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth()],
            '3-bulan' => [now()->subMonthsNoOverflow(2)->startOfMonth(), today()],
            'tahun' => [now()->startOfYear(), today()],
            default => [now()->startOfMonth(), today()],
        };
        $this->from = $from->toDateString();
        $this->to = $to->toDateString();
    }

    private function report(BranchContext $context): array
    {
        [$from, $to] = Report::range($this->from, $this->to);
        $branches = $context->options()
            ->when($context->id(), fn ($c) => $c->where('id', $context->id()))
            ->keyBy('id');

        return VisitReport::build($this->clinicId(), $branches, $from, $to);
    }

    /** Ekspor Excel: satu lembar per bagian laporan. Telepon tetap disamarkan. */
    public function export(BranchContext $context)
    {
        $v = $this->report($context);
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
        return $this->page('laporan-kunjungan', 'livewire.modules.laporan-kunjungan', [
            'context' => $context,
            'v' => $this->report($context),
        ]);
    }
}
