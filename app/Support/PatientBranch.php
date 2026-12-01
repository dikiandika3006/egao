<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda cabang asal pasien (Batu/Malang): hanya penanda & filter, bukan batas akses.
 * Pasien tanpa penanda (mis. dari file SQL impor yang tidak berisi branch_id) diisi dari jejak:
 * cabang kunjungan pertama → cabang kunjungan lama (impor Excel) → cabang Batu (cadangan: cabang pertama klinik).
 */
class PatientBranch
{
    /** @return int jumlah pasien yang diisi */
    public static function fillMissing(?int $clinicId = null): int
    {
        if (! Schema::hasColumn('patients', 'branch_id')) {
            return 0;
        }

        $filled = 0;
        $clinicIds = DB::table('patients')->whereNull('branch_id')
            ->when($clinicId, fn ($q) => $q->where('clinic_id', $clinicId))
            ->distinct()->pluck('clinic_id');

        foreach ($clinicIds as $cid) {
            $branches = DB::table('branches')->where('clinic_id', $cid)->orderBy('id')->get(['id', 'code']);
            $fallback = $branches->firstWhere('code', 'BTU')?->id ?? $branches->first()?->id;
            if (! $fallback) {
                continue;
            }

            $ids = DB::table('patients')->where('clinic_id', $cid)->whereNull('branch_id')->pluck('id');
            $firstOf = fn (string $table) => DB::table($table)->whereIn('patient_id', $ids)
                ->whereIn('branch_id', $branches->pluck('id'))
                ->orderBy('visit_date')->orderBy('id')->get(['patient_id', 'branch_id'])
                ->unique('patient_id')->pluck('branch_id', 'patient_id');
            $visit = $firstOf('visits');
            $legacy = Schema::hasTable('patient_legacy_visits') ? $firstOf('patient_legacy_visits') : collect();

            $groups = [];
            foreach ($ids as $id) {
                $groups[$visit[$id] ?? $legacy[$id] ?? $fallback][] = $id;
            }
            foreach ($groups as $branchId => $group) {
                foreach (array_chunk($group, 500) as $chunk) {
                    // updated_at sengaja tidak diubah: urutan "terakhir diperbarui" di daftar pasien tetap.
                    $filled += DB::table('patients')->whereIn('id', $chunk)->whereNull('branch_id')->update(['branch_id' => $branchId]);
                }
            }
        }

        return $filled;
    }
}
