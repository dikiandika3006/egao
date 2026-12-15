<?php

namespace App\Livewire\Modules;

use App\Enums\VisitStatus;
use App\Livewire\Concerns\GantiDokter;
use App\Livewire\Concerns\ModulePage;
use App\Livewire\Concerns\PicksBranch;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Receipt;
use App\Models\Visit;
use App\Enums\Role;
use App\Services\ExamService;
use App\Services\InvoiceCorrectionService;
use App\Support\BranchContext;
use App\Support\Format;
use App\Support\PatientDues;
use App\Support\Receipts;
use App\Support\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * 05 Kasir (FR-KSR-01 … 06, FR-CTK-01 … 03): tagihan dari tindakan dokter, diskon, pembayaran, kwitansi.
 */
class Kasir extends Component
{
    use GantiDokter, ModulePage, PicksBranch, WithPagination;

    public const MENU = 'kasir';

    /** Boleh tanpa izin Edit (lihat ModulePage). */
    public const READ_ACTIONS = ['open', 'close', 'tutupGantiDokter'];

    #[Url(as: 'tagihan', except: null)]
    public ?int $selected = null;

    #[Url(as: 'tab', except: 'tagihan')]
    public string $tab = 'tagihan';

    // ── Riwayat: tagihan lunas semua tanggal, untuk melihat & cetak ulang kwitansi lama ──

    #[Url(as: 'cari', except: '')]
    public string $historySearch = '';

    #[Url(as: 'dari', except: '')]
    public ?string $historyFrom = '';

    #[Url(as: 'sampai', except: '')]
    public ?string $historyTo = '';

    public function updatedTab(): void
    {
        $this->resetPage();
        $this->tab === 'riwayat' && $this->fillHistoryRange();
    }

    /** Isi input tanggal riwayat dengan rentang yang berlaku (bawaan 30 hari terakhir). */
    private function fillHistoryRange(): void
    {
        [$from, $to] = $this->historyRange();
        $this->historyFrom = $from->toDateString();
        $this->historyTo = $to->toDateString();
    }

    public function updatedHistorySearch(): void
    {
        $this->resetPage();
    }

    public function updatedHistoryFrom(): void
    {
        $this->resetPage();
    }

    public function updatedHistoryTo(): void
    {
        $this->resetPage();
    }

    /** Rentang riwayat; bawaan 30 hari terakhir, tanggal tidak valid diabaikan, dari > sampai ditukar. */
    private function historyRange(): array
    {
        $parse = fn (?string $d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d)
            ? rescue(fn () => Carbon::createFromFormat('!Y-m-d', $d), null, false)
            : null;
        $from = $parse($this->historyFrom) ?? today()->subDays(30);
        $to = $parse($this->historyTo) ?? today();

        return $from->gt($to) ? [$to, $from] : [$from, $to];
    }

    private function history()
    {
        [$from, $to] = $this->historyRange();
        $term = trim($this->historySearch);

        return $this->query()
            ->where('status', Invoice::STATUS_PAID)
            ->whereDate('paid_at', '>=', $from)
            ->whereDate('paid_at', '<=', $to)
            ->when($term !== '', fn ($q) => $q->where(function ($q) use ($term) {
                $q->where('buyer_name', 'like', "%{$term}%")
                    ->orWhereHas('receipts', fn ($r) => $r->where('code', 'like', "%{$term}%"))
                    ->orWhereHas('patient', fn ($p) => $p->search($term))
                    ->orWhereHas('visit.patient', fn ($p) => $p->search($term));
            }));
    }

    /**
     * Form pembayaran. Baris pertama = method/amount/cash; baris alat bayar tambahan di `splits` (multi alat bayar).
     * `due`/`note` = jatuh tempo & catatan saat tagihan dijadikan piutang.
     */
    public array $pay = ['discount' => 0, 'discount_reason' => '', 'method' => 'tunai', 'amount' => 0, 'cash' => null, 'splits' => [], 'due' => '', 'note' => ''];

    public function mount(): void
    {
        $this->tab === 'riwayat' && $this->fillHistoryRange();

        if ($visitId = request()->integer('kunjungan')) {
            $invoice = $this->query()->where('visit_id', $visitId)->first();
            $invoice && $this->open($invoice->id);
        } elseif ($this->selected) {
            $this->open($this->selected);
        }
    }

    public function open(int $id): void
    {
        $invoice = $this->query()->findOrFail($id);
        $this->selected = $invoice->id;
        $this->koreksi = null;
        $this->resetValidation();
        $this->pay = [
            'discount' => (int) $invoice->discount,
            'discount_reason' => (string) $invoice->discount_reason,
            'method' => array_key_first(Settings::paymentMethods()),
            'amount' => $invoice->outstanding(),
            'cash' => null,
            'splits' => [],
            'due' => $invoice->receivable_due?->toDateString() ?? '',
            'note' => (string) $invoice->receivable_note,
        ];
    }

