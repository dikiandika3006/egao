<?php

namespace App\Services;

use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Models\AuditLog;
use App\Models\Appointment;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\MedicalRecord;
use App\Models\Procedure;
use App\Models\User;
use App\Models\Visit;
use App\Services\SatuSehat\SatuSehatService;
use App\Support\Access;
use App\Support\BranchContext;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Logika modul Rekam medis (FR-RM). Komponen Livewire hanya mengirim data form ke sini.
 *
 * Bentuk $data:
 *  complaint, anamnesis, blood_pressure, current_medication, plan, follow_up_label, follow_up_date, allergy_confirmed,
 *  findings[]      = {tooth, condition_id, surfaces[], note}
 *  diagnoses[]     = {code, primary}
 *  procedures[]    = {procedure_id, tooth, quantity}
 *  prescriptions[] = {drug_name, dose, quantity}
 *  goods[]         = {item_id, quantity}  barang lain-lain (bukan obat): hanya ditagihkan, tidak masuk rekam medis
 *  assistant_id, assistant2_id = asisten pendamping 1 & 2 (opsional; kunci tidak ada = tidak diubah)
 */
class ExamService
{
    public function __construct(private BranchContext $context) {}

    /** Dokter penanggung jawab kunjungan, dengan peran aktif Dokter (FR-RM: hanya dokter bertugas yang mengubah). */
    public function isOwningDoctor(Visit $visit, ?User $user = null): bool
    {
        $user ??= auth()->user();
        $visit->loadMissing('doctor');

        return $user !== null
            && $this->context->is(Role::Dokter)
            && $visit->doctor->user_id === $user->id;
    }

    /**
     * Owner boleh mengisi/mengoreksi pemeriksaan atas nama dokter kunjungan, hanya untuk cabang yang boleh diakses.
     * Admin/Asisten (28 Nov 2026) juga boleh, bila Owner mencentang Rekam medis › Edit di Hak akses peran, dan hanya
     * untuk kunjungan di cabang aktifnya. Bawaan tertutup (Admin hanya membaca). Penginput tercatat di created_by / audit;
     * bagi hasil tetap milik dokter kunjungan.
     */
    public function isStaffEditor(Visit $visit): bool
    {
        if ($this->context->is(Role::Admin)) {
            return Access::can('rekam-medis', 'edit') && $this->context->id() === $visit->branch_id;
        }

        return $this->context->is(Role::Owner)
            && $this->context->options()->contains('id', $visit->branch_id);
    }

    /** Boleh membuka pemeriksaan dari antrean: Dokter, Owner, atau Admin/Asisten yang diberi izin Rekam medis › Edit. */
    public function canExamine(): bool
    {
        return $this->context->is(Role::Dokter, Role::Owner)
            || ($this->context->is(Role::Admin) && Access::can('rekam-medis', 'edit'));
    }

    /** Catatan klinis boleh diubah: dokter pemilik atau Owner, kunjungan tidak batal. Setelah final, perubahan = koreksi berversi. */
    public function canEditClinical(Visit $visit): bool
    {
        return ($this->isOwningDoctor($visit) || $this->isStaffEditor($visit))
            && $visit->status !== VisitStatus::Batal
            && Access::can('rekam-medis', 'edit');
    }

    /**
     * Tindakan & tagihan boleh diubah selama belum dikirim ke kasir, dan hanya dari cabang kunjungan
     * (FR-AUT-05: dokter di cabang lain tetap bisa membaca, tidak bisa memulai/mengisi kunjungan).
     */
    public function canEditBilling(Visit $visit): bool
    {
        return $this->canEditClinical($visit)
            && $visit->isOpenForExam()
            && ($this->context->id() === $visit->branch_id || ($this->context->isAll() && $this->isStaffEditor($visit)));
    }

    /**
     * Edit di tempat (26 Nov 2026): setelah dikirim ke kasir, Dokter pemeriksa/Owner masih boleh mengubah tindakan, harga,
     * barang & diskon selama tagihan belum dibayar sama sekali. Tagihan tetap di antrean Kasir.
     */
    public function canEditSentBilling(Visit $visit): bool
    {
        $visit->loadMissing('invoice');

        return $this->canEditClinical($visit)
            && $visit->status === VisitStatus::MenungguPembayaran
            && $visit->invoice?->status === Invoice::STATUS_UNPAID
            && ! $visit->invoice->payments()->exists()
            && ($this->context->id() === $visit->branch_id || ($this->context->isAll() && $this->isStaffEditor($visit)));
    }

