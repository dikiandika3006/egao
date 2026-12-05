<?php

namespace App\Services;

use App\Models\Patient;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Menyusun SATU file SQL dari Excel rekam medis lama klinik (sheet A–Z berisi:
 * No. RM, Nama, Jenis Kelamin, NIK, Alamat, No. Telp, lalu deret tanggal kunjungan).
 * Format Malang (5 Des 2026): No. RM "2A-001" dipertahankan, ada kolom "Tempat/Tanggal Lahir" sebelum Alamat.
 *
 * Database hanya DIBACA untuk mencocokkan pasien; perubahan baru terjadi saat SQL dijalankan.
 * SQL aman dijalankan ulang dan di server lain: setiap UPDATE/INSERT dijaga No. RM + nama,
 * sehingga baris yang tidak cocok sekadar dilewati, bukan mengenai pasien lain.
 *
 * Aturan (keputusan Owner, 1 Des 2026):
 * - No. RM sama + nama mirip = pasien lama → hanya melengkapi telp/NIK/alamat yang kosong; nama tidak diubah.
 * - Pasien No. RM lama "MR0000xx" yang cocok lewat NIK/nama → No. RM diganti sesuai Excel.
 * - No. RM bentrok dengan pasien lain / ganda di Excel → pasien Excel diberi nomor berikutnya.
 * - Tanggal kunjungan → patient_legacy_visits (catatan riwayat, tanpa tindakan/tagihan).
 */
class LegacyRekamExcelService
{
    private const MONTHS = [
        'jan' => 1, 'feb' => 2, 'peb' => 2, 'mar' => 3, 'apr' => 4, 'mei' => 5, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'agu' => 8, 'agt' => 8, 'aug' => 8, 'ags' => 8, 'sep' => 9, 'spt' => 9, 'okt' => 10, 'oct' => 10,
        'nov' => 11, 'nop' => 11, 'des' => 12, 'dec' => 12,
    ];

    /** @var array<string,int> nomor terbesar per huruf RM (DB + seluruh Excel) */
    private array $maxPerLetter = [];

    /** @var array<string,true> No. RM yang sudah terpakai/terklaim */
    private array $used = [];

    /** @var array<string,true> No. RM di DB yang dilepas karena pemiliknya disamakan ke nomor Excel */
    private array $vacated = [];