    /** Tambah baris alat bayar (mis. sebagian tunai + sebagian QRIS). Nominal awal = sisa yang belum terisi. */
    public function addSplit(): void
    {
        $invoice = $this->query()->findOrFail($this->selected);
        $filled = (int) $this->pay['amount'] + collect($this->pay['splits'] ?? [])->sum(fn ($r) => (int) ($r['amount'] ?? 0));
        $used = array_merge([$this->pay['method']], array_column($this->pay['splits'] ?? [], 'method'));
        $next = collect(array_keys(Settings::paymentMethods()))->first(fn ($m) => ! in_array($m, $used, true)) ?? $this->pay['method'];

        $this->pay['splits'][] = ['method' => $next, 'amount' => max(0, $invoice->outstanding() - $filled)];
    }

    public function removeSplit(int $index): void
    {
        unset($this->pay['splits'][$index]);
        $this->pay['splits'] = array_values($this->pay['splits']);
    }

    /**
     * Validasi & gabungkan baris alat bayar → [['method' => .., 'amount' => ..], ...] (nominal 0 dibuang).
     * $allowZero: menjadikan piutang boleh tanpa pembayaran.
     */
    private function paymentRows(Invoice $invoice, bool $allowZero = false): array
    {
        $methods = array_keys(Settings::paymentMethods());
        $this->pay['splits'] = array_values($this->pay['splits'] ?? []);

        $this->validate([
            'pay.method' => ['required', Rule::in($methods)],
            'pay.amount' => [$allowZero ? 'nullable' : 'required', 'integer', 'min:'.($allowZero ? 0 : 1)],
            'pay.splits' => ['array', 'max:5'],
            'pay.splits.*.method' => ['required', Rule::in($methods)],
            'pay.splits.*.amount' => ['required', 'integer', 'min:1'],
            'pay.cash' => ['nullable', 'integer', 'min:0'],
        ], [
            'pay.splits.*.amount.min' => 'Nominal minimal Rp1 (hapus baris bila tidak dipakai).',
            'pay.splits.*.amount.required' => 'Isi nominal atau hapus baris ini.',
        ], [
            'pay.amount' => 'jumlah bayar', 'pay.cash' => 'uang diterima', 'pay.method' => 'metode',
            'pay.splits.*.method' => 'metode', 'pay.splits.*.amount' => 'nominal',
        ]);

        $rows = collect([['method' => $this->pay['method'], 'amount' => (int) $this->pay['amount']]])
            ->concat(collect($this->pay['splits'])->map(fn ($r) => ['method' => $r['method'], 'amount' => (int) $r['amount']]))
            ->filter(fn ($r) => $r['amount'] > 0)
            ->values();

        $total = (int) $rows->sum('amount');
        if ($total > $invoice->outstanding()) {
            throw ValidationException::withMessages(['pay.amount' => 'Total pembayaran '.Format::rupiah($total).' melebihi sisa tagihan ('.Format::rupiah($invoice->outstanding()).').']);
        }

        $cashPart = (int) $rows->where('method', 'tunai')->sum('amount');
        if ($cashPart > 0 && filled($this->pay['cash']) && (int) $this->pay['cash'] < $cashPart) {
            throw ValidationException::withMessages(['pay.cash' => 'Uang diterima kurang dari bagian tunai ('.Format::rupiah($cashPart).').']);
        }

        return $rows->all();
    }

    /**
     * Catat pembayaran (satu baris per alat bayar) + satu kwitansi untuk penerimaan ini, di dalam transaksi.
     * Kwitansi cicilan (is_final = false) bila belum lunas; kwitansi final saat lunas. Mengembalikan kwitansi.
     */
    private function recordPayments(Invoice $invoice, array $rows): Receipt
    {
        $amount = (int) array_sum(array_column($rows, 'amount'));
        if ($amount > $invoice->outstanding()) {
            throw ValidationException::withMessages(['pay.amount' => 'Tagihan sudah berubah, muat ulang.']);
        }

        $paid = $invoice->paid + $amount;
        $done = $paid >= $invoice->total;
        $receipt = Receipts::issue($invoice, $amount, $done);

        foreach ($rows as $row) {
            $invoice->payments()->create([
                'receipt_id' => $receipt->id,
                'received_by' => auth()->id(),
                'method' => $row['method'],
                'amount' => (int) $row['amount'],
                'paid_at' => now(),
            ]);
        }

        // Pembayaran pertama tagihan berbiaya pendaftaran → pasien tercatat sebagai pasien lama.
        if ($invoice->visit && $invoice->items()->where('fee_kind', InvoiceItem::FEE_REGISTRATION)->exists()) {
            Patient::whereKey($invoice->visit->patient_id)->update(['registration_paid' => true]);
        }

        $invoice->update([
            'paid' => $paid,
            'status' => $done ? Invoice::STATUS_PAID : Invoice::STATUS_PARTIAL,
            'paid_at' => $done ? now() : null,
        ]);

        if ($done) {
            $this->completeVisit($invoice);
        }

        return $receipt;
    }

