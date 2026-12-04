{{-- Laporan analisa (grafik). Data: App\Support\AnalyticsReport --}}
@php
    use App\Support\AnalyticsReport as AR;
    use App\Support\Format;

    $k = $a['kpi'];
    $series = $a['series'];
    $points = $series->map(fn ($s) => ['label' => $s['label'], 'long' => $s['long']])->all();
    $unit = ['minggu' => 'minggu', 'bulan' => 'bulan', 'tahun' => 'tahun'][$a['scale']];
    $rp = fn ($v) => Format::rupiah($v);
    $axisRp = fn ($v) => Format::masked() ? '•••' : AR::short($v);
    $isAll = $a['branches']->count() > 1;

    // Grafik 1: total + garis per cabang (Semua cabang), atau satu garis cabang.
    $incomeLines = $isAll
        ? [['name' => 'Total', 'color' => '#26352b', 'area' => true, 'values' => $series->pluck('in')->all()],
           ...$a['branches']->map(fn ($b) => ['name' => $b['name'], 'color' => $b['color'], 'area' => false, 'values' => array_values($b['values'])])->all()]
        : $a['branches']->map(fn ($b) => ['name' => $b['name'], 'color' => $b['color'], 'area' => true, 'values' => array_values($b['values'])])->all();

    $donutColors = ['tunai' => '#00b894', 'transfer' => '#f2a600', 'debit' => '#6a4ce2', 'kredit' => '#ee7fac', 'qris' => '#008a17'];
    $methodTotal = max(1, $a['methods']->sum('total'));
    $maxProc = max(1, $a['procedures']->max('total') ?? 0);
    $maxDoc = max(1, $a['doctors']->max('total') ?? 0);