    /** Simpan perubahan tagihan yang sudah dikirim ke kasir (belum dibayar). Catatan klinis & resep tidak diubah. */
    public function updateSentBilling(Visit $visit, array $data): Invoice
    {
        abort_unless($this->canEditSentBilling($visit), 403, 'Tagihan ini tidak dapat diubah (sudah ada pembayaran atau bukan kunjungan Anda).');

        if (empty($data['procedures'])) {
            throw ValidationException::withMessages(['procedures' => 'Tambahkan minimal satu tindakan.']);
        }

        return DB::transaction(function () use ($visit, $data) {
            // Kunci tagihan: cegah balapan dengan pembayaran di Kasir.
            $locked = Invoice::whereKey($visit->invoice->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== Invoice::STATUS_UNPAID || $locked->payments()->exists()) {
                throw ValidationException::withMessages(['procedures' => 'Tagihan sudah dibayar di kasir, tidak bisa diubah lagi.']);
            }
            $before = (int) $locked->total;

            $invoice = $this->persistBilling($visit, $data['procedures'], Invoice::STATUS_UNPAID, $data['prescriptions'] ?? [], $this->discountFrom($visit, $data), $data['goods'] ?? []);
            $this->syncAssistant($visit, $data);

            // Obat resep ikut tagihan: bila resep diubah di Mode edit, rekam medis disimpan sebagai versi baru.
            if (array_key_exists('prescriptions', $data)
                && $this->prescriptionKey($data['prescriptions']) != $this->prescriptionKey($visit->prescriptions()->get()->map->toArray())) {
                $this->syncPrescriptions($visit, $data['prescriptions']);
                if ($record = $visit->medicalRecord()->first()) {
                    $this->snapshot($record, 'Resep diubah saat Mode edit tagihan');
                }
            }

            $invoice->fresh()->settleIfZero();

            AuditLog::record('tagihan.diubah_setelah_kirim', $invoice, [
                'total_lama' => $before,
                'total_baru' => (int) $invoice->total,
                'tindakan' => $invoice->items()->whereNotNull('procedure_id')->get()
                    ->map(fn ($i) => "{$i->name} ×{$i->quantity} @ {$i->unit_price}")->all(),
            ]);

            return $invoice;
        });
    }

    /**
     * Owner (15 Des 2026): obat resep dari stok tetap boleh diubah setelah tagihan dibayar (lunas/sebagian), dengan
     * peringatan di layar. Hanya baris obat; tindakan, barang lain-lain, diskon & bagi hasil tidak berubah.
     */
    public function canEditPaidDrugs(Visit $visit): bool
    {
        $visit->loadMissing('invoice');

        return $this->context->is(Role::Owner)
            && $this->canEditClinical($visit)
            && in_array($visit->invoice?->status, [Invoice::STATUS_PAID, Invoice::STATUS_PARTIAL], true);
    }

    /** Baris obat resep di tagihan kunjungan (item stok berkategori obat). */
    public function paidDrugLines(Invoice $invoice): \Illuminate\Support\Collection
    {
        return $invoice->items()->whereNotNull('item_id')->whereHas('item', fn ($q) => $q->where('category', 'obat'))->get();
    }

    /**
     * Pratinjau perubahan obat stok di form dibanding tagihan yang sudah dibayar; null bila tidak ada perubahan.
     *
     * @return array{total_lama:int,total_baru:int,dibayar:int}|null
     */
    public function paidDrugsPreview(Visit $visit, array $prescriptions): ?array
    {
        $invoice = $visit->invoice;
        if (! $invoice) {
            return null;
        }
        $old = $this->paidDrugLines($invoice);
        $new = collect($this->stockLines($visit, $prescriptions, 'item_quantity', 'prescriptions', fn ($q) => $q->where('category', 'obat'), false));
        $norm = fn ($rows) => collect($rows)->groupBy('item_id')->map(fn ($g) => (int) $g->sum('quantity'))->sortKeys()->all();

        if ($norm($new) == $norm($old->map->only(['item_id', 'quantity']))) {
            return null;
        }

        $subtotal = (int) $invoice->subtotal - (int) $old->sum('amount') + (int) $new->sum('amount');

        return [
            'total_lama' => (int) $invoice->total,
            'total_baru' => $subtotal - min((int) $invoice->discount, $subtotal),
            'dibayar' => (int) $invoice->paid,
        ];
    }

