<?php

namespace App\Services;

use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Expense;
use App\Models\InvoiceItem;
use App\Models\Visit;
use App\Support\Access;
use App\Support\BranchContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ganti dokter sebuah kunjungan (salah input admin). Dokter dipindah di kunjungan, rekam medis (versi baru),
 * baris tindakan tagihan (dasar bagi hasil/gaji), dan janji kontrol dari kunjungan itu. Harga, pembayaran,
 * kwitansi, asisten, dan order lab tidak diubah. Gaji dihitung ulang otomatis dari tagihan (Payroll).
 *
 * Hak akses: sebelum pemeriksaan → yang boleh Edit Antrean; setelah pemeriksaan (ada rekam medis/tagihan) → khusus Owner.
 */
class VisitDoctorService
{
    public function __construct(private ExamService $exam) {}

    /** Sudah masuk pemeriksaan: status lewat Dipanggil, atau sudah ada rekam medis / tagihan. */
    public function examined(Visit $visit): bool
    {
        return ! in_array($visit->status, [VisitStatus::Menunggu, VisitStatus::Dipanggil], true)
            || $visit->medicalRecord()->exists()
            || $visit->invoice()->exists();
    }

    public function canChange(Visit $visit): bool
    {
        if ($visit->status === VisitStatus::Batal) {
            return false;
        }

        $context = app(BranchContext::class);
        if ($context->is(Role::Owner)) {
            return true;
        }

        return ! $this->examined($visit) && $context->is(Role::Admin, Role::Owner) && Access::can('antrean', 'edit');
    }

    /** Jumlah baris tindakan (ber-dokter) di tagihan kunjungan ini. */
    public function procedureCount(Visit $visit): int
    {
        return InvoiceItem::whereNotNull('doctor_id')->whereHas('invoice', fn ($q) => $q->where('visit_id', $visit->id))->count();
    }

    /**
     * @return array{visit:Visit, from:Doctor, to:Doctor, procedures:int, payroll_posted:bool}
     */
    public function change(Visit $visit, int $doctorId, string $reason): array
    {
        abort_unless($this->canChange($visit), 403);

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['gantiDokter.reason' => 'Alasan wajib diisi.']);
        }

        $clinicId = (int) $visit->branch()->value('clinic_id');
        $to = Doctor::where('clinic_id', $clinicId)->where('is_active', true)->find($doctorId);
        if (! $to) {
            throw ValidationException::withMessages(['gantiDokter.doctor_id' => 'Pilih dokter aktif.']);
        }
        if ($to->id === (int) $visit->doctor_id) {
            throw ValidationException::withMessages(['gantiDokter.doctor_id' => 'Dokter baru sama dengan dokter sekarang.']);
        }

        $result = DB::transaction(function () use ($visit, $to, $reason) {
            DB::table('doctors')->where('id', $to->id)->lockForUpdate()->first();
            $visit = Visit::lockForUpdate()->findOrFail($visit->id);
            abort_unless($this->canChange($visit), 403);
            $from = Doctor::findOrFail($visit->doctor_id);

            $visit->update([
                'doctor_id' => $to->id,
                'queue_number' => Visit::nextQueueNumber((int) $visit->branch_id, $to->id, $visit->visit_date->toDateString()),
            ]);

            if ($record = $visit->medicalRecord()->first()) {
                $record->update(['doctor_id' => $to->id]);
                $this->exam->snapshot($record->refresh(), "Ganti dokter: {$from->name} → {$to->name}. {$reason}");
            }

            $procedures = InvoiceItem::whereNotNull('doctor_id')
                ->whereHas('invoice', fn ($q) => $q->where('visit_id', $visit->id))
                ->update(['doctor_id' => $to->id]);

            Appointment::where('source_visit_id', $visit->id)
                ->where('source', 'kontrol')
                ->where('status', Appointment::SCHEDULED)
                ->update(['doctor_id' => $to->id]);

            return ['visit' => $visit, 'from' => $from, 'to' => $to, 'procedures' => $procedures];
        });

        AuditLog::record('visit.ganti_dokter', $result['visit'], [
            'dari' => $result['from']->name, 'ke' => $to->name, 'alasan' => $reason, 'tindakan' => $result['procedures'],
        ]);

        // Gaji bulan itu sudah dicatat ke Pengeluaran → perlu dicatat ulang (posting di menu Gaji idempoten).
        $tag = '[GJI '.$result['visit']->visit_date->format('Y-m').']';
        $result['payroll_posted'] = Expense::where('description', 'like', $tag.'%')
            ->whereHas('branch', fn ($q) => $q->where('clinic_id', $clinicId))
            ->exists();

        return $result;
    }
}