    /**
     * @return array{sql: string, report: array<int,array<int,string>>, stats: array<string,int>}
     */
    public function build(string $file, int $clinicId, string $branchCode = 'BTU', string $source = 'excel-batu', ?CarbonInterface $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $rows = $this->readRows($file);
        $report = [];
        $stats = array_fill_keys([
            'baris', 'pasien_lama', 'rm_diganti', 'pasien_baru', 'nomor_baru', 'isi_telp', 'isi_nik', 'isi_alamat',
            'isi_lahir', 'cabang_disamakan', 'jadi_pasien_lama', 'tanggal', 'tanggal_dilewati', 'nik_ditolak', 'baris_dilewati',
        ], 0);
        $branchFix = [];

        $db = Patient::query()->where('clinic_id', $clinicId)
            ->get(['id', 'medical_record_number', 'name', 'nik', 'phone', 'address', 'birth_place', 'birth_date', 'registration_paid', 'created_at'])
            ->each->makeVisible(['nik', 'phone']);
        $dbByRm = $db->keyBy(fn ($p) => Patient::normalizeRm($p->medical_record_number));

        $this->used = [];
        $this->maxPerLetter = [];
        foreach ($dbByRm->keys() as $rm) {
            $this->markUsed($rm);
        }

        // Rapikan baris Excel.
        $items = [];
        foreach ($rows as $r) {
            $name = trim(preg_replace('/\s+/u', ' ', (string) $r['name']));
            if ($name === '') {
                if (trim((string) $r['rm']) !== '') {
                    $report[] = [$r['loc'], (string) $r['rm'], '', 'Dilewati', 'Nama kosong'];
                    $stats['baris_dilewati']++;
                } elseif ($rest = $this->leftover($r)) {
                    // Sisa telp/tanggal tanpa identitas: tidak bisa dipasangkan ke pasien mana pun.
                    $report[] = [$r['loc'], '', '', 'Dilewati', 'Tanpa No. RM & nama — isi: '.$rest];
                    $stats['baris_dilewati']++;
                }

                continue;
            }
            $stats['baris']++;
            $rm = $this->cleanRm((string) $r['rm']);
            if ($rm !== Patient::normalizeRm((string) $r['rm']) && $rm !== '') {
                $report[] = [$r['loc'], (string) $r['rm'], $name, 'Catatan', "No. RM dibaca sebagai {$rm}"];
            }
            [$nik, $nikNote] = $this->cleanNik($r['nik']);
            if ($nikNote) {
                $stats['nik_ditolak']++;
                $report[] = [$r['loc'], $rm, $name, 'NIK dilewati', $nikNote];
            }
            // Kolom telp kadang berisi tanggal kunjungan pertama (kolom bergeser): angka seri Excel 2010–2030.
            if ((is_int($r['phone']) || is_float($r['phone'])) && $r['phone'] >= 40179 && $r['phone'] <= 47483) {
                array_unshift($r['dates'], $r['phone']);
                $r['phone'] = null;
            }
            [$dates, $bad] = $this->cleanDates($r['dates'], $today);
            foreach ($bad as $b) {
                $stats['tanggal_dilewati']++;
                $report[] = [$r['loc'], $rm, $name, 'Tanggal dilewati', $b];
            }
            $phone = $this->cleanPhone($r['phone']);
            if ($phone === null && filled($r['phone'])) {
                $report[] = [$r['loc'], $rm, $name, 'Telp dilewati', 'Nomor tidak wajar: '.$r['phone']];
            }
            $genderRaw = mb_strtolower(trim((string) $r['gender']));
            [$birthPlace, $birthDate] = $this->parseTtl($r['ttl'] ?? null, $today);
            if ($birthDate === null && filled($r['ttl'] ?? null)) {
                $report[] = [$r['loc'], $rm, $name, 'Catatan', 'Tanggal lahir tidak terbaca: '.trim((string) $r['ttl'])];
            }

            $items[] = [
                'loc' => $r['loc'], 'rm' => $rm, 'name' => mb_substr($name, 0, 255), 'nik' => $nik, 'phone' => $phone,
                'address' => trim((string) $r['address']) ?: null, 'dates' => $dates,
                'birth_place' => $birthPlace, 'birth_date' => $birthDate,
                'gender' => str_starts_with($genderRaw, 'l') ? 'L' : 'P', 'genderMissing' => $genderRaw === '',
                'match' => null,
            ];
            if ($rm !== '') {
                $this->markUsed($rm);
            }
        }

        // Tahap 1: No. RM sama + nama mirip.
        $claimed = [];
        foreach ($items as $i => $it) {
            $p = $dbByRm[$it['rm']] ?? null;
            if ($p && ! isset($claimed[$p->id]) && $this->similar($p->name, $it['name'])) {
                $items[$i]['match'] = $p;
                $claimed[$p->id] = true;
            }
        }

        // Pasien DB yang belum terpasang ke baris Excel mana pun.
        $excelRmNames = [];
        foreach ($items as $it) {
            $excelRmNames[$it['rm']][] = $it['name'];
        }
        $orphans = $db->reject(fn ($p) => isset($claimed[$p->id]));

        $renames = [];
        $inserts = [];
        $fills = [];
        $visits = [];
        $claimedRm = [];
        foreach ($items as $i => $it) {
            if ($it['match']) {
                $claimedRm[$it['rm']] = true;
            }
        }

        // Tahap 2a: cocokkan sisanya ke pasien yatim (sebelum memberi nomor, agar nomor yang dilepas pasien geser diketahui).
        foreach ($items as $i => $it) {
            $items[$i]['found'] = null;
            if (! $it['match']) {
                $found = $orphans->first(function ($o) use ($it, $claimed, $excelRmNames) {
                    if (isset($claimed[$o->id])) {
                        return false;
                    }
                    $orm = Patient::normalizeRm($o->medical_record_number);
                    $isMr = ! self::isStandardRm($orm);
                    // NIK sama cukup untuk pasien MR0000xx; selain itu nama juga harus mirip (NIK di Excel bisa salah salin).
                    if ($it['nik'] && $o->nik === $it['nik'] && ($isMr || $this->similar($o->name, $it['name']))) {
                        return true;
                    }
                    // Pasien yang sudah diinput manual (nomor bisa bergeser, nama disingkat): nama mirip + telp/tgl lahir sama.
                    if ($this->similar($o->name, $it['name']) && (
                        ($it['phone'] !== null && $this->cleanPhone($o->phone) === $it['phone'])
                        || ($it['birth_date'] !== null && $o->birth_date?->format('Y-m-d') === $it['birth_date'])
                    )) {
                        return true;
                    }
                    if ($this->normName($o->name) !== $this->normName($it['name'])) {
                        return false;
                    }

                    // RM lama MR0000xx, nomor hasil geser impor Assist.id (slot RM-nya di Excel dipakai nama lain),
                    // atau pasien cabang lain dengan nama & telp sama (Excel Malang memakai deret No. RM sendiri).
                    return $isMr || isset($excelRmNames[$orm])
                        || ($it['phone'] !== null && $this->cleanPhone($o->phone) === $it['phone']);
                });
                if ($found) {
                    $claimed[$found->id] = true;
                    $items[$i]['found'] = $found;
                }
            }
        }

        // Tahap 2b: pasien deret cabang (2A-xxx) yang diinput manual dengan nomor bergeser → disamakan dengan No. RM Excel.
        // Nomor yang dilepas dicatat lebih dulu agar pertukaran berantai (2A-032 → 2A-050, 2A-050 → 2A-047, …) tetap bisa.
        $this->vacated = [];
        $shiftCandidates = [];
        foreach ($items as $i => $it) {
            $f = $it['found'];
            $orm = $f ? Patient::normalizeRm($f->medical_record_number) : '';
            if ($f && $it['rm'] !== '' && $orm !== $it['rm'] && self::isBranchRm($orm) && self::isBranchRm($it['rm'])) {
                $shiftCandidates[$i] = $orm;
                $this->vacated[$orm] = true;
            }
        }
        $shifts = [];
        foreach ($shiftCandidates as $i => $orm) {
            $target = $items[$i]['rm'];
            $holder = $dbByRm[$target] ?? null;
            if (isset($claimedRm[$target]) || ($holder && ! isset($this->vacated[$target]))) {
                unset($this->vacated[$orm]); // nomor Excel dipakai pasien lain yang tidak bergeser: nomor server dipertahankan
                $report[] = [$items[$i]['loc'], $target, $items[$i]['name'], 'No. RM tetap', "{$orm} dipertahankan: {$target} dipakai pasien lain"];

                continue;
            }
            $claimedRm[$target] = true;
            $shifts[$i] = $target;
        }
        $shiftTmp = [];
        $shiftSet = [];
        $shiftUndo = [];

        // Tahap 2c: susun SQL — pasien lama dilengkapi, sisanya pasien baru.
        foreach ($items as $i => $it) {
            $p = $it['match'];
            $finalRm = $p ? $p->medical_record_number : null;
            $finalName = $p ? $p->name : $it['name'];

            if (! $p) {
                $p = $it['found'];

                if ($p && isset($shifts[$i])) {
                    $target = $shifts[$i];
                    $tmp = '~'.$p->medical_record_number;
                    $where = ' WHERE clinic_id = @clinic AND name = '.$this->q($p->name).' AND medical_record_number = ';
                    $shiftTmp[] = 'UPDATE patients SET medical_record_number = '.$this->q($tmp).$where.$this->q($p->medical_record_number).';';
                    $shiftSet[] = 'UPDATE patients SET medical_record_number = '.$this->q($target).', updated_at = NOW()'.$where.$this->q($tmp)
                        .' AND NOT EXISTS (SELECT 1 FROM (SELECT medical_record_number FROM patients WHERE clinic_id = @clinic) x WHERE x.medical_record_number = '.$this->q($target).');';
                    // Bila nomor tujuan ternyata terpakai, kembalikan nomor semula.
                    $shiftUndo[] = 'UPDATE patients SET medical_record_number = '.$this->q($p->medical_record_number).$where.$this->q($tmp).';';
                    $stats['rm_diganti']++;
                    $report[] = [$it['loc'], $it['rm'], $it['name'], 'No. RM disamakan dengan Excel', "{$p->medical_record_number} {$p->name} → {$target}"];
                    $finalName = $p->name;
                    $finalRm = $target;
                } elseif ($p) {
                    $finalName = $p->name;
                    $orm = Patient::normalizeRm($p->medical_record_number);
                    if (! self::isStandardRm($orm) && $it['rm'] !== '') {
                        $target = $this->freeRm($it['rm'], $it['name'], $dbByRm, $claimedRm);
                        $renames[] = 'UPDATE patients SET medical_record_number = '.$this->q($target).', updated_at = NOW()'
                            .' WHERE clinic_id = @clinic AND medical_record_number = '.$this->q($p->medical_record_number)
                            .' AND name = '.$this->q($p->name).' AND NOT EXISTS (SELECT 1 FROM (SELECT medical_record_number FROM patients WHERE clinic_id = @clinic) x WHERE x.medical_record_number = '.$this->q($target).');';
                        $stats['rm_diganti']++;
                        $report[] = [$it['loc'], $it['rm'], $it['name'], 'No. RM diganti', "{$p->medical_record_number} → {$target}".($target !== $it['rm'] ? ' (nomor Excel sudah dipakai pasien lain)' : '')];
                        $finalRm = $target;
                    } else {
                        $finalRm = $p->medical_record_number;
                        $report[] = [$it['loc'], $it['rm'], $it['name'], 'Pasien lama (No. RM beda)', "Dicocokkan ke {$p->medical_record_number} {$p->name}"];
                    }
                }
            }

            if ($p) {
                $stats['pasien_lama']++;
                if ($this->normName($p->name) !== $this->normName($it['name'])) {
                    $report[] = [$it['loc'], $it['rm'], $it['name'], 'Ejaan beda (tidak diubah)', "Di aplikasi: {$p->name}"];
                }
                foreach (['phone' => 'isi_telp', 'nik' => 'isi_nik', 'address' => 'isi_alamat', 'birth_place' => 'isi_lahir', 'birth_date' => 'isi_lahir'] as $col => $stat) {
                    if ($it[$col] !== null && blank($p->{$col})) {
                        $fills[] = "UPDATE patients SET {$col} = ".$this->q($it[$col]).', updated_at = NOW()'
                            .' WHERE clinic_id = @clinic AND medical_record_number = '.$this->q($finalRm)
                            .' AND name = '.$this->q($finalName)
                            // Kolom tanggal tidak dibandingkan dengan '' (mode strict MySQL menolaknya).
                            .($col === 'birth_date' ? " AND {$col} IS NULL;" : " AND ({$col} IS NULL OR {$col} = '');");
                        $stats[$stat]++;
                    }
                }
                // Pasien di Excel rekam medis lama = pasien lama: tidak ditagih biaya pendaftaran lagi.
                if (! $p->registration_paid) {
                    $fills[] = 'UPDATE patients SET registration_paid = 1, updated_at = NOW()'
                        .' WHERE clinic_id = @clinic AND medical_record_number = '.$this->q($finalRm)
                        .' AND name = '.$this->q($finalName).' AND registration_paid = 0;';
                    $stats['jadi_pasien_lama']++;
                }
                // No. RM berawalan angka cabang (2A-xxx) = pasien cabang Excel ini: penanda cabangnya ikut disamakan.
                if (self::isBranchRm(Patient::normalizeRm($finalRm))) {
                    $branchFix[] = 'UPDATE patients SET branch_id = @branch, updated_at = NOW()'
                        .' WHERE clinic_id = @clinic AND @branch IS NOT NULL AND medical_record_number = '.$this->q($finalRm)
                        .' AND name = '.$this->q($finalName).' AND (branch_id IS NULL OR branch_id <> @branch);';
                    $stats['cabang_disamakan']++;
                }
            } else {
                $target = $this->freeRm($it['rm'], $it['name'], $dbByRm, $claimedRm);
                if ($target !== $it['rm']) {
                    $stats['nomor_baru']++;
                    $holder = $dbByRm[$it['rm']] ?? null;
                    $why = $it['rm'] === '' ? 'No. RM kosong/tidak terbaca'
                        : ($holder ? "{$it['rm']} sudah dipakai {$holder->name}" : "{$it['rm']} ganda di Excel");
                    $report[] = [$it['loc'], $it['rm'], $it['name'], 'Pasien baru, nomor baru', "{$target} ({$why})"];
                }
                $twin = $db->first(fn ($o) => $this->normName($o->name) === $this->normName($it['name']));
                if ($twin) {
                    $report[] = [$it['loc'], $it['rm'], $it['name'], 'Nama sama (dibiarkan dua)', "Sudah ada {$twin->medical_record_number} {$twin->name}"];
                }
                if ($it['genderMissing']) {
                    $report[] = [$it['loc'], $it['rm'], $it['name'], 'Catatan', 'Jenis kelamin kosong, diisi P — mohon dicek'];
                }
                $inserts[] = 'INSERT INTO patients (clinic_id, branch_id, medical_record_number, name, gender, phone, nik, address, birth_place, birth_date, allergies, registration_paid, created_at, updated_at)'
                    .' SELECT @clinic, @branch, '.implode(', ', array_map(fn ($v) => $this->q($v), [$target, $it['name'], $it['gender'], $it['phone'], $it['nik'], $it['address'], $it['birth_place'], $it['birth_date']]))
                    .", 'Tidak ada', 1, NOW(), NOW() FROM DUAL"
                    .' WHERE NOT EXISTS (SELECT 1 FROM patients WHERE clinic_id = @clinic AND medical_record_number = '.$this->q($target).');';
                $stats['pasien_baru']++;
                $finalRm = $target;
            }

            if ($it['dates']) {
                $union = implode(' UNION ALL ', array_map(fn ($d) => 'SELECT '.$this->q($d).' AS dt', $it['dates']));
                $visits[] = 'INSERT IGNORE INTO patient_legacy_visits (patient_id, branch_id, visit_date, source, created_at, updated_at)'
                    .' SELECT p.id, @branch, d.dt, '.$this->q($source).', NOW(), NOW() FROM patients p JOIN ('.$union.') d'
                    .' WHERE p.clinic_id = @clinic AND p.medical_record_number = '.$this->q($finalRm).' AND p.name = '.$this->q($finalName).';';
                $stats['tanggal'] += count($it['dates']);
            }
        }

        // Pasien MR0000xx yang tidak tersentuh: biasanya No. RM Excel-nya sudah dimiliki pasien yang sama (data ganda).
        foreach ($orphans as $o) {
            if (isset($claimed[$o->id]) || self::isStandardRm(Patient::normalizeRm($o->medical_record_number))) {
                continue;
            }
            $twin = $db->first(fn ($x) => $x->id !== $o->id && $this->similar($x->name, $o->name));
            $report[] = ['Aplikasi', $o->medical_record_number, $o->name, 'No. RM MR tetap',
                $twin ? "Kemungkinan ganda dengan {$twin->medical_record_number} {$twin->name} — mohon dicek" : 'Tidak ditemukan di Excel'];
        }

        $summary = json_encode(['source' => $source, 'file' => basename($file)] + $stats, JSON_UNESCAPED_UNICODE);
        $statements = array_merge(
            [
                '-- Impor Excel rekam medis lama → Egao Dental Care',
                '-- Dibuat '.now()->format('Y-m-d H:i').' dari '.basename($file),
                '-- Jalankan SETELAH backup. Aman dijalankan ulang.',
                'SET NAMES utf8mb4;',
                '',
                '-- 0. Tabel kunjungan lama (sama dengan migrasi; dicatat di tabel migrations agar deploy berikutnya tidak membuat ulang)',
                ...self::tableSql(),
                'SET @clinic := (SELECT id FROM clinics ORDER BY id LIMIT 1);',
                'SET @branch := (SELECT id FROM branches WHERE clinic_id = @clinic AND code = '.$this->q($branchCode).' LIMIT 1);',
                'START TRANSACTION;',
                '', '-- 1. Ganti No. RM lama (MR0000xx) sesuai Excel',
            ],
            $renames,
            ['', '-- 1b. Samakan No. RM pasien deret cabang yang bergeser dengan Excel (dua tahap agar nomor yang bertukar tidak bentrok)'],
            $shiftTmp,
            $shiftSet,
            $shiftUndo,
            ['', '-- 2. Pasien baru'],
            $inserts,
            ['', '-- 3. Lengkapi telp/NIK/alamat/tempat & tanggal lahir yang masih kosong (data terisi tidak ditimpa)'],
            $fills,
            ['', '-- 3b. Penanda cabang pasien deret cabang (2A-xxx)'],
            $branchFix,
            ['', '-- 4. Catatan tanggal kunjungan lama'],
            $visits,
            [
                '', '-- 5. Jejak audit',
                "INSERT INTO audit_logs (action, changes, created_at) SELECT 'patient.imported', ".$this->q($summary).', NOW() FROM DUAL'
                    ." WHERE NOT EXISTS (SELECT 1 FROM (SELECT changes FROM audit_logs WHERE action = 'patient.imported') a WHERE a.changes LIKE ".$this->q('%'.$source.'%').' AND a.changes LIKE '.$this->q('%'.addcslashes(basename($file), '%_').'%').');',
                'COMMIT;',
            ],
        );

        return ['sql' => implode("\n", $statements)."\n", 'report' => $report, 'stats' => $stats];
    }