    /** Kunjungan selesai (pasien pulang). Yang sudah selesai (mis. piutang) tidak diubah waktunya. */
    private function completeVisit(Invoice $invoice): void
    {
        $invoice->visit()->where('status', '!=', VisitStatus::Selesai)->update(['status' => VisitStatus::Selesai, 'completed_at' => now()]);
    }

    public function close(): void
    {
        $this->selected = null;
        $this->koreksi = null;
    }

    // ── Koreksi transaksi lunas/piutang (khusus Owner, InvoiceCorrectionService) ──

    /** Form koreksi; null = tidak sedang mengedit. */
    public ?array $koreksi = null;

    private function koreksiInvoice(): Invoice
    {
        $invoice = $this->query()->findOrFail($this->selected);
        abort_unless(app(InvoiceCorrectionService::class)->canCorrect($invoice), 403);

        return $invoice;
    }

    public function bukaKoreksi(): void
    {
        $this->resetValidation();
        $this->koreksi = app(InvoiceCorrectionService::class)->formFor($this->koreksiInvoice());
    }

    public function tutupKoreksi(): void
    {
        $this->koreksi = null;
        $this->resetValidation();
    }

    /** Tambah baris tindakan / obat-barang ke form koreksi (belum disimpan). */
    public function koreksiTambahBaris(): void
    {
        $invoice = $this->koreksiInvoice();
        $add = $this->koreksi['add'] ?? [];
        $qty = max(1, min(999, (int) ($add['quantity'] ?? 1)));
        $service = app(InvoiceCorrectionService::class);

        if (($add['type'] ?? '') === 'tindakan') {
            $procedure = $service->procedureOptions($invoice)->firstWhere('id', (int) ($add['ref'] ?? 0));
            if (! $procedure) {
                throw ValidationException::withMessages(['koreksi.add.ref' => 'Pilih tindakan.']);
            }
            $row = ['procedure_id' => $procedure->id, 'item_id' => null, 'name' => $procedure->name, 'unit_price' => $procedure->rangeFor($invoice->branch_id)[0]];
        } else {
            $item = $service->itemOptions($invoice)->firstWhere('id', (int) ($add['ref'] ?? 0));
            if (! $item) {
                throw ValidationException::withMessages(['koreksi.add.ref' => 'Pilih obat/barang.']);
            }
            $row = ['procedure_id' => null, 'item_id' => $item->id, 'name' => $item->name, 'unit_price' => (int) $item->sell_price];
        }

        $this->koreksi['rows'][] = $row + ['k' => 'n'.uniqid(), 'id' => null, 'quantity' => $qty];
        $this->koreksi['add'] = ['type' => $add['type'] ?? 'tindakan', 'ref' => '', 'quantity' => 1];
    }

    public function koreksiHapusBaris(int $index): void
    {
        unset($this->koreksi['rows'][$index]);
        $this->koreksi['rows'] = array_values($this->koreksi['rows'] ?? []);
    }

    public function koreksiTambahBayar(): void
    {
        $this->koreksi['payments'][] = [
            'k' => 'n'.uniqid(), 'id' => null, 'method' => array_key_first(Settings::paymentMethods()) ?? 'tunai',
            'amount' => max(0, $this->koreksiSelisih()), 'paid_at' => now()->format('Y-m-d\TH:i'),
        ];
    }

    public function koreksiHapusBayar(int $index): void
    {
        unset($this->koreksi['payments'][$index]);
        $this->koreksi['payments'] = array_values($this->koreksi['payments'] ?? []);
    }

    /** Selisih total baru − total pembayaran di form. */
    private function koreksiSelisih(): int
    {
        $subtotal = collect($this->koreksi['rows'] ?? [])->sum(fn ($r) => (int) ($r['quantity'] ?? 0) * (int) ($r['unit_price'] ?? 0));
        $total = max(0, $subtotal - (int) ($this->koreksi['discount'] ?? 0));

        return $total - (int) collect($this->koreksi['payments'] ?? [])->sum(fn ($p) => (int) ($p['amount'] ?? 0));
    }