    /**
     * Ganti baris obat resep pada tagihan yang sudah dibayar. Stok yang sudah keluar saat lunas disesuaikan selisihnya
     * (jual / batal_jual). Status: lunas bila pembayaran menutup total baru, selain itu bayar sebagian (sisa ditagih di
     * Kasir). Kelebihan bayar dicatat di audit (dikembalikan manual). Panggil di dalam transaksi.
     *
     * @return array{total_lama:int,total_baru:int,dibayar:int}
     */
    public function updatePaidDrugs(Visit $visit, array $prescriptions): array
    {
        abort_unless($this->canEditPaidDrugs($visit), 403, 'Hanya Owner yang dapat mengubah obat pada tagihan yang sudah dibayar.');

        $invoice = Invoice::whereKey($visit->invoice->id)->lockForUpdate()->firstOrFail();
        $old = $this->paidDrugLines($invoice);
        $new = collect($this->stockLines($visit, $prescriptions, 'item_quantity', 'prescriptions', fn ($q) => $q->where('category', 'obat'), false));
        $before = (int) $invoice->total;

        if ($invoice->stock_posted_at) {
            $stock = app(StockService::class);
            $delta = $new->groupBy('item_id')->map(fn ($g) => (int) $g->sum('quantity'));
            foreach ($old->groupBy('item_id') as $id => $g) {
                $delta[$id] = ($delta[$id] ?? 0) - (int) $g->sum('quantity');
            }
            foreach ($delta as $id => $d) {
                if ($d !== 0) {
                    $price = (int) ($new->firstWhere('item_id', $id)['unit_price'] ?? $old->firstWhere('item_id', $id)?->unit_price);
                    $stock->move((int) $id, $invoice->branch_id, -$d, $d > 0 ? 'jual' : 'batal_jual', [
                        'unit_price' => $price, 'invoice_id' => $invoice->id, 'note' => 'Ubah obat tagihan #'.$invoice->id.' (Owner)',
                    ]);
                }
            }
        }

        InvoiceItem::whereIn('id', $old->pluck('id'))->delete();
        $invoice->items()->createMany($new->all());
        $invoice->recalculate();

        $paid = (int) $invoice->paid;
        $full = $paid >= (int) $invoice->total;
        $invoice->update([
            'status' => $full ? Invoice::STATUS_PAID : Invoice::STATUS_PARTIAL,
            'paid_at' => $full ? ($invoice->paid_at ?? now()) : null,
        ]);

        AuditLog::record('tagihan.obat_diubah_setelah_bayar', $invoice, [
            'total_lama' => $before,
            'total_baru' => (int) $invoice->total,
            'dibayar' => $paid,
            'kelebihan_bayar' => max(0, $paid - (int) $invoice->total),
            'kurang_bayar' => max(0, (int) $invoice->total - $paid),
            'obat_lama' => $old->map(fn ($i) => "{$i->name} ×{$i->quantity}")->all(),
            'obat_baru' => $new->map(fn ($i) => "{$i['name']} ×{$i['quantity']}")->all(),
        ]);

        return ['total_lama' => $before, 'total_baru' => (int) $invoice->total, 'dibayar' => $paid];
    }

    /** FR-ANT-06: dokter membuka rekam medis → status Sedang diperiksa. */
    public function start(Visit $visit): void
    {
        if ($this->canEditBilling($visit) && in_array($visit->status, [VisitStatus::Menunggu, VisitStatus::Dipanggil], true)) {
            $visit->update([
                'status' => VisitStatus::Diperiksa,
                'called_at' => $visit->called_at ?? now(),
                'examined_at' => now(),
            ]);
        }
    }

    /** FR-RM-20: simpan semua isian tanpa mengirim ke kasir. */
    public function saveDraft(Visit $visit, array $data): MedicalRecord
    {
        abort_unless($this->canEditBilling($visit), 403, 'Rekam medis ini tidak dapat diubah.');

        return DB::transaction(function () use ($visit, $data) {
            $record = $this->persistClinical($visit, $data);
            $this->persistBilling($visit, $data['procedures'] ?? [], Invoice::STATUS_DRAFT, $data['prescriptions'] ?? [], $this->discountFrom($visit, $data), $data['goods'] ?? []);
            $this->syncAssistant($visit, $data);

            return $record;
        });
    }

    /** FR-RM-19 / FR-ANT-07: final, buat tagihan untuk kasir cabang yang sama. */
    public function sendToCashier(Visit $visit, array $data): MedicalRecord
    {
        abort_unless($this->canEditBilling($visit), 403, 'Rekam medis ini tidak dapat diubah.');

        $this->validateForSend($visit, $data);

        $record = DB::transaction(function () use ($visit, $data) {
            $record = $this->persistClinical($visit, $data);
            $invoice = $this->persistBilling($visit, $data['procedures'], Invoice::STATUS_UNPAID, $data['prescriptions'] ?? [], $this->discountFrom($visit, $data), $data['goods'] ?? []);
            $this->syncAssistant($visit, $data);

            $record->update(['status' => MedicalRecord::STATUS_FINAL, 'finalized_at' => now()]);
            $this->snapshot($record->fresh(), 'Dikirim ke kasir');

            $visit->update(['status' => VisitStatus::MenungguPembayaran, 'sent_to_cashier_at' => now()]);
            $invoice->fresh()->settleIfZero();
            $this->syncFollowUp($visit, $record->fresh());

            AuditLog::record('rekam_medis.kirim_kasir', $visit, ['invoice_id' => $invoice->id, 'total' => $invoice->total]);

            return $record;
        });

        // SATUSEHAT: masuk antrean kirim setelah transaksi berhasil (tanpa HTTP di sini).
        $this->queueSatuSehat($visit);

        return $record;
    }