    /**
     * DDL tabel patient_legacy_visits identik dengan migrasi 2026_12_01_000001, untuk server yang kodenya belum di-deploy.
     *
     * @return array<int,string>
     */
    public static function tableSql(): array
    {
        $migration = '2026_12_01_000001_create_patient_legacy_visits_table';

        return [
            'CREATE TABLE IF NOT EXISTS `patient_legacy_visits` ('
                .' `id` bigint unsigned NOT NULL AUTO_INCREMENT, `patient_id` bigint unsigned NOT NULL, `branch_id` bigint unsigned DEFAULT NULL,'
                .' `visit_date` date NOT NULL, `source` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,'
                .' `created_at` timestamp NULL DEFAULT NULL, `updated_at` timestamp NULL DEFAULT NULL, PRIMARY KEY (`id`),'
                .' UNIQUE KEY `patient_legacy_visits_patient_id_visit_date_source_unique` (`patient_id`,`visit_date`,`source`),'
                .' KEY `patient_legacy_visits_branch_id_foreign` (`branch_id`),'
                .' CONSTRAINT `patient_legacy_visits_branch_id_foreign` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL,'
                .' CONSTRAINT `patient_legacy_visits_patient_id_foreign` FOREIGN KEY (`patient_id`) REFERENCES `patients` (`id`) ON DELETE CASCADE'
                .') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;',
            "INSERT INTO migrations (migration, batch) SELECT '{$migration}', x.b FROM (SELECT COALESCE(MAX(batch), 0) + 1 AS b FROM migrations) x"
                ." WHERE NOT EXISTS (SELECT 1 FROM (SELECT migration FROM migrations) m WHERE m.migration = '{$migration}');",
        ];
    }

