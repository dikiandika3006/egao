<?php

namespace App\Services;

use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Procedure;
use App\Models\Receipt;
use App\Support\BranchContext;
use App\Support\Format;
use App\Support\Receipts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Koreksi transaksi yang sudah lunas atau menjadi piutang langsung di Kasir (khusus Owner, 15 Des 2026).
 *
 * Rincian (harga/jumlah, tambah/hapus baris), diskon, dan pembayaran (metode/nominal/tanggal) boleh diubah.
 * Total pembayaran sama dengan total baru = Lunas; bila kurang, sisanya harus dipilih menjadi piutang. Stok obat/barang digerakkan sebesar
 * selisihnya, bahan resep tindakan disinkronkan, nominal kwitansi dihitung ulang, rekam medis disnapshot (versi baru),
 * dan semuanya tercatat di audit. Bagi hasil/gaji & laporan ikut otomatis karena dihitung dari rincian & pembayaran.
 */
class InvoiceCorrectionService
{
    public function __construct(private BranchContext $context, private StockService $stock) {}

    public function canCorrect(?Invoice $invoice): bool
    {
        return $invoice !== null && ($invoice->status === Invoice::STATUS_PAID || $invoice->isReceivable()) && $this->context->is(Role::Owner);
    }

    /** Isi awal form koreksi dari tagihan. */
    public function formFor(Invoice $invoice): array
    {
        $invoice->loadMissing(['items', 'payments']);

        return [
            'rows' => $invoice->items->map(fn (InvoiceItem $i) => [
                'k' => 'i'.$i->id,
                'id' => $i->id,
                'procedure_id' => $i->procedure_id,
                'item_id' => $i->item_id,
                'name' => $i->name.($i->tooth ? " (gigi {$i->tooth})" : ''),
                'quantity' => (int) $i->quantity,
                'unit_price' => (int) $i->unit_price,
            ])->values()->all(),
            'discount' => (int) $invoice->discount,
            'discount_reason' => (string) $invoice->discount_reason,
            'payments' => $invoice->payments->sortBy('id')->map(fn (Payment $p) => [
                'k' => 'p'.$p->id,
                'id' => $p->id,
                'method' => $p->method,
                'amount' => (int) $p->amount,
                'paid_at' => $p->paid_at?->format('Y-m-d\TH:i'),
            ])->values()->all(),
            'assistant_id' => $invoice->visit?->assistant_id,
            'assistant2_id' => $invoice->visit?->assistant2_id,
            // Sisa pembayaran dijadikan piutang; tagihan yang memang piutang langsung terisi.
            'piutang' => $invoice->isReceivable(),
            'due' => $invoice->isReceivable() ? (string) $invoice->receivable_due?->toDateString() : '',
            'note' => $invoice->isReceivable() ? (string) $invoice->receivable_note : '',
            // Data saat form dibuka: cicilan/rincian yang masuk setelahnya tidak boleh tertimpa.
            'asal' => $this->fingerprint($invoice->items, $invoice->payments),
            'reason' => '',
            'add' => ['type' => 'tindakan', 'ref' => '', 'quantity' => 1],
        ];
    }

    private function fingerprint(Collection $items, Collection $payments): string
    {
        return $items->pluck('id')->sort()->implode(',').'|'.$payments->pluck('id')->sort()->implode(',');
    }

    /** Asisten dokter yang boleh dipilih untuk kunjungan tagihan (kosong untuk penjualan langsung). */
    public function assistantOptions(Invoice $invoice): Collection
    {
        return $invoice->visit ? app(ExamService::class)->assistantOptions($invoice->visit) : collect();
    }

    /** Ubah asisten pendamping kunjungan (dasar fee asisten di Gaji). Mengembalikan [lama, baru] bila berubah. */
    private function saveAssistants(Invoice $invoice, array $form): ?array
    {
        $visit = $invoice->visit;
        if (! $visit || (! array_key_exists('assistant_id', $form) && ! array_key_exists('assistant2_id', $form))) {
            return null;
        }

        $toId = fn ($v) => filled($v) ? (int) $v : null;
        $first = $toId($form['assistant_id'] ?? null);
        $second = $toId($form['assistant2_id'] ?? null);
        if ($first === null) {
            [$first, $second] = [$second, null];
        }
        if ($first !== null && $first === $second) {
            throw ValidationException::withMessages(['koreksi.assistant2_id' => 'Asisten 2 tidak boleh sama dengan asisten 1.']);
        }
        $options = $this->assistantOptions($invoice);
        foreach (['koreksi.assistant_id' => $first, 'koreksi.assistant2_id' => $second] as $field => $id) {
            if ($id !== null && ! $options->contains('id', $id)) {
                throw ValidationException::withMessages([$field => 'Pilih asisten berjabatan "Asisten dokter" di cabang ini.']);
            }
        }

        $before = [$visit->assistant_id, $visit->assistant2_id];
        if ($before === [$first, $second]) {
            return null;
        }
        $visit->update(['assistant_id' => $first, 'assistant2_id' => $second]);
        AuditLog::record('visit.assistant.updated', $visit, ['before' => $before, 'after' => [$first, $second], 'oleh' => 'koreksi kasir']);

        return ['lama' => $before, 'baru' => [$first, $second]];
    }