    /** Selisih dimasukkan ke pembayaran terakhir (atau baris baru bila belum ada). */
    public function koreksiSamakan(): void
    {
        $diff = $this->koreksiSelisih();
        $last = array_key_last($this->koreksi['payments'] ?? []);
        if ($diff === 0) {
            return;
        }
        if ($last === null) {
            $this->koreksiTambahBayar();

            return;
        }
        $this->koreksi['payments'][$last]['amount'] = max(0, (int) $this->koreksi['payments'][$last]['amount'] + $diff);
    }

    public function simpanKoreksi(InvoiceCorrectionService $service): void
    {
        $invoice = $this->koreksiInvoice();
        $result = $service->save($invoice, $this->koreksi ?? []);

        if ($result['sisa'] > 0) {
            $this->tab = 'piutang';
        } elseif ($this->tab === 'piutang') {
            $this->tab = 'tagihan';
        }
        $this->open($invoice->id); // form koreksi ditutup, form bayar memakai sisa terbaru
        $message = 'Transaksi dikoreksi: total '.Format::rupiah($result['total_lama']).' → '.Format::rupiah($result['total_baru']).'. '.($result['sisa'] > 0 ? 'Sisa '.Format::rupiah($result['sisa']).' menjadi piutang (tab Piutang). ' : '').'Kwitansi siap dicetak ulang.';
        if ($result['payroll_posted']) {
            $message .= ' Gaji bulan itu sudah dicatat ke Pengeluaran: catat ulang di menu Gaji.';
        }
        $this->toast($message);
    }

    /**
     * Hapus satu transaksi yang salah (khusus Owner): tagihan, pembayaran, kwitansi, kunjungan & rekam medisnya; stok kembali.
     * Backup otomatis dulu (TransactionDeletionService).
     */
    public function hapusTransaksi(int $id, \App\Services\TransactionDeletionService $deletion): void
    {
        abort_unless(app(BranchContext::class)->is(Role::Owner), 403);
        $invoice = $this->query()->findOrFail($id);

        try {
            $deletion->delete($invoice);
        } catch (\Throwable $e) {
            report($e);
            $this->toast('Gagal menghapus transaksi: '.$e->getMessage());

            return;
        }

        $this->selected = null;
        $this->toast('Transaksi dihapus, stok dikembalikan. Backup sebelum hapus tersimpan.');
    }

    private function deleteConfirmText(Invoice $invoice): string
    {
        $text = "Hapus PERMANEN transaksi {$invoice->payerName()} (".Format::rupiah($invoice->total).')? Tagihan, pembayaran, dan kwitansi dihapus; stok obat/bahan dikembalikan.';
        if ($counts = app(\App\Services\TransactionDeletionService::class)->visitCounts($invoice)) {
            $text .= ' Kunjungan ikut dihapus: '.collect($counts)->filter()->map(fn ($n, $label) => "{$n} {$label}")->implode(', ').'.';
        } elseif ($invoice->visit_id) {
            $text .= ' Kunjungan tidak dihapus karena masih punya tagihan lain.';
        }

        return $text.' Backup dibuat otomatis sebelum dihapus.';
    }

    /**
     * Diskon diberikan dokter di pemeriksaan (ExamService). Di Kasir hanya Owner yang boleh memberi/mengubah diskon;
     * Admin/Asisten hanya mencatat pembayaran & mencetak kwitansi.
     */
    private function canDiscount(): bool
    {
        return app(BranchContext::class)->is(Role::Owner);
    }

    /** Owner tanpa batas. */
    private function maxDiscount(Invoice $invoice): int
    {
        return (int) $invoice->subtotal;
    }

    /** FR-KSR-03: diskon wajib beralasan, hanya sebelum ada pembayaran. Khusus Owner. */
    public function applyDiscount(): void
    {
        abort_unless($this->canDiscount(), 403);
        $invoice = $this->query()->findOrFail($this->selected);
        abort_unless($invoice->paid === 0 && $invoice->status === Invoice::STATUS_UNPAID, 422);

        $this->validate([
            'pay.discount' => ['required', 'integer', 'min:0', 'max:'.$this->maxDiscount($invoice)],
            'pay.discount_reason' => [Rule::requiredIf((int) $this->pay['discount'] > 0), 'nullable', 'string', 'max:255'],
        ], [
            'pay.discount.max' => 'Diskon maksimal '.Format::rupiah($this->maxDiscount($invoice)).'.',
        ], ['pay.discount' => 'diskon', 'pay.discount_reason' => 'alasan diskon']);

        $invoice->update([
            'discount' => (int) $this->pay['discount'],
            'discount_reason' => $this->pay['discount'] > 0 ? $this->pay['discount_reason'] : null,
        ]);
        $invoice->recalculate();
        AuditLog::record('invoice.discount', $invoice, ['discount' => $invoice->discount, 'reason' => $invoice->discount_reason]);

        $this->pay['amount'] = $invoice->outstanding();
        if (! $this->settleZero($invoice)) {
            $this->toast('Diskon diterapkan.');
        }
    }

