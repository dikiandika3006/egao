<?php

namespace App\Livewire\Concerns;

use App\Models\Doctor;
use App\Models\Visit;
use App\Services\VisitDoctorService;
use App\Support\BranchContext;

/**
 * Modal "Ganti dokter" kunjungan (Antrean & Kasir). Logika & hak akses di VisitDoctorService.
 * Pemakai wajib memakai trait ModulePage.
 */
trait GantiDokter
{
    /** Form ganti dokter: visit_id, doctor_id, reason. Kosong = modal tertutup. */
    public array $gantiDokter = [];

    private function gantiDokterVisit(int $id): Visit
    {
        $context = app(BranchContext::class);

        return Visit::query()
            ->whereIn('branch_id', $context->options()->pluck('id'))
            ->when($context->id(), fn ($q) => $q->where('branch_id', $context->id()))
            ->with(['patient', 'doctor', 'branch'])
            ->findOrFail($id);
    }

    public function bukaGantiDokter(int $visitId): void
    {
        $visit = $this->gantiDokterVisit($visitId);
        abort_unless(app(VisitDoctorService::class)->canChange($visit), 403);

        $this->resetValidation();
        $this->gantiDokter = ['visit_id' => $visit->id, 'doctor_id' => '', 'reason' => ''];
    }

    public function tutupGantiDokter(): void
    {
        $this->gantiDokter = [];
        $this->resetValidation();
    }

    public function simpanGantiDokter(VisitDoctorService $service): void
    {
        abort_unless($this->gantiDokter['visit_id'] ?? null, 422);

        $this->validate([
            'gantiDokter.doctor_id' => ['required', 'integer'],
            'gantiDokter.reason' => ['required', 'string', 'max:255'],
        ], [], ['gantiDokter.doctor_id' => 'dokter baru', 'gantiDokter.reason' => 'alasan']);

        $visit = $this->gantiDokterVisit((int) $this->gantiDokter['visit_id']);
        $result = $service->change($visit, (int) $this->gantiDokter['doctor_id'], (string) $this->gantiDokter['reason']);

        $this->gantiDokter = [];
        $this->toast("Dokter {$visit->patient->name} diganti: {$result['from']->name} → {$result['to']->name}."
            .($result['procedures'] ? " {$result['procedures']} tindakan & bagi hasilnya ikut pindah." : '')
            .($result['payroll_posted'] ? ' Gaji bulan '.$visit->visit_date->translatedFormat('F Y').' sudah dicatat ke Pengeluaran: buka Gaji › Catat ke pengeluaran lagi.' : ''));
    }

    /** Data modal untuk view (null bila tertutup). */
    private function gantiDokterData(): ?array
    {
        if (! ($this->gantiDokter['visit_id'] ?? null)) {
            return null;
        }

        $visit = $this->gantiDokterVisit((int) $this->gantiDokter['visit_id']);

        return [
            'visit' => $visit,
            'procedures' => app(VisitDoctorService::class)->procedureCount($visit),
            'doctors' => Doctor::where('clinic_id', $this->clinicId())->where('is_active', true)
                ->whereKeyNot($visit->doctor_id)->orderBy('name')->get(['id', 'name']),
        ];
    }
}
