<?php

namespace App\Livewire\Modules;

use App\Exports\ArrayExport;
use App\Livewire\Concerns\ModulePage;
use App\Livewire\Concerns\PicksBranch;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Services\StockService;
use App\Support\Access;
use App\Support\BranchContext;
use App\Support\Navigation;
use App\Support\Report;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Stok obat, bahan & alat (permintaan klien poin 5 & 8).
 * Tab: Barang · Posisi · Kartu stok · Mutasi · Pembelian · Pemakaian & opname · Laporan jual-beli.
 * Tiap tab punya menu (izin) sendiri di grup "Manajemen stok" (lihat TAB_MENUS).
 */
class Stok extends Component
{
    use ModulePage, PicksBranch, WithFileUploads;

    public const MENU = 'stok';

    /** Boleh tanpa izin Edit (lihat ModulePage). */
    public const READ_ACTIONS = ['setTab', 'export', 'exportPosition', 'cancelPurchaseEdit', 'closeCancelPurchase'];

    /** Aksi master barang mengikuti izin menu "Master barang". */
    private const ITEM_ACTIONS = ['newItem', 'editItem', 'saveItem', 'askDeleteItem', 'closeDeleteItem', 'deleteItem'];

    protected function menuKey(?string $method = null): string
    {
        if ($method !== null) {
            return match (true) {
                in_array($method, self::ITEM_ACTIONS, true) => 'master-barang',
                $method === 'export' => 'laporan-stok',
                $method === 'exportPosition' => 'posisi-stok',
                default => 'stok', // pembelian & opname
            };
        }

        return self::TAB_MENUS[$this->tab] ?? 'stok';
    }

    /** Tab yang izinnya Lihat menu pemiliknya. */
    private function tabs(): array
    {
        return array_filter(
            self::TABS,
            fn ($k) => Access::can(self::TAB_MENUS[$k], 'lihat'),
            ARRAY_FILTER_USE_KEY,
        );
    }

    public const TABS = [
        'barang' => 'Barang', 'posisi' => 'Posisi stok', 'kartu' => 'Kartu stok',
        'pembelian' => 'Pembelian', 'pakai' => 'Pemakaian & opname', 'laporan' => 'Laporan jual-beli',
    ];

    /** Tab lama yang digabung: Mutasi stok kini bagian Kartu stok (tanpa barang dipilih = semua mutasi). */
    public const TAB_ALIASES = ['mutasi' => 'kartu'];

    /** Tab → key menu Navigation (izin lihat/edit/keuangan). */
    public const TAB_MENUS = [
        'barang' => 'master-barang', 'posisi' => 'posisi-stok', 'kartu' => 'kartu-stok',
        'pembelian' => 'stok', 'pakai' => 'stok', 'laporan' => 'laporan-stok',
    ];

    #[Url(except: 'barang')]
    public string $tab = 'barang';