    public function submitPayment(BranchContext $context): void
    {
        $invoice = $this->query()->with('visit')->findOrFail($this->selected);
        abort_unless(in_array($invoice->status, [Invoice::STATUS_UNPAID, Invoice::STATUS_PARTIAL], true), 422);

        $rows = $this->paymentRows($invoice);

        $receipt = DB::transaction(function () use ($invoice, $rows) {
            $locked = Invoice::with('visit')->lockForUpdate()->findOrFail($invoice->id);
            abort_unless(in_array($locked->status, [Invoice::STATUS_UNPAID, Invoice::STATUS_PARTIAL], true), 422);

            return $this->recordPayments($locked, $rows);
        });

        AuditLog::record('invoice.payment', $invoice, ['amount' => $receipt->amount, 'rows' => $rows, 'receipt' => $receipt->code]);

        $this->toast($receipt->is_final
            ? "Lunas. Kwitansi {$receipt->code} siap dicetak."
            : 'Pembayaran sebagian dicatat. Kwitansi cicilan '.$receipt->code.' · sisa '.Format::rupiah($invoice->fresh()->outstanding()).'.');

        $this->open($invoice->id);
    }

    /**
     * Pasien pulang belum lunas: catat pembayaran sekarang (boleh Rp0, boleh beberapa alat bayar), lalu sisanya jadi piutang.
     * Kunjungan selesai; tagihan pindah ke tab Piutang dan bisa dicicil kapan saja. Fee dokter tidak menunggu pelunasan.
     */
    public function jadikanPiutang(): void
    {
        $invoice = $this->query()->with('visit')->findOrFail($this->selected);
        abort_unless(in_array($invoice->status, [Invoice::STATUS_UNPAID, Invoice::STATUS_PARTIAL], true) && $invoice->outstanding() > 0, 422);

        $this->validate([
            'pay.due' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'pay.note' => ['nullable', 'string', 'max:255'],
        ], ['pay.due.after_or_equal' => 'Jatuh tempo tidak boleh sebelum hari ini.'], ['pay.due' => 'jatuh tempo', 'pay.note' => 'catatan']);

        $rows = $this->paymentRows($invoice, allowZero: true);
        if (array_sum(array_column($rows, 'amount')) >= $invoice->outstanding()) {
            throw ValidationException::withMessages(['pay.amount' => 'Jumlah bayar melunasi tagihan. Kurangi jumlah bayar (boleh Rp0) agar sisanya jadi piutang, atau tekan "Terima pembayaran".']);
        }

        $receipt = DB::transaction(function () use ($invoice, $rows) {
            $locked = Invoice::with('visit')->lockForUpdate()->findOrFail($invoice->id);
            abort_unless(in_array($locked->status, [Invoice::STATUS_UNPAID, Invoice::STATUS_PARTIAL], true), 422);

            $receipt = $rows ? $this->recordPayments($locked, $rows) : null;

            $locked->update([
                'receivable_at' => $locked->receivable_at ?? now(),
                'receivable_due' => filled($this->pay['due']) ? $this->pay['due'] : null,
                'receivable_note' => filled($this->pay['note']) ? trim($this->pay['note']) : null,
            ]);
            $this->completeVisit($locked);

            return $receipt;
        });

        $invoice->refresh();
        AuditLog::record('invoice.receivable', $invoice, [
            'paid_now' => (int) $receipt?->amount, 'rows' => $rows, 'outstanding' => $invoice->outstanding(),
            'due' => $invoice->receivable_due?->toDateString(), 'note' => $invoice->receivable_note,
        ]);

        $this->tab = 'piutang';
        $this->toast('Disimpan sebagai piutang · sisa '.Format::rupiah($invoice->outstanding()).($receipt ? ". Kwitansi {$receipt->code} siap dicetak." : '.'));
        $this->open($invoice->id);
    }

    /** Ubah jatuh tempo/catatan piutang yang sudah ada (tanpa mencatat pembayaran). */
    public function ubahPiutang(): void
    {
        $invoice = $this->query()->findOrFail($this->selected);
        abort_unless($invoice->isReceivable(), 422);

        $this->validate([
            'pay.due' => ['nullable', 'date_format:Y-m-d'],
            'pay.note' => ['nullable', 'string', 'max:255'],
        ], attributes: ['pay.due' => 'jatuh tempo', 'pay.note' => 'catatan']);

        $invoice->update([
            'receivable_at' => $invoice->receivable_at ?? $invoice->created_at,
            'receivable_due' => filled($this->pay['due']) ? $this->pay['due'] : null,
            'receivable_note' => filled($this->pay['note']) ? trim($this->pay['note']) : null,
        ]);
        AuditLog::record('invoice.receivable.updated', $invoice, ['due' => $invoice->receivable_due?->toDateString(), 'note' => $invoice->receivable_note]);
        $this->toast('Data piutang disimpan.');
    }

