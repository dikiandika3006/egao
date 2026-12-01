<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tanggal kunjungan lama (sebelum aplikasi), hanya catatan riwayat. */
class PatientLegacyVisit extends Model
{
    protected $fillable = ['patient_id', 'branch_id', 'visit_date', 'source'];

    protected function casts(): array
    {
        return ['visit_date' => 'date'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
