<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\Receipt;
use App\Services\TransactionDeletionService;
use Illuminate\Console\Command;

/**
 * Versi terminal tombol "Hapus transaksi" di Kasir (logika di TransactionDeletionService).
 *
 *   php artisan egao:hapus-transaksi 123            → lihat saja (tidak mengubah apa pun)
 *   php artisan egao:hapus-transaksi --kwitansi=XX  → cari lewat nomor kwitansi
 *   php artisan egao:hapus-transaksi 123 --hapus    → backup, lalu hapus
 */
class HapusTransaksi extends Command
{
    protected $signature = 'egao:hapus-transaksi {invoice? : ID tagihan} {--kwitansi= : Nomor kwitansi seperti tercetak} {--hapus : Benar-benar menghapus (tanpa ini hanya menampilkan)}';

    protected $description = 'Hapus satu transaksi (tagihan, pembayaran, kwitansi, kunjungan & rekam medis) dan kembalikan stoknya';

    public function handle(TransactionDeletionService $deletion): int
    {
        $invoice = $this->findInvoice();
        if (! $invoice) {
            $this->error('Tagihan tidak ditemukan.');

            return self::FAILURE;
        }

        $this->summary($invoice, $deletion);

        if (! $this->option('hapus')) {
            $this->line('');
            $this->info('Mode lihat saja — belum ada yang dihapus. Tambahkan --hapus untuk menghapus.');

            return self::SUCCESS;
        }

        if (trim((string) $this->ask("Ketik ID tagihan ({$invoice->id}) untuk konfirmasi hapus")) !== (string) $invoice->id) {
            $this->warn('Konfirmasi tidak cocok. Dibatalkan.');

            return self::FAILURE;
        }

        $keepVisit = $invoice->visit_id && ! $deletion->visitDeletable($invoice);

        try {
            $file = $deletion->delete($invoice);
        } catch (\Throwable $e) {
            report($e);
            $this->error('Gagal, tidak ada yang dihapus: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line("Backup: {$file}");
        $this->info("Transaksi tagihan #{$invoice->id} dihapus, stok dikembalikan.");
        $keepVisit && $this->warn("Kunjungan #{$invoice->visit_id} masih punya tagihan lain, jadi tidak dihapus.");

        return self::SUCCESS;
    }

    private function findInvoice(): ?Invoice
    {
        if ($code = $this->option('kwitansi')) {
            return Receipt::where('code', $code)->first()?->invoice;
        }

        return $this->argument('invoice') ? Invoice::find($this->argument('invoice')) : null;
    }

    private function summary(Invoice $invoice, TransactionDeletionService $deletion): void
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
        } elseif ($counts = $deletion->visitCounts($invoice)) {
            $list = collect($counts)->map(fn ($n, $label) => "{$n} {$label}")->implode(', ');
            $this->line("Kunjungan #{$invoice->visit_id} IKUT DIHAPUS: {$list}.");
        } else {
            $this->line("Kunjungan #{$invoice->visit_id} punya tagihan lain → tidak dihapus.");
        }
    }
}
