<?php

namespace App\Support;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Support\Collection;

/**
 * Sisa tagihan lama (piutang) per pasien, lintas cabang. Dipakai sebagai pengingat saat pasien datang lagi untuk
 * melanjutkan tindakan (mis. crown dua kali kedatangan): Antrean, Pemeriksaan, dan Kasir.
 */
class PatientDues
{
    /**
     * @param  iterable<int>  $patientIds
     * @return Collection<int, Collection<int, Invoice>> per patient_id, terlama dulu
     */
    public static function forPatients(int $clinicId, iterable $patientIds): Collection
    {
        $ids = collect($patientIds)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        return Invoice::query()
            ->whereIn('status', [Invoice::STATUS_UNPAID, Invoice::STATUS_PARTIAL])
            ->whereHas('branch', fn ($q) => $q->where('clinic_id', $clinicId))
            ->where(fn ($q) => $q->whereIn('patient_id', $ids)->orWhereHas('visit', fn ($v) => $v->whereIn('patient_id', $ids)))
            ->with(['visit.patient', 'patient', 'branch', 'items', 'payments'])
            ->orderBy('created_at')
            ->get()
            ->filter(fn (Invoice $i) => $i->isReceivable() && $i->outstanding() > 0)
            ->groupBy(fn (Invoice $i) => (int) $i->payerPatient()?->id);
    }

    /**
     * Sisa tagihan satu pasien, tanpa tagihan kunjungan yang sedang dibuka.
     *
     * @return Collection<int, Invoice>
     */
    public static function forPatient(int $clinicId, ?int $patientId, ?int $exceptVisitId = null): Collection
    {
        return (static::forPatients($clinicId, [$patientId])->get((int) $patientId) ?? collect())
            ->reject(fn (Invoice $i) => $exceptVisitId !== null && (int) $i->visit_id === $exceptVisitId)
            ->values();
    }

    /** Baris utama tagihan: tindakan bernilai terbesar, atau barang bila penjualan langsung. */
    public static function mainItem(Invoice $invoice): ?InvoiceItem
    {
        $items = $invoice->items->where('is_admin_fee', false);

        return $items->whereNotNull('procedure_id')->sortByDesc('amount')->first() ?? $items->sortByDesc('amount')->first();
    }

    /** Mis. "Crown PFM gigi 46 (+1 lainnya), 6 Des 2026". */
    public static function describe(Invoice $invoice): string
    {
        $main = static::mainItem($invoice);
        $more = $invoice->items->where('is_admin_fee', false)->count() - 1;

        return ($main ? $main->name.($main->tooth ? ' gigi '.$main->tooth : '').($more > 0 ? " (+{$more} lainnya)" : '') : 'Tagihan')
            .', '.($invoice->visit?->visit_date ?? $invoice->created_at)->translatedFormat('j M Y');
    }
}