    /** @return array<int,array{loc:string,rm:mixed,name:mixed,gender:mixed,nik:mixed,ttl:mixed,address:mixed,phone:mixed,dates:array}> */
    private function readRows(string $file): array
    {
        $reader = IOFactory::createReaderForFile($file);
        $reader->setReadDataOnly(true);
        $out = [];
        foreach ($reader->load($file)->getAllSheets() as $sheet) {
            $hasTtl = false; // format Malang: kolom ke-5 "Tempat/Tanggal Lahir", alamat & telp bergeser satu
            foreach ($sheet->toArray(null, false, false, false) as $i => $row) {
                $first = mb_strtolower(trim((string) ($row[0] ?? '')));
                if ($i === 0 || str_contains($first, 'rm') && str_contains($first, 'no')) {
                    $col4 = mb_strtolower((string) ($row[4] ?? ''));
                    $hasTtl = $hasTtl || str_contains($col4, 'lahir') || str_contains($col4, 'tempat');

                    continue; // judul kolom
                }
                $shift = $hasTtl ? 1 : 0;
                $out[] = [
                    'loc' => $sheet->getTitle().' baris '.($i + 1),
                    'rm' => $row[0] ?? '', 'name' => $row[1] ?? '', 'gender' => $row[2] ?? '', 'nik' => $row[3] ?? null,
                    'ttl' => $hasTtl ? ($row[4] ?? null) : null,
                    'address' => $row[4 + $shift] ?? '', 'phone' => $row[5 + $shift] ?? null,
                    'dates' => array_values(array_filter(array_slice($row, 6 + $shift), fn ($v) => $v !== null && trim((string) $v) !== '')),
                ];
            }
        }

        return $out;
    }

