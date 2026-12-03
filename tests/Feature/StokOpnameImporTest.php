<?php

use App\Livewire\Modules\Stok;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Item;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockService;
use App\Support\Access;
use App\Support\BranchContext;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/*
 * Impor opname dari Excel di tab Posisi stok (3 Des 2026): format sama dengan Ekspor Excel posisi stok.
 */

beforeEach(function () {
    $this->seed();
    $this->batu = Branch::where('code', 'BTU')->firstOrFail();
    $this->malang = Branch::where('code', 'MLG')->firstOrFail();
    [$this->a, $this->b] = Item::where('is_active', true)->orderBy('id')->limit(2)->get()->all();
    $this->stock = app(StockService::class);
});

function opnameLogin(string $username, string $role, string|int $branch): void
{
    $ctx = [BranchContext::SESSION_ROLE => $role, BranchContext::SESSION_BRANCH => $branch];
    test()->actingAs(User::where('username', $username)->firstOrFail())->withSession($ctx);
    session($ctx);
    Access::flush();
}

/** File xlsx dengan baris judul seperti hasil ekspor Posisi stok. */
function opnameFile(array $rows): UploadedFile
{
    $sheet = new Spreadsheet;
    $sheet->getActiveSheet()->fromArray($rows, null, 'A1', true);
    $path = tempnam(sys_get_temp_dir(), 'opn').'.xlsx';
    (new Xlsx($sheet))->save($path);

    return UploadedFile::fake()->createWithContent('posisi-stok.xlsx', file_get_contents($path));
}

it('impor opname menyesuaikan stok sesuai stok fisik, sel kosong tidak diubah', function () {
    opnameLogin('owner', 'owner', 'all');
    $aBatu = $this->stock->available($this->a->id, $this->batu->id);
    $aMalang = $this->stock->available($this->a->id, $this->malang->id);
    $bBatu = $this->stock->available($this->b->id, $this->batu->id);

    $file = opnameFile([
        ['Kode', 'Barang', 'Kategori', 'Satuan', 'Stok '.$this->batu->shortName(), 'Stok '.$this->malang->shortName(), 'Min.', 'Nilai (Rp)'],
        [$this->a->code, $this->a->name, '', '', $aBatu + 5, null, 1, 999],
        [$this->b->code, $this->b->name, '', '', $bBatu, null, 1, 0],
        ['XX-TIDAK-ADA', 'Hantu', '', '', 3, 3, 0, 0],
    ]);

    Livewire::test(Stok::class, ['tab' => 'posisi'])
        ->call('openOpnameImport')
        ->set('opnameFile', $file)
        ->call('previewOpname')
        ->assertHasNoErrors()
        ->assertSet('opnamePreview.unchanged', 1)
        ->assertSee('XX-TIDAK-ADA')
        ->call('applyOpname')->assertHasErrors('opnameNote')
        ->set('opnameNote', 'Akhir tahun')
        ->call('applyOpname')
        ->assertHasNoErrors()
        ->assertSet('showOpnameImport', false);

    expect($this->stock->available($this->a->id, $this->batu->id))->toBe($aBatu + 5)
        ->and($this->stock->available($this->a->id, $this->malang->id))->toBe($aMalang)
        ->and($this->stock->available($this->b->id, $this->batu->id))->toBe($bBatu)
        ->and(StockMovement::where('item_id', $this->a->id)->where('type', 'penyesuaian')->latest('id')->first()->note)
        ->toBe('Opname: Akhir tahun (impor Excel)')
        ->and(AuditLog::where('action', 'stok.opname_impor')->exists())->toBeTrue();
});

it('angka tidak valid dilaporkan, cabang di luar konteks aktif diabaikan', function () {
    opnameLogin('owner', 'owner', $this->batu->id);
    $aMalang = $this->stock->available($this->a->id, $this->malang->id);

    $file = opnameFile([
        ['Kode', 'Barang', 'Stok '.$this->batu->shortName(), 'Stok '.$this->malang->shortName()],
        [$this->a->code, '', -2, $aMalang + 10],
        [$this->b->code, '', 'abc', null],
    ]);

    $c = Livewire::test(Stok::class, ['tab' => 'posisi'])
        ->set('opnameFile', $file)->call('previewOpname')->assertHasNoErrors();

    expect($c->get('opnamePreview')['changes'])->toBe([])
        ->and($c->get('opnamePreview')['issues'])->toHaveCount(2);
    expect($this->stock->available($this->a->id, $this->malang->id))->toBe($aMalang);
});

it('file tanpa kolom Kode ditolak', function () {
    opnameLogin('owner', 'owner', $this->batu->id);

    Livewire::test(Stok::class, ['tab' => 'posisi'])
        ->set('opnameFile', opnameFile([['Nama', 'Jumlah'], ['x', 1]]))
        ->call('previewOpname')->assertHasErrors('opnameFile');
});

it('Admin tanpa izin Edit Pembelian & opname tidak bisa impor opname', function () {
    opnameLogin('admin', 'admin', $this->batu->id);

    Livewire::test(Stok::class, ['tab' => 'posisi'])
        ->assertDontSee('Impor opname')
        ->call('applyOpname')->assertForbidden();
});
