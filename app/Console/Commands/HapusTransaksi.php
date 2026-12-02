<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Services\DatabaseBackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Hapus SATU transaksi yang salah/uji (atas perintah Owner): tagihan + pembayaran + kwitansi, stok dikembalikan,
 * dan kunjungan beserta rekam medisnya ikut dihapus. Ini pengecualian sadar atas aturan "rekam medis tidak dihapus",
 * hanya untuk koreksi data yang memang keliru, dan selalu didahului backup otomatis.
 *
 *   php artisan egao:hapus-transaksi 123            → lihat saja (tidak mengubah apa pun)
 *   php artisan egao:hapus-transaksi --kwitansi=XX  → cari lewat nomor kwitansi
 *   php artisan egao:hapus-transaksi 123 --hapus    → backup, lalu hapus
 */
class HapusTransaksi extends Command
{
    protected $signature = 'egao:hapus-transaksi {invoice? : ID tagihan} {--kwitansi= : Nomor kwitansi seperti tercetak} {--hapus : Benar-benar menghapus (tanpa ini hanya menampilkan)}';

    protected $description = 'Hapus satu transaksi (tagihan, pembayaran, kwitansi, kunjungan & rekam medis) dan kembalikan stoknya';

    private const VISIT_TABLES = ['diagnoses', 'prescriptions', 'tooth_findings', 'satusehat_submissions'];

    public function handle(DatabaseBackupService $backups): int
    {
        $invoice = $this->findInvoice();
        if (! $invoice) {
            $this->error('Tagihan tidak ditemukan.');

            return self::FAILURE;
        }

        $visit = $invoice->visit;
        $visitDeletable = $visit && ! Invoice::where('visit_id', $visit->id)->whereKeyNot($invoice->id)->exists();
        $this->summary($invoice, $visitDeletable);

        if (! $this->option('hapus')) {
            $this->line('');
            $this->info('Mode lihat saja — belum ada yang dihapus. Tambahkan --hapus untuk menghapus.');

            return self::SUCCESS;
        }

        if (trim((string) $this->ask("Ketik ID tagihan ({$invoice->id}) untuk konfirmasi hapus")) !== (string) $invoice->id) {
            $this->warn('Konfirmasi tidak cocok. Dibatalkan.');

            return self::FAILURE;
        }

        try {
            $file = $backups->exclusive(fn () => $backups->backup('_sebelum-hapus-transaksi-'.$invoice->id));
            $this->line("Backup: {$file}");
        } catch (\Throwable $e) {
            $this->error('Backup gagal, penghapusan dibatalkan: '.$e->getMessage());

            return self::FAILURE;
        }

        $log = $this->snapshot($invoice);

        DB::transaction(function () use ($invoice, $visit, $visitDeletable) {
            $invoice = Invoice::lockForUpdate()->findOrFail($invoice->id);

            // Kembalikan stok lewat alur batal yang sudah ada (event Invoice: reverseSale + syncMaterials).
            if ($invoice->status !== Invoice::STATUS_VOID) {
                $invoice->update(['status' => Invoice::STATUS_VOID]);
            }

            // Buku stok: hapus pasangan potong/kembali yang saling meniadakan; sisanya dibiarkan agar kartu stok tetap cocok.
            $zeroItems = DB::table('stock_movements')->where('invoice_id', $invoice->id)
                ->groupBy('item_id', 'branch_id')->havingRaw('SUM(quantity) = 0')->get(['item_id', 'branch_id']);
            foreach ($zeroItems as $row) {
                DB::table('stock_movements')->where('invoice_id', $invoice->id)
                    ->where(['item_id' => $row->item_id, 'branch_id' => $row->branch_id])->delete();
            }

            $invoice->receipts()->delete();
            $invoice->payments()->delete();
            $invoice->items()->delete();
            $invoice->delete();

            if ($visit && $visitDeletable) {
                $recordIds = DB::table('medical_records')->where('visit_id', $visit->id)->pluck('id');
                DB::table('medical_record_versions')->whereIn('medical_record_id', $recordIds)->delete();
                DB::table('medical_records')->where('visit_id', $visit->id)->delete();
                foreach (self::VISIT_TABLES as $table) {
                    DB::table($table)->where('visit_id', $visit->id)->delete();
                }
                $visit->delete();
            }
        });

        AuditLog::record('transaksi.hapus', null, $log + ['kunjungan_dihapus' => $visit && $visitDeletable]);

        $this->info("Transaksi tagihan #{$invoice->id} dihapus, stok dikembalikan.");
        if ($visit && ! $visitDeletable) {
            $this->warn("Kunjungan #{$visit->id} masih punya tagihan lain, jadi tidak dihapus.");
        }

        return self::SUCCESS;
    }

    private function findInvoice(): ?Invoice
    {
        if ($number = $this->option('kwitansi')) {
            return Receipt::where('code', $number)->first()?->invoice;
        }

        return $this->argument('invoice') ? Invoice::find($this->argument('invoice')) : null;
    }

    private function snapshot(Invoice $invoice): array
    {
        return [
            'tagihan_id' => $invoice->id,
            'cabang_id' => $invoice->branch_id,
            'pembayar' => $invoice->payerName(),
            'kunjungan_id' => $invoice->visit_id,
            'total' => $invoice->total,
            'dibayar' => $invoice->paid,
            'status' => $invoice->status,
            'kwitansi' => $invoice->receipts()->pluck('code')->all(),
            'baris' => $invoice->items()->get(['name', 'quantity', 'amount'])->toArray(),
        ];
    }

    private function summary(Invoice $invoice, bool $visitDeletable): void
    {
        $invoice->loadMissing('branch', 'items');
        $this->table(['Data', 'Nilai'], [
            ['Tagihan', "#{$invoice->id} ({$invoice->statusLabel()})"],
            ['Cabang', $invoice->branch?->name],
            ['Pasien/pembeli', $invoice->payerName()],
            ['Tanggal', $invoice->created_at?->format('d/m/Y H:i')],
            ['Total / dibayar', 'Rp '.number_format($invoice->total, 0, ',', '.').' / Rp '.number_format($invoice->paid, 0, ',', '.')],
            ['Pembayaran', $invoice->payments()->count().' baris'],
            ['Kwitansi', $invoice->receipts()->pluck('code')->implode(', ') ?: '-'],
        ]);

        $this->line('Isi tagihan:');
        foreach ($invoice->items as $line) {
            $this->line("  - {$line->name} × {$line->quantity} = Rp ".number_format($line->amount, 0, ',', '.'));
        }

        if (! $invoice->visit_id) {
            $this->line('Penjualan langsung (tanpa kunjungan).');
        } elseif ($visitDeletable) {
            $counts = collect(['medical_records' => 'rekam medis'] + array_combine(self::VISIT_TABLES, ['diagnosis', 'resep', 'odontogram', 'kirim SatuSehat']))
                ->map(fn ($label, $table) => DB::table($table)->where('visit_id', $invoice->visit_id)->count()." {$label}")->implode(', ');
            $this->line("Kunjungan #{$invoice->visit_id} IKUT DIHAPUS: {$counts}.");
        } else {
            $this->line("Kunjungan #{$invoice->visit_id} punya tagihan lain → tidak dihapus.");
        }
    }
}
