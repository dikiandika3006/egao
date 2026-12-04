{{--
    Grafik garis/area SVG (gaya grafik saham) dengan garis bantu & tooltip saat disentuh/hover.
    $points: list ['label','long'] per titik · $lines: list ['name','color','values'(list),'area'(bool)] · $axisLabel: fn(nilai) teks sumbu
--}}
@php
    $n = count($points);
    $all = collect($lines)->flatMap(fn ($l) => array_filter($l['values'], fn ($v) => $v !== null));
    [$lo, $hi, $ticks] = \App\Support\AnalyticsReport::axis((float) ($all->max() ?? 0), (float) ($all->min() ?? 0));
    $span = max($hi - $lo, 1);
    $x = fn (int $i) => ($i + 0.5) / max($n, 1) * 1000;
    $y = fn ($v) => ($hi - $v) / $span * 100;
    $every = max(1, (int) ceil($n / 8));
    $uid = 'g'.substr(md5(json_encode([$lines, $points])), 0, 8);
@endphp
<div x-data="{ i: null }" @mouseleave="i = null" class="relative">
    @if (count($lines) > 1)
        <div class="mb-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted">
            @foreach ($lines as $l)
                <span class="flex items-center gap-1.5"><span class="inline-block h-0.5 w-4 rounded" style="background: {{ $l['color'] }}; height: {{ ($l['area'] ?? false) ? 3 : 2 }}px"></span>{{ $l['name'] }}</span>
            @endforeach
        </div>
    @endif

    <div class="flex">
        {{-- Sumbu Y --}}
        <div class="relative h-60 w-14 shrink-0 text-right text-[10px] text-muted sm:h-72">
            @foreach ($ticks as $t)
                <span class="absolute right-2 -translate-y-1/2 tabular-nums" style="top: {{ $y($t) }}%">{{ $axisLabel($t) }}</span>
            @endforeach
        </div>

        <div class="relative h-60 flex-1 sm:h-72">
            @foreach ($ticks as $t)
                <div class="absolute inset-x-0 border-t {{ $t == 0 ? 'border-muted/40' : 'border-line/70' }}" style="top: {{ $y($t) }}%"></div>
            @endforeach

            <svg viewBox="0 0 1000 100" preserveAspectRatio="none" class="absolute inset-0 h-full w-full overflow-visible" aria-hidden="true">
                <defs>
                    @foreach ($lines as $k => $l)
                        <linearGradient id="{{ $uid }}-{{ $k }}" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stop-color="{{ $l['color'] }}" stop-opacity="0.22"/>
                            <stop offset="100%" stop-color="{{ $l['color'] }}" stop-opacity="0.02"/>
                        </linearGradient>
                    @endforeach
                </defs>
                @foreach ($lines as $k => $l)
                    @php
                        $pts = collect($l['values'])->map(fn ($v, $i) => $v === null ? null : round($x($i), 2).','.round($y($v), 3))->filter()->values();
                    @endphp
                    @if ($pts->isNotEmpty())
                        @if ($l['area'] ?? false)
                            @php
                                $first = explode(',', $pts->first())[0];
                                $last = explode(',', $pts->last())[0];
                                $base = round($y(max($lo, 0)), 3);
                            @endphp
                            <path d="M{{ $pts->implode(' L') }} L{{ $last }},{{ $base }} L{{ $first }},{{ $base }} Z" fill="url(#{{ $uid }}-{{ $k }})" stroke="none"/>
                        @endif
                        <polyline points="{{ $pts->implode(' ') }}" fill="none" stroke="{{ $l['color'] }}" stroke-width="{{ ($l['area'] ?? false) ? 2.5 : 2 }}" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke"/>
                    @endif
                @endforeach
            </svg>

            {{-- Titik aktif, garis bantu, dan tooltip --}}
            @foreach ($points as $i => $p)
                <template x-if="i === {{ $i }}">
                    <div>
                        <div class="pointer-events-none absolute inset-y-0 border-l border-dashed border-brand-700/40" style="left: {{ $x($i) / 10 }}%"></div>
                        @foreach ($lines as $l)
                            @if (($l['values'][$i] ?? null) !== null)
                                <span class="pointer-events-none absolute size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full ring-2 ring-white" style="left: {{ $x($i) / 10 }}%; top: {{ $y($l['values'][$i]) }}%; background: {{ $l['color'] }}"></span>
                            @endif
                        @endforeach
                        <div class="pointer-events-none absolute top-1 z-10 min-w-44 rounded-xl border border-line bg-white px-3 py-2 text-xs shadow-lg"
                             style="{{ $i < $n / 2 ? 'left: calc('.($x($i) / 10).'% + 10px)' : 'right: calc('.(100 - $x($i) / 10).'% + 10px)' }}">
                            <p class="font-semibold text-brand-700">{{ $p['long'] }}</p>
                            @foreach ($lines as $l)
                                <p class="mt-1 flex items-center justify-between gap-4">
                                    <span class="flex items-center gap-1.5 text-muted"><span class="inline-block size-2 rounded-full" style="background: {{ $l['color'] }}"></span>{{ $l['name'] }}</span>
                                    <b class="tabular-nums text-brand-700">{{ ($l['values'][$i] ?? null) === null ? '—' : $tooltipValue($l['values'][$i]) }}</b>
                                </p>
                            @endforeach
                            @isset($tooltipExtra)
                                {!! $tooltipExtra($i) !!}
                            @endisset
                        </div>
                    </div>
                </template>
            @endforeach

            {{-- Area sentuh per titik (lebih lebar dari garis) --}}
            <div class="absolute inset-0 flex">
                @foreach ($points as $i => $p)
                    <div class="h-full flex-1 cursor-crosshair" @mouseenter="i = {{ $i }}" @click="i = {{ $i }}"></div>
                @endforeach
            </div>
        </div>
    </div>

    {{-- Sumbu X --}}
    <div class="ml-14 mt-2 flex text-[10px] text-muted">
        @foreach ($points as $i => $p)
            <span class="flex-1 overflow-visible whitespace-nowrap text-center">{{ $i % $every === 0 ? $p['label'] : '' }}</span>
        @endforeach
    </div>
</div>
