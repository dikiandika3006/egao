<?php

/**
 * Menu Laporan analisa (grafik): pemasukan per minggu/bulan/tahun per cabang, top 10 tindakan, kas, metode, dokter.
 */

use App\Livewire\Modules\LaporanAnalisa;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\User;
use App\Support\AnalyticsReport;
use App\Support\BranchContext;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed();
    $this->travelTo(Carbon::create(2031, 7, 20, 10));
    $this->batu = Branch::where('code', 'BTU')->first();
    $this->malang = Branch::where('code', 'MLG')->first();
    $this->doctor = Doctor::first();
    $this->patient = Patient::create([
        'clinic_id' => $this->batu->clinic_id, 'branch_id' => $this->batu->id, 'medical_record_number' => 'AN-1',
        'name' => 'Pasien Analisa', 'gender' => 'P', 'phone' => '081200000001', 'allergies' => 'Tidak ada',
    ]);

    test()->actingAs(User::where('username', 'owner')->firstOrFail());
    session([BranchContext::SESSION_ROLE => 'owner', BranchContext::SESSION_BRANCH => BranchContext::ALL]);
});

/** Tagihan lunas berisi satu tindakan + satu pembayaran pada waktu $at. */
function analisaBayar(Branch $branch, string $at, int $amount, string $name = 'Scaling', string $method = 'tunai', int $qty = 1): Invoice
{
    $invoice = Invoice::create([
        'patient_id' => test()->patient->id, 'branch_id' => $branch->id, 'subtotal' => $amount, 'discount' => 0,
        'total' => $amount, 'paid' => $amount, 'status' => Invoice::STATUS_PAID, 'paid_at' => Carbon::parse($at),
    ]);
    InvoiceItem::create([
        'invoice_id' => $invoice->id, 'doctor_id' => test()->doctor->id, 'name' => $name,
        'quantity' => $qty, 'unit_price' => intdiv($amount, $qty), 'amount' => $amount,
    ]);
    Payment::create(['invoice_id' => $invoice->id, 'method' => $method, 'amount' => $amount, 'paid_at' => Carbon::parse($at)]);

    return $invoice;
}

function analisa(string $from, string $to, string $scale, ?Branch $only = null): array
{
    $branches = Branch::query()->when($only, fn ($q) => $q->whereKey($only->id))->orderBy('id')->get()->keyBy('id');

    return AnalyticsReport::build($branches, Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay(), $scale);
}

it('menjumlah pemasukan per bulan per cabang, bulan kosong tetap nol', function () {
    analisaBayar(test()->batu, '2031-03-05 10:00', 100_000);
    analisaBayar(test()->batu, '2031-03-28 10:00', 50_000);
    analisaBayar(test()->malang, '2031-03-10 10:00', 200_000);
    analisaBayar(test()->malang, '2031-05-02 10:00', 70_000);
    analisaBayar(test()->batu, '2031-06-01 10:00', 999_000); // di luar rentang

    $a = analisa('2031-03-01', '2031-05-31', 'bulan');

    expect($a['series']->pluck('key')->all())->toBe(['2031-03', '2031-04', '2031-05'])
        ->and($a['series']->pluck('in')->all())->toBe([350_000, 0, 70_000])
        ->and($a['series'][0]['branches'])->toBe([test()->batu->id => 150_000, test()->malang->id => 200_000])
        ->and($a['kpi']['in'])->toBe(420_000)
        ->and($a['kpi']['best']['key'])->toBe('2031-03');

    // Satu cabang saja.
    $malang = analisa('2031-03-01', '2031-05-31', 'bulan', test()->malang);
    expect($malang['series']->pluck('in')->all())->toBe([200_000, 0, 70_000])
        ->and($malang['branches']->first()['color'])->toBe(AnalyticsReport::BRANCH_COLORS[1]);
});