    /** Gagal mengantrekan SATUSEHAT tidak boleh mengganggu alur kasir. */
    private function queueSatuSehat(Visit $visit): void
    {
        try {
            app(SatuSehatService::class)->queue($visit->fresh());
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** FR-RM-22: koreksi setelah final = versi baru; tindakan/tagihan tidak berubah. */
    public function correct(Visit $visit, array $data, string $reason): MedicalRecord
    {
        $record = $visit->medicalRecord;

        abort_unless($record?->isFinal() && $this->canEditClinical($visit), 403, 'Koreksi tidak diizinkan.');

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['correctionReason' => 'Tuliskan alasan koreksi.']);
        }

        return DB::transaction(function () use ($visit, $data, $reason) {
            $record = $this->persistClinical($visit, $data);
            $this->snapshot($record->fresh(), $reason);
            $this->syncFollowUp($visit, $record->fresh());
            AuditLog::record('rekam_medis.koreksi', $record, ['reason' => $reason]);

            return $record;
        });
    }

    /**
     * Rencana evaluasi dokter → janji kontrol otomatis di cabang & dokter yang sama ("Janji temu").
     * Janji yang sudah dibuat dari kunjungan ini ikut diperbarui/dibatalkan bila rencana berubah.
     */
    private function syncFollowUp(Visit $visit, MedicalRecord $record): void
    {
        $existing = Appointment::where('source_visit_id', $visit->id)->where('status', Appointment::SCHEDULED)->first();

        if (! $record->follow_up_date) {
            $existing?->update(['status' => Appointment::CANCELLED, 'note' => 'Rencana evaluasi dihapus dokter']);

            return;
        }

        Appointment::updateOrCreate(
            ['source_visit_id' => $visit->id, 'status' => Appointment::SCHEDULED],
            [
                'clinic_id' => $visit->patient()->value('clinic_id'),
                'patient_id' => $visit->patient_id,
                'branch_id' => $visit->branch_id,
                'doctor_id' => $visit->doctor_id,
                'date' => $record->follow_up_date->toDateString(),
                'purpose' => $record->follow_up_label ?: 'Kontrol',
                'note' => str($record->plan)->limit(200)->toString() ?: null,
                'source' => 'kontrol',
                'created_by' => auth()->id(),
            ],
        );
    }

    public function validateForSend(Visit $visit, array $data): void
    {
        $errors = [];

        if (blank($data['complaint'] ?? null)) {
            $errors['complaint'] = 'Keluhan utama wajib diisi.';
        }
        if (empty($data['diagnoses'])) {
            $errors['diagnoses'] = 'Tambahkan minimal satu diagnosis ICD-10.';
        }
        if (empty($data['procedures'])) {
            $errors['procedures'] = 'Tambahkan minimal satu tindakan.';
        }
        // FR-RM-21 / UAT-11: alergi wajib dikonfirmasi sebelum disimpan final.
        if (! ($data['allergy_confirmed'] ?? false)) {
            $errors['allergy_confirmed'] = 'Konfirmasi alergi pasien terlebih dahulu.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function persistClinical(Visit $visit, array $data): MedicalRecord
    {
        $record = MedicalRecord::firstOrNew(['visit_id' => $visit->id]);
        $record->fill([
            'patient_id' => $visit->patient_id,
            'doctor_id' => $visit->doctor_id,
            'branch_id' => $visit->branch_id,
            'complaint' => $this->clean($data['complaint'] ?? null, 500),
            'anamnesis' => $this->clean($data['anamnesis'] ?? null),
            'blood_pressure' => $this->clean($data['blood_pressure'] ?? null, 20),
            'current_medication' => $this->clean($data['current_medication'] ?? null, 255),
            'plan' => $this->clean($data['plan'] ?? null),
            'follow_up_label' => $this->clean($data['follow_up_label'] ?? null, 255),
            'follow_up_date' => $data['follow_up_date'] ?: null,
            'allergy_confirmed' => (bool) ($data['allergy_confirmed'] ?? false),
        ])->save();

        // Temuan gigi, diagnosis, resep: disinkronkan. Riwayat lama tetap ada di snapshot versi.
        $visit->findings()->delete();
        foreach ($data['findings'] ?? [] as $f) {
            $visit->findings()->create([
                'patient_id' => $visit->patient_id,
                'tooth' => (int) $f['tooth'],
                'tooth_condition_type_id' => (int) $f['condition_id'],
                'surfaces' => array_values($f['surfaces'] ?? []),
                'note' => $this->clean($f['note'] ?? null, 255),
            ]);
        }

        $visit->diagnoses()->delete();
        $hasPrimary = collect($data['diagnoses'] ?? [])->contains(fn ($d) => $d['primary'] ?? false);
        foreach (array_values($data['diagnoses'] ?? []) as $i => $d) {
            $visit->diagnoses()->create([
                'icd10_code' => $d['code'],
                'is_primary' => $hasPrimary ? (bool) ($d['primary'] ?? false) : $i === 0,
            ]);
        }

        $this->syncPrescriptions($visit, $data['prescriptions'] ?? []);

        return $record;
    }

    /**
     * Pilihan asisten pendamping: karyawan aktif berjabatan "Asisten dokter" di cabang kunjungan
     * (cabang utama, atau punya jadwal rutin di cabang itu), plus asisten yang sudah tersimpan di kunjungan.
     */
    public function assistantOptions(Visit $visit): \Illuminate\Support\Collection
    {
        $visit->loadMissing('patient');
        $branchId = $visit->branch_id;
        $saved = array_filter([$visit->assistant_id, $visit->assistant2_id]);

        return \App\Models\Employee::where('clinic_id', $visit->patient->clinic_id)->where('position', 'Asisten dokter')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('is_active', true)->where(fn ($q) => $q->where('primary_branch_id', $branchId)
                    ->orWhereHas('schedules', fn ($s) => $s->where('branch_id', $branchId))))
                ->when($saved, fn ($q) => $q->orWhereIn('id', $saved)))
            ->orderBy('name')->get(['id', 'name', 'is_active']);
    }