    #[Url(as: 'kategori', except: '')]
    public string $category = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'dari', except: '')]
    public string $from = '';

    #[Url(as: 'sampai', except: '')]
    public string $to = '';

    /** Kartu stok: barang & cabang yang dilihat. */
    #[Url(as: 'barang', except: '')]
    public string $cardItem = '';

    #[Url(as: 'cabang', except: '')]
    public string $cardBranch = '';

    // Form barang
    public bool $showItemForm = false;

    public ?int $editingId = null;

    public array $itemForm = [];

    /** Barang yang akan dihapus (konfirmasi / peringatan sudah dipakai). */
    public ?int $deletingItemId = null;

    // Form pembelian
    public array $purchase = [];

    /** Pembelian yang sedang diubah (null = catat baru). */
    public ?int $editingPurchaseId = null;

    /** Pembelian yang akan dibatalkan + alasannya. */
    public ?int $cancellingPurchaseId = null;

    public string $cancelReason = '';

    // Form pemakaian / opname
    public array $usage = ['item_id' => '', 'mode' => 'pakai', 'quantity' => '', 'note' => ''];

    // Impor opname dari Excel (format = hasil ekspor Posisi stok)
    public bool $showOpnameImport = false;

    public $opnameFile = null;

    /** @var array{changes:list<array>, issues:list<string>, unchanged:int}|null */
    public ?array $opnamePreview = null;

    public string $opnameNote = '';

    public function mount(): void
    {
        $this->from = $this->from ?: now()->startOfMonth()->toDateString();
        $this->to = $this->to ?: today()->toDateString();
        $this->resetItem();
        $this->resetPurchase();
    }

    public function setTab(string $tab): void
    {
        $tab = self::TAB_ALIASES[$tab] ?? $tab;
        abort_unless(array_key_exists($tab, $this->tabs()), 404);
        $this->tab = $tab;
        $this->resetErrorBag();
    }

    private function items()
    {
        return Item::where('clinic_id', $this->clinicId());
    }

    // ── Barang ──────────────────────────────────────────────────────

    private function resetItem(): void
    {
        $this->itemForm = ['code' => '', 'name' => '', 'category' => 'obat', 'unit' => 'tablet', 'buy_price' => null, 'sell_price' => null, 'margin_percent' => '', 'sellable' => true, 'min_stock' => 0, 'is_active' => true];
        $this->editingId = null;
    }

    public function newItem(): void
    {
        $this->resetItem();
        $this->resetErrorBag();
        $this->showItemForm = true;
    }

    public function editItem(int $id): void
    {
        $i = $this->items()->findOrFail($id);
        $this->editingId = $i->id;
        $this->deletingItemId = null;
        $this->itemForm = [
            'code' => $i->code, 'name' => $i->name, 'category' => $i->category, 'unit' => $i->unit,
            'buy_price' => (int) $i->buy_price, 'sell_price' => $i->sell_price !== null ? (int) $i->sell_price : null,
            'margin_percent' => $i->margin_percent !== null ? (string) (float) $i->margin_percent : '',
            'sellable' => $i->sell_price !== null, 'min_stock' => $i->min_stock, 'is_active' => $i->is_active,
        ];
        $this->resetErrorBag();
        $this->showItemForm = true;
    }

    public function saveItem(): void
    {
        $data = $this->validate([
            'itemForm.code' => ['required', 'string', 'max:20', Rule::unique('items', 'code')->where('clinic_id', $this->clinicId())->ignore($this->editingId)],
            'itemForm.name' => ['required', 'string', 'max:255'],
            'itemForm.category' => ['required', Rule::in(array_keys(Item::CATEGORIES))],
            'itemForm.unit' => ['required', 'string', 'max:20'],
            'itemForm.buy_price' => ['nullable', 'integer', 'min:0'],
            'itemForm.sellable' => ['boolean'],
            'itemForm.margin_percent' => ['nullable', 'numeric', 'between:0,1000'],
            'itemForm.sell_price' => [Rule::requiredIf((bool) $this->itemForm['sellable']), 'nullable', 'integer', 'min:0'],
            'itemForm.min_stock' => ['required', 'integer', 'min:0', 'max:100000'],
            'itemForm.is_active' => ['boolean'],
        ], attributes: [
            'itemForm.code' => 'kode', 'itemForm.name' => 'nama', 'itemForm.unit' => 'satuan', 'itemForm.buy_price' => 'harga beli',
            'itemForm.sell_price' => 'harga jual', 'itemForm.min_stock' => 'stok minimum', 'itemForm.margin_percent' => 'margin',
        ])['itemForm'];

        $item = $this->editingId ? $this->items()->findOrFail($this->editingId) : new Item(['clinic_id' => $this->clinicId()]);
        $item->fill([
            'code' => strtoupper($data['code']), 'name' => $data['name'], 'category' => $data['category'], 'unit' => $data['unit'],
            'buy_price' => (int) ($data['buy_price'] ?? 0), 'sell_price' => $data['sellable'] ? (int) $data['sell_price'] : null,
            'margin_percent' => ($data['margin_percent'] ?? '') === '' ? null : $data['margin_percent'],
            'min_stock' => (int) $data['min_stock'], 'is_active' => (bool) $data['is_active'],
        ])->save();

        AuditLog::record($this->editingId ? 'stok.barang.updated' : 'stok.barang.created', $item, $item->only(['code', 'sell_price', 'buy_price']));
        $this->showItemForm = false;
        $this->toast('Barang tersimpan.');
    }

    /**
     * Tempat barang sudah dipakai; barang yang dipakai tidak boleh dihapus (cukup dinonaktifkan).
     *
     * @return list<string>
     */
    public static function itemUsages(Item $item): array
    {
        $count = fn (string $table) => DB::table($table)->where('item_id', $item->id)->count();
        $usages = [];

        if ($n = (int) DB::table('item_stocks')->where('item_id', $item->id)->where('quantity', '!=', 0)->count()) {
            $usages[] = "Stok masih ada di {$n} cabang";
        }
        foreach ([
            'stock_movements' => 'mutasi stok (kartu stok)',
            'purchase_items' => 'baris pembelian',
            'invoice_items' => 'baris tagihan / kwitansi kasir',
            'prescriptions' => 'resep rekam medis',
            'procedure_materials' => 'resep bahan tindakan',
        ] as $table => $label) {
            if ($n = $count($table)) {
                $usages[] = "{$n} {$label}";
            }
        }

        return $usages;
    }

    public function askDeleteItem(int $id): void
    {
        $this->deletingItemId = $this->items()->findOrFail($id)->id;
    }

    public function closeDeleteItem(): void
    {
        $this->deletingItemId = null;
    }

    public function deleteItem(): void
    {
        $item = $this->items()->findOrFail($this->deletingItemId);
        if ($usages = static::itemUsages($item)) {
            $this->addError('deleteItem', 'Barang tidak bisa dihapus karena sudah dipakai: '.implode(', ', $usages).'.');

            return;
        }

        DB::transaction(function () use ($item) {
            DB::table('item_stocks')->where('item_id', $item->id)->delete();
            DB::table('item_usage_balances')->where('item_id', $item->id)->delete();
            $item->delete();
        });
        AuditLog::record('stok.barang.deleted', null, $item->only(['id', 'code', 'name']));
        $this->deletingItemId = null;
        $this->toast("Barang {$item->name} dihapus.");
    }

    /** Saran harga jual = harga beli × (1 + margin barang, atau margin bawaan), dibulatkan ke atas Rp500. */
    public static function suggestedPrice(int $buyPrice, ?float $margin): int
    {
        $margin ??= \App\Support\Settings::float('default_margin_percent');

        return (int) (ceil($buyPrice * (1 + $margin / 100) / 500) * 500);
    }

    public function applySuggestedPrice(): void
    {
        $margin = ($this->itemForm['margin_percent'] ?? '') === '' ? null : (float) str_replace(',', '.', (string) $this->itemForm['margin_percent']);
        $this->itemForm['sell_price'] = static::suggestedPrice((int) ($this->itemForm['buy_price'] ?? 0), $margin);
    }

    // ── Pembelian ───────────────────────────────────────────────────

    /** Pembelian di cabang yang boleh diakses. */
    private function purchaseQuery(BranchContext $context)
    {
        $branchIds = $context->id() ? [$context->id()] : $context->options()->pluck('id')->all();

        return Purchase::whereIn('branch_id', $branchIds);
    }

    public function editPurchase(int $id, BranchContext $context): void
    {
        $p = $this->purchaseQuery($context)->with('items')->findOrFail($id);
        $this->resetValidation();
        $this->editingPurchaseId = $p->id;
        $this->branchPick = (string) $p->branch_id;
        $this->purchase = [
            'date' => $p->date->toDateString(),
            'supplier' => (string) $p->supplier,
            'reference' => (string) $p->reference,
            'lines' => $p->items->map(fn ($l) => ['item_id' => (string) $l->item_id, 'quantity' => (int) $l->quantity, 'unit_cost' => (int) $l->unit_cost])->values()->all(),
        ];
    }

    public function cancelPurchaseEdit(): void
    {
        $this->resetValidation();
        $this->resetPurchase();
    }

    public function askCancelPurchase(int $id, BranchContext $context): void
    {
        $this->cancellingPurchaseId = $this->purchaseQuery($context)->findOrFail($id)->id;
        $this->cancelReason = '';
        $this->resetValidation();
    }

    public function closeCancelPurchase(): void
    {
        $this->cancellingPurchaseId = null;
        $this->resetValidation();
    }

    public function confirmCancelPurchase(BranchContext $context, StockService $stock): void
    {
        $this->validate(['cancelReason' => ['required', 'string', 'min:5', 'max:255']], attributes: ['cancelReason' => 'alasan']);
        $p = $this->purchaseQuery($context)->findOrFail($this->cancellingPurchaseId);

        $stock->cancelPurchase($p, $this->cancelReason);

        if ($this->editingPurchaseId === $p->id) {
            $this->resetPurchase();
        }
        $this->cancellingPurchaseId = null;
        $this->toast('Pembelian dibatalkan: stok dikurangi dan pengeluarannya dihapus.');
    }

    private function resetPurchase(): void
    {
        $this->editingPurchaseId = null;
        $this->purchase =['date' => today()->toDateString(), 'supplier' => '', 'reference' => '', 'lines' => [['item_id' => '', 'quantity' => 1, 'unit_cost' => null]]];
    }

    public function addLine(): void
    {
        $this->purchase['lines'][] = ['item_id' => '', 'quantity' => 1, 'unit_cost' => null];
    }

    public function removeLine(int $i): void
    {
        unset($this->purchase['lines'][$i]);
        $this->purchase['lines'] = array_values($this->purchase['lines']) ?: [['item_id' => '', 'quantity' => 1, 'unit_cost' => null]];
    }

    /** Pilih barang → harga beli terakhir terisi otomatis. */
    public function updatedPurchase($value, string $key): void
    {
        if (preg_match('/^lines\.(\d+)\.item_id$/', $key, $m) && filled($value)) {
            $last = $this->items()->whereKey((int) $value)->value('buy_price');
            if ($last && blank($this->purchase['lines'][$m[1]]['unit_cost'] ?? null)) {
                $this->purchase['lines'][$m[1]]['unit_cost'] = (int) $last;
            }
        }
    }

    public function savePurchase(BranchContext $context, StockService $stock): void
    {
        $branchId = $this->targetBranch($context);

        $data = $this->validate([
            'purchase.date' => ['required', 'date', 'before_or_equal:today'],
            'purchase.supplier' => ['nullable', 'string', 'max:255'],
            'purchase.reference' => ['nullable', 'string', 'max:50'],
            'purchase.lines' => ['required', 'array', 'min:1'],
            'purchase.lines.*.item_id' => ['required', Rule::exists('items', 'id')->where('clinic_id', $this->clinicId())],
            'purchase.lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'purchase.lines.*.unit_cost' => ['required', 'integer', 'min:0', 'max:1000000000'],
        ], attributes: [
            'purchase.date' => 'tanggal', 'purchase.lines.*.item_id' => 'barang', 'purchase.lines.*.quantity' => 'jumlah', 'purchase.lines.*.unit_cost' => 'harga beli',
        ])['purchase'];

        if ($this->editingPurchaseId) {
            $p = $stock->updatePurchase(
                $this->purchaseQuery($context)->findOrFail($this->editingPurchaseId),
                $branchId, Carbon::parse($data['date']), $data['supplier'] ?: null, $data['reference'] ?: null, $data['lines'],
            );
            $this->resetPurchase();
            $this->toast('Pembelian diperbarui: stok dan pengeluaran '.\App\Support\Format::rupiah($p->total).' ikut disesuaikan.');

            return;
        }

        $p = $stock->purchase($this->clinicId(), $branchId, Carbon::parse($data['date']), $data['supplier'] ?: null, $data['reference'] ?: null, $data['lines']);

        $this->resetPurchase();
        $this->toast('Pembelian tersimpan: stok bertambah dan pengeluaran '.\App\Support\Format::rupiah($p->total).' tercatat.');
    }

    // ── Pemakaian & opname ──────────────────────────────────────────

    public function saveUsage(BranchContext $context, StockService $stock): void
    {
        $branchId = $this->targetBranch($context);

        $data = $this->validate([
            'usage.item_id' => ['required', Rule::exists('items', 'id')->where('clinic_id', $this->clinicId())],
            'usage.mode' => ['required', Rule::in(['pakai', 'opname'])],
            'usage.quantity' => ['required', 'integer', 'min:'.($this->usage['mode'] === 'opname' ? 0 : 1), 'max:100000'],
            'usage.note' => [Rule::requiredIf($this->usage['mode'] === 'opname'), 'nullable', 'string', 'max:255'],
        ], attributes: ['usage.item_id' => 'barang', 'usage.quantity' => 'jumlah', 'usage.note' => 'keterangan'])['usage'];

        $current = $stock->available((int) $data['item_id'], $branchId);
        $qty = (int) $data['quantity'];

        if ($data['mode'] === 'pakai') {
            $stock->move((int) $data['item_id'], $branchId, -$qty, 'pakai', ['note' => $data['note'] ?: 'Pemakaian klinik']);
            $msg = "Pemakaian {$qty} dicatat.";
        } else {
            $delta = $qty - $current;
            if ($delta === 0) {
                $this->toast('Stok fisik sama dengan sistem, tidak ada perubahan.');

                return;
            }
            $stock->move((int) $data['item_id'], $branchId, $delta, 'penyesuaian', ['note' => 'Opname: '.$data['note']], allowNegative: true);
            $msg = 'Stok disesuaikan '.($delta > 0 ? '+' : '').$delta.'.';
        }

        AuditLog::record('stok.'.$data['mode'], null, ['item_id' => (int) $data['item_id'], 'qty' => $qty, 'before' => $current]);
        $this->usage = ['item_id' => '', 'mode' => $data['mode'], 'quantity' => '', 'note' => ''];
        $this->toast($msg);
    }

    // ── Laporan jual-beli ───────────────────────────────────────────

    /** Per barang: beli (qty & nilai), jual (qty, omzet, HPP, laba kotor), pakai. */
    private function report(BranchContext $context): array
    {
        [$from, $to] = Report::range($this->from, $this->to);
        $branchIds = $context->id() ? [$context->id()] : $context->options()->pluck('id')->all();

        $moves = StockMovement::whereIn('branch_id', $branchIds)
            ->whereBetween('occurred_at', [$from, $to])
            ->whereHas('item', fn ($q) => $q->where('clinic_id', $this->clinicId()))
            ->with('item')->get();

        $rows = $moves->groupBy('item_id')->map(function (Collection $g) {
            $sold = $g->whereIn('type', ['jual', 'batal_jual']);
            $soldQty = -$sold->sum('quantity');
            $revenue = (int) $sold->sum(fn ($m) => -$m->quantity * (int) $m->unit_price);
            $cogs = (int) $sold->sum(fn ($m) => -$m->quantity * (int) $m->unit_cost);
            $in = $g->where('type', 'masuk');
            $used = $g->where('type', 'pakai');

            return [
                'item' => $g->first()->item,
                'buy_qty' => (int) $in->sum('quantity'),
                'buy_value' => (int) $in->sum(fn ($m) => $m->quantity * $m->unit_cost),
                'sell_qty' => (int) $soldQty,
                'revenue' => $revenue,
                'cogs' => $cogs,
                'profit' => $revenue - $cogs,
                'use_qty' => (int) -$used->sum('quantity'),
                'use_value' => (int) $used->sum(fn ($m) => -$m->quantity * $m->unit_cost),
            ];
        })->sortBy(fn ($r) => $r['item']->name)->values();

        return ['from' => $from, 'to' => $to, 'rows' => $rows, 'totals' => [
            'buy_value' => $rows->sum('buy_value'), 'revenue' => $rows->sum('revenue'), 'cogs' => $rows->sum('cogs'),
            'profit' => $rows->sum('profit'), 'use_value' => $rows->sum('use_value'),
        ]];
    }

    public function export(BranchContext $context)
    {
        abort_unless(Access::can('laporan-stok', 'lihat'), 403);
        $r = $this->report($context);
        $rows = $r['rows']->map(fn ($x) => [
            $x['item']->code, $x['item']->name, Item::CATEGORIES[$x['item']->category] ?? $x['item']->category, $x['item']->unit,
            $x['buy_qty'], $x['buy_value'], $x['sell_qty'], $x['revenue'], $x['cogs'], $x['profit'], $x['use_qty'], $x['use_value'],
        ])->all();
        $rows[] = ['TOTAL', '', '', '', '', $r['totals']['buy_value'], '', $r['totals']['revenue'], $r['totals']['cogs'], $r['totals']['profit'], '', $r['totals']['use_value']];

        return Excel::download(
            new ArrayExport(['Kode', 'Barang', 'Kategori', 'Satuan', 'Beli (qty)', 'Beli (Rp)', 'Jual (qty)', 'Penjualan (Rp)', 'HPP (Rp)', 'Laba kotor (Rp)', 'Pakai (qty)', 'Pakai (Rp)'], $rows, 'Jual-beli'),
            sprintf('laporan-stok-%s-%s_%s.xlsx', str($context->label())->slug(), $r['from']->format('Ymd'), $r['to']->format('Ymd')),
        );
    }

    // ── Posisi stok & kartu stok ────────────────────────────────────

    /** Status posisi: habis (≤ 0), menipis (≤ minimum), aman. */
    public static function positionStatus(int $qty, int $min): string
    {
        return $qty <= 0 ? 'habis' : ($min > 0 && $qty <= $min ? 'menipis' : 'aman');
    }

    public function exportPosition(BranchContext $context)
    {
        abort_unless(Access::can('posisi-stok', 'lihat'), 403);
        $withValue = Access::can('posisi-stok', 'keuangan');
        $branches = $context->id() ? $context->options()->where('id', $context->id()) : $context->options();
        $items = $this->items()->where('is_active', true)
            ->with(['stocks' => fn ($q) => $q->whereIn('branch_id', $branches->pluck('id'))])
            ->orderBy('category')->orderBy('name')->get();

        $head = ['Kode', 'Barang', 'Kategori', 'Satuan', ...$branches->map(fn ($b) => 'Stok '.$b->shortName())->all(), 'Min.'];
        if ($withValue) {
            $head[] = 'Nilai (Rp)';
        }
        $rows = $items->map(function (Item $i) use ($branches, $withValue) {
            $row = [$i->code, $i->name, Item::CATEGORIES[$i->category] ?? $i->category, $i->unit,
                ...$branches->map(fn ($b) => $i->stockAt($b->id))->all(), $i->min_stock];
            if ($withValue) {
                $row[] = (int) $i->stocks->sum(fn ($s) => max(0, $s->quantity) * $s->avg_cost);
            }

            return $row;
        })->all();

        return Excel::download(new ArrayExport($head, $rows, 'Posisi stok'),
            sprintf('posisi-stok-%s-%s.xlsx', str($context->label())->slug(), today()->format('Ymd')));
    }

    // ── Impor opname dari Excel (tab Posisi stok) ───────────────────

    public function openOpnameImport(): void
    {
        $this->resetValidation();
        $this->reset('opnameFile', 'opnamePreview', 'opnameNote');
        $this->showOpnameImport = true;
    }

    public function closeOpnameImport(): void
    {
        $this->reset('opnameFile', 'opnamePreview', 'opnameNote', 'showOpnameImport');
    }

    /** Baca file hasil ekspor Posisi stok yang angkanya sudah diganti stok fisik, lalu tampilkan pratinjau selisih. */
    public function previewOpname(BranchContext $context, StockService $stock): void
    {
        $this->validate(['opnameFile' => ['required', 'file', 'max:5120']], attributes: ['opnameFile' => 'file Excel']);

        // Ekstensi dicek manual: xlsx sering terbaca sebagai application/zip oleh aturan mimes.
        $ext = strtolower($this->opnameFile->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx', 'xls'], true)) {
            $this->addError('opnameFile', 'File harus Excel (.xlsx atau .xls).');

            return;
        }

        // File unggahan bernama acak tanpa ekstensi; salin ke path berekstensi agar pembaca Excel mengenalinya.
        $local = tempnam(sys_get_temp_dir(), 'opname').'.'.$ext;
        copy($this->opnameFile->getRealPath(), $local);
        try {
            $rows = IOFactory::load($local)->getActiveSheet()->toArray(null, false, false, false);
        } catch (\Throwable) {
            $this->addError('opnameFile', 'File Excel tidak bisa dibaca.');

            return;
        } finally {
            @unlink($local);
        }

        $result = $this->parseOpname($rows, $context, $stock);
        if (is_string($result)) {
            $this->addError('opnameFile', $result);

            return;
        }

        $this->opnamePreview = $result;
    }

    /**
     * Cocokkan baris lewat Kode dan kolom "Stok <cabang>" ke cabang yang boleh diakses. Sel kosong = tidak diubah.
     *
     * @param  list<list<mixed>>  $rows
     * @return array{changes:list<array>, issues:list<string>, unchanged:int}|string  string = galat format file
     */
    private function parseOpname(array $rows, BranchContext $context, StockService $stock): array|string
    {
        $headIndex = null;
        foreach (array_slice($rows, 0, 10, true) as $i => $r) {
            if (in_array('kode', array_map(fn ($c) => strtolower(trim((string) $c)), $r), true)) {
                $headIndex = $i;
                break;
            }
        }
        if ($headIndex === null) {
            return 'Kolom "Kode" tidak ditemukan. Pakai file hasil Ekspor Excel di Posisi stok.';
        }

        $branches = $context->id() ? $context->options()->where('id', $context->id()) : $context->options();
        $codeCol = null;
        $branchCols = [];
        foreach ($rows[$headIndex] as $col => $h) {
            $h = trim((string) $h);
            if (strcasecmp($h, 'Kode') === 0) {
                $codeCol = $col;
            } elseif (str_starts_with(strtolower($h), 'stok ')) {
                $b = $branches->first(fn ($b) => strcasecmp($b->shortName(), trim(substr($h, 5))) === 0);
                if ($b) {
                    $branchCols[$col] = $b;
                }
            }
        }
        if (! $branchCols) {
            return 'Tidak ada kolom "Stok <cabang>" untuk '.$context->label().'.';
        }

        $items = $this->items()->get()->keyBy(fn (Item $i) => strtolower(trim((string) $i->code)));
        $changes = [];
        $issues = [];
        $unchanged = 0;
        $seen = [];

        foreach (array_slice($rows, $headIndex + 1, null, true) as $i => $r) {
            $line = $i + 1;
            $rawCode = trim((string) ($r[$codeCol] ?? ''));
            $code = strtolower($rawCode);
            if ($code === '') {
                continue;
            }
            $item = $items->get($code);
            if (! $item) {
                $issues[] = "Baris {$line}: kode \"{$rawCode}\" tidak ditemukan.";

                continue;
            }
            if (isset($seen[$code])) {
                $issues[] = "Baris {$line}: kode {$item->code} ganda, baris ini dilewati.";

                continue;
            }
            $seen[$code] = true;

            foreach ($branchCols as $col => $b) {
                $raw = $r[$col] ?? null;
                if ($raw === null || trim((string) $raw) === '') {
                    continue;
                }
                if (! is_numeric($raw) || floor((float) $raw) != (float) $raw) {
                    $issues[] = "Baris {$line}: stok {$b->shortName()} {$item->code} \"{$raw}\" bukan bilangan bulat.";

                    continue;
                }
                $val = (int) $raw;
                if ($val < 0 || $val > 1000000) {
                    $issues[] = "Baris {$line}: stok {$b->shortName()} {$item->code} harus 0 sampai 1.000.000.";

                    continue;
                }
                $before = $stock->available($item->id, $b->id);
                if ($before === $val) {
                    $unchanged++;

                    continue;
                }
                $changes[] = ['item_id' => $item->id, 'branch_id' => $b->id, 'code' => $item->code, 'name' => $item->name,
                    'unit' => $item->unit, 'branch' => $b->shortName(), 'before' => $before, 'after' => $val];
            }
        }

        return ['changes' => $changes, 'issues' => $issues, 'unchanged' => $unchanged];
    }

    public function applyOpname(BranchContext $context, StockService $stock): void
    {
        if (! $this->opnamePreview || ! $this->opnamePreview['changes']) {
            $this->closeOpnameImport();

            return;
        }
        $this->validate(['opnameNote' => ['required', 'string', 'max:200']], attributes: ['opnameNote' => 'keterangan']);

        // Pratinjau berasal dari properti publik: cabang & barang dicek ulang di server.
        $allowed = ($context->id() ? $context->options()->where('id', $context->id()) : $context->options())->pluck('id')->all();
        $itemIds = $this->items()->pluck('id')->all();
        $note = 'Opname: '.trim($this->opnameNote).' (impor Excel)';
        $count = 0;

        DB::transaction(function () use ($stock, $allowed, $itemIds, $note, &$count) {
            foreach ($this->opnamePreview['changes'] as $c) {
                $itemId = (int) $c['item_id'];
                $branchId = (int) $c['branch_id'];
                $after = (int) $c['after'];
                if (! in_array($branchId, $allowed, true) || ! in_array($itemId, $itemIds, true) || $after < 0) {
                    continue;
                }
                // Selisih dihitung dari stok terkini, bukan dari saat pratinjau.
                $delta = $after - $stock->available($itemId, $branchId);
                if ($delta !== 0) {
                    $stock->move($itemId, $branchId, $delta, 'penyesuaian', ['note' => $note], allowNegative: true);
                    $count++;
                }
            }
        });

        AuditLog::record('stok.opname_impor', null, ['jumlah' => $count, 'keterangan' => trim($this->opnameNote)]);
        $this->closeOpnameImport();
        $this->toast($count ? "Opname diterapkan: {$count} stok disesuaikan." : 'Stok sudah sesuai, tidak ada perubahan.');
    }

    /**
     * Kartu stok satu barang di satu cabang: saldo awal (mutasi sebelum periode) lalu baris berjalan.
     *
     * @return array{item:?Item, branch_id:?int, opening:int, rows:Collection, in:int, out:int, closing:int}
     */
    private function stockCard(Collection $branches): array
    {
        $item = filled($this->cardItem) ? $this->items()->find((int) $this->cardItem) : null;
        $branchId = $branches->has((int) $this->cardBranch) ? (int) $this->cardBranch : $branches->keys()->first();
        $empty = ['item' => $item, 'branch_id' => $branchId, 'opening' => 0, 'rows' => collect(), 'in' => 0, 'out' => 0, 'closing' => 0];
        if (! $item || ! $branchId) {
            return $empty;
        }

        [$from, $to] = Report::range($this->from, $this->to);
        $base = StockMovement::where('item_id', $item->id)->where('branch_id', $branchId);
        // Dihitung mundur dari stok sekarang agar saldo selalu cocok dengan Posisi stok (termasuk saldo awal tanpa mutasi).
        $opening = $item->stockAt($branchId) - (int) (clone $base)->where('occurred_at', '>=', $from)->sum('quantity');

        $balance = $opening;
        $rows = (clone $base)->whereBetween('occurred_at', [$from, $to])->with('user')
            ->orderBy('occurred_at')->orderBy('id')->get()
            ->map(function (StockMovement $m) use (&$balance) {
                $balance += $m->quantity;

                return ['m' => $m, 'balance' => $balance];
            });

        return ['item' => $item, 'branch_id' => $branchId, 'opening' => $opening, 'rows' => $rows,
            'in' => (int) $rows->sum(fn ($r) => max(0, $r['m']->quantity)),
            'out' => (int) $rows->sum(fn ($r) => max(0, -$r['m']->quantity)),
            'closing' => $balance];
    }

    public function render(BranchContext $context)
    {
        $tabs = $this->tabs();
        $this->tab = self::TAB_ALIASES[$this->tab] ?? $this->tab;
        if (! array_key_exists($this->tab, $tabs)) {
            $this->tab = (string) array_key_first($tabs);
        }

        $branchIds = $context->id() ? [$context->id()] : $context->options()->pluck('id')->all();
        $branches = $context->options()->whereIn('id', $branchIds)->keyBy('id');

        $items = $this->items()
            ->when($this->category, fn ($q) => $q->where('category', $this->category))
            ->when(trim($this->search) !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.trim($this->search).'%')->orWhere('code', 'like', trim($this->search).'%')))
            ->with(['stocks' => fn ($q) => $q->whereIn('branch_id', $branchIds)])
            ->orderByDesc('is_active')->orderBy('category')->orderBy('name')
            ->get();

        $allItems = $this->items()->where('is_active', true)->with(['stocks' => fn ($q) => $q->whereIn('branch_id', $branchIds)])->orderBy('name')->get();
        $low = $allItems->filter(fn (Item $i) => $i->min_stock > 0 && $branches->contains(fn ($b) => $i->stockAt($b->id) <= $i->min_stock));

        $data = [
            'context' => $context,
            'branches' => $branches,
            'items' => $items,
            'allItems' => $allItems,
            'lowCount' => $low->count(),
            'stockValue' => (int) $allItems->sum(fn (Item $i) => $i->stocks->sum(fn ($s) => max(0, $s->quantity) * $s->avg_cost)),
            // Menu sidebar sudah memisahkan tab; di halaman hanya tampil tab milik menu yang sama (Pembelian ↔ Pemakaian & opname).
            'canOpname' => Access::can('stok', 'edit'),
            'delItem' => $delItem = $this->deletingItemId ? $this->items()->find($this->deletingItemId) : null,
            'usages' => $delItem ? static::itemUsages($delItem) : [],
            'tabs' => array_filter($tabs, fn ($k) => self::TAB_MENUS[$k] === self::TAB_MENUS[$this->tab], ARRAY_FILTER_USE_KEY),
        ];

        if ($this->tab === 'pembelian') {
            $data['purchases'] = Purchase::whereIn('branch_id', $branchIds)->with(['items.item', 'branch'])->latest('date')->latest('id')->limit(30)->get();
            $data['purchaseTotal'] = (int) collect($this->purchase['lines'])->sum(fn ($l) => (int) ($l['quantity'] ?? 0) * (int) ($l['unit_cost'] ?? 0));
        }

        // Kartu stok tanpa barang dipilih = daftar mutasi semua barang.
        if ($this->tab === 'kartu' && blank($this->cardItem)) {
            [$from, $to] = Report::range($this->from, $this->to);
            $data['movements'] = StockMovement::whereIn('branch_id', $branchIds)->whereBetween('occurred_at', [$from, $to])
                ->whereHas('item', fn ($q) => $q->where('clinic_id', $this->clinicId())
                    ->when(trim($this->search) !== '', fn ($q) => $q->where('name', 'like', '%'.trim($this->search).'%')))
                ->with(['item', 'branch', 'user'])->latest('occurred_at')->latest('id')->limit(300)->get();
        }

        if ($this->tab === 'laporan') {
            $data['r'] = $this->report($context);
        }

        if ($this->tab === 'pakai' && filled($this->usage['item_id']) && $this->formBranchId($context)) {
            $data['currentStock'] = app(StockService::class)->available((int) $this->usage['item_id'], $this->formBranchId($context));
        }

        if ($this->tab === 'posisi') {
            $data['positions'] = $items->where('is_active', true)->values();
        }

        if ($this->tab === 'kartu') {
            $data['card'] = $this->stockCard($branches);
        }

        // Judul & breadcrumb ikut menu tab yang dibuka; menu tersorot tetap dihitung Navigation::isActive.
        $view = $this->page('stok', 'livewire.modules.stok', $data);

        $menu = Navigation::item(self::TAB_MENUS[$this->tab]);

        return $view->with('item', $menu)->title($menu['label'])
            ->layoutData(['breadcrumb' => $menu['breadcrumb'], 'active' => 'stok']);
    }
}