it('skala mingguan memakai minggu Senin–Minggu dan tahunan per tahun', function () {
    analisaBayar(test()->batu, '2031-06-29 10:00', 10_000); // Minggu → minggu mulai Senin 23 Jun
    analisaBayar(test()->batu, '2031-06-30 10:00', 20_000); // Senin 30 Jun
    analisaBayar(test()->batu, '2030-12-31 10:00', 5_000);

    $week = analisa('2031-06-23', '2031-07-06', 'minggu');
    expect($week['series']->pluck('key')->all())->toBe(['2031-06-23', '2031-06-30'])
        ->and($week['series']->pluck('in')->all())->toBe([10_000, 20_000]);

    $year = analisa('2030-01-01', '2031-07-20', 'tahun');
    expect($year['series']->pluck('key')->all())->toBe(['2030', '2031'])
        ->and($year['series']->pluck('in')->all())->toBe([5_000, 30_000]);
});

it('top tindakan maksimal 10, terurut dari pemasukan terbesar, beserta metode, dokter, dan kas', function () {
    foreach (range(1, 12) as $n) {
        analisaBayar(test()->batu, '2031-07-0'.($n % 9 + 1).' 10:00', $n * 10_000, 'Tindakan '.$n, $n % 2 ? 'tunai' : 'qris');
    }
    Expense::create(['branch_id' => test()->batu->id, 'expense_category_id' => ExpenseCategory::first()->id, 'date' => '2031-07-03', 'amount' => 100_000, 'description' => 'Listrik']);

    $a = analisa('2031-07-01', '2031-07-31', 'bulan');

    expect($a['procedures'])->toHaveCount(10)
        ->and($a['procedures'][0]['name'])->toBe('Tindakan 12')
        ->and($a['procedures'][9]['name'])->toBe('Tindakan 3')
        ->and($a['procedure_kinds'])->toBe(12)
        ->and($a['procedure_total'])->toBe(780_000)
        ->and($a['methods']->pluck('key')->all())->toBe(['tunai', 'qris'])
        ->and($a['doctors'][0]['total'])->toBe(780_000)
        ->and($a['kpi']['out'])->toBe(100_000)
        ->and($a['kpi']['net'])->toBe(680_000);
});

it('membandingkan dengan periode sebelumnya yang sama panjang', function () {
    analisaBayar(test()->batu, '2031-05-15 10:00', 100_000); // periode sebelumnya
    analisaBayar(test()->batu, '2031-06-15 10:00', 150_000);

    $a = analisa('2031-06-01', '2031-06-30', 'bulan');

    expect($a['kpi']['prev_in'])->toBe(100_000)
        ->and($a['kpi']['change'])->toBe(50.0);
});

it('rentang dibatasi maksimal 5 tahun dan default 12 bulan terakhir', function () {
    [$from, $to] = AnalyticsReport::range('2020-01-01', '2031-07-20');
    expect($to->toDateString())->toBe('2024-12-31');

    [$from] = AnalyticsReport::range('', '');
    expect($from->toDateString())->toBe('2030-08-01');
});

it('menampilkan menu Laporan analisa untuk Owner dan merender grafik', function () {
    analisaBayar(test()->batu, '2031-07-05 10:00', 100_000);

    $this->get(route('laporan-analisa'))->assertOk()->assertSee('Laporan analisa')->assertSee('Pemasukan bulanan per cabang');

    Livewire::test(LaporanAnalisa::class)
        ->call('setScale', 'minggu')->assertSet('scale', 'minggu')
        ->call('setScale', 'ngawur')->assertSet('scale', 'bulan')
        ->call('preset', '3-tahun')->assertSet('scale', 'tahun')->assertSet('from', '2029-01-01')
        ->assertSee('10 tindakan dengan pemasukan terbesar');
});

it('menu Laporan analisa tertutup untuk Admin', function () {
    test()->actingAs(User::where('username', 'admin')->firstOrFail());
    session([BranchContext::SESSION_ROLE => 'admin', BranchContext::SESSION_BRANCH => test()->batu->id]);

    $this->get(route('laporan-analisa'))->assertForbidden();
});