    /**
     * Asisten dipilih saat tindakan (27 Nov 2026; dulu di Kasir), maksimal 2, masing-masing fee penuh.
     * Divalidasi ulang di server (jabatan, cabang, tidak dobel); asisten 2 tanpa asisten 1 digeser ke 1. Perubahan dicatat di audit.
     */
    private function syncAssistant(Visit $visit, array $data): void
    {
        if (! array_key_exists('assistant_id', $data) && ! array_key_exists('assistant2_id', $data)) {
            return;
        }

        $toId = fn ($v) => filled($v) ? (int) $v : null;
        $first = $toId($data['assistant_id'] ?? null);
        $second = $toId($data['assistant2_id'] ?? null);
        if ($first === null) {
            [$first, $second] = [$second, null];
        }
        if ($first !== null && $first === $second) {
            throw ValidationException::withMessages(['assistant2Id' => 'Asisten 2 tidak boleh sama dengan asisten 1.']);
        }

        $options = $this->assistantOptions($visit);
        foreach (['assistantId' => $first, 'assistant2Id' => $second] as $field => $id) {
            if ($id !== null && ! $options->contains('id', $id)) {
                throw ValidationException::withMessages([$field => 'Pilih asisten berjabatan "Asisten dokter" di cabang ini.']);
            }
        }

        $before = [$visit->assistant_id, $visit->assistant2_id];
        if ($before === [$first, $second]) {
            return;
        }
        $visit->update(['assistant_id' => $first, 'assistant2_id' => $second]);
        AuditLog::record('visit.assistant.updated', $visit, ['before' => $before, 'after' => [$first, $second]]);
    }

    /**
     * Diskon tagihan diberikan dokter penanggung jawab, Owner, atau Admin/Asisten yang diizinkan memeriksa
     * (batas % sama dengan dokter, lihat maxDiscount()), sebelum tagihan dibayar.
     */
    public function canGiveDiscount(Visit $visit): bool
    {
        return ($this->isOwningDoctor($visit) || $this->isStaffEditor($visit))
            && ($this->canEditBilling($visit) || $this->canEditSentBilling($visit));
    }

    /** Batas diskon dokter (% dari subtotal) dari Pengaturan; Owner tidak dibatasi. */
    public function maxDiscount(int $subtotal): int
    {
        return $this->context->is(Role::Owner)
            ? $subtotal
            : (int) floor($subtotal * Settings::int('admin_max_discount_percent') / 100);
    }

    /** Diskon dari isian pemeriksaan; null = tidak berhak / tidak dikirim → diskon tersimpan dipertahankan. */
    private function discountFrom(Visit $visit, array $data): ?array
    {
        if (! array_key_exists('discount', $data) || ! $this->canGiveDiscount($visit)) {
            return null;
        }

        return ['amount' => max(0, (int) $data['discount']), 'reason' => $this->clean($data['discount_reason'] ?? null, 255)];
    }

    /**
     * Dokter & Owner boleh mengubah harga tindakan (≥ tarif minimal; di bawahnya hanya bila tidak selesai).
     * Admin/Asisten boleh bila diizinkan Rekam medis › Edit + Keuangan (tanpa Keuangan harga disamarkan).
     */
    public function canRaisePrice(): bool
    {
        return $this->context->is(Role::Dokter, Role::Owner)
            || ($this->context->is(Role::Admin) && Access::can('rekam-medis', 'edit') && Access::can('rekam-medis', 'keuangan'));
    }