@endphp
<div class="w-full">
    <x-page-header :title="$item['title']" :subtitle="$item['subtitle']" />

    {{-- Filter --}}
    <div class="mt-7 flex flex-wrap items-end gap-3">
        <div>
            <label class="label text-xs">Dari</label>
            <input type="date" wire:model.live="from" class="input min-h-10">
        </div>
        <div>
            <label class="label text-xs">Sampai</label>
            <input type="date" wire:model.live="to" class="input min-h-10">
        </div>
        <div class="flex rounded-xl border border-line bg-white p-1" role="group" aria-label="Skala waktu">
            @foreach (AR::SCALES as $key => $label)
                <button type="button" wire:click="setScale('{{ $key }}')" @class(['min-h-8 rounded-lg px-3 text-xs font-medium', 'bg-brand-600 text-white' => $a['scale'] === $key, 'text-muted hover:text-brand-700' => $a['scale'] !== $key])>{{ $label }}</button>
            @endforeach
        </div>
        <div class="flex flex-wrap gap-2">
            @foreach (['3-bulan' => '3 bln', '6-bulan' => '6 bln', '12-bulan' => '12 bln', 'tahun-ini' => 'Tahun ini', '3-tahun' => '3 thn'] as $key => $label)
                <button type="button" wire:click="preset('{{ $key }}')" class="btn-ghost min-h-10 px-3 text-xs">{{ $label }}</button>
            @endforeach
        </div>
        <p class="ml-auto text-xs text-muted">{{ $context->label() }} · {{ $a['from']->translatedFormat('j M Y') }} – {{ $a['to']->translatedFormat('j M Y') }}</p>
    </div>

    <div wire:key="analisa-{{ md5($a['from'].$a['to'].$a['scale'].$context->label()) }}">
        {{-- Angka utama --}}
        <div class="mt-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <div class="card p-5">
                <p class="eyebrow">Pemasukan periode ini</p>
                <p class="mt-2 text-2xl font-semibold tabular-nums">{{ $rp($k['in']) }}</p>
                @if ($k['change'] !== null)
                    <p @class(['mt-1 text-xs font-medium', 'text-brand-600' => $k['change'] >= 0, 'text-rose-ink' => $k['change'] < 0])>
                        {{ $k['change'] >= 0 ? '▲ Naik' : '▼ Turun' }} {{ number_format(abs($k['change']), 1, ',', '.') }}%
                        <span class="font-normal text-muted">vs {{ $k['prev_from']->translatedFormat('j M y') }} – {{ $k['prev_to']->translatedFormat('j M y') }} ({{ $rp($k['prev_in']) }})</span>
                    </p>
                @else
                    <p class="mt-1 text-xs text-muted">Belum ada pembanding periode sebelumnya.</p>
                @endif
            </div>
            <div class="card p-5">
                <p class="eyebrow">Rata-rata per {{ $unit }}</p>
                <p class="mt-2 text-2xl font-semibold tabular-nums">{{ $rp($k['avg']) }}</p>
                <p class="mt-1 text-xs text-muted">{{ $series->count() }} {{ $unit }} di rentang ini</p>
            </div>
            <div class="card p-5">
                <p class="eyebrow">{{ ucfirst($unit) }} tertinggi</p>
                <p class="mt-2 text-2xl font-semibold tabular-nums">{{ $k['best'] ? $rp($k['best']['in']) : '—' }}</p>
                <p class="mt-1 text-xs text-muted">{{ $k['best']['long'] ?? 'Belum ada pemasukan' }}</p>
            </div>
            <div class="card p-5">
                <p class="eyebrow">Laba kas (masuk − keluar)</p>
                <p @class(['mt-2 text-2xl font-semibold tabular-nums', 'text-rose-ink' => $k['net'] < 0])>{{ $rp($k['net']) }}</p>
                <p class="mt-1 text-xs text-muted">Pengeluaran {{ $rp($k['out']) }}</p>
            </div>
        </div>

        {{-- 1. Pemasukan per periode --}}
        <section class="card mt-6 p-5">
            <div class="mb-4">
                <h2 class="text-lg font-semibold">Pemasukan {{ strtolower(AR::SCALES[$a['scale']]) }}{{ $isAll ? ' per cabang' : ' · '.($a['branches']->first()['name'] ?? '') }}</h2>
                <p class="text-xs text-muted">Arahkan kursor / sentuh grafik untuk melihat angka tiap {{ $unit }}. Pemasukan = pembayaran yang diterima kasir (termasuk cicilan tagihan sebagian).</p>
            </div>
            @include('livewire.modules.partials.analisa-line', ['points' => $points, 'lines' => $incomeLines, 'axisLabel' => $axisRp, 'tooltipValue' => $rp])
        </section>

        <div class="mt-6 grid gap-6 xl:grid-cols-2">
            {{-- 2. Top 10 tindakan --}}
            <section class="card p-5">
                <h2 class="text-lg font-semibold">10 tindakan dengan pemasukan terbesar</h2>
                <p class="text-xs text-muted">Dari {{ $a['procedure_kinds'] }} jenis tindakan · total {{ $rp($a['procedure_total']) }}. Nilai sebelum diskon tagihan; hanya tagihan lunas.</p>
                <ol class="mt-4 space-y-3">
                    @forelse ($a['procedures'] as $i => $p)
                        <li title="{{ $p['name'] }}: {{ $rp($p['total']) }} · {{ $p['qty'] }}× · {{ $p['share'] }}% dari pemasukan tindakan">
                            <div class="flex items-baseline justify-between gap-3 text-sm">
                                <span class="min-w-0 truncate"><span class="mr-1.5 text-xs text-muted tabular-nums">{{ $i + 1 }}.</span>{{ $p['name'] }}</span>
                                <span class="shrink-0 tabular-nums"><b>{{ $rp($p['total']) }}</b> <span class="text-xs text-muted">· {{ $p['qty'] }}× · {{ number_format($p['share'], 1, ',', '.') }}%</span></span>
                            </div>
                            <span class="mt-1 block h-2 rounded-full bg-mist"><span class="block h-2 rounded-full bg-brand-600" style="width: {{ max(1, $p['total'] / $maxProc * 100) }}%"></span></span>
                        </li>
                    @empty
                        <li class="py-6 text-center text-sm text-muted">Belum ada tindakan lunas di periode ini.</li>
                    @endforelse
                </ol>
            </section>

            {{-- 3a. Pemasukan vs pengeluaran --}}
            <section class="card p-5">
                <h2 class="text-lg font-semibold">Pemasukan vs pengeluaran</h2>
                <p class="text-xs text-muted">Batang = uang masuk & keluar tiap {{ $unit }}; garis = laba kas (masuk − keluar). Pengeluaran termasuk gaji & bagi hasil yang tercatat.</p>
                @php
                    $cashMax = max($series->max('in') ?? 0, $series->max('out') ?? 0, $series->max('net') ?? 0);
                    [$clo, $chi, $cticks] = AR::axis((float) $cashMax, (float) min(0, $series->min('net') ?? 0));
                    $cspan = max($chi - $clo, 1);
                    $cy = fn ($v) => ($chi - $v) / $cspan * 100;
                    $cn = max($series->count(), 1);
                    $cevery = max(1, (int) ceil($cn / 8));
                    $netPts = $series->values()->map(fn ($s, $i) => round(($i + 0.5) / $cn * 1000, 2).','.round($cy($s['net']), 3))->implode(' ');
                @endphp
                <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted">
                    <span class="flex items-center gap-1.5"><span class="inline-block size-2.5 rounded-sm" style="background:#00b894"></span>Masuk</span>
                    <span class="flex items-center gap-1.5"><span class="inline-block size-2.5 rounded-sm" style="background:#6a4ce2"></span>Keluar</span>
                    <span class="flex items-center gap-1.5"><span class="inline-block h-0.5 w-4 rounded bg-brand-700"></span>Laba kas</span>
                </div>
                <div x-data="{ i: null }" @mouseleave="i = null" class="mt-3">
                    <div class="flex">
                        <div class="relative h-56 w-14 shrink-0 text-right text-[10px] text-muted">
                            @foreach ($cticks as $t)
                                <span class="absolute right-2 -translate-y-1/2 tabular-nums" style="top: {{ $cy($t) }}%">{{ $axisRp($t) }}</span>
                            @endforeach
                        </div>
                        <div class="relative h-56 flex-1">
                            @foreach ($cticks as $t)
                                <div class="absolute inset-x-0 border-t {{ $t == 0 ? 'border-muted/40' : 'border-line/70' }}" style="top: {{ $cy($t) }}%"></div>
                            @endforeach
                            <div class="absolute inset-0 flex">
                                @foreach ($series as $i => $s)
                                    <div class="relative h-full flex-1 cursor-crosshair" :class="i === {{ $i }} && 'bg-mist/70'" @mouseenter="i = {{ $i }}" @click="i = {{ $i }}">
                                        <div class="absolute inset-x-[12%] flex items-end justify-center gap-px" style="top: 0; bottom: {{ 100 - $cy(0) }}%">
                                            <span class="w-1/2 max-w-3 rounded-t" style="background:#00b894; height: {{ $s['in'] / max($chi, 1) * 100 }}%"></span>
                                            <span class="w-1/2 max-w-3 rounded-t" style="background:#6a4ce2; height: {{ $s['out'] / max($chi, 1) * 100 }}%"></span>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                            <svg viewBox="0 0 1000 100" preserveAspectRatio="none" class="pointer-events-none absolute inset-0 h-full w-full overflow-visible" aria-hidden="true">
                                <polyline points="{{ $netPts }}" fill="none" stroke="#26352b" stroke-width="2" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
                            </svg>
                            @foreach ($series as $i => $s)
                                <template x-if="i === {{ $i }}">
                                    <div class="pointer-events-none absolute top-1 z-10 min-w-44 rounded-xl border border-line bg-white px-3 py-2 text-xs shadow-lg"
                                         style="{{ $i < $cn / 2 ? 'left: calc('.(($i + 1) / $cn * 100).'% + 4px)' : 'right: calc('.(100 - $i / $cn * 100).'% + 4px)' }}">
                                        <p class="font-semibold text-brand-700">{{ $s['long'] }}</p>
                                        <p class="mt-1 flex justify-between gap-4"><span class="text-muted">Masuk</span><b class="tabular-nums">{{ $rp($s['in']) }}</b></p>
                                        <p class="flex justify-between gap-4"><span class="text-muted">Keluar</span><b class="tabular-nums">{{ $rp($s['out']) }}</b></p>
                                        <p class="flex justify-between gap-4 border-t border-line pt-1"><span class="text-muted">Laba kas</span><b @class(['tabular-nums', 'text-rose-ink' => $s['net'] < 0])>{{ $rp($s['net']) }}</b></p>
                                    </div>
                                </template>
                            @endforeach
                        </div>
                    </div>
                    <div class="ml-14 mt-2 flex text-[10px] text-muted">
                        @foreach ($series as $i => $s)
                            <span class="flex-1 whitespace-nowrap text-center">{{ $i % $cevery === 0 ? $s['label'] : '' }}</span>
                        @endforeach
                    </div>
                </div>
            </section>

            {{-- 3b. Metode pembayaran --}}
            <section class="card p-5">
                <h2 class="text-lg font-semibold">Komposisi metode pembayaran</h2>
                <p class="text-xs text-muted">Bagian tiap metode dari seluruh pemasukan periode ini.</p>
                @if ($a['methods']->isEmpty())
                    <p class="py-10 text-center text-sm text-muted">Belum ada pembayaran di periode ini.</p>
                @else
                    <div class="mt-4 flex flex-col items-center gap-6 sm:flex-row">
                        <svg viewBox="0 0 42 42" class="size-44 shrink-0 -rotate-90" role="img" aria-label="Komposisi metode pembayaran">
                            <circle cx="21" cy="21" r="15.915" fill="none" stroke="#f1f3ef" stroke-width="6"/>
                            @php $offset = 0; @endphp
                            @foreach ($a['methods'] as $m)
                                @php $pct = $m['total'] / $methodTotal * 100; @endphp
                                <circle cx="21" cy="21" r="15.915" fill="none" stroke="{{ $donutColors[$m['key']] ?? '#6d776b' }}" stroke-width="6"
                                        stroke-dasharray="{{ max(0.01, $pct - ($a['methods']->count() > 1 ? 0.6 : 0)) }} {{ 100 - max(0.01, $pct - ($a['methods']->count() > 1 ? 0.6 : 0)) }}" stroke-dashoffset="{{ -$offset }}">
                                    <title>{{ $m['label'] }}: {{ $rp($m['total']) }} ({{ number_format($pct, 1, ',', '.') }}%)</title>
                                </circle>
                                @php $offset += $pct; @endphp
                            @endforeach
                        </svg>
                        <ul class="w-full space-y-2 text-sm">
                            @foreach ($a['methods'] as $m)
                                <li class="flex items-center justify-between gap-3 border-b border-line pb-2 last:border-0">
                                    <span class="flex items-center gap-2"><span class="inline-block size-3 rounded-sm" style="background: {{ $donutColors[$m['key']] ?? '#6d776b' }}"></span>{{ $m['label'] }}</span>
                                    <span class="tabular-nums"><b>{{ $rp($m['total']) }}</b> <span class="text-xs text-muted">{{ number_format($m['total'] / $methodTotal * 100, 1, ',', '.') }}%</span></span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </section>

            {{-- 3c. Pemasukan per dokter --}}
            <section class="card p-5">
                <h2 class="text-lg font-semibold">Pemasukan tindakan per dokter</h2>
                <p class="text-xs text-muted">Nilai tindakan yang dikerjakan tiap dokter pada tagihan lunas (sebelum diskon tagihan).</p>
                <ol class="mt-4 space-y-3">
                    @forelse ($a['doctors'] as $d)
                        <li title="{{ $d['name'] }}: {{ $rp($d['total']) }} · {{ $d['qty'] }} tindakan">
                            <div class="flex items-baseline justify-between gap-3 text-sm">
                                <span class="min-w-0 truncate">{{ $d['name'] }}</span>
                                <span class="shrink-0 tabular-nums"><b>{{ $rp($d['total']) }}</b> <span class="text-xs text-muted">· {{ $d['qty'] }} tindakan</span></span>
                            </div>
                            <span class="mt-1 block h-2 rounded-full bg-mist"><span class="block h-2 rounded-full bg-sky-ink/80" style="width: {{ max(1, $d['total'] / $maxDoc * 100) }}%"></span></span>
                        </li>
                    @empty
                        <li class="py-6 text-center text-sm text-muted">Belum ada tindakan lunas di periode ini.</li>
                    @endforelse
                </ol>
            </section>
        </div>

        {{-- 3d. Rata-rata pemasukan per kunjungan --}}
        <section class="card mt-6 p-5">
            <div class="mb-4 flex flex-wrap items-end justify-between gap-2">
                <div>
                    <h2 class="text-lg font-semibold">Rata-rata pemasukan per kunjungan</h2>
                    <p class="text-xs text-muted">Pemasukan ÷ kunjungan selesai tiap {{ $unit }}. Naik = nilai tiap pasien yang datang makin besar.</p>
                </div>
                <p class="text-sm">Periode ini: <b class="tabular-nums">{{ $k['per_visit'] !== null ? $rp($k['per_visit']) : '—' }}</b> <span class="text-xs text-muted">· {{ number_format($k['visits'], 0, ',', '.') }} kunjungan</span></p>
            </div>
            @include('livewire.modules.partials.analisa-line', [
                'points' => $points,
                'lines' => [['name' => 'Per kunjungan', 'color' => '#34583c', 'area' => true, 'values' => $series->pluck('per_visit')->all()]],
                'axisLabel' => $axisRp,
                'tooltipValue' => $rp,
                'tooltipExtra' => fn ($i) => '<p class="mt-1 text-muted">'.$series[$i]['visits'].' kunjungan · '.e($rp($series[$i]['in'])).'</p>',
            ])
        </section>
    </div>
</div>
