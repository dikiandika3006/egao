<?php

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Services\LegacyRekamExcelService;
use Illuminate\Console\Command;

/**
 * Membuat SATU file SQL dari Excel rekam medis lama (sheet A–Z) untuk dijalankan di lokal maupun server.
 * Perintah ini hanya membaca database; tidak ada yang ditulis sampai file SQL dijalankan.
 */
class SqlRekamExcel extends Command
{
    protected $signature = 'egao:sql-rekam-excel {file : Path Excel rekam medis lama}
        {--out= : File SQL keluaran (default storage/app/imports/rekam-batu.sql)}
        {--branch=BTU : Kode cabang asal kunjungan lama}
        {--source=excel-batu : Penanda sumber data}';

    protected $description = 'Buat file SQL impor pasien + catatan kunjungan lama dari Excel rekam medis';

    public function handle(LegacyRekamExcelService $service): int
    {
        $file = (string) $this->argument('file');
        if (! is_file($file)) {
            $this->error("File tidak ditemukan: {$file}");

            return self::FAILURE;
        }

        $clinicId = (int) Clinic::query()->min('id');
        $result = $service->build($file, $clinicId, (string) $this->option('branch'), (string) $this->option('source'));

        $out = (string) ($this->option('out') ?: storage_path('app/imports/rekam-batu.sql'));
        if (! is_dir(dirname($out))) {
            mkdir(dirname($out), 0775, true);
        }
        file_put_contents($out, $result['sql']);

        $csv = preg_replace('/\.sql$/i', '', $out).'-laporan.csv';
        $fh = fopen($csv, 'w');
        fwrite($fh, "\xEF\xBB\xBF"); // BOM agar Excel membaca UTF-8
        fputcsv($fh, ['Lokasi', 'No. RM Excel', 'Nama Excel', 'Status', 'Keterangan'], ';');
        foreach ($result['report'] as $row) {
            fputcsv($fh, $row, ';');
        }
        fclose($fh);

        $this->table(['Ringkasan', 'Jumlah'], collect($result['stats'])->map(fn ($v, $k) => [str_replace('_', ' ', $k), $v])->values());
        $this->info("SQL    : {$out}");
        $this->info("Laporan: {$csv}");

        return self::SUCCESS;
    }
}