    /** No. RM deret cabang lama, mis. Malang "2A-001". */
    public static function isBranchRm(string $rm): bool
    {
        return (bool) preg_match('/^\d[A-Z]-\d+$/', $rm);
    }

    /** No. RM standar aplikasi "A-001", termasuk awalan angka cabang Malang "2A-001". */
    public static function isStandardRm(string $rm): bool
    {
        return (bool) preg_match('/^\d?[A-Z]-\d+$/', $rm);
    }

    /** "mM-123" → "M-123", "2E -1" → "2E-001"; format yang sudah rapi lewat Patient::normalizeRm(). */
    public function cleanRm(string $raw): string
    {
        $rm = Patient::normalizeRm($raw);
        if ($rm === '' || self::isStandardRm($rm)) {
            return $rm;
        }
        if (preg_match('/(\d?[A-Z])\s*[-_.]?\s*(\d+)\s*$/', strtoupper($raw), $m)) {
            return Patient::normalizeRm($m[1].'-'.$m[2]);
        }

        return '';
    }

    /** @return array{0:?string,1:?string} [NIK 16 digit atau null, alasan ditolak] */
    public function cleanNik(mixed $raw): array
    {
        if ($raw === null || trim((string) $raw) === '') {
            return [null, null];
        }
        if (is_int($raw) || is_float($raw)) {
            $digits = sprintf('%.0f', $raw);
            // Excel hanya menyimpan 15 angka penting: NIK angka berakhiran 0 kemungkinan terpotong.
            if (strlen($digits) === 16 && ! str_ends_with($digits, '0')) {
                return [$digits, null];
            }

            return [null, 'NIK tersimpan sebagai angka, kemungkinan terpotong: '.$digits];
        }
        $digits = preg_replace('/\D/', '', (string) $raw);
        if (strlen($digits) === 16) {
            return [$digits, null];
        }

        return [null, 'NIK tidak 16 digit: '.trim((string) $raw)];
    }