    // ── Penjualan langsung tanpa kunjungan (pasien rujukan / pembeli umum) ──

    public bool $showDirectSale = false;

    public array $direct = ['patient_id' => null, 'buyer_name' => ''];

    public string $directSearch = '';

    public function openDirectSale(): void
    {
        $this->direct = ['patient_id' => null, 'buyer_name' => ''];
        $this->directSearch = '';
        $this->resetErrorBag();
        $this->showDirectSale = true;
    }

    /** Membuat tagihan kosong tanpa kunjungan; barang ditambahkan lewat "Tambah obat / barang". */
    public function createDirectSale(BranchContext $context): void
    {
        $branchId = $this->targetBranch($context);

        $this->validate([
            'direct.patient_id' => ['nullable', Rule::exists('patients', 'id')->where('clinic_id', $this->clinicId())],
            'direct.buyer_name' => [Rule::requiredIf(blank($this->direct['patient_id'])), 'nullable', 'string', 'max:255'],
        ], ['direct.buyer_name.required' => 'Pilih pasien terdaftar atau ketik nama pembeli.'], ['direct.buyer_name' => 'nama pembeli']);

        $invoice = Invoice::create([
            'visit_id' => null,
            'patient_id' => $this->direct['patient_id'] ?: null,
            'buyer_name' => $this->direct['patient_id'] ? null : trim($this->direct['buyer_name']),
            'branch_id' => $branchId,
            'subtotal' => 0, 'total' => 0, 'paid' => 0,
            'status' => Invoice::STATUS_UNPAID,
        ]);

        AuditLog::record('invoice.direct_sale.created', $invoice, ['buyer' => $invoice->payerName()]);
        $this->showDirectSale = false;
        $this->tab = 'tagihan';
        $this->open($invoice->id);
        $this->toast('Tagihan penjualan langsung dibuat. Tambahkan barangnya.');
    }

    /** Tagihan penjualan langsung yang kosong boleh dihapus (bukan tagihan pemeriksaan). */
    public function discardDirectSale(): void
    {
        $invoice = $this->query()->findOrFail($this->selected);
        abort_unless($invoice->isDirectSale() && $invoice->paid === 0 && ! $invoice->items()->exists(), 422);

        AuditLog::record('invoice.direct_sale.discarded', $invoice);
        $invoice->delete();
        $this->selected = null;
    }

    // ── Penjualan obat/barang di kasir (permintaan klien poin 5 & 8) ──

    public array $goods = ['item_id' => '', 'quantity' => 1];

    /** Tambah obat/barang ke tagihan yang belum dibayar. Stok dicek sekarang, dipotong saat lunas. */
    public function addGoods(\App\Services\StockService $stock): void
    {
        $invoice = $this->query()->findOrFail($this->selected);
        abort_unless($invoice->paid === 0 && $invoice->status === Invoice::STATUS_UNPAID, 422);

        $this->validate([
            'goods.item_id' => ['required', 'integer'],
            'goods.quantity' => ['required', 'integer', 'min:1', 'max:999'],
        ], attributes: ['goods.item_id' => 'barang', 'goods.quantity' => 'jumlah']);

        $item = \App\Models\Item::where('clinic_id', $this->clinicId())->where('is_active', true)
            ->whereNotNull('sell_price')->findOrFail((int) $this->goods['item_id']);
        $qty = (int) $this->goods['quantity'];
        $already = (int) $invoice->items()->where('item_id', $item->id)->sum('quantity');

        if ($stock->available($item->id, $invoice->branch_id) < $already + $qty) {
            throw ValidationException::withMessages(['goods.quantity' => "Stok {$item->name} tidak cukup (tersisa {$stock->available($item->id, $invoice->branch_id)} {$item->unit})."]);
        }

        $invoice->items()->create([
            'item_id' => $item->id, 'name' => $item->name, 'quantity' => $qty,
            'unit_price' => (int) $item->sell_price, 'amount' => (int) $item->sell_price * $qty,
        ]);
        $invoice->recalculate();
        AuditLog::record('invoice.goods.added', $invoice, ['item' => $item->name, 'qty' => $qty]);

        $this->goods = ['item_id' => '', 'quantity' => 1];
        $this->pay['amount'] = $invoice->fresh()->outstanding();
        $this->toast("{$item->name} ditambahkan ke tagihan.");
    }

