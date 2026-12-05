<?php

use App\Models\Branch;
use App\Models\Patient;
use App\Services\LegacyRekamExcelService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

beforeEach(function () {
    $this->seed();
    $this->malang = Branch::where('code', 'MLG')->first();
    $this->clinicId = $this->malang->clinic_id;
    Patient::query()->update(['medical_record_number' => DB::raw("CONCAT('T-9', id)")]);
});

/** Excel tiruan format Malang: No. RM 2A-001, ada kolom Tempat/Tanggal Lahir sebelum Alamat. */
function malangXlsx(array $sheets): string
{
    $book = new Spreadsheet;
    $book->removeSheetByIndex(0);
    foreach ($sheets as $title => $rows) {
        $sheet = $book->createSheet();
        $sheet->setTitle($title);
        $sheet->fromArray(['No. Rekam Medis', 'Nama', 'Jenis Kelamin', 'NIK', 'Tempat/Tanggal Lahir ', 'Alamat ', 'No.Telp'], null, 'A1');
        foreach ($rows as $i => $row) {
            foreach (array_values($row) as $c => $v) {
                if ($v !== null) {
                    $sheet->setCellValueExplicit([$c + 1, $i + 2], $v, is_string($v) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                }
            }
        }
    }
    $path = tempnam(sys_get_temp_dir(), 'malang').'.xlsx';
    (new Xlsx($book))->save($path);

    return $path;
}

function jalankanSqlMalang(string $sql): void
{
    foreach (explode("\n", $sql) as $line) {
        $line = trim($line);
        if ($line !== '' && ! str_starts_with($line, '--') && ! in_array($line, ['START TRANSACTION;', 'COMMIT;'], true)) {
            DB::unprepared($line);
        }
    }
}

it('mengimpor pasien Malang dengan No. RM 2A-xxx, tanggal lahir, dan penanda cabang Malang', function () {
    $sama = Patient::create(['clinic_id' => $this->clinicId, 'medical_record_number' => 'G-033', 'name' => 'Ghava Saksono',
        'gender' => 'L', 'phone' => '081200000001', 'allergies' => 'Tidak ada']);
    $mr = Patient::create(['clinic_id' => $this->clinicId, 'medical_record_number' => 'MR000008', 'name' => 'Mochamad Ramdani',
        'gender' => 'L', 'allergies' => 'Tidak ada']);
    $beda = Patient::create(['clinic_id' => $this->clinicId, 'medical_record_number' => 'A-001', 'name' => 'Agies Batu',
        'gender' => 'P', 'allergies' => 'Tidak ada']);

    $file = malangXlsx([
        'A' => [
            ['2A-001', 'Agies Fitria ', 'P', '3.513.196.641.200.001.', 'Probolinggo,24 Desember 2000 ', 'Jl. Deanles ', '+6285259401313'],
            ['2A-002 ', 'Azkiya Bella', 'P', null, 'Malang, 25April 2017', 'Jl. Cakalang', '+6281230035667  (Ibu)'],
            [null, null, null, null, null, 8133599799, 45693], // sisa telp + tanggal tanpa identitas
        ],
        'E' => [['2E -001', 'Embun Dhea', 'P', null, 'Malang,3,Januari 2014', 'Perum Omah', null]],
        'G' => [['2G-004', 'Ghava Saksono', 'L ', null, 'Malang,1 Mei 2015', 'Jl. Baru', '+6281200000001']],
        'M' => [['2M-019', 'Mochamad Ramdani', 'L', null, 'Kediri 13 Agustus 1983', 'Polowijen', null]],
    ]);

    $hasil = app(LegacyRekamExcelService::class)->build($file, $this->clinicId, 'MLG', 'excel-malang', Carbon::parse('2026-12-05'));
    jalankanSqlMalang($hasil['sql']);
    jalankanSqlMalang($hasil['sql']); // aman diulang

    $agies = Patient::where('medical_record_number', '2A-001')->first()->makeVisible(['phone', 'nik']);
    expect($agies->name)->toBe('Agies Fitria')
        ->and($agies->nik)->toBe('3513196641200001')
        ->and($agies->phone)->toBe('085259401313')
        ->and($agies->birth_place)->toBe('Probolinggo')
        ->and($agies->birth_date->format('Y-m-d'))->toBe('2000-12-24')
        ->and($agies->branch_id)->toBe($this->malang->id)
        ->and($agies->registration_paid)->toBeTrue();

    expect(Patient::where('medical_record_number', '2A-002')->first()->birth_date->format('Y-m-d'))->toBe('2017-04-25')
        ->and(Patient::where('medical_record_number', '2E-001')->first()->birth_date->format('Y-m-d'))->toBe('2014-01-03');

    // Pasien Batu dengan nomor A-001 tidak tersentuh.
    expect($beda->refresh()->name)->toBe('Agies Batu');

    // Nama + telp sama → pasien lama, tidak dibuat ganda; kolom lahir yang kosong dilengkapi.
    expect(Patient::where('name', 'Ghava Saksono')->count())->toBe(1)
        ->and($sama->refresh()->medical_record_number)->toBe('G-033')
        ->and($sama->birth_date->format('Y-m-d'))->toBe('2015-05-01');

    // RM lama MR0000xx → nomor Excel.
    expect($mr->refresh()->medical_record_number)->toBe('2M-019')
        ->and($mr->birth_place)->toBe('Kediri');

    expect(Patient::where('medical_record_number', 'like', '2%')->count())->toBe(4)
        ->and(DB::table('audit_logs')->where('action', 'patient.imported')->count())->toBe(1);

    $sisa = collect($hasil['report'])->first(fn ($r) => str_contains($r[4], 'Tanpa No. RM & nama'));
    expect($sisa[4])->toContain('08133599799', '05-02-2025');
});

it('tidak menggandakan pasien yang sudah diinput manual dengan nomor bergeser dan nama disingkat', function () {
    $manual = Patient::create(['clinic_id' => $this->clinicId, 'medical_record_number' => '2A-033', 'name' => 'Ade bagus ',
        'gender' => 'L', 'birth_date' => '1997-02-07', 'phone' => '081299990000', 'allergies' => 'Tidak ada', 'registration_paid' => false]);
    $chila = Patient::create(['clinic_id' => $this->clinicId, 'medical_record_number' => 'C-031', 'name' => 'Chila maela',
        'gender' => 'P', 'birth_date' => '2010-05-07', 'phone' => '0812344488717', 'allergies' => 'Tidak ada']);

    $file = malangXlsx([
        'A' => [
            ['2A-031', 'Ade Bagus Sudiyono', 'L', null, 'Malang,7 Februari 1997', 'Jl. A', '+6281299990000'],
            ['2A-033', 'Ali Mujayanto', 'L', null, 'Malang,1 September 2001', 'Jl. B', '+6281200000033'],
        ],
        'C' => [['2C-008', 'Chila Maela Atha Nazafarin', 'P', null, 'Malang,7 Mei 2010 ', 'Jl.Cakalang 2G', '+6281234488717']],
    ]);

    $hasil = app(LegacyRekamExcelService::class)->build($file, $this->clinicId, 'MLG', 'excel-malang', Carbon::parse('2026-12-05'));
    jalankanSqlMalang($hasil['sql']);

    jalankanSqlMalang($hasil['sql']); // aman diulang

    $manual->refresh();
    expect(Patient::where('name', 'like', 'Ade%')->count())->toBe(1)
        ->and($manual->name)->toBe('Ade bagus ') // data yang sudah ada dipakai apa adanya
        // Nomor bergeser disamakan dengan Excel dan cabangnya jadi Malang.
        ->and($manual->medical_record_number)->toBe('2A-031')
        ->and($manual->branch_id)->toBe($this->malang->id)
        ->and($manual->registration_paid)->toBeTrue() // ada di Excel = pasien lama, tanpa biaya pendaftaran
        ->and(Patient::where('name', 'like', 'Chila%')->count())->toBe(1)
        ->and($chila->refresh()->medical_record_number)->toBe('C-031')
        // 2A-033 dilepas pasien yang bergeser → pasien baru tetap memakai nomor Excel.
        ->and(Patient::where('name', 'Ali Mujayanto')->value('medical_record_number'))->toBe('2A-033')
        ->and(Patient::where('medical_record_number', 'like', '~%')->count())->toBe(0);
});

it('menyamakan nomor yang bertukar berantai tanpa bentrok', function () {
    $a = Patient::create(['clinic_id' => $this->clinicId, 'medical_record_number' => '2A-002', 'name' => 'Budi Satu',
        'gender' => 'L', 'birth_date' => '1990-01-01', 'allergies' => 'Tidak ada', 'branch_id' => $this->malang->id - 1]);
    $b = Patient::create(['clinic_id' => $this->clinicId, 'medical_record_number' => '2A-001', 'name' => 'Cici Dua',
        'gender' => 'P', 'birth_date' => '1991-02-02', 'allergies' => 'Tidak ada']);

    $file = malangXlsx(['A' => [
        ['2A-001', 'Budi Satu', 'L', null, 'Malang,1 Januari 1990', 'Jl. A', null],
        ['2A-002', 'Cici Dua', 'P', null, 'Malang,2 Februari 1991', 'Jl. B', null],
    ]]);
    $hasil = app(LegacyRekamExcelService::class)->build($file, $this->clinicId, 'MLG', 'excel-malang', Carbon::parse('2026-12-05'));
    jalankanSqlMalang($hasil['sql']);

    expect($a->refresh()->medical_record_number)->toBe('2A-001')
        ->and($b->refresh()->medical_record_number)->toBe('2A-002')
        ->and($a->branch_id)->toBe($this->malang->id)
        ->and(Patient::where('name', 'Budi Satu')->count())->toBe(1);
});

it('merapikan No. RM berawalan angka cabang dan menemukannya lewat pencarian', function () {
    expect(Patient::normalizeRm('2e -1'))->toBe('2E-001')
        ->and(Patient::normalizeRm(' 2A-001 '))->toBe('2A-001')
        ->and(Patient::normalizeRm('a-5'))->toBe('A-005')
        ->and(Patient::normalizeRm('MR000003'))->toBe('MR000003');

    $p = Patient::create(['clinic_id' => $this->clinicId, 'medical_record_number' => '2B-007', 'name' => 'Bravoli',
        'gender' => 'L', 'allergies' => 'Tidak ada']);
    expect(Patient::search('2b-7')->pluck('id')->all())->toContain($p->id);
});
