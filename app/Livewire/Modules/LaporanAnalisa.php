<?php

namespace App\Livewire\Modules;

use App\Livewire\Concerns\ModulePage;
use App\Support\AnalyticsReport;
use App\Support\BranchContext;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Laporan analisa (grafik) untuk Owner: pemasukan per minggu/bulan/tahun per cabang, top 10 tindakan,
 * pemasukan vs pengeluaran, metode bayar, per dokter, rata-rata per kunjungan. Data: App\Support\AnalyticsReport.
 */
class LaporanAnalisa extends Component
{
    use ModulePage;

    public const MENU = 'laporan-analisa';

    /** Boleh tanpa izin Edit (lihat ModulePage). */
    public const READ_ACTIONS = ['preset', 'setScale'];

    #[Url(as: 'dari', except: '')]
    public string $from = '';

    #[Url(as: 'sampai', except: '')]
    public string $to = '';

    #[Url(as: 'skala', except: 'bulan')]
    public string $scale = 'bulan';

    public function mount(): void
    {
        [$from, $to] = AnalyticsReport::range($this->from, $this->to);
        $this->from = $from->toDateString();
        $this->to = $to->toDateString();
        $this->scale = AnalyticsReport::scale($this->scale);
    }

    public function setScale(string $scale): void
    {
        $this->scale = AnalyticsReport::scale($scale);
    }

    public function preset(string $key): void
    {
        [$from, $scale] = match ($key) {
            '3-bulan' => [now()->subMonthsNoOverflow(2)->startOfMonth(), 'minggu'],
            '6-bulan' => [now()->subMonthsNoOverflow(5)->startOfMonth(), 'bulan'],
            'tahun-ini' => [now()->startOfYear(), 'bulan'],
            '3-tahun' => [now()->subYears(2)->startOfYear(), 'tahun'],
            default => [now()->subMonthsNoOverflow(11)->startOfMonth(), 'bulan'],
        };
        $this->from = $from->toDateString();
        $this->to = today()->toDateString();
        $this->scale = $scale;
    }

    public function render(BranchContext $context)
    {
        [$from, $to] = AnalyticsReport::range($this->from, $this->to);
        $branches = $context->options()
            ->when($context->id(), fn ($c) => $c->where('id', $context->id()))
            ->sortBy('id')
            ->keyBy('id');

        return $this->page('laporan-analisa', 'livewire.modules.laporan-analisa', [
            'context' => $context,
            'a' => AnalyticsReport::build($branches, $from, $to, AnalyticsReport::scale($this->scale)),
        ]);
    }
}