    public function removeGoods(int $lineId): void
    {
        $invoice = $this->query()->findOrFail($this->selected);
        abort_unless($invoice->paid === 0 && $invoice->status === Invoice::STATUS_UNPAID, 422);

        $line = $invoice->items()->whereNotNull('item_id')->findOrFail($lineId);
        AuditLog::record('invoice.goods.removed', $invoice, ['item' => $line->name, 'qty' => $line->quantity]);
        $line->delete();
        $invoice->recalculate();
        $this->pay['amount'] = $invoice->fresh()->outstanding();
        $this->settleZero($invoice);
    }

    /**
     * Hapus baris biaya admin. Hanya sebelum ada pembayaran; tidak ditagih ulang di tagihan ini.
     * Menghapus biaya pendaftaran = pasien ternyata pasien lama → tidak ditagih pendaftaran lagi.
     */
    public function removeAdminFee(int $lineId): void
    {
        $invoice = $this->query()->with('visit.patient')->findOrFail($this->selected);
        abort_unless($invoice->paid === 0 && $invoice->status === Invoice::STATUS_UNPAID, 422);

        $line = $invoice->items()->where('is_admin_fee', true)->findOrFail($lineId);
        AuditLog::record('invoice.admin_fee.removed', $invoice, ['item' => $line->name, 'jenis' => $line->fee_kind, 'amount' => $line->amount]);
        if ($line->fee_kind === InvoiceItem::FEE_REGISTRATION && $invoice->visit?->patient) {
            $invoice->visit->patient->update(['registration_paid' => true]);
        }
        $line->delete();
        $invoice->recalculate();
        $this->pay['amount'] = $invoice->fresh()->outstanding();
        if (! $this->settleZero($invoice)) {
            $this->toast('Biaya admin dihapus dari tagihan ini.');
        }
    }

    /** Tagihan kunjungan yang menjadi Rp0 (garansi/diskon penuh) langsung lunas dengan kwitansi Rp0. */
    private function settleZero(Invoice $invoice): bool
    {
        $receipt = DB::transaction(fn () => $invoice->fresh()->settleIfZero());
        if ($receipt) {
            $this->toast("Tagihan Rp0 langsung lunas. Kwitansi {$receipt->code} siap dicetak.");
        }

        return (bool) $receipt;
    }

    /** Asisten pendamping kunjungan (dasar fee asisten di Gaji). Boleh diubah sebelum/sesudah lunas. */
    private function query()
    {
        $context = app(BranchContext::class);

        return Invoice::query()
            ->where('status', '!=', Invoice::STATUS_DRAFT)
            ->when($context->id(), fn ($q) => $q->where('branch_id', $context->id()), fn ($q) => $q->whereIn('branch_id', $context->options()->pluck('id')));
    }

    /**
     * Sisa tagihan lama pasien yang hari ini sudah selesai ditangani dokter. Tagihan lanjutan Rp0 langsung lunas sehingga
     * pasiennya tidak ada di daftar tunggu; tanpa daftar ini ia bisa pulang tanpa ditagih. Hilang setelah membayar hari ini.
     *
     * @return Collection<int, Invoice>
     */
    private function duesToday(BranchContext $context): Collection
    {
        $visits = Visit::query()->forBranch($context->id())->whereIn('branch_id', $context->options()->pluck('id'))
            ->whereDate('visit_date', today())
            ->whereIn('status', [VisitStatus::MenungguPembayaran, VisitStatus::Selesai])
            ->get(['id', 'patient_id']);

        return PatientDues::forPatients($this->clinicId(), $visits->pluck('patient_id'))->flatten(1)
            ->reject(fn (Invoice $i) => $visits->contains('id', $i->visit_id) || $i->payments->contains(fn ($p) => $p->paid_at?->isToday()))
            ->values();
    }

    /** Tagihan berada di cabang yang sedang dibuka, jadi bisa dibayar di sini. */
    private function payableHere(Invoice $invoice, BranchContext $context): bool
    {
        return $context->id() ? (int) $invoice->branch_id === $context->id() : $context->options()->contains('id', $invoice->branch_id);
    }

