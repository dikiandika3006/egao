<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Daftar Harga Perawatan Egao (Excel Owner, 1 Des 2026) — tarif sama untuk semua cabang.
 * - Tindakan lama yang sama: nama/kategori/tarif diperbarui (kode & riwayat tetap).
 * - Tindakan yang belum ada: ditambah. Tindakan yang tidak ada di daftar: dinonaktifkan (tidak dihapus).
 * - Kelompok "Lain-lain" (obat & barang jual) masuk ke stok barang dengan harga jual, stok awal 0.
 * Tarif range [min, maks] = harga diisi manual saat tindakan. Hanya klinik yang sudah punya master tindakan.
 */
return new class extends Migration
{
    /** kode => [nama, kategori, min, maks|null] — tindakan lama yang diperbarui, atau dibuat bila belum ada. */
    private const PROCEDURES = [
        // Pemeriksaan
        'KONS' => ['Konsultasi', 'Pemeriksaan', 35_000, null],
        'IDA' => ['Insisi/drainase abses', 'Pemeriksaan', 100_000, 150_000],
        // Pedodonsia
        'CA' => ['Exo Cabut Gigi Anak (per gigi)', 'Pedodonsia', 150_000, 500_000],
        'TAKG' => ['Tambal komposit anak (per gigi)', 'Pedodonsia', 150_000, 500_000],
        'TGICA' => ['Tambal GIC anak (per gigi)', 'Pedodonsia', 150_000, 500_000],
        'TF' => ['Topikal Fluoride RA-RB', 'Pedodonsia', 200_000, null],
        'PDVA' => ['Devitalisasi per gigi anak', 'Pedodonsia', 150_000, null],
        'PPSA' => ['Preparasi saluran akar gigi anak', 'Pedodonsia', 350_000, 450_000],
        'PSTA' => ['Sterilisasi per gigi anak', 'Pedodonsia', 150_000, null],
        'PPGA' => ['Pengisian saluran akar gigi anak', 'Pedodonsia', 200_000, 500_000],
        // Periodonsia
        'SCAL' => ['Scaling dan Root Planing RA-RB', 'Periodonsia', 200_000, 350_000],
        'KURE' => ['Kuretase (per gigi)', 'Periodonsia', 100_000, null],
        'SPIL' => ['Splinting (per gigi)', 'Periodonsia', 100_000, null],
        'KPK' => ['Kontrol post kuretase/splinting', 'Periodonsia', 50_000, null],
        'GING' => ['Gingivektomi (per gigi)', 'Periodonsia', 100_000, null],
        // Konservasi
        'TGD' => ['Tambal gigi GIC dewasa per gigi', 'Konservasi', 250_000, 500_000],
        'TKD' => ['Tambal gigi Komposit dewasa per gigi', 'Konservasi', 250_000, 500_000],
        'MEDT' => ['Medikasi sebelum tambal (per gigi)', 'Konservasi', 150_000, null],
        'AOD' => ['Access opening per gigi', 'Konservasi', 150_000, null],
        'DVD' => ['Devitalisasi per gigi dewasa', 'Konservasi', 150_000, null],
        'SD' => ['Sterilisasi per gigi dewasa', 'Konservasi', 150_000, null],
        'PSAT' => ['Preparasi saluran akar tunggal dewasa', 'Konservasi', 250_000, null],
        'PSAG' => ['Preparasi saluran akar ganda 2-3 dewasa', 'Konservasi', 350_000, null],
        'PSA45' => ['Preparasi saluran akar ganda 4-6 dewasa', 'Konservasi', 400_000, 600_000],
        'MTAT' => ['Pengisian MTA Tunggal', 'Konservasi', 150_000, null],
        'MTAG' => ['Pengisian MTA Ganda', 'Konservasi', 200_000, 300_000],
        'PSAT2' => ['Pengisian saluran akar tunggal dewasa', 'Konservasi', 250_000, null],
        'PSAG2' => ['Pengisian saluran akar ganda dewasa', 'Konservasi', 350_000, 500_000],
        'PPT' => ['Pemasangan pasak tunggal', 'Konservasi', 250_000, null],
        'PPG' => ['Pemasangan pasak ganda', 'Konservasi', 350_000, null],
        'CRS' => ['Crown sementara per gigi', 'Konservasi', 250_000, null],
        'CPC' => ['Cetak pembuatan crown', 'Konservasi', 250_000, null],
        'BLEA' => ['Bleaching RA-RB + Scaling', 'Konservasi', 600_000, 1_000_000],
        // Prosthodonsia
        'GPA12U' => ['Gigi palsu akrilik 1-2 unilateral / bilateral', 'Prosthodonsia', 800_000, null],
        'GPV12GU' => ['Gigi palsu vaplast 1-2 unilateral / bilateral', 'Prosthodonsia', 1_100_000, null],
        'GPL12' => ['Gigi palsu Lucitone 1-2 unilateral / bilateral', 'Prosthodonsia', 1_200_000, null],
        'TPG' => ['Gigi palsu tambahan per gigi', 'Prosthodonsia', 100_000, null],
        'AFDPR' => ['Akrilik full denture (per rahang)', 'Prosthodonsia', 2_500_000, null],
        'ARP' => ['Akrilik reparasi patah (per rahang)', 'Prosthodonsia', 500_000, null],
        'CPPG' => ['Crown/inlay/onlay PFM per gigi termasuk cetak', 'Prosthodonsia', 1_500_000, null],
        'CZPG' => ['Crown Porcelain Fused to Zirconia', 'Prosthodonsia', 3_000_000, null],
        'PPPG' => ['Pink Porcelain per gigi', 'Prosthodonsia', 150_000, null],
        'PPZ' => ['Pink Porcelain Zirconia per gigi', 'Prosthodonsia', 500_000, null],
        'TMFPR' => ['Tambahan metal frame per rahang', 'Prosthodonsia', 1_000_000, null],
        'LGDTG' => ['Lepas GT Tukang Gigi', 'Prosthodonsia', 250_000, 500_000],
        // Bedah Mulut
        'CGD' => ['Exo Cabut Gigi dewasa per gigi', 'Bedah Mulut', 200_000, 500_000],
        'OMPG' => ['Exo Cabut Gigi Open Method per gigi', 'Bedah Mulut', 500_000, 1_000_000],
        'CGBS' => ['Exo Cabut Gigi belum selesai per gigi', 'Bedah Mulut', 100_000, 200_000],
        'OSBPG' => ['Odontektomi per gigi Sp.BMM', 'Bedah Mulut', 2_500_000, 3_500_000],
        'EXBM' => ['Exo Sp.BMM per gigi', 'Bedah Mulut', 500_000, 1_000_000],
        'EOMSBPG' => ['Open method Sp.BMM', 'Bedah Mulut', 1_000_000, null],
        'EESB' => ['Eksisi epulis Sp.BMM', 'Bedah Mulut', 1_000_000, null],
        'KAJ' => ['Kontrol Aff Jahitan', 'Bedah Mulut', 100_000, null],
        // Orthodonsia
        'CMG' => ['Cetak Model Alginat RA-RB', 'Orthodonsia', 200_000, null],
        'AKO' => ['Analisis Kasus Ortho', 'Orthodonsia', 100_000, null],
        'KO' => ['Kontrol Ortho', 'Orthodonsia', 200_000, null],
        'RBPG' => ['Reattach per gigi', 'Orthodonsia', 35_000, null],
        'RPB' => ['Reposisi bracket per gigi', 'Orthodonsia', 35_000, null],
        'GWR' => ['Ganti Wire selain Px Egao per rahang', 'Orthodonsia', 25_000, null],
        'GBHMPG' => ['Ganti Bracket Metal per gigi', 'Orthodonsia', 85_000, null],
        'GBHCPG' => ['Ganti Bracket Ceramic per gigi', 'Orthodonsia', 110_000, null],
        'GBHSPG' => ['Ganti Bracket Sapphire per gigi', 'Orthodonsia', 235_000, null],
        'GBHDPG' => ['Ganti Damon Self Ligating Metal per gigi', 'Orthodonsia', 285_000, null],
        'RHPR' => ['Retainer Hawley per rahang', 'Orthodonsia', 400_000, null],
        'RC' => ['Retainer Clear per rahang', 'Orthodonsia', 400_000, null],
        'LBRRS' => ['Lepas Bracket + Scaling per rahang', 'Orthodonsia', 200_000, null],
        'MWLMW' => ['Memasukkan Wire Lepas', 'Orthodonsia', 35_000, null],
        'MW' => ['Memotong Wire', 'Orthodonsia', 35_000, null],
        'MSRR' => ['Bracket Metal Asia RA-RB', 'Orthodonsia', 2_500_000, null],
        'MSURR' => ['Bracket Metal Standar USA RA-RB', 'Orthodonsia', 3_500_000, null],
        'CPSRR' => ['Bracket Ceramic RA-RB', 'Orthodonsia', 3_000_000, null],
        'SBKRR' => ['Bracket Sapphire RA-RB', 'Orthodonsia', 4_000_000, null],
        'DMARR' => ['Bracket Self Ligating Damon Metal Amerika RA-RB', 'Orthodonsia', 6_500_000, null],
        'DCARR' => ['Bracket Damon Ceramic Amerika RA-RB', 'Orthodonsia', 12_000_000, null],
        'OLRR' => ['Ortho Lepasan Anak RA-RB', 'Orthodonsia', 2_000_000, 4_000_000],
    ];

    /** Tindakan yang tidak ada di daftar harga baru → dinonaktifkan. */
    private const DEACTIVATE = ['KPS', 'PSA5P', 'TGCL', 'CL', 'GPV2GB', 'ARTG1G', 'ESA', 'RB', 'OA', 'OA2', 'FRPPG'];

    /** kode => [nama, kategori, satuan, harga jual] — kelompok "Lain-lain". */
    private const ITEMS = [
        'AMOX' => ['Amoxicilin', 'obat', 'tablet', 2_000],
        'METRO' => ['Metronidazole', 'obat', 'tablet', 2_000],
        'PCT' => ['Paracetamol', 'obat', 'tablet', 1_000],
        'ASMEF' => ['Asam mefenamat', 'obat', 'tablet', 1_000],
        'NADIC' => ['Natrium diclofenac', 'obat', 'tablet', 1_000],
        'SODIC' => ['Sodium Diclofenac', 'obat', 'tablet', 1_000],
        'OXY473' => ['Oxyfresh Mouth wash 473ml', 'barang', 'botol', 300_000],
        'OXY89' => ['Oxyfresh Mouth wash 89ml', 'barang', 'botol', 125_000],
        'SAN80' => ['Obat Kumur Sanorine 80ml', 'barang', 'botol', 15_000],
        'SAN200' => ['Obat Kumur Sanorine 200ml', 'barang', 'botol', 25_000],
        'GCTM40' => ['GC Tooth Mouse 40gr', 'barang', 'tube', 275_000],
        'GCTM5' => ['GC Tooth Mouse 5gr', 'barang', 'tube', 50_000],
        'SKSENS2' => ['Sikat Sensodyne isi 2', 'barang', 'pak', 35_000],
        'POLI6' => ['Polident Cleanser sachet isi 6', 'barang', 'pak', 30_000],
        'FLOSR' => ['Dental Floss Roll', 'barang', 'pcs', 15_000],
        'FLOSB' => ['Dental Floss Box', 'barang', 'pcs', 15_000],
        'IDBO' => ['Interdental Brush Ortho', 'barang', 'pcs', 10_000],
        'IDBO1' => ['Interdental Brush Ortho Onemed 1 pax', 'barang', 'pak', 25_000],
        'OWAX' => ['Orthowax', 'barang', 'pcs', 10_000],
        'JRD05' => ['Odol Jordan 0-5 tahun', 'barang', 'tube', 35_000],
        'JRD612' => ['Odol Jordan 6-12 tahun', 'barang', 'tube', 35_000],
        'FLOSO' => ['Floss Ortho', 'barang', 'pcs', 75_000],
    ];

    public function up(): void
    {
        $clinicIds = DB::table('procedures')->distinct()->pluck('clinic_id');

        DB::transaction(function () use ($clinicIds) {
            $now = now();

            foreach ($clinicIds as $clinicId) {
                $branchIds = DB::table('branches')->where('clinic_id', $clinicId)->pluck('id');
                $codes = DB::table('procedures')->where('clinic_id', $clinicId)->pluck('id', 'code')
                    ->mapWithKeys(fn ($id, $code) => [strtoupper($code) => $id]);

                foreach (self::PROCEDURES as $code => [$name, $category, $min, $max]) {
                    $id = $codes->get($code);
                    if ($id) {
                        DB::table('procedures')->where('id', $id)
                            ->update(['name' => $name, 'category' => $category, 'is_active' => true, 'updated_at' => $now]);
                    } else {
                        $id = DB::table('procedures')->insertGetId([
                            'clinic_id' => $clinicId, 'code' => $code, 'name' => $name, 'category' => $category,
                            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                        ]);
                    }

                    foreach ($branchIds as $branchId) {
                        $key = ['procedure_id' => $id, 'branch_id' => $branchId];
                        $values = ['price' => $min, 'max_price' => $max, 'updated_at' => $now];
                        DB::table('procedure_prices')->where($key)->exists()
                            ? DB::table('procedure_prices')->where($key)->update($values)
                            : DB::table('procedure_prices')->insert($key + $values + ['created_at' => $now]);
                    }
                }

                DB::table('procedures')->where('clinic_id', $clinicId)->whereIn('code', self::DEACTIVATE)
                    ->update(['is_active' => false, 'updated_at' => $now]);

                $itemCodes = DB::table('items')->where('clinic_id', $clinicId)->pluck('code')->map(fn ($c) => strtoupper($c));
                $itemNames = DB::table('items')->where('clinic_id', $clinicId)->pluck('name')->map(fn ($n) => mb_strtolower(trim($n)));
                foreach (self::ITEMS as $code => [$name, $category, $unit, $sell]) {
                    if ($itemCodes->contains($code) || $itemNames->contains(mb_strtolower($name))) {
                        continue;
                    }
                    DB::table('items')->insert([
                        'clinic_id' => $clinicId, 'code' => $code, 'name' => $name, 'category' => $category, 'unit' => $unit,
                        'buy_price' => 0, 'sell_price' => $sell, 'min_stock' => 0, 'is_active' => true,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        });
    }

    /** Perubahan data tarif tidak dibalik otomatis (bisa diubah lewat Master data › Tindakan & tarif dan Stok). */
    public function down(): void {}
};
