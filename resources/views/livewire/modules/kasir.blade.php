@php use App\Models\Invoice; use App\Support\Format; @endphp
<div wire:poll.30s class="w-full">
    <x-page-header :title="$item['title']" :subtitle="$item['subtitle']">
        @if ($canEdit)<button type="button" wire:click="openDirectSale" class="btn-soft">+ Penjualan langsung</button>@endif
    </x-page-header>

    <div class="mt-7 grid min-w-0 gap-6 lg:grid-cols-[minmax(0,1fr)_400px]">
        <section class="card overflow-hidden">
            <div class="flex gap-x-8 gap-y-1 overflow-x-auto border-b border-line px-5 pt-4 text-sm whitespace-nowrap">
                @foreach (['tagihan' => 'Menunggu pembayaran ('.$pending->count().')', 'piutang' => 'Piutang ('.$receivables->count().')', 'lunas' => 'Lunas hari ini ('.$paidToday->count().')', 'riwayat' => 'Riwayat'] as $key => $label)
                    <button type="button" wire:click="$set('tab', '{{ $key }}')" @class([
                        '-mb-px border-b-2 pb-3',
                        'border-leaf-500 font-semibold text-brand-600' => $tab === $key,
                        'border-transparent text-muted' => $tab !== $key,
                    ])>{{ $label }}</button>
                @endforeach
            </div>
            @if ($tab === 'riwayat')
                <div class="grid gap-2 border-b border-line px-5 py-4 sm:grid-cols-[minmax(0,1fr)_150px_150px]">
                    <input type="search" wire:model.live.debounce.300ms="historySearch" class="input" placeholder="Cari nama, No. RM, atau nomor kwitansi…" aria-label="Cari riwayat">
                    <input type="date" wire:model.live="historyFrom" class="input" aria-label="Dari tanggal">
                    <input type="date" wire:model.live="historyTo" class="input" aria-label="Sampai tanggal">
                    <p class="text-xs text-muted sm:col-span-3">Tagihan lunas {{ $rangeFrom->translatedFormat('j M Y') }} – {{ $rangeTo->translatedFormat('j M Y') }}. Klik untuk melihat rincian & cetak ulang kwitansi.</p>
                </div>
                <ul class="divide-y divide-line">
                    @forelse ($history as $inv)
                        <li wire:key="h-{{ $inv->id }}">
                            <button type="button" wire:click="open({{ $inv->id }})" @class(['flex w-full flex-wrap items-center gap-3 px-5 py-4 text-left hover:bg-mist', 'bg-leaf-50' => $invoice?->id === $inv->id])>
                                <div class="min-w-0 flex-1">
                                    <p class="font-semibold">{{ $inv->payerName() }}@if ($inv->isDirectSale()) <span class="ml-1 rounded bg-orange-soft px-1.5 py-0.5 text-[10px] font-semibold text-orange-ink">Penjualan langsung</span>@endif</p>
                                    <p class="mt-0.5 text-[12px] text-muted">{{ $inv->payerPatient()?->rmCode() ?? 'Tanpa RM' }}@if ($context->isAll()) · {{ $inv->branch->shortName() }}@endif · {{ $inv->paid_at->translatedFormat('j M Y, H.i') }} · {{ $inv->mainReceipt()?->code ?? '—' }}</p>
                                </div>
                                <div class="text-right">
                                    <p class="font-semibold">@rupiah($inv->total)</p>
                                    <p class="text-[11px] text-muted">{{ $inv->statusLabel() }}</p>
                                </div>
                            </button>
                        </li>
                    @empty
                        <li class="py-14 text-center text-sm text-muted">Tidak ada tagihan lunas yang cocok di periode ini.</li>
                    @endforelse
                </ul>
                @if ($history->total())
                    <p class="flex justify-between border-t border-line px-5 py-3 text-sm"><span class="text-muted">{{ $history->total() }} tagihan · total</span><b>@rupiah($historyTotal)</b></p>
                @endif
                @if ($history->hasPages())
                    <div class="border-t border-line p-4">{{ $history->links() }}</div>
                @endif
            @else
            {{-- Pasien yang datang hari ini dan masih punya sisa tagihan lama (mis. lanjutan perawatan Rp0). --}}
            @if ($tab === 'tagihan' && $duesToday->isNotEmpty())
                <div class="border-b border-line bg-amber-soft px-5 py-4" data-sisa-hari-ini>
                    <p class="text-sm font-semibold text-amber-ink">Datang hari ini, masih punya sisa tagihan ({{ $duesToday->count() }})</p>
                    <ul class="mt-2 space-y-2">
                        @foreach ($duesToday as $due)
                            <li wire:key="sisa-{{ $due->id }}" class="flex flex-wrap items-center gap-3 rounded-xl bg-white px-4 py-3">
                                <div class="min-w-0 flex-1">
                                    <p class="font-semibold">{{ $due->payerName() }}</p>
                                    <p class="mt-0.5 text-[12px] text-muted">{{ \App\Support\PatientDues::describe($due) }}</p>
                                </div>
                                <p class="font-semibold">@rupiah($due->outstanding())</p>
                                @if (in_array($due->id, $payableIds, true))
                                    <button type="button" wire:click="open({{ $due->id }})" class="btn-primary min-h-9 px-4">Lunasi sisa</button>
                                @else
                                    <span class="text-[12px] text-muted">Tagihan cabang {{ $due->branch->shortName() }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-2 text-xs text-muted">Belum bisa membayar? Biarkan saja, sisanya tetap di tab Piutang.</p>
                </div>
            @endif
            <ul class="divide-y divide-line">
                @forelse (match ($tab) { 'lunas' => $paidToday, 'piutang' => $receivables, default => $pending } as $inv)
                    <li wire:key="i-{{ $inv->id }}" @class(['flex items-center', 'bg-leaf-50' => $invoice?->id === $inv->id])>
                        <button type="button" wire:click="open({{ $inv->id }})" class="flex min-w-0 flex-1 flex-wrap items-center gap-3 px-5 py-4 text-left hover:bg-mist">
                            <div class="min-w-0 flex-1">
                                <p class="font-semibold">{{ $inv->payerName() }}@if ($inv->isDirectSale()) <span class="ml-1 rounded bg-orange-soft px-1.5 py-0.5 text-[10px] font-semibold text-orange-ink">Penjualan langsung</span>@endif</p>
                                <p class="mt-0.5 text-[12px] text-muted">{{ $inv->payerPatient()?->rmCode() ?? 'Tanpa RM' }}@if ($context->isAll()) · {{ $inv->branch->shortName() }}@endif
                                    @if ($tab === 'lunas') · {{ $inv->paid_at->format('H.i') }} · {{ $inv->mainReceipt()?->code }}@endif
                                    @if ($tab === 'piutang') · {{ $inv->created_at->translatedFormat('j M Y') }} · {{ (int) $inv->created_at->copy()->startOfDay()->diffInDays(today()) }} hari · dibayar @rupiah($inv->paid)@endif</p>
                                @if ($tab === 'piutang' && ($inv->receivable_due || $inv->receivable_note))
                                    <p class="mt-1 text-[12px]">
                                        @if ($inv->receivable_due)
                                            <span @class(['pill', 'bg-rose-soft text-rose-ink' => $inv->isOverdue(), 'bg-mist text-muted' => ! $inv->isOverdue()])>{{ $inv->isOverdue() ? 'Lewat jatuh tempo' : 'Jatuh tempo' }} {{ $inv->receivable_due->translatedFormat('j M Y') }}</span>
                                        @endif
                                        @if ($inv->receivable_note)<span class="text-muted">{{ $inv->receivable_note }}</span>@endif
                                    </p>
                                @endif
                            </div>
                            <div class="text-right">
                                <p class="font-semibold">@rupiah($tab === 'lunas' ? $inv->total : $inv->outstanding())</p>
                                <p class="text-[11px] text-muted">{{ $inv->statusLabel() }}</p>
                            </div>
                        </button>
                        {{-- Edit tindakan/harga lewat Mode edit pemeriksaan (hanya bila belum ada pembayaran & pengguna berhak). --}}
                        @if ($tab !== 'lunas' && in_array($inv->id, $editableIds, true))
                            <a href="{{ route('rekam-medis.periksa', ['visit' => $inv->visit_id, 'edit' => 1]) }}" wire:navigate class="mr-3 inline-flex shrink-0 items-center gap-1 rounded-lg border border-orange-ink/30 bg-orange-soft px-3 py-1.5 text-xs font-semibold text-orange-ink transition hover:bg-orange-ink hover:text-white" data-edit-billing>✎ Edit</a>
                        @endif
                    </li>
                @empty
                    <li class="py-14 text-center text-sm text-muted">{{ match ($tab) { 'lunas' => 'Belum ada pembayaran lunas hari ini.', 'piutang' => 'Tidak ada piutang.', default => 'Tidak ada tagihan yang menunggu.' } }}</li>
                @endforelse
            </ul>
            @if ($tab === 'piutang' && $receivables->isNotEmpty())
                <p class="flex justify-between border-t border-line px-5 py-3 text-sm"><span class="text-muted">Total piutang</span><b>@rupiah($receivables->sum(fn ($i) => $i->outstanding()))</b></p>
            @endif
            @if ($tab === 'lunas' && $paidToday->isNotEmpty())
                <p class="flex justify-between border-t border-line px-5 py-3 text-sm"><span class="text-muted">Total lunas hari ini</span><b>@rupiah($totalToday)</b></p>
            @endif
            @endif
        </section>

        @if ($invoice)
            <aside class="card p-5 lg:sticky lg:top-[96px] lg:self-start">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <p class="text-[11px] text-muted">{{ $invoice->payerPatient()?->rmCode() ?? 'Tanpa RM' }} · {{ $invoice->branch->shortName() }}</p>
                        <h2 class="mt-1 text-xl font-semibold">{{ $invoice->payerName() }}</h2>
                        @if ($invoice->payerPatient()?->referred_by)
                            <p class="mt-1"><span class="pill bg-sky-soft text-sky-ink">Rujukan {{ $invoice->payerPatient()->referred_by }}</span></p>
                        @endif
                        @if ($invoice->visit)
                            <p class="mt-1 text-sm text-muted">{{ $invoice->visit->doctor->name }} · {{ $invoice->visit->visit_date->translatedFormat('j M Y') }}</p>
                            @if ($canChangeDoctor)
                                <button type="button" wire:click="bukaGantiDokter({{ $invoice->visit->id }})" class="btn-soft mt-2 min-h-9 px-3 text-xs" title="Khusus Owner: pindahkan kunjungan, tindakan, dan bagi hasil ke dokter yang benar">⇄ Ganti dokter</button>
                            @endif
                            @if ($invoice->visit->assistantNames())
                                <p class="mt-1 text-xs text-muted">Asisten · {{ $invoice->visit->assistantNames() }}</p>
                            @endif
                        @else
                            <p class="mt-1 text-sm text-muted">Penjualan langsung · {{ $invoice->created_at->translatedFormat('j M Y') }}</p>
                            @if ($invoice->items->isEmpty() && $invoice->paid === 0)
                                <button type="button" wire:click="discardDirectSale" wire:confirm="Hapus penjualan kosong ini?" class="mt-1 text-xs text-rose-ink hover:underline">Hapus (belum ada barang)</button>
                            @endif
                        @endif
                    </div>
                    <button type="button" wire:click="close" class="btn-ghost min-h-9 px-3" aria-label="Tutup">✕</button>
                </div>

                @if ($otherDues->isNotEmpty())
                    <div class="mt-3 space-y-1 rounded-xl bg-amber-soft px-3 py-2.5 text-sm text-amber-ink">
                        <p class="font-semibold">Pasien ini punya sisa tagihan lain</p>
                        @foreach ($otherDues as $due)
                            <p wire:key="lain-{{ $due->id }}" class="text-xs">{{ \App\Support\PatientDues::describe($due) }} · <b>@rupiah($due->outstanding())</b>
                                @if (in_array($due->id, $payableIds, true))<button type="button" wire:click="open({{ $due->id }})" class="ml-1 font-semibold underline">Buka</button>@else · cabang {{ $due->branch->shortName() }}@endif</p>
                        @endforeach
                    </div>
                @endif

                @if ($koreksi && $canCorrect)
                    @include('livewire.partials.kasir-koreksi')
                @else
                <ul class="mt-4 divide-y divide-line text-sm">
                    @foreach ($invoice->items as $i)
                        <li class="flex justify-between gap-3 py-2.5">
                            <span>{{ $i->name }}@if ($i->tooth) <span class="text-xs text-muted">gigi {{ $i->tooth }}</span>@endif @if ($i->quantity > 1)<span class="text-xs text-muted">×{{ $i->quantity }}</span>@endif
                                @if ($i->isLowered())<span class="block text-[11px] text-amber-ink">Di bawah standar @rupiah($i->standard_price){{ $i->price_reason ? ' — '.$i->price_reason : '' }}</span>@endif</span>
                            <span class="flex items-center gap-2">
                                @rupiah($i->amount)
                                @if ($i->is_admin_fee && $canEdit && $invoice->paid === 0 && $invoice->status === Invoice::STATUS_UNPAID)
                                    <button type="button" wire:click="removeAdminFee({{ $i->id }})" wire:confirm="{{ $i->fee_kind === \App\Models\InvoiceItem::FEE_REGISTRATION ? 'Hapus biaya pendaftaran? Pasien dicatat sebagai pasien lama dan tidak ditagih pendaftaran lagi.' : 'Hapus biaya admin dari tagihan ini? Biaya admin tidak akan ditagih ulang di tagihan ini.' }}" class="text-muted hover:text-rose-ink" title="Hapus biaya admin">✕</button>
                                @endif
                                @if ($i->item_id && $goodsOptions->isNotEmpty())
                                    <button type="button" wire:click="removeGoods({{ $i->id }})" class="text-muted hover:text-rose-ink" title="Hapus barang">✕</button>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>

                {{-- Jual obat/barang (stok dipotong saat lunas) --}}
                @if ($goodsOptions->isNotEmpty())
                    <details class="mt-3 rounded-xl bg-mist p-3 text-sm" @if ($errors->has('goods.*')) open @endif>
                        <summary class="cursor-pointer font-medium">+ Tambah obat / barang</summary>
                        <div class="mt-3 grid grid-cols-[1fr_76px] gap-2">
                            <select wire:model="goods.item_id" class="input">
                                <option value="">Pilih barang…</option>
                                @foreach ($goodsOptions->groupBy('category') as $cat => $group)
                                    <optgroup label="{{ \App\Models\Item::CATEGORIES[$cat] ?? $cat }}">
                                        @foreach ($group as $g)
                                            @php $left = (int) ($g->stocks->first()?->quantity ?? 0); @endphp
                                            <option value="{{ $g->id }}" @disabled($left <= 0)>{{ $g->name }} — @rupiah($g->sell_price) · stok {{ $left }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                            <input type="number" wire:model="goods.quantity" min="1" max="999" class="input" aria-label="Jumlah">
                            <div class="col-span-2"><x-error for="goods.item_id" /><x-error for="goods.quantity" /></div>
                            <button type="button" wire:click="addGoods" class="btn-ghost col-span-2 w-full bg-white">Tambahkan ke tagihan</button>
                        </div>
                    </details>
                @endif
                <x-error for="stock" />
                <dl class="mt-2 space-y-1.5 border-t border-line pt-3 text-sm">
                    <div class="flex justify-between"><dt class="text-muted">Subtotal</dt><dd>@rupiah($invoice->subtotal)</dd></div>
                    @if ($invoice->discount)
                        <div class="flex justify-between"><dt class="text-muted">Diskon <span class="text-xs">({{ $invoice->discount_reason }})</span></dt><dd>−@rupiah($invoice->discount)</dd></div>
                    @endif
                    <div class="flex justify-between text-base font-semibold"><dt>Total</dt><dd>@rupiah($invoice->total)</dd></div>
                    @if ($invoice->paid)
                        <div class="flex justify-between"><dt class="text-muted">Sudah dibayar</dt><dd>@rupiah($invoice->paid)</dd></div>
                        <div class="flex justify-between font-semibold"><dt>Sisa</dt><dd>@rupiah($invoice->outstanding())</dd></div>
                    @endif
                </dl>

                {{-- Khusus Owner: koreksi transaksi lunas/piutang (rincian, diskon, pembayaran) — InvoiceCorrectionService. --}}
                @if ($canCorrect)
                    <button type="button" wire:click="bukaKoreksi" class="btn-soft mt-3 w-full" title="Khusus Owner: ubah rincian, diskon, dan pembayaran transaksi ini">
                        <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 20h4L19 9l-4-4L4 16v4zM13.5 6.5l4 4"/></svg>
                        Edit transaksi
                    </button>
                @endif

                @if ($invoice->isReceivable())
                    <div @class(['mt-3 rounded-xl px-3 py-2.5 text-sm', 'bg-rose-soft text-rose-ink' => $invoice->isOverdue(), 'bg-amber-soft text-amber-ink' => ! $invoice->isOverdue()])>
                        <p class="font-semibold">Piutang @rupiah($invoice->outstanding()){{ $invoice->isOverdue() ? ' · lewat jatuh tempo' : '' }}</p>
                        <p class="mt-0.5 text-xs">
                            Sejak {{ ($invoice->receivable_at ?? $invoice->created_at)->translatedFormat('j M Y') }}
                            @if ($invoice->receivable_due) · jatuh tempo {{ $invoice->receivable_due->translatedFormat('j M Y') }}@endif
                            @if ($invoice->receivable_note) · {{ $invoice->receivable_note }}@endif
                        </p>
                    </div>
                @endif

                {{-- Diskon diberikan dokter di pemeriksaan; di Kasir hanya Owner yang bisa mengubah. --}}
                @if ($canDiscount && $invoice->status === Invoice::STATUS_UNPAID && $invoice->paid === 0)
                    <details class="mt-4 rounded-xl bg-mist p-3 text-sm" @if ($invoice->discount || $errors->has('pay.discount*')) open @endif>
                        <summary class="cursor-pointer font-medium">Diskon</summary>
                        <div class="mt-3 space-y-2">
                            <x-money model="pay.discount" placeholder="0" />
                            <p class="text-xs text-muted">Maksimal @rupiah($maxDiscount)</p>
                            <x-error for="pay.discount" />
                            <input type="text" wire:model="pay.discount_reason" class="input" placeholder="Alasan diskon">
                            <x-error for="pay.discount_reason" />
                            <button type="button" wire:click="applyDiscount" class="btn-ghost w-full bg-white">Terapkan diskon</button>
                        </div>
                    </details>
                @endif

                @if (in_array($invoice->status, [Invoice::STATUS_UNPAID, Invoice::STATUS_PARTIAL], true))
                    @php
                        // Multi alat bayar: baris pertama (pay.method/amount) + baris tambahan (pay.splits).
                        $splitRows = $pay['splits'] ?? [];
                        $payNow = (int) $pay['amount'] + collect($splitRows)->sum(fn ($r) => (int) ($r['amount'] ?? 0));
                        $cashPart = ($pay['method'] === 'tunai' ? (int) $pay['amount'] : 0) + collect($splitRows)->where('method', 'tunai')->sum(fn ($r) => (int) ($r['amount'] ?? 0));
                        $hasCash = $pay['method'] === 'tunai' || collect($splitRows)->contains('method', 'tunai');
                        $after = $invoice->outstanding() - $payNow;
                    @endphp
                    <form wire:submit="submitPayment" class="mt-4 space-y-3" x-data>
                        <div>
                            <label class="label">Metode</label>
                            <div class="grid grid-cols-3 gap-2">
                                @foreach ($methods as $key => $label)
                                    <label class="cursor-pointer">
                                        <input type="radio" wire:model.live="pay.method" value="{{ $key }}" class="peer sr-only">
                                        <span class="flex min-h-10 items-center justify-center rounded-lg border border-line px-2 text-center text-xs peer-checked:border-brand-600 peer-checked:bg-leaf-100 peer-checked:font-semibold peer-checked:text-brand-600">{{ $label }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <x-error for="pay.method" />
                        </div>
                        <div>
                            <label class="label">{{ $splitRows ? 'Jumlah ('.($methods[$pay['method']] ?? $pay['method']).')' : 'Jumlah bayar' }}</label>
                            <x-money model="pay.amount" live />
                            <x-error for="pay.amount" />
                        </div>

                        {{-- Alat bayar tambahan, mis. sebagian tunai + sebagian QRIS --}}
                        @foreach ($splitRows as $i => $row)
                            <div wire:key="split-{{ $i }}" class="rounded-xl border border-line p-2.5" data-split-row>
                                <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)_auto] items-center gap-2">
                                    <select wire:model.live="pay.splits.{{ $i }}.method" class="input" aria-label="Metode tambahan {{ $i + 1 }}">
                                        @foreach ($methods as $key => $label)
                                            <option value="{{ $key }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <x-money model="pay.splits.{{ $i }}.amount" live />
                                    <button type="button" wire:click="removeSplit({{ $i }})" class="btn-ghost min-h-9 px-2.5 text-muted hover:text-rose-ink" title="Hapus alat bayar ini">✕</button>
                                </div>
                                <x-error for="pay.splits.{{ $i }}.method" /><x-error for="pay.splits.{{ $i }}.amount" />
                            </div>
                        @endforeach
                        @if (count($splitRows) < 5 && count($methods) > 1)
                            <button type="button" wire:click="addSplit" class="text-sm font-medium text-brand-600 hover:underline">+ Tambah alat bayar</button>
                        @endif

                        @if ($hasCash)
                            <div>
                                <label class="label">Uang diterima (tunai)</label>
                                <x-money model="pay.cash" live />
                                <x-error for="pay.cash" />
                                @if (filled($pay['cash']) && (int) $pay['cash'] >= $cashPart)
                                    <p class="mt-1.5 text-sm">Kembalian: <b>@rupiah((int) $pay['cash'] - $cashPart)</b></p>
                                @endif
                            </div>
                        @endif

                        <dl class="space-y-1 rounded-xl bg-mist px-3 py-2.5 text-sm">
                            <div class="flex justify-between"><dt class="text-muted">Dibayar sekarang</dt><dd class="font-semibold">@rupiah($payNow)</dd></div>
                            <div class="flex justify-between"><dt class="text-muted">Sisa setelah ini</dt><dd @class(['font-semibold', 'text-rose-ink' => $after < 0])>{{ $after < 0 ? 'Lebih '.Format::rupiah(-$after) : Format::rupiah($after) }}</dd></div>
                        </dl>
                        <button class="btn-primary w-full" wire:loading.attr="disabled">Terima pembayaran</button>
                    </form>

                    {{-- Pasien pulang belum lunas: sisa dicatat sebagai piutang (boleh tanpa bayar). --}}
                    @if ($canEdit && $invoice->outstanding() > 0)
                        <details class="mt-3 rounded-xl border border-line p-3 text-sm" @if ($errors->has('pay.due') || $errors->has('pay.note')) open @endif>
                            <summary class="cursor-pointer font-medium">{{ $invoice->isReceivable() ? 'Ubah jatuh tempo / catatan piutang' : 'Jadikan piutang' }}</summary>
                            <div class="mt-3 space-y-2">
                                @unless ($invoice->isReceivable())
                                    <p class="text-xs text-muted">Pembayaran yang diisi di atas (boleh Rp0) dicatat dulu, lalu sisanya menjadi piutang. Kunjungan selesai dan tagihan pindah ke tab Piutang untuk dicicil.</p>
                                @endunless
                                <div>
                                    <label class="label">Jatuh tempo (opsional)</label>
                                    <input type="date" wire:model="pay.due" min="{{ today()->toDateString() }}" class="input">
                                    <x-error for="pay.due" />
                                </div>
                                <div>
                                    <label class="label">Catatan (opsional)</label>
                                    <input type="text" wire:model="pay.note" maxlength="255" class="input" placeholder="mis. cicilan behel tiap bulan">
                                    <x-error for="pay.note" />
                                </div>
                                @if ($invoice->isReceivable())
                                    <button type="button" wire:click="ubahPiutang" wire:loading.attr="disabled" class="btn-soft w-full">Simpan</button>
                                @else
                                    <button type="button" wire:click="jadikanPiutang" wire:confirm="Simpan sisa tagihan {{ $invoice->payerName() }} sebagai piutang? Pembayaran yang diisi (bila ada) dicatat dulu." wire:loading.attr="disabled" class="btn-soft w-full">Simpan sebagai piutang</button>
                                @endif
                            </div>
                        </details>
                    @endif
                @endif

                @if ($invoice->payments->isNotEmpty())
                    <h3 class="mt-5 text-sm font-semibold">Pembayaran</h3>
                    <ul class="mt-2 space-y-1 text-[13px] text-muted">
                        @foreach ($invoice->payments as $p)
                            <li class="flex justify-between gap-2"><span>{{ $p->paid_at->format('d/m H.i') }} · {{ $allMethods[$p->method] ?? $p->method }} · {{ $p->receiver?->name }}@if ($p->receipt_id) · <span class="text-[11px]">{{ $invoice->receipts->firstWhere('id', $p->receipt_id)?->code }}</span>@endif</span><span class="text-brand-700">@rupiah($p->amount)</span></li>
                        @endforeach
                    </ul>
                @endif

                @foreach ($invoice->receipts as $r)
                    {{-- Kwitansi dibatalkan: hanya arsip, tidak dicetak/dikirim ke pasien. --}}
                    @if ($r->voided_at)
                        <div wire:key="rcpt-{{ $r->id }}" class="mt-4 flex items-center justify-between gap-3 text-xs text-muted">
                            <p>Kwitansi {{ $r->code }} · <span class="font-semibold text-rose-ink">Dibatalkan</span> · <span class="line-through">@rupiah($r->paidAmount())</span></p>
                            <a href="{{ route('kasir.kwitansi', $r) }}" target="_blank" class="shrink-0 font-medium text-brand-600 hover:underline" title="Lihat PDF kwitansi {{ $r->code }} yang dibatalkan">Lihat PDF lama</a>
                        </div>
                        @continue
                    @endif
                    {{-- Kirim WA: chat WA ke nomor pasien tercatat berisi pesan + link sementara kwitansi (Receipt::whatsappUrl). --}}
                    <div wire:key="rcpt-{{ $r->id }}" class="mt-4 grid grid-cols-3 gap-2">
                        <p class="col-span-3 text-xs text-muted">Kwitansi {{ $r->code }} · <span @class(['font-semibold', 'text-brand-600' => $r->is_final, 'text-amber-ink' => ! $r->is_final])>{{ $r->is_final ? 'Lunas' : 'Cicilan' }}</span> · @rupiah($r->paidAmount())</p>
                        <a href="{{ route('kasir.kwitansi', $r) }}" target="_blank" class="btn-soft w-full px-2" title="Cetak kwitansi {{ $r->code }}">
                            <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9V3h12v6M6 18H4a1 1 0 0 1-1-1v-6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v6a1 1 0 0 1-1 1h-2M6 14h12v7H6z"/></svg>
                            Cetak
                        </a>
                        <a href="{{ route('kasir.kwitansi', $r) }}" download="{{ $r->fileName() }}" class="btn-soft w-full px-2" title="Unduh PDF kwitansi {{ $r->code }}">
                            <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v12m0 0-4-4m4 4 4-4M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/></svg>
                            PDF
                        </a>
                        <a href="{{ $r->whatsappUrl() }}" target="_blank" rel="noopener" class="btn-soft w-full px-2" title="Kirim link kwitansi ke WA {{ $r->invoice->payerName() }}{{ $r->hasPatientWhatsapp() ? '' : ' (nomor belum tercatat, pilih kontak sendiri)' }}">
                            <svg class="h-4 w-4 shrink-0" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Zm0 18.2a8.2 8.2 0 0 1-4.2-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2Zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.3-.4.3-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.2 5.2 0 0 0 1.1 2.8 11.9 11.9 0 0 0 4.6 4c1.7.7 2.3.8 3.2.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.2-1.2-.1-.1-.2-.2-.4-.3Z"/></svg>
                            Kirim WA
                        </a>
                    </div>
                @endforeach

                {{-- Khusus Owner: hapus transaksi yang salah (TransactionDeletionService, backup otomatis dulu). --}}
                @if ($deleteConfirm)
                    <div class="mt-6 border-t border-line pt-4">
                        <button type="button" wire:click="hapusTransaksi({{ $invoice->id }})" wire:confirm="{{ $deleteConfirm }}" wire:loading.attr="disabled" class="btn-ghost w-full text-rose-ink hover:bg-rose-soft" title="Khusus Owner">
                            <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 7h16M10 11v6m4-6v6M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/></svg>
                            Hapus transaksi
                        </button>
                        <p class="mt-1 text-center text-[11px] text-muted">Khusus Owner · stok kembali · kunjungan & rekam medis ikut terhapus</p>
                    </div>
                @endif
                @endif
            </aside>
        @endif
    </div>

    {{-- Penjualan langsung: tanpa kunjungan (pasien rujukan / pembeli umum). Setelah dibuat, tambah barang di panel tagihan. --}}
    @if ($showDirectSale)
        <div class="fixed inset-0 z-50 flex items-end justify-center bg-brand-800/40 p-4 sm:items-center">
            <form wire:submit="createDirectSale" class="card w-full max-w-md p-6">
                <h3 class="text-lg font-semibold">Penjualan langsung</h3>
                <p class="mt-1 text-sm text-muted">Untuk pembelian barang tanpa pemeriksaan, mis. dental floss atau behel per satuan untuk pasien rujukan.</p>
                <div class="mt-5 space-y-4">
                    <x-branch-pick :context="$context" />
                    <div>
                        <label class="label">Pembeli</label>
                        @if ($directPatient)
                            <div class="flex items-center justify-between rounded-lg bg-leaf-100 px-4 py-3 text-sm">
                                <span><b>{{ $directPatient->name }}</b> · {{ $directPatient->rmCode() }}</span>
                                <button type="button" wire:click="$set('direct.patient_id', null)" class="text-xs text-brand-600 hover:underline">Ganti</button>
                            </div>
                        @else
                            <input type="search" wire:model.live.debounce.300ms="directSearch" placeholder="Cari pasien terdaftar (opsional)…" class="input">
                            @if ($directResults->isNotEmpty())
                                <ul class="mt-1 rounded-xl border border-line bg-white p-1">
                                    @foreach ($directResults as $p)
                                        <li><button type="button" wire:click="$set('direct.patient_id', {{ $p->id }})" class="flex min-h-10 w-full items-center justify-between rounded-lg px-3 text-left text-sm hover:bg-mist"><span>{{ $p->name }}</span><span class="text-xs text-muted">{{ $p->rmCode() }}</span></button></li>
                                    @endforeach
                                </ul>
                            @endif
                            <input type="text" wire:model="direct.buyer_name" maxlength="255" class="input mt-2" placeholder="…atau ketik nama pembeli, mis. drg. Rina (rujukan)">
                        @endif
                        <x-error for="direct.buyer_name" />
                    </div>
                </div>
                <div class="mt-6 flex flex-col gap-2 sm:flex-row-reverse">
                    <button type="submit" class="btn-primary flex-1">Buat tagihan</button>
                    <button type="button" wire:click="$set('showDirectSale', false)" class="btn-ghost">Batal</button>
                </div>
            </form>
        </div>
    @endif

    @include('livewire.partials.ganti-dokter')
</div>