    /**
     * Harga standar = tarif minimal cabang kunjungan saat disimpan (FR-RM-15), lalu dibekukan di invoice_items.
     * Tarif bisa berupa range (min–maks); harga range wajib diisi manual (draf menyimpan Rp0 = belum diisi; kirim ke kasir ditolak). Dokter/Owner boleh mengisi unit_price ≥ minimal; di atas maks tetap boleh tetapi
     * dicatat di audit (bagi hasil ikut harga ini). Di bawah minimal hanya bila dicentang "tidak selesai" (atau tindakan
     * bertanda "harga boleh di bawah standar") dan beralasan. Tindakan bertarif terkunci selalu tarif minimal.
     * Peran lain tidak bisa mengubah harga, tetapi harga yang sudah tersimpan untuk tindakan yang sama dipertahankan.
     * Biaya bahan resep dibekukan per baris (material_cost); biaya admin per transaksi tindakan (+ pendaftaran pasien baru), lihat adminFeeLines().
     */
    private function persistBilling(Visit $visit, array $procedures, string $status, array $prescriptions = [], ?array $discount = null, array $goods = []): Invoice
    {
        $ids = collect($procedures)->pluck('procedure_id')->unique();
        $master = Procedure::with(['prices', 'materials.item'])->whereIn('id', $ids)->get()->keyBy('id');
        $canRaise = $this->canRaisePrice();
        $stock = app(StockService::class);

        // Harga yang sudah tersimpan per tindakan (antrian sesuai urutan) untuk dipertahankan saat Admin menyimpan.
        $existing = InvoiceItem::whereHas('invoice', fn ($q) => $q->where('visit_id', $visit->id))->orderBy('id')
            ->get(['procedure_id', 'unit_price', 'price_reason', 'is_incomplete', 'is_admin_fee', 'fee_kind']);
        $saved = $existing->whereNotNull('procedure_id')->groupBy('procedure_id')
            ->map(fn ($g) => $g->map(fn ($i) => ['price' => (int) $i->unit_price, 'reason' => $i->price_reason, 'incomplete' => (bool) $i->is_incomplete])->values()->all())
            ->all();

        $raised = [];
        $lowered = [];

        $items = collect($procedures)->map(function (array $p) use ($master, $visit, $canRaise, $stock, $status, &$saved, &$raised, &$lowered) {
            $procedure = $master->get((int) $p['procedure_id']);
            $range = $procedure?->rangeFor($visit->branch_id);

            if (! $procedure || $range === null) {
                throw ValidationException::withMessages(['procedures' => 'Tindakan tidak tersedia di cabang ini.']);
            }

            [$standard, $max] = $range;
            $requested = filled($p['unit_price'] ?? null) ? (int) $p['unit_price'] : null;
            $reason = $this->clean($p['price_reason'] ?? null, 255);
            $incomplete = $canRaise ? (bool) ($p['is_incomplete'] ?? false) : false;
            $previous = ! empty($saved[$procedure->id]) ? array_shift($saved[$procedure->id]) : null;
            $pending = false;

            if ($procedure->price_locked) {
                $price = $standard;
                $incomplete = false;
            } elseif ($canRaise && $requested !== null) {
                if ($requested < $standard && ! $incomplete && ! $procedure->allow_lower_price) {
                    throw ValidationException::withMessages([
                        'procedures' => "Harga {$procedure->name} di bawah tarif minimal Rp ".number_format($standard, 0, ',', '.')
                            .'. Centang "Tidak selesai" bila tindakannya tidak selesai.',
                    ]);
                }
                $price = max(0, $requested);
            } elseif ($previous !== null && ($previous['price'] >= $standard || $previous['incomplete']
                || ($procedure->allow_lower_price && ! ($max !== null && $previous['price'] === 0)))) {
                $price = $previous['price'];
                $reason ??= $previous['reason'];
                $incomplete = $previous['incomplete'];
            } elseif ($max === null) {
                $price = $standard;
            } elseif ($status === Invoice::STATUS_DRAFT) {
                // Tarif range wajib diisi manual; draf menyimpan Rp0 sebagai tanda "belum diisi".
                $price = 0;
                $pending = true;
            } else {
                throw ValidationException::withMessages([
                    'procedures' => "Isi harga {$procedure->name} (Rp ".number_format($standard, 0, ',', '.')
                        .' – Rp '.number_format($max, 0, ',', '.').').',
                ]);
            }

            if ($price < $standard && ! $pending) {
                if (! $reason) {
                    throw ValidationException::withMessages([
                        'procedures' => "Tuliskan alasan harga {$procedure->name} di bawah tarif minimal (mis. cabut tidak selesai).",
                    ]);
                }
                $lowered[] = ['tindakan' => $procedure->name, 'standar' => $standard, 'harga' => $price, 'alasan' => $reason, 'tidak_selesai' => $incomplete];
            } else {
                $reason = null;
                $incomplete = false;
            }

            // Di dalam range = wajar; di atas maks (atau di atas tarif tunggal) dicatat di audit.
            if ($price > ($max ?? $standard)) {
                $raised[] = ['tindakan' => $procedure->name, 'standar' => $standard, 'maks' => $max, 'harga' => $price];
            }

            $qty = max(1, min(99, (int) ($p['quantity'] ?? 1)));
            $material = (int) round($procedure->materials->sum(
                fn ($m) => $m->item ? $m->quantity * $stock->unitCost($m->item, $visit->branch_id) : 0
            ) * $qty);

            return [
                'procedure_id' => $procedure->id,
                'doctor_id' => $visit->doctor_id,
                'name' => $procedure->name,
                'tooth' => $this->clean($p['tooth'] ?? null, 10),
                'quantity' => $qty,
                'unit_price' => $price,
                'standard_price' => $standard,
                'price_reason' => $reason,
                'is_incomplete' => $incomplete,
                'material_cost' => $material,
                'amount' => $price * $qty,
            ];
        });

        // Obat resep & barang lain-lain dari stok klinik ikut ditagihkan (tanpa doctor_id → tidak masuk bagi hasil).
        $check = $status !== Invoice::STATUS_DRAFT;
        $items = $items
            ->merge($this->stockLines($visit, $prescriptions, 'item_quantity', 'prescriptions', fn ($q) => $q, $check))
            ->merge($this->stockLines($visit, $goods, 'quantity', 'goods', fn ($q) => $q->where('category', '!=', 'obat'), $check));

        $invoice = Invoice::firstOrNew(['visit_id' => $visit->id]);

        $items = $items->merge($this->adminFeeLines($visit, $invoice, $existing, (int) $items->whereNotNull('procedure_id')->sum('amount')));

        $total = (int) $items->sum('amount');

        // Diskon dokter (per tagihan): wajib beralasan, dibatasi % di Pengaturan (Owner bebas).
        if ($discount !== null) {
            $max = $this->maxDiscount($total);
            if ($discount['amount'] > $max) {
                throw ValidationException::withMessages(['discount' => 'Diskon maksimal Rp '.number_format($max, 0, ',', '.').'.']);
            }
            if ($discount['amount'] > 0 && ! $discount['reason']) {
                throw ValidationException::withMessages(['discountReason' => 'Tuliskan alasan diskon.']);
            }
            $changed = (int) $invoice->discount !== $discount['amount'];
            $invoice->discount = $discount['amount'];
            $invoice->discount_reason = $discount['amount'] > 0 ? $discount['reason'] : null;
            if ($changed && $status !== Invoice::STATUS_DRAFT) {
                AuditLog::record('invoice.discount', $invoice, ['discount' => $invoice->discount, 'reason' => $invoice->discount_reason, 'oleh' => 'pemeriksaan']);
            }
        }

        $invoice->fill([
            'branch_id' => $visit->branch_id,
            'subtotal' => $total,
            'total' => max(0, $total - (int) $invoice->discount),
            'status' => $status,
        ])->save();

        $invoice->items()->delete();
        $invoice->items()->createMany($items->all());

        // Bahan resep tindakan: stok dipotong (pecahan dikumpulkan) sejak tagihan dikirim ke kasir.
        $stock->syncMaterials($invoice);

        if ($status !== Invoice::STATUS_DRAFT) {
            if ($raised) {
                AuditLog::record('tindakan.harga_dinaikkan', $invoice, ['tindakan' => $raised]);
            }
            if ($lowered) {
                AuditLog::record('tindakan.harga_diturunkan', $invoice, ['tindakan' => $lowered]);
            }
        }

        return $invoice;
    }

