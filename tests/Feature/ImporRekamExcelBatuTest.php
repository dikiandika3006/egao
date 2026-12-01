<?php

use App\Livewire\Modules\Pasien;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\PatientLegacyVisit;
use App\Models\User;
use App\Services\LegacyRekamExcelService;
use App\Support\BranchContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

beforeEach(function () {
    $this->seed();
    $this->batu = Branch::where('code', 'BTU')->first();
    $this->clinicId = $this->batu->clinic_id;
    Patient::query()->update(['medical_record_number' => DB::raw("CONCAT('T-9', id)")]);
});

/** Excel tiruan: satu sheet per huruf; nilai string ditulis sebagai teks, angka sebagai angka. */
function rekamXlsx(array $sheets): string
{
    $book = new Spreadsheet;
    $book->removeSheetByIndex(0);
    foreach ($sheets as $title => $rows) {
        $sheet = $book->createSheet();
        $sheet->setTitle($title);
        $sheet->fromArray(['No. RM', 'Nama', 'Jenis Kelamin', 'NIK', 'Alamat', 'No. Telp', 'Tanggal Terakhir Kunjungan'], null, 'A1');
        foreach ($rows as $i => $row) {
            foreach (array_values($row) as $c => $v) {
                if ($v === null) {
                    continue;
                }
                is_string($v)
                    ? $sheet->setCellValueExplicit([$c + 1, $i + 2], $v, DataType::TYPE_STRING)
                    : $sheet->setCellValueExplicit([$c + 1, $i + 2], $v, DataType::TYPE_NUMERIC);
            }
        }
    }
    $path = tempnam(sys_get_temp_dir(), 'rekam').'.xlsx';
    (new Xlsx($book))->save($path);

    return $path;
}

/** Jalankan file SQL per pernyataan (tanpa START TRANSACTION/COMMIT agar tetap di transaksi test). */
function jalankanSql(string $sql): void
{
    foreach (explode("\n", $sql) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '--') || in_array($line, ['START TRANSACTION;', 'COMMIT;'], true)) {
            continue;
        }
        DB::unprepared($line);
    }
}

function pasien(array $data): Patient
{
    return Patient::create($data + ['clinic_id' => test()->clinicId, 'gender' => 'P', 'allergies' => 'Tidak ada']);
}

