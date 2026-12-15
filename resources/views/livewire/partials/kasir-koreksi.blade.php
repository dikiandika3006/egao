{{-- Koreksi transaksi lunas (khusus Owner). Data: $koreksi (form), $invoice, $koreksiProcedures, $koreksiItems, $allMethods. --}}
@php
    $kRows = $koreksi['rows'] ?? [];
    $kPays = $koreksi['payments'] ?? [];
    $kSubtotal = collect($kRows)->sum(fn ($r) => (int) ($r['quantity'] ?? 0) * (int) ($r['unit_price'] ?? 0));
    $kTotal = max(0, $kSubtotal - (int) ($koreksi['discount'] ?? 0));
    $kPaid = (int) collect($kPays)->sum(fn ($p) => (int) ($p['amount'] ?? 0));
    $kDiff = $kTotal - $kPaid;
@endphp
<div class="mt-4 space-y-4 text-sm" data-koreksi>
    <div class="rounded-xl bg-amber-soft px-3 py-2.5 text-amber-ink">
        <p class="font-semibold">Edit transaksi lunas</p>
        <p class="mt-0.5 text-xs">Perubahan ikut mengubah bagi hasil/gaji, stok, laporan, dan nominal kwitansi. Tercatat di jejak audit.</p>
    </div>

    <div>
        <h3 class="eyebrow">Rincian</h3>
        <ul class="mt-2 space-y-2">
            @foreach ($kRows as $i => $row)
                <li wire:key="krow-{{ $row['k'] }}" class="rounded-xl border border-line p-2.5">
                    <div class="flex items-start justify-between gap-2">
                        <span class="font-medium">{{ $row['name'] }}@if (! $row['id']) <span class="pill bg-leaf-100 text-brand-600">baru</span>@endif</span>
                        <button type="button" wire:click="koreksiHapusBaris({{ $i }})" class="text-muted hover:text-rose-ink" title="Hapus baris">✕</button>
                    </div>
                    <div class="mt-2 grid grid-cols-[70px_minmax(0,1fr)] gap-2">
                        <input type="number" wire:model.live.debounce.400ms="koreksi.rows.{{ $i }}.quantity" min="1" max="999" class="input" aria-label="Jumlah {{ $row['name'] }}">
                        <x-money model="koreksi.rows.{{ $i }}.unit_price" live aria-label="Harga satuan {{ $row['name'] }}" />
                    </div>
                    <p class="mt-1 text-right text-xs text-muted">= @rupiah((int) ($row['quantity'] ?? 0) * (int) ($row['unit_price'] ?? 0))</p>
                    <x-error for="koreksi.rows.{{ $i }}.quantity" /><x-error for="koreksi.rows.{{ $i }}.unit_price" />
                </li>
            @endforeach
        </ul>
        <x-error for="koreksi.rows" /><x-error for="stock" />

        <details class="mt-2 rounded-xl bg-mist p-3" @if ($errors->has('koreksi.add.*')) open @endif>
            <summary class="cursor-pointer font-medium">+ Tambah baris</summary>
            <div class="mt-3 space-y-2">
                @if (! $invoice->isDirectSale())
                    <div class="grid grid-cols-2 gap-2">
                        @foreach (['tindakan' => 'Tindakan', 'barang' => 'Obat / barang'] as $key => $label)
                            <label class="cursor-pointer">
                                <input type="radio" wire:model.live="koreksi.add.type" value="{{ $key }}" class="peer sr-only">
                                <span class="flex min-h-9 items-center justify-center rounded-lg border border-line bg-white px-2 text-xs peer-checked:border-brand-600 peer-checked:bg-leaf-100 peer-checked:font-semibold peer-checked:text-brand-600">{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                @endif
                <div class="grid grid-cols-[minmax(0,1fr)_70px] gap-2">
                    <select wire:model="koreksi.add.ref" class="input" aria-label="Pilih tindakan atau barang">
                        <option value="">Pilih…</option>
                        @if (($koreksi['add']['type'] ?? 'tindakan') === 'tindakan' && ! $invoice->isDirectSale())
                            @foreach ($koreksiProcedures as $p)
                                <option value="{{ $p->id }}">{{ $p->name }} · @rupiah($p->rangeFor($invoice->branch_id)[0])</option>
                            @endforeach
                        @else
                            @foreach ($koreksiItems as $it)
                                <option value="{{ $it->id }}">{{ $it->name }} · @rupiah($it->sell_price)</option>
                            @endforeach
                        @endif
                    </select>
                    <input type="number" wire:model="koreksi.add.quantity" min="1" max="999" class="input" aria-label="Jumlah">
                </div>
                <x-error for="koreksi.add.ref" />
                <button type="button" wire:click="koreksiTambahBaris" class="btn-ghost w-full bg-white">Tambahkan</button>
            </div>
        </details>
    </div>

    @if ($invoice->visit)
        <div>
            <h3 class="eyebrow">Asisten (maks. 2)</h3>
            <div class="mt-2 grid grid-cols-2 gap-2">
                @foreach (['assistant_id' => 'Asisten 1', 'assistant2_id' => 'Asisten 2'] as $field => $label)
                    <select wire:model="koreksi.{{ $field }}" class="input" aria-label="{{ $label }}">
                        <option value="">{{ $label }}: tidak ada</option>
                        @foreach ($koreksiAssistants as $a)
                            <option value="{{ $a->id }}">{{ $a->name }}{{ $a->is_active ? '' : ' (nonaktif)' }}</option>
                        @endforeach
                    </select>
                @endforeach
            </div>
            <p class="mt-1 text-xs text-muted">Dasar fee asisten di Gaji.</p>
            <x-error for="koreksi.assistant_id" /><x-error for="koreksi.assistant2_id" />
        </div>
    @endif

    <div>
        <h3 class="eyebrow">Diskon</h3>
        <div class="mt-2 grid grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)] gap-2">
            <x-money model="koreksi.discount" live aria-label="Diskon" />
            <input type="text" wire:model="koreksi.discount_reason" maxlength="255" class="input" placeholder="Alasan diskon">
        </div>
        <x-error for="koreksi.discount" /><x-error for="koreksi.discount_reason" />
    </div>

    <dl class="space-y-1 border-t border-line pt-3">
        <div class="flex justify-between"><dt class="text-muted">Subtotal</dt><dd>@rupiah($kSubtotal)</dd></div>
        <div class="flex justify-between text-base font-semibold"><dt>Total baru</dt><dd>@rupiah($kTotal)</dd></div>
        <div class="flex justify-between text-xs text-muted"><dt>Total sebelumnya</dt><dd>@rupiah($invoice->total)</dd></div>
    </dl>

    <div>
        <h3 class="eyebrow">Pembayaran</h3>
        <ul class="mt-2 space-y-2">
            @foreach ($kPays as $i => $p)
                <li wire:key="kpay-{{ $p['k'] }}" class="rounded-xl border border-line p-2.5">
                    <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)_auto] items-center gap-2">
                        <select wire:model="koreksi.payments.{{ $i }}.method" class="input" aria-label="Metode pembayaran {{ $i + 1 }}">
                            @foreach ($allMethods as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <x-money model="koreksi.payments.{{ $i }}.amount" live aria-label="Nominal pembayaran {{ $i + 1 }}" />
                        <button type="button" wire:click="koreksiHapusBayar({{ $i }})" class="btn-ghost min-h-9 px-2.5 text-muted hover:text-rose-ink" title="Hapus pembayaran ini">✕</button>
                    </div>
                    <input type="datetime-local" wire:model="koreksi.payments.{{ $i }}.paid_at" max="{{ now()->format('Y-m-d\TH:i') }}" class="input mt-2" aria-label="Tanggal bayar {{ $i + 1 }}">
                    <x-error for="koreksi.payments.{{ $i }}.method" /><x-error for="koreksi.payments.{{ $i }}.amount" /><x-error for="koreksi.payments.{{ $i }}.paid_at" />
                </li>
            @endforeach
        </ul>
        <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1">
            <button type="button" wire:click="koreksiTambahBayar" class="text-sm font-medium text-brand-600 hover:underline">+ Tambah pembayaran</button>
            @if ($kDiff !== 0)
                <button type="button" wire:click="koreksiSamakan" class="text-sm font-medium text-brand-600 hover:underline">Samakan dengan total</button>
            @endif
        </div>
        <dl class="mt-2 space-y-1 rounded-xl bg-mist px-3 py-2.5">
            <div class="flex justify-between"><dt class="text-muted">Total pembayaran</dt><dd class="font-semibold">@rupiah($kPaid)</dd></div>
            <div class="flex justify-between"><dt class="text-muted">Selisih</dt><dd @class(['font-semibold', 'text-rose-ink' => $kDiff !== 0, 'text-brand-600' => $kDiff === 0])>{{ $kDiff === 0 ? 'Sesuai' : ($kDiff > 0 ? 'Kurang '.\App\Support\Format::rupiah($kDiff) : 'Lebih '.\App\Support\Format::rupiah(-$kDiff)) }}</dd></div>
        </dl>
        <x-error for="koreksi.payments" />
    </div>

    <div>
        <label class="label">Alasan koreksi</label>
        <input type="text" wire:model="koreksi.reason" maxlength="255" class="input" placeholder="mis. harga tindakan salah input">
        <x-error for="koreksi.reason" />
    </div>

    <div class="flex flex-col gap-2 sm:flex-row-reverse">
        <button type="button" wire:click="simpanKoreksi" wire:confirm="Simpan koreksi transaksi {{ $invoice->payerName() }}? Rincian, pembayaran, stok, bagi hasil, dan kwitansi ikut berubah." wire:loading.attr="disabled" class="btn-primary flex-1">Simpan koreksi</button>
        <button type="button" wire:click="tutupKoreksi" class="btn-ghost">Batal</button>
    </div>
</div>