    /**
     * Baris tagihan barang dari stok (obat resep / barang lain-lain) dengan harga jual saat ini.
     * Hanya item klinik sendiri yang punya harga jual; stok cabang dicek saat tagihan dikirim ke kasir.
     */
    private function stockLines(Visit $visit, array $lines, string $qtyKey, string $errorKey, \Closure $scope, bool $checkStock): array
    {
        $ids = collect($lines)->pluck('item_id')->filter()->map(fn ($id) => (int) $id);
        $stock = app(StockService::class);
        $catalog = $scope(Item::whereIn('id', $ids)->where('clinic_id', $visit->patient->clinic_id)->whereNotNull('sell_price'))
            ->get()->keyBy('id');

        $rows = [];
        foreach ($lines as $line) {
            $item = filled($line['item_id'] ?? null) ? $catalog->get((int) $line['item_id']) : null;
            if (! $item) {
                continue;
            }
            $qty = max(1, min(999, (int) ($line[$qtyKey] ?? 1)));
            if ($checkStock && $stock->available($item->id, $visit->branch_id) < $qty) {
                throw ValidationException::withMessages([$errorKey => "Stok {$item->name} di cabang ini tidak cukup untuk {$qty} {$item->unit}."]);
            }
            $rows[] = [
                'item_id' => $item->id, 'doctor_id' => null, 'name' => $item->name, 'tooth' => null,
                'quantity' => $qty, 'unit_price' => (int) $item->sell_price, 'amount' => (int) $item->sell_price * $qty,
            ];
        }

        return $rows;
    }

    public const ADMIN_FEE_NAME = 'Biaya admin';

    public const REGISTRATION_FEE_NAME = 'Biaya pendaftaran';