    public function render(BranchContext $context)
    {
        $open = $this->query()
            ->whereIn('status', [Invoice::STATUS_UNPAID, Invoice::STATUS_PARTIAL])
            ->with(['visit.patient', 'visit.doctor', 'patient', 'branch'])
            ->orderBy('updated_at')
            ->get();

        // Piutang: dijadikan piutang di kasir, atau sisa tagihan dari hari sebelumnya. Fee dokter tidak menunggu pelunasan.
        // Urut: lewat jatuh tempo dulu, lalu jatuh tempo terdekat, lalu yang tanpa jatuh tempo (terlama dulu).
        [$receivables, $pending] = $open->partition(fn (Invoice $i) => $i->isReceivable());
        $receivables = $receivables->sortBy(fn (Invoice $i) => [$i->receivable_due ? 0 : 1, $i->receivable_due?->timestamp ?? 0, $i->created_at->timestamp])->values();
        $pending = $pending->values();

        $paidToday = $this->query()
            ->where('status', Invoice::STATUS_PAID)
            ->whereDate('paid_at', today())
            ->with(['visit.patient', 'patient', 'branch', 'receipts', 'payments'])
            ->latest('paid_at')
            ->get();

        $invoice = $this->selected
            ? $this->query()->with(['visit.patient', 'visit.doctor', 'visit.assistant', 'visit.assistant2', 'patient', 'branch', 'items', 'payments.receiver', 'receipts.branch'])->find($this->selected)
            : null;
        // Kwitansi bisa lebih dari satu (cicilan): pasang relasi balik agar tidak lazy load.
        $invoice?->receipts->each->setRelation('invoice', $invoice);

        [$historyFrom, $historyTo] = $this->historyRange();
        $history = $this->tab === 'riwayat'
            ? $this->history()->with(['visit.patient', 'patient', 'branch', 'receipts'])->latest('paid_at')->paginate(25)
            : null;

        $duesToday = $this->duesToday($context);
        // Sisa tagihan lain milik pasien yang tagihannya sedang dibuka.
        $otherDues = $invoice?->payerPatient()
            ? PatientDues::forPatient($this->clinicId(), $invoice->payerPatient()->id)->where('id', '!=', $invoice->id)->values()
            : collect();

        return $this->page('kasir', 'livewire.modules.kasir', [
            'duesToday' => $duesToday,
            'otherDues' => $otherDues,
            'payableIds' => $duesToday->concat($otherDues)->filter(fn (Invoice $i) => $this->payableHere($i, $context))->pluck('id')->all(),
            'context' => $context,
            'history' => $history,
            'historyTotal' => $history ? (int) $this->history()->sum('total') : 0,
            'rangeFrom' => $historyFrom,
            'rangeTo' => $historyTo,
            'pending' => $pending,
            // Tombol Edit: tagihan kunjungan yang belum dibayar sama sekali dan boleh diubah pengguna ini (aturan Mode edit pemeriksaan).
            'editableIds' => $open->filter(fn (Invoice $i) => $i->visit && app(ExamService::class)->canEditSentBilling($i->visit))->pluck('id')->all(),
            'paidToday' => $paidToday,
            'receivables' => $receivables,
            'invoice' => $invoice,
            'methods' => Settings::paymentMethods(),
            'allMethods' => Payment::METHODS,
            'maxDiscount' => $invoice ? $this->maxDiscount($invoice) : 0,
            'canDiscount' => $this->canDiscount(),
            // Hapus transaksi khusus Owner; teks konfirmasi menyebut data kunjungan yang ikut terhapus.
            'deleteConfirm' => $invoice && $context->is(Role::Owner) ? $this->deleteConfirmText($invoice) : null,
            // Ganti dokter kunjungan: tagihan ada = sudah diperiksa → khusus Owner (VisitDoctorService).
            'canChangeDoctor' => $invoice?->visit && app(\App\Services\VisitDoctorService::class)->canChange($invoice->visit),
            'gantiDokterData' => $this->gantiDokterData(),
            'directPatient' => $this->showDirectSale && ($this->direct['patient_id'] ?? null) ? \App\Models\Patient::where('clinic_id', $this->clinicId())->find($this->direct['patient_id']) : null,
            'directResults' => $this->showDirectSale && mb_strlen(trim($this->directSearch)) >= 2 ? \App\Models\Patient::where('clinic_id', $this->clinicId())->search($this->directSearch)->limit(6)->get() : collect(),
            'goodsOptions' => $invoice && $invoice->paid === 0 && $invoice->status === Invoice::STATUS_UNPAID
                ? \App\Models\Item::where('clinic_id', $this->clinicId())->where('is_active', true)->whereNotNull('sell_price')
                    ->with(['stocks' => fn ($q) => $q->where('branch_id', $invoice->branch_id)])->orderBy('category')->orderBy('name')->get()
                : collect(),
            'totalToday' => $paidToday->sum('total'),
            'canCorrect' => app(InvoiceCorrectionService::class)->canCorrect($invoice),
            'koreksiProcedures' => $this->koreksi && $invoice ? app(InvoiceCorrectionService::class)->procedureOptions($invoice) : collect(),
            'koreksiAssistants' => $this->koreksi && $invoice ? app(InvoiceCorrectionService::class)->assistantOptions($invoice) : collect(),
            'koreksiItems' =>$this->koreksi && $invoice ? app(InvoiceCorrectionService::class)->itemOptions($invoice) : collect(),
        ]);
    }
}
