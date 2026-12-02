<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;

/**
 * Hapus SATU transaksi yang salah/uji (khusus Owner): tagihan + pembayaran + kwitansi, stok dikembalikan, dan kunjungan
 * beserta rekam medisnya ikut dihapus. Pengecualian sadar atas aturan "rekam medis tidak dihapus", hanya untuk koreksi
 * data yang memang keliru; selalu didahului backup otomatis dan tercatat di jejak audit.
 * Dipakai tombol "Hapus transaksi" di Kasir dan perintah egao:hapus-transaksi.
 */
class TransactionDeletionService
{
    /** Tabel ber-visit_id yang ikut dihapus bersama kunjungan (selain medical_records). */
    public const VISIT_TABLES = ['diagnoses' => 'diagnosis', 'prescriptions' => 'resep', 'tooth_findings' => 'odontogram', 'satusehat_submissions' => 'kirim SatuSehat'];

    public function __construct(private DatabaseBackupService $backups) {}

    /** Kunjungan ikut dihapus hanya bila tidak punya tagihan lain. */
    public function visitDeletable(Invoice $invoice): bool
    {
        return $invoice->visit_id && ! Invoice::where('visit_id', $invoice->visit_id)->whereKeyNot($invoice->id)->exists();
    }

    /** Jumlah data kunjungan yang ikut terhapus, mis. ['rekam medis' => 1, 'diagnosis' => 2, …]. */
    public function visitCounts(Invoice $invoice): array
    {
        if (! $this->visitDeletable($invoice)) {
            return [];
        }

        $counts = ['rekam medis' => DB::table('medical_records')->where('visit_id', $invoice->visit_id)->count()];
        foreach (self::VISIT_TABLES as $table => $label) {
            $counts[$label] = DB::table($table)->where('visit_id', $invoice->visit_id)->count();
        }

        return $counts;
    }

    /** Backup dulu, lalu hapus. Mengembalikan nama file backup. Gagal backup = tidak ada yang dihapus. */
    public function delete(Invoice $invoice): string
    {
        $file = $this->backups->exclusive(fn () => $this->backups->backup('_sebelum-hapus-transaksi-'.$invoice->id));

        $visitId = $invoice->visit_id;
        $withVisit = $this->visitDeletable($invoice);
        $log = [
            'tagihan_id' => $invoice->id,
            'cabang_id' => $invoice->branch_id,
            'pembayar' => $invoice->payerName(),
            'kunjungan_id' => $visitId,
            'kunjungan_dihapus' => $withVisit,
            'total' => $invoice->total,
            'dibayar' => $invoice->paid,
            'status' => $invoice->status,
            'kwitansi' => $invoice->receipts()->pluck('code')->all(),
            'baris' => $invoice->items()->get(['name', 'quantity', 'amount'])->toArray(),
            'backup' => $file,
        ];

        DB::transaction(function () use ($invoice, $visitId, $withVisit) {
            $invoice = Invoice::lockForUpdate()->findOrFail($invoice->id);

            // Kembalikan stok lewat alur batal yang sudah ada (event Invoice: reverseSale + syncMaterials).
            if ($invoice->status !== Invoice::STATUS_VOID) {
                $invoice->update(['status' => Invoice::STATUS_VOID]);
            }

            // Buku stok: hapus pasangan potong/kembali yang saling meniadakan; sisanya dibiarkan agar kartu stok tetap cocok.
            $zero = DB::table('stock_movements')->where('invoice_id', $invoice->id)
                ->groupBy('item_id', 'branch_id')->havingRaw('SUM(quantity) = 0')->get(['item_id', 'branch_id']);
            foreach ($zero as $row) {
                DB::table('stock_movements')->where('invoice_id', $invoice->id)
                    ->where(['item_id' => $row->item_id, 'branch_id' => $row->branch_id])->delete();
            }

            $invoice->receipts()->delete();
            $invoice->payments()->delete();
            $invoice->items()->delete();
            $invoice->delete();

            if ($withVisit) {
                $recordIds = DB::table('medical_records')->where('visit_id', $visitId)->pluck('id');
                DB::table('medical_record_versions')->whereIn('medical_record_id', $recordIds)->delete();
                DB::table('medical_records')->where('visit_id', $visitId)->delete();
                foreach (array_keys(self::VISIT_TABLES) as $table) {
                    DB::table($table)->where('visit_id', $visitId)->delete();
                }
                DB::table('visits')->where('id', $visitId)->delete();
            }
        });

        AuditLog::record('transaksi.hapus', null, $log);

        return $file;
    }
}