    /**
     * Biaya admin (aturan Owner 27 Nov): Rp admin_fee tiap transaksi tindakan, plus registration_fee sekali untuk
     * pasien baru. Tidak ditagih bila tindakannya Rp0 (garansi) atau tagihan hanya obat/barang.
     * Ditambahkan otomatis selama tagihan baru/draf; setelah dikirim ke kasir hanya dipertahankan
     * (baris yang dihapus Kasir tidak muncul lagi saat pemeriksaan disimpan ulang).
     */
    private function adminFeeLines(Visit $visit, Invoice $invoice, \Illuminate\Support\Collection $existing, int $procedureTotal): array
    {
        if ($procedureTotal <= 0) {
            return [];
        }

        $fresh = ! $invoice->exists || $invoice->status === Invoice::STATUS_DRAFT;
        $had = fn (string $kind) => $existing->contains(fn ($i) => $i->is_admin_fee && $i->fee_kind === $kind);
        $newPatient = ! $visit->patient->registration_paid;

        $fees = [
            [InvoiceItem::FEE_ADMIN, self::ADMIN_FEE_NAME, Settings::int('admin_fee'), true],
            [InvoiceItem::FEE_REGISTRATION, self::REGISTRATION_FEE_NAME, Settings::int('registration_fee'),
                $newPatient && ! $this->patientHasRegistrationFee($visit->patient_id, $invoice->id)],
        ];

        $rows = [];
        foreach ($fees as [$kind, $name, $amount, $due]) {
            if ($amount > 0 && ($had($kind) || ($fresh && $due))) {
                $rows[] = [
                    'doctor_id' => null, 'name' => $name, 'tooth' => null, 'is_admin_fee' => true, 'fee_kind' => $kind,
                    'quantity' => 1, 'unit_price' => $amount, 'amount' => $amount,
                ];
            }
        }

        return $rows;
    }

    /** Biaya pendaftaran pasien sudah ada di tagihan lain yang tidak batal. */
    private function patientHasRegistrationFee(int $patientId, ?int $exceptInvoiceId): bool
    {
        return InvoiceItem::where('is_admin_fee', true)->where('fee_kind', InvoiceItem::FEE_REGISTRATION)
            ->whereHas('invoice', fn ($q) => $q->where('status', '!=', Invoice::STATUS_VOID)
                ->when($exceptInvoiceId, fn ($q) => $q->whereKeyNot($exceptInvoiceId))
                ->where(fn ($q) => $q->where('patient_id', $patientId)->orWhereHas('visit', fn ($v) => $v->where('patient_id', $patientId))))
            ->exists();
    }

    /** Simpan versi rekam medis (isi terbaru) beserta alasannya; juga dipakai VisitDoctorService saat ganti dokter. */
    public function snapshot(MedicalRecord $record, string $reason): void
    {
        $visit = $record->visit()->with(['findings.condition', 'diagnoses', 'prescriptions', 'invoice.items'])->first();
        $version = $record->version + 1;

        $record->versions()->create([
            'version' => $version,
            'user_id' => auth()->id(),
            'reason' => $reason,
            'snapshot' => [
                'record' => $record->only(['complaint', 'anamnesis', 'blood_pressure', 'current_medication', 'plan', 'follow_up_label', 'allergy_confirmed']),
                'follow_up_date' => $record->follow_up_date?->toDateString(),
                'doctor' => $record->doctor()->value('name'),
                'findings' => $visit->findings->map(fn ($f) => ['tooth' => $f->tooth, 'condition' => $f->condition->code, 'surfaces' => $f->surfaces, 'note' => $f->note])->all(),
                'diagnoses' => $visit->diagnoses->map(fn ($d) => ['code' => $d->icd10_code, 'primary' => $d->is_primary])->all(),
                'prescriptions' => $visit->prescriptions->map->only(['drug_name', 'dose', 'quantity'])->all(),
                'procedures' => $visit->invoice?->items->map->only(['name', 'tooth', 'quantity', 'unit_price', 'amount'])->all() ?? [],
                'discount' => ['amount' => (int) $visit->invoice?->discount, 'reason' => $visit->invoice?->discount_reason],
            ],
        ]);

        $record->update(['version' => $version]);
    }

    /** Simpan ulang baris resep kunjungan dari form. */
    private function syncPrescriptions(Visit $visit, array $prescriptions): void
    {
        $visit->prescriptions()->delete();
        foreach ($prescriptions as $p) {
            if (filled($p['drug_name'] ?? null)) {
                $itemQty = filled($p['item_id'] ?? null) ? max(1, min(999, (int) ($p['item_quantity'] ?? 1))) : null;
                $visit->prescriptions()->create([
                    'item_id' => filled($p['item_id'] ?? null) ? (int) $p['item_id'] : null,
                    'drug_name' => $this->clean($p['drug_name'], 255),
                    'dose' => $this->clean($p['dose'] ?? null, 255),
                    'quantity' => $this->clean($p['quantity'] ?? null, 30),
                    'item_quantity' => $itemQty,
                ]);
            }
        }
    }

    /** Resep di form (yang terisi nama obatnya) dalam bentuk ringkas untuk dibandingkan. */
    private function prescriptionKey(iterable $rows): array
    {
        return collect($rows)->filter(fn ($p) => filled($p['drug_name'] ?? null))->map(fn ($p) => [
            filled($p['item_id'] ?? null) ? (int) $p['item_id'] : null,
            $this->clean($p['drug_name'] ?? null, 255),
            $this->clean($p['dose'] ?? null, 255),
            $this->clean($p['quantity'] ?? null, 30),
            filled($p['item_id'] ?? null) ? max(1, min(999, (int) ($p['item_quantity'] ?? 1))) : null,
        ])->values()->all();
    }

    private function clean(?string $value, ?int $max = null): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        return $max ? mb_substr($value, 0, $max) : $value;
    }
}