    public function cleanPhone(mixed $raw): ?string
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }
        // Angka bulat besar → tulis utuh; desimal (salah ketik "8.95621092947") → ambil semua angkanya.
        $text = is_int($raw) || (is_float($raw) && floor($raw) == $raw) ? sprintf('%.0f', $raw) : (string) $raw;
        // Nomor pertama yang cukup panjang ("0851... oct25", "0812 / 0813").
        preg_match_all('/\+?\d[\d.\- ]*\d/', $text, $m);
        $digits = collect($m[0])->map(fn ($x) => preg_replace('/\D/', '', $x))->first(fn ($x) => strlen($x) >= 9) ?? '';
        if ($digits === '' && is_float($raw)) {
            $digits = preg_replace('/\D/', '', (string) $raw);
        }
        if (str_starts_with($digits, '62')) {
            $digits = '0'.substr($digits, 2);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '0'.$digits;
        }

        return strlen($digits) >= 9 && strlen($digits) <= 15 ? $digits : null;
    }

    /** @return array{0:array<int,string>,1:array<int,string>} [tanggal Y-m-d unik, keterangan yang dilewati] */
    public function cleanDates(array $values, CarbonInterface $today): array
    {
        $ok = [];
        $bad = [];
        foreach ($values as $v) {
            $date = $this->parseDate($v);
            if (! $date) {
                $bad[] = 'Tidak terbaca: '.trim((string) $v);
            } elseif ($date->year < 2010 || $date->greaterThan($today)) {
                $bad[] = 'Di luar rentang: '.trim((string) $v).' ('.$date->format('Y-m-d').')';
            } else {
                $ok[$date->format('Y-m-d')] = true;
            }
        }
        $dates = array_keys($ok);
        sort($dates);

        return [$dates, $bad];
    }

    public function parseDate(mixed $v): ?Carbon
    {
        if (is_int($v) || is_float($v) || (is_string($v) && is_numeric(trim($v)))) {
            $n = (float) $v;

            return $n > 1 && $n < 100000 ? Carbon::instance(ExcelDate::excelToDateTimeObject($n))->startOfDay() : null;
        }
        $s = mb_strtolower(trim((string) $v));
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
        if (! preg_match('/^(\d{1,2}) ?([a-z]+|\d{1,2}) ?(\d{2}|\d{4})$/', trim($s), $m)) {
            return null;
        }
        $day = (int) $m[1];
        $year = (int) $m[3];
        $year = $year < 100 ? 2000 + $year : $year;
        if (ctype_digit($m[2])) {
            $month = (int) $m[2];
        } else {
            $word = preg_replace('/(.)\1+/', '$1', $m[2]); // "juul" → "jul"
            $month = self::MONTHS[substr($word, 0, 3)] ?? null;
        }

        return $month && checkdate($month, $day, $year) ? Carbon::create($year, $month, $day)->startOfDay() : null;
    }

    /**
     * "Malang,12 April 2017" / "Kediri 13 Agustus 1983" / "Malang, 25April 2003" → [tempat, Y-m-d].
     *
     * @return array{0:?string,1:?string}
     */
    public function parseTtl(mixed $raw, CarbonInterface $today): array
    {
        if ($raw === null || trim((string) $raw) === '') {
            return [null, null];
        }
        if (is_int($raw) || is_float($raw)) {
            $date = $this->parseDate($raw);

            return [null, $date && $date->year >= 1900 && $date->lessThanOrEqualTo($today) ? $date->format('Y-m-d') : null];
        }
        $text = trim(preg_replace('/\s+/u', ' ', (string) $raw));
        if (! preg_match('/^(.*?)[\s,.\/]*(\d{1,2}[\s\-\/.,]*(?:[A-Za-z]+|\d{1,2})[\s\-\/.,]*\d{4})$/u', $text, $m)) {
            $place = trim($text, " ,.\t");

            return [$place !== '' && ! preg_match('/\d/', $place) ? mb_substr($place, 0, 100) : null, null];
        }
        $place = trim($m[1], " ,.\t");
        $date = $this->parseDate($m[2]);
        $ok = $date && $date->year >= 1900 && $date->lessThanOrEqualTo($today);

        return [$place !== '' ? mb_substr($place, 0, 100) : null, $ok ? $date->format('Y-m-d') : null];
    }

    /** Ringkasan isi baris tanpa No. RM & nama (telp/tanggal sisa), atau '' bila kosong. */
    private function leftover(array $r): string
    {
        $values = array_merge([$r['ttl'] ?? null, $r['address'] ?? null, $r['phone'] ?? null], $r['dates'] ?? []);
        $parts = [];
        foreach ($values as $v) {
            if ($v === null || trim((string) $v) === '') {
                continue;
            }
            if ((is_int($v) || is_float($v)) && $v >= 40179 && $v <= 47483) {
                $parts[] = $this->parseDate($v)->format('d-m-Y');
            } else {
                $parts[] = $this->cleanPhone($v) ?? trim((string) $v);
            }
        }

        return implode(', ', $parts);
    }

    private function markUsed(string $rm): void
    {
        $this->used[$rm] = true;
        if (preg_match('/^(\d?[A-Z])-(\d+)$/', $rm, $m)) {
            $this->maxPerLetter[$m[1]] = max($this->maxPerLetter[$m[1]] ?? 0, (int) $m[2]);
        }
    }

    /** No. RM Excel bila belum dipakai pasien lain; selain itu nomor berikutnya untuk hurufnya. */
    private function freeRm(string $rm, string $name, $dbByRm, array &$claimedRm): string
    {
        $heldInDb = isset($dbByRm[$rm]) && ! isset($this->vacated[$rm]); // nomor yang dilepas pasien geser = bebas
        if ($rm !== '' && ! $heldInDb && ! isset($claimedRm[$rm])) {
            $claimedRm[$rm] = true;

            return $rm;
        }
        // Awalan cabang ("2A") dipertahankan agar nomor pengganti tetap di deret Malang.
        $letter = preg_match('/^(\d?[A-Z])-/', $rm, $m) ? $m[1] : Patient::rmLetter($name);
        $next = $letter.'-'.str_pad((string) (($this->maxPerLetter[$letter] ?? 0) + 1), 3, '0', STR_PAD_LEFT);
        $this->markUsed($next);
        $claimedRm[$next] = true;

        return $next;
    }

    private function normName(string $name): string
    {
        return preg_replace('/[^a-z]/', '', mb_strtolower($name));
    }

    private function similar(string $a, string $b): bool
    {
        $a = $this->normName($a);
        $b = $this->normName($b);
        if ($a === '' || $b === '') {
            return false;
        }

        return $a === $b || str_contains($a, $b) || str_contains($b, $a) || levenshtein($a, $b) <= 3;
    }

    private function q(?string $v): string
    {
        if ($v === null) {
            return 'NULL';
        }

        return "'".str_replace(['\\', "'", "\0", "\n", "\r", "\x1a"], ['\\\\', "\\'", '\\0', '\\n', '\\r', '\\Z'], $v)."'";
    }
}
