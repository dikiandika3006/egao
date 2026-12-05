<?php

namespace App\Livewire\Modules;

use App\Livewire\Concerns\ModulePage;
use App\Support\AttendanceBoard;
use App\Support\BranchContext;
use App\Support\Payroll;
use Carbon\Carbon;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Kontrol absen harian (Owner): jadwal dokter & asisten vs absen per shift, terlambat, tidak hadir, belum clock out,
 * plus jam & estimasi upah per jam asisten bulan berjalan (sama dengan menu Gaji). Hanya pantau; koreksi di Absensi.
 */
class KontrolAbsen extends Component
{
    use ModulePage;

    public const MENU = 'kontrol-absen';

    /** Boleh tanpa izin Edit (lihat ModulePage). */
    public const READ_ACTIONS = ['shiftDay', 'goToday'];

    #[Url(as: 'tanggal', except: '')]
    public string $date = '';

    public function mount(): void
    {
        $this->date = $this->day()->toDateString();
    }

    private function day(): Carbon
    {
        return rescue(fn () => Carbon::parse($this->date ?: today())->startOfDay(), today(), false);
    }

    public function shiftDay(int $days): void
    {
        $this->date = $this->day()->addDays(max(-31, min(31, $days)))->toDateString();
    }

    public function goToday(): void
    {
        $this->date = today()->toDateString();
    }

    public function render(BranchContext $context)
    {
        $day = $this->day();
        $branches = $context->options()
            ->when($context->id(), fn ($c) => $c->where('id', $context->id()))
            ->sortBy('id')
            ->keyBy('id');

        $assistants = Payroll::employeesForMonth($this->clinicId(), $day->copy()->startOfMonth())
            ->filter(fn ($r) => $r['role'] === Payroll::ROLE_ASSISTANT && ($r['employee']->is_active || $r['from_attendance']))
            ->values();

        return $this->page('kontrol-absen', 'livewire.modules.kontrol-absen', [
            'context' => $context,
            'board' => AttendanceBoard::forDate($this->clinicId(), $branches, $day),
            'assistants' => $assistants,
        ]);
    }
}