it('menyusun SQL yang melengkapi pasien lama, mengganti RM MR, memberi nomor baru, dan mencatat kunjungan lama', function () {
    $lama = pasien(['medical_record_number' => 'A-001', 'name' => 'Dimas Pratamaa', 'phone' => null, 'nik' => null]);
    $berisi = pasien(['medical_record_number' => 'A-002', 'name' => 'Budi Contoh', 'phone' => '081111111111']);
    $mr = pasien(['medical_record_number' => 'MR000003', 'name' => 'Rani Kusuma', 'nik' => '3500000000000022']);
    $asli = pasien(['medical_record_number' => 'A-004', 'name' => 'Pasien Uji']);

    $file = rekamXlsx([
        'A' => [
            ['A-001', 'Dimas Pratama', 'L', '3.500.000.000.000.011.', 'Jl. Contoh 1', 8120000001, 44673, '5 nov 23', '10 juul 25', 'cabut 2025'],
            ['A-002', 'Budi Contoh', 'L', null, 'Batu', '085222222222', 44690],
            ['A-004', 'Uji Nomor Baru', 'P', 3500000000000000, 'Batu', '62812 0000 0033', 44700],
            ['A-005', 'Cici Baru', ' ', null, null, 45002, 45010],
        ],
        'N' => [
            ['N-038', 'Rani Kusuma Wardhani', 'P', '3500000000000022', 'Contoh', '081200000022', 44800],
        ],
    ]);

    $hasil = app(LegacyRekamExcelService::class)->build($file, $this->clinicId, 'BTU', 'excel-batu', Carbon::parse('2026-12-01'));
    jalankanSql($hasil['sql']);
    jalankanSql($hasil['sql']); // dijalankan ulang tidak menggandakan apa pun

    $lama->refresh()->makeVisible(['phone', 'nik']);
    expect($lama->name)->toBe('Dimas Pratamaa') // ejaan beda: nama aplikasi tidak diubah
        ->and($lama->phone)->toBe('08120000001')
        ->and($lama->nik)->toBe('3500000000000011')
        ->and($lama->legacyVisits()->pluck('visit_date')->map->format('Y-m-d')->all())
        ->toBe(['2022-04-22', '2023-11-05', '2025-07-10']);

    expect($berisi->refresh()->makeVisible('phone')->phone)->toBe('081111111111'); // yang sudah terisi tidak ditimpa

    expect($mr->refresh()->medical_record_number)->toBe('N-038')
        ->and($mr->name)->toBe('Rani Kusuma')
        ->and($mr->legacyVisits()->count())->toBe(1);

    // RM bentrok dengan pasien sungguhan → pasien Excel dapat nomor berikutnya; pasien lama tidak berubah.
    expect($asli->refresh()->name)->toBe('Pasien Uji')
        ->and($asli->legacyVisits()->count())->toBe(0);
    $ayu = Patient::where('name', 'Uji Nomor Baru')->first()->makeVisible(['phone', 'nik']);
    expect($ayu->medical_record_number)->toBe('A-006')
        ->and($ayu->phone)->toBe('081200000033')
        ->and($ayu->nik)->toBeNull() // NIK angka terpotong ditolak
        ->and($ayu->registration_paid)->toBeTrue();

    // Kolom telp berisi tanggal → masuk kunjungan, telp kosong.
    $cici = Patient::where('name', 'Cici Baru')->first()->makeVisible('phone');
    expect($cici->medical_record_number)->toBe('A-005')
        ->and($cici->phone)->toBeNull()
        ->and($cici->legacyVisits()->count())->toBe(2)
        ->and($cici->legacyVisits()->first()->branch_id)->toBe($this->batu->id);

    expect(Patient::where('name', 'Uji Nomor Baru')->count())->toBe(1)
        ->and(PatientLegacyVisit::count())->toBe(8)
        ->and(DB::table('audit_logs')->where('action', 'patient.imported')->count())->toBe(1);

    $status = collect($hasil['report'])->pluck(3);
    expect($status)->toContain('Ejaan beda (tidak diubah)', 'No. RM diganti', 'Pasien baru, nomor baru', 'NIK dilewati', 'Tanggal dilewati');
});

it('membaca tanggal teks berbahasa Indonesia dan salah ketik', function (string $teks, ?string $hasil) {
    $d = app(LegacyRekamExcelService::class)->parseDate($teks);
    expect($d?->format('Y-m-d'))->toBe($hasil);
})->with([
    ['5 nov 23', '2023-11-05'], ['18-Spt-24', '2024-09-18'], ['10 juul 25', '2025-07-10'], ['1 agust 26', '2026-08-01'],
    ['17 des 23`', '2023-12-17'], ['12/03/2024', '2024-03-12'], ['24-Augt', null], ['cabut gigi 2025', null],
]);

it('menampilkan kunjungan lama di detail pasien', function () {
    $p = pasien(['medical_record_number' => 'A-001', 'name' => 'Contoh Lama']);
    PatientLegacyVisit::create(['patient_id' => $p->id, 'branch_id' => $this->batu->id, 'visit_date' => '2023-11-05', 'source' => 'excel-batu']);

    test()->actingAs(User::where('username', 'admin')->firstOrFail());
    session([BranchContext::SESSION_ROLE => 'admin', BranchContext::SESSION_BRANCH => $this->batu->id]);

    Livewire::test(Pasien::class)->call('open', $p->id)
        ->assertSee('Kunjungan lama')
        ->assertSee('5 Nov 2023');
});