    /** Tindakan aktif yang punya tarif di cabang tagihan (untuk tambah baris). */
    public function procedureOptions(Invoice $invoice): Collection
    {
        if ($invoice->isDirectSale()) {
            return collect();
        }

        return Procedure::with('prices')->where('clinic_id', $this->clinicOf($invoice))->where('is_active', true)
            ->orderBy('name')->get()
            ->filter(fn (Procedure $p) => $p->rangeFor($invoice->branch_id) !== null)->values();
    }

    /** Obat/barang aktif berharga jual (untuk tambah baris). */
    public function itemOptions(Invoice $invoice): Collection
    {
        return Item::where('clinic_id', $this->clinicOf($invoice))->where('is_active', true)->whereNotNull('sell_price')
            ->orderBy('category')->orderBy('name')->get();
    }

    /**
     * Simpan koreksi. Mengembalikan ringkasan untuk toast.
     *
     * @return array{total_lama:int,total_baru:int,sisa:int,payroll_posted:bool}
     */
    public function save(Invoice $invoice, array $form): array
    {
        abort_unless($this->canCorrect($invoice), 403, 'Hanya Owner yang dapat mengoreksi transaksi.');

        $reason = trim((string) ($form['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages(['koreksi.reason' => 'Tuliskan alasan koreksi.']);
        }

        $result = DB::transaction(function () use ($invoice, $form, $reason) {
            $invoice = Invoice::with('visit')->lockForUpdate()->findOrFail($invoice->id);
            abort_unless($this->canCorrect($invoice), 403);

            $oldItems = $invoice->items()->orderBy('id')->get();
            $oldPayments = $invoice->payments()->orderBy('id')->get();
            if (($form['asal'] ?? null) !== $this->fingerprint($oldItems, $oldPayments)) {
                throw ValidationException::withMessages(['koreksi.payments' => 'Rincian atau pembayaran tagihan ini baru saja berubah. Tekan Batal lalu buka Edit transaksi lagi.']);
            }
            $before = ['status' => $invoice->status, 'total' => (int) $invoice->total, 'discount' => (int) $invoice->discount];

            $lines = $this->buildLines($invoice, $oldItems, $form['rows'] ?? [], $reason);
            $subtotal = (int) collect($lines)->sum('amount');

            $discount = max(0, (int) ($form['discount'] ?? 0));
            $discountReason = trim((string) ($form['discount_reason'] ?? ''));
            if ($discount > $subtotal) {
                throw ValidationException::withMessages(['koreksi.discount' => 'Diskon melebihi subtotal.']);
            }
            if ($discount > 0 && $discountReason === '') {
                throw ValidationException::withMessages(['koreksi.discount_reason' => 'Tuliskan alasan diskon.']);
            }
            $total = $subtotal - $discount;

            $payments = $this->validPayments($form['payments'] ?? [], $oldPayments, $total, (bool) ($form['piutang'] ?? false));
            $remaining = $total - (int) collect($payments)->sum('amount');
            [$due, $note] = $remaining > 0 ? $this->receivableData($form) : [null, null];

            // Rincian: perbarui baris lama, hapus yang dibuang, tambah baris baru.
            $keep = collect($lines)->pluck('id')->filter()->all();
            InvoiceItem::whereIn('id', $oldItems->pluck('id')->diff($keep))->delete();
            foreach ($lines as $line) {
                $id = $line['id'];
                unset($line['id']);
                $id ? InvoiceItem::whereKey($id)->update($line) : $invoice->items()->create($line);
            }

            $this->moveStock($invoice, $oldItems, collect($lines));

            $invoice->forceFill(['discount' => $discount, 'discount_reason' => $discount > 0 ? $discountReason : null])->save();
            $invoice->recalculate();
            $this->stock->syncMaterials($invoice);

            $this->savePayments($invoice, $oldPayments, $payments, $remaining === 0);
            $this->saveStatus($invoice, $payments, $remaining, $due, $note);
            $assistants = $this->saveAssistants($invoice, $form);

            if ($record = $invoice->visit?->medicalRecord()->first()) {
                app(ExamService::class)->snapshot($record, 'Koreksi transaksi di Kasir (Owner): '.$reason);
            }

            AuditLog::record('tagihan.dikoreksi_owner', $invoice, [
                'alasan' => $reason,
                'status_lama' => $before['status'],
                'status_baru' => $invoice->status,
                'sisa_piutang' => $remaining,
                'jatuh_tempo' => $due,
                'total_lama' => $before['total'],
                'total_baru' => (int) $invoice->total,
                'diskon_lama' => $before['discount'],
                'diskon_baru' => (int) $invoice->discount,
                'rincian_lama' => $oldItems->map(fn ($i) => "{$i->name} ×{$i->quantity} @{$i->unit_price}")->all(),
                'rincian_baru' => $invoice->items()->get()->map(fn ($i) => "{$i->name} ×{$i->quantity} @{$i->unit_price}")->all(),
                'bayar_lama' => $oldPayments->map(fn ($p) => "{$p->method} {$p->amount} {$p->paid_at?->format('Y-m-d H:i')}")->all(),
                'bayar_baru' => $invoice->payments()->get()->map(fn ($p) => "{$p->method} {$p->amount} {$p->paid_at?->format('Y-m-d H:i')}")->all(),
                'asisten' => $assistants,
            ]);

            return ['invoice' => $invoice, 'total_lama' => $before['total'], 'total_baru' => (int) $invoice->total, 'sisa' => $remaining];
        });

        /** @var Invoice $saved */
        $saved = $result['invoice'];
        $month = ($saved->visit?->visit_date ?? $saved->paid_at ?? now())->format('Y-m');
        $result['payroll_posted'] = Expense::where('description', 'like', '[GJI '.$month.']%')
            ->whereHas('branch', fn ($q) => $q->where('clinic_id', $this->clinicOf($saved)))->exists();
        unset($result['invoice']);

        return $result;
    }

    private function clinicOf(Invoice $invoice): int
    {
        return (int) $invoice->branch()->value('clinic_id');
    }

    /** Baris rincian baru (siap disimpan) dari form; id = baris lama yang diperbarui, null = baris baru. */
    private function buildLines(Invoice $invoice, Collection $oldItems, array $rows, string $reason): array
    {
        $old = $oldItems->keyBy('id');
        $clinic = $this->clinicOf($invoice);
        $lines = [];

        foreach (array_values($rows) as $n => $row) {
            $qty = (int) ($row['quantity'] ?? 0);
            $price = $row['unit_price'] ?? null;
            if ($qty < 1 || $qty > 999) {
                throw ValidationException::withMessages(["koreksi.rows.{$n}.quantity" => 'Jumlah 1–999.']);
            }
            if ($price === null || $price === '' || ! is_numeric($price) || (int) $price < 0) {
                throw ValidationException::withMessages(["koreksi.rows.{$n}.unit_price" => 'Isi harga (boleh Rp0).']);
            }
            $price = (int) $price;

            if (filled($row['id'] ?? null)) {
                $item = $old->get((int) $row['id']);
                if (! $item) {
                    throw ValidationException::withMessages(['koreksi.rows' => 'Rincian tagihan berubah, buka ulang tagihannya.']);
                }
                $line = [
                    'id' => $item->id,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'amount' => $qty * $price,
                ];
                if ($item->procedure_id) {
                    $line['material_cost'] = (int) round((int) $item->material_cost * $qty / max(1, (int) $item->quantity));
                }
                if ($item->standard_price !== null) {
                    $lowered = $price < (int) $item->standard_price;
                    $line['price_reason'] = $lowered ? ($item->unit_price == $price && $item->price_reason ? $item->price_reason : mb_substr($reason, 0, 255)) : null;
                    $line['is_incomplete'] = $lowered && $item->is_incomplete;
                }
                $lines[] = $line + ['item_id' => $item->item_id];

                continue;
            }

            if (filled($row['procedure_id'] ?? null)) {
                abort_if($invoice->isDirectSale(), 422);
                $procedure = Procedure::with(['prices', 'materials.item'])->where('clinic_id', $clinic)->where('is_active', true)
                    ->find((int) $row['procedure_id']);
                $range = $procedure?->rangeFor($invoice->branch_id);
                if (! $range) {
                    throw ValidationException::withMessages(["koreksi.rows.{$n}.unit_price" => 'Tindakan tidak tersedia di cabang ini.']);
                }
                $material = (int) round($procedure->materials->sum(
                    fn ($m) => $m->item ? $m->quantity * $this->stock->unitCost($m->item, $invoice->branch_id) : 0
                ) * $qty);
                $lines[] = [
                    'id' => null,
                    'procedure_id' => $procedure->id,
                    'item_id' => null,
                    'doctor_id' => $invoice->visit?->doctor_id,
                    'name' => $procedure->name,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'standard_price' => $range[0],
                    'price_reason' => $price < $range[0] ? mb_substr($reason, 0, 255) : null,
                    'material_cost' => $material,
                    'amount' => $qty * $price,
                ];

                continue;
            }

            $goods = Item::where('clinic_id', $clinic)->where('is_active', true)->whereNotNull('sell_price')->find((int) ($row['item_id'] ?? 0));
            if (! $goods) {
                throw ValidationException::withMessages(["koreksi.rows.{$n}.unit_price" => 'Barang tidak ditemukan.']);
            }
            $lines[] = [
                'id' => null, 'item_id' => $goods->id, 'name' => $goods->name,
                'quantity' => $qty, 'unit_price' => $price, 'amount' => $qty * $price,
            ];
        }

        if ($lines === []) {
            throw ValidationException::withMessages(['koreksi.rows' => 'Tagihan minimal berisi satu rincian. Untuk membuang seluruh transaksi pakai "Hapus transaksi".']);
        }

        return $lines;
    }

    /** Validasi baris pembayaran; tidak boleh melebihi total, dan boleh kurang hanya bila sisanya dijadikan piutang. */
    private function validPayments(array $rows, Collection $oldPayments, int $total, bool $receivable): array
    {
        $out = [];
        foreach (array_values($rows) as $n => $row) {
            if (! array_key_exists($row['method'] ?? '', Payment::METHODS)) {
                throw ValidationException::withMessages(["koreksi.payments.{$n}.method" => 'Pilih metode pembayaran.']);
            }
            $amount = (int) ($row['amount'] ?? 0);
            if ($amount < 1) {
                throw ValidationException::withMessages(["koreksi.payments.{$n}.amount" => 'Nominal minimal Rp1 (hapus barisnya bila tidak ada).']);
            }
            try {
                $at = Carbon::parse((string) ($row['paid_at'] ?? ''));
            } catch (\Throwable) {
                $at = null;
            }
            if (! filled($row['paid_at'] ?? null) || ! $at || $at->gt(now()->addMinutes(5))) {
                throw ValidationException::withMessages(["koreksi.payments.{$n}.paid_at" => 'Isi tanggal & jam bayar (tidak boleh di masa depan).']);
            }
            $id = filled($row['id'] ?? null) ? (int) $row['id'] : null;
            if ($id && ! $oldPayments->contains('id', $id)) {
                throw ValidationException::withMessages(['koreksi.payments' => 'Data pembayaran berubah, buka ulang tagihannya.']);
            }
            $out[] = ['id' => $id, 'method' => $row['method'], 'amount' => $amount, 'paid_at' => $at];
        }

        $sum = (int) collect($out)->sum('amount');
        if ($sum > $total) {
            throw ValidationException::withMessages(['koreksi.payments' => 'Pembayaran lebih '.Format::rupiah($sum - $total).' dari total tagihan. Kurangi nominalnya.']);
        }
        if ($sum < $total && ! $receivable) {
            throw ValidationException::withMessages([
                'koreksi.payments' => 'Pembayaran kurang '.Format::rupiah($total - $sum).'. Centang "Jadikan piutang" bila pasien belum membayar sisanya, atau lengkapi pembayarannya.',
            ]);
        }

        return $out;
    }

    /** Jatuh tempo & catatan piutang dari form (keduanya opsional). */
    private function receivableData(array $form): array
    {
        $due = trim((string) ($form['due'] ?? '')) ?: null;
        $note = trim((string) ($form['note'] ?? '')) ?: null;
        if ($due !== null && ! Carbon::hasFormat($due, 'Y-m-d')) {
            throw ValidationException::withMessages(['koreksi.due' => 'Tanggal jatuh tempo tidak valid.']);
        }
        if ($note !== null && mb_strlen($note) > 255) {
            throw ValidationException::withMessages(['koreksi.note' => 'Catatan maksimal 255 karakter.']);
        }

        return [$due, $note];
    }

    /** Status mengikuti sisa tagihan. Menjadi Lunas memicu pemotongan stok bila belum pernah dipotong (Invoice::booted). */
    private function saveStatus(Invoice $invoice, array $payments, int $remaining, ?string $due, ?string $note): void
    {
        if ($remaining > 0) {
            $invoice->update([
                'status' => $payments === [] ? Invoice::STATUS_UNPAID : Invoice::STATUS_PARTIAL,
                'paid_at' => null,
                'receivable_at' => $invoice->receivable_at ?? now(),
                'receivable_due' => $due,
                'receivable_note' => $note,
            ]);
        } else {
            $invoice->update(['status' => Invoice::STATUS_PAID, 'paid_at' => collect($payments)->max('paid_at') ?? $invoice->paid_at ?? now()]);
        }

        if ($invoice->visit) {
            if ($payments !== [] && $invoice->items()->where('fee_kind', InvoiceItem::FEE_REGISTRATION)->exists()) {
                Patient::whereKey($invoice->visit->patient_id)->update(['registration_paid' => true]);
            }
            $invoice->visit()->where('status', '!=', VisitStatus::Selesai)->update(['status' => VisitStatus::Selesai, 'completed_at' => now()]);
        }
    }

    /** Stok yang sudah keluar saat lunas digerakkan sebesar selisih jumlah per barang. */
    private function moveStock(Invoice $invoice, Collection $oldItems, Collection $lines): void
    {
        if (! $invoice->stock_posted_at) {
            return;
        }

        $delta = $lines->whereNotNull('item_id')->groupBy('item_id')->map(fn ($g) => (int) $g->sum('quantity'));
        foreach ($oldItems->whereNotNull('item_id')->groupBy('item_id') as $id => $g) {
            $delta[$id] = ($delta[$id] ?? 0) - (int) $g->sum('quantity');
        }

        foreach ($delta as $id => $d) {
            if ($d === 0) {
                continue;
            }
            $price = (int) ($lines->firstWhere('item_id', $id)['unit_price'] ?? $oldItems->firstWhere('item_id', $id)?->unit_price);
            $this->stock->move((int) $id, $invoice->branch_id, -$d, $d > 0 ? 'jual' : 'batal_jual', [
                'unit_price' => $price, 'invoice_id' => $invoice->id, 'note' => 'Koreksi transaksi #'.$invoice->id.' (Owner)',
            ]);
        }
    }

    /** Simpan pembayaran, lalu hitung ulang nominal kwitansi; kwitansi yang kosong dibatalkan. Kwitansi utama = pelunasan hanya bila lunas. */
    private function savePayments(Invoice $invoice, Collection $oldPayments, array $payments, bool $full): void
    {
        $keep = collect($payments)->pluck('id')->filter()->all();
        Payment::whereIn('id', $oldPayments->pluck('id')->diff($keep))->delete();

        $invoice->load('receipts');
        $main = $invoice->mainReceipt();
        if (! $main && ($payments !== [] || $full)) {
            $main = Receipts::issue($invoice, 0, $full);
        }
        // Kwitansi lama tanpa nominal & tanpa tautan pembayaran: pembayaran baru juga tanpa tautan (kwitansi = total tagihan).
        // Bila sisanya jadi piutang, semua pembayaran ditautkan agar kwitansi menampilkan nominal yang benar-benar dibayar.
        $legacy = $full && $main && $main->amount === null && ! Payment::where('receipt_id', $main->id)->exists();

        foreach ($payments as $p) {
            $attrs = ['method' => $p['method'], 'amount' => $p['amount'], 'paid_at' => $p['paid_at']];
            if ($p['id']) {
                Payment::whereKey($p['id'])->update($attrs);
            } else {
                $invoice->payments()->create($attrs + ['receipt_id' => $legacy ? null : $main?->id, 'received_by' => auth()->id()]);
            }
        }

        if (! $full && $main) {
            Payment::where('invoice_id', $invoice->id)->whereNull('receipt_id')->update(['receipt_id' => $main->id]);
        }

        foreach (Receipt::where('invoice_id', $invoice->id)->whereNull('voided_at')->get() as $receipt) {
            $linked = Payment::where('receipt_id', $receipt->id);
            if (! (clone $linked)->exists()) {
                if ($receipt->id !== $main?->id || ! $full) {
                    $receipt->update(['voided_at' => now(), 'void_reason' => 'Koreksi transaksi (Owner)']);
                } elseif ($receipt->amount !== null) {
                    $receipt->update(['amount' => 0, 'is_final' => true]);
                }

                continue;
            }
            $receipt->update(['amount' => (int) $linked->sum('amount'), 'is_final' => $full && $receipt->id === $main?->id]);
        }

        $invoice->forceFill(['paid' => (int) collect($payments)->sum('amount')])->save();
    }
}
