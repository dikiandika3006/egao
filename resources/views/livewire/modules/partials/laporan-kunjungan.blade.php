{{-- Tab Kunjungan di Laporan: rekap pasien baru/lama, tren, demografi, tindakan, operasional, retensi. Data: App\Support\VisitReport --}}
@php
    $s = $v['summary'];
    $p = $v['previous'];
    $pct = fn ($part, $total) => $total ? round($part / $total * 100) : 0;
    $delta = function ($now, $before) {
        if (! $before) {
            return $now ? ['baru', 'text-muted'] : null;
        }
        $d = round(($now - $before) / $before * 100);

        return [($d > 0 ? '▲ ' : ($d < 0 ? '▼ ' : '')).abs($d).'%', $d > 0 ? 'text-brand-600' : ($d < 0 ? 'text-rose-ink' : 'text-muted')];
    };
    $maxMonth = max(1, $v['monthly']->max(fn ($m) => max($m['visits'], $m['projected_visits'] ?? 0)));
    $maxAge = max(1, $v['ages']->max('total'));
    $maxWeek = max(1, $v['weekdays']->max('count'));
    $maxHour = max(1, $v['hours']->max('count') ?? 0);
    $thisMonth = $v['monthly']->first(fn ($m) => $m['projected_visits'] !== null);
@endphp

<div class="mt-6 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
    @foreach ([
        ['Kunjungan', $s['visits'], $p['visits'], 'bg-leaf-100'],
        ['Pasien unik', $s['patients'], $p['patients'], ''],
        ['Pasien baru', $s['new'], $p['new'], 'bg-leaf-100'],
        ['Pasien lama', $s['old'], $p['old'], ''],
        ['Rata-rata / hari', $s['per_day'], $p['per_day'], ''],
        ['Tidak hadir', $s['absent'], $p['absent'], ''],
    ] as [$label, $now, $before, $bg])
        @php $d = $delta($now, $before); @endphp
        <div class="card {{ $bg }} p-4">
            <p class="text-[12px] text-muted">{{ $label }}</p>
            <p class="mt-2 text-[22px] font-semibold tracking-tight">{{ $now }}</p>
            <p class="mt-0.5 text-[11px] text-muted">
                @if ($d)<span class="{{ $d[1] }} font-semibold">{{ $d[0] }}</span>@endif
                vs {{ $before }} periode lalu
            </p>
        </div>
    @endforeach
</div>
<p class="mt-2 text-[11px] text-muted">Periode lalu: {{ $v['prevFrom']->translatedFormat('j M Y') }} – {{ $v['prevTo']->translatedFormat('j M Y') }} ({{ $v['days'] }} hari). Kunjungan = pasien hadir (tidak termasuk yang tidak hadir).</p>

{{-- Tren bulanan & perkiraan --}}
<div class="mt-6 grid min-w-0 gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
    <section class="card p-5">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-lg font-semibold">Kunjungan & pasien baru per bulan</h2>
            <div class="flex gap-3 text-[11px] text-muted">
                <span class="flex items-center gap-1"><span class="inline-block size-2.5 rounded-sm bg-brand-600/25"></span>Kunjungan</span>
                <span class="flex items-center gap-1"><span class="inline-block size-2.5 rounded-sm bg-leaf-500"></span>Pasien baru</span>
                <span class="flex items-center gap-1"><span class="inline-block size-2.5 rounded-sm border border-dashed border-brand-500"></span>Proyeksi</span>
            </div>
        </div>
        <div class="mt-4 overflow-x-auto">
            <div class="flex h-52 min-w-[560px] items-end gap-2">
                @foreach ($v['monthly'] as $m)
                    <div class="flex h-full flex-1 flex-col items-center justify-end" title="{{ $m['month']->translatedFormat('F Y') }}: {{ $m['visits'] }} kunjungan, {{ $m['new'] }} pasien baru">
                        <span class="mb-1 text-[10px] font-semibold text-brand-600">{{ $m['new'] ?: '' }}</span>
                        <div class="relative flex w-full flex-1 items-end">
                            @if ($m['projected_visits'])
                                <div class="absolute inset-x-0 bottom-0 rounded-t border border-dashed border-brand-500" style="height: {{ $pct($m['projected_visits'], $maxMonth) }}%"></div>
                            @endif
                            <div class="relative w-full rounded-t bg-brand-600/25" style="height: {{ $pct($m['visits'], $maxMonth) }}%">
                                <div class="absolute inset-x-0 bottom-0 rounded-t bg-leaf-500" style="height: {{ $pct($m['new'], max(1, $m['visits'])) }}%"></div>
                            </div>
                        </div>
                        <span class="mt-1 text-[10px] text-muted">{{ $m['month']->translatedFormat('M') }}</span>
                        <span class="text-[10px] font-medium">{{ $m['visits'] }}</span>
                    </div>
                @endforeach
            </div>
        </div>
        <p class="mt-3 text-[11px] text-muted"><span class="sm:hidden">Geser grafik ke samping untuk melihat semua bulan. </span>Angka hijau di atas batang = pasien baru. 12 bulan sampai {{ $v['to']->translatedFormat('F Y') }}.</p>
    </section>

    <section class="card space-y-4 p-5">
        <div>
            <p class="eyebrow">Bulan ini</p>
            @if ($thisMonth)
                <p class="mt-1 text-sm"><b class="text-[22px]">{{ $thisMonth['new'] }}</b> pasien baru · {{ $thisMonth['visits'] }} kunjungan</p>
                <p class="mt-1 text-[12px] text-muted">Proyeksi akhir {{ $thisMonth['month']->translatedFormat('F') }}: ± <b>{{ $thisMonth['projected_new'] }}</b> pasien baru, ± {{ $thisMonth['projected_visits'] }} kunjungan (laju per hari sampai hari ini).</p>
            @else
                <p class="mt-1 text-[12px] text-muted">Rentang tanggal tidak mencakup bulan berjalan.</p>
            @endif
        </div>
        <div class="border-t border-line pt-4">
            <p class="eyebrow">Perkiraan {{ $v['forecast']['month']->translatedFormat('F Y') }}</p>
            <ul class="mt-2 space-y-1.5 text-sm">
                <li class="flex justify-between"><span>Janji temu terjadwal</span><b>{{ $v['forecast']['appointments'] }}</b></li>
                <li class="flex justify-between"><span>… dari pasien yang belum pernah datang</span><b>{{ $v['forecast']['appointments_new'] }}</b></li>
                <li class="flex justify-between"><span>Perkiraan pasien baru</span><b>{{ $v['forecast']['avg_new'] !== null ? '± '.$v['forecast']['avg_new'] : '—' }}</b></li>
                <li class="flex justify-between"><span>Perkiraan kunjungan</span><b>{{ $v['forecast']['avg_visits'] !== null ? '± '.$v['forecast']['avg_visits'] : '—' }}</b></li>
            </ul>
            <p class="mt-2 text-[11px] text-muted">
                @if ($v['forecast']['basis_months'])
                    Perkiraan = rata-rata {{ $v['forecast']['basis_months'] }} bulan penuh terakhir. Bukan angka pasti; makin lama aplikasi dipakai, makin akurat.
                @else
                    Belum ada data bulan penuh sebelumnya untuk perkiraan.
                @endif
            </p>
        </div>
    </section>
</div>

{{-- Demografi --}}
<h2 class="mt-8 text-lg font-semibold">Demografi pasien <span class="text-sm font-normal text-muted">· {{ $v['gender']['total'] }} pasien yang datang di periode ini</span></h2>
<div class="mt-3 grid min-w-0 gap-6 lg:grid-cols-[340px_minmax(0,1fr)]">
    <section class="card p-5">
        <h3 class="font-semibold">Jenis kelamin</h3>
        @php $g = $v['gender']; @endphp
        <div class="mt-4 flex h-3 overflow-hidden rounded-full bg-mist">
            <div class="bg-sky-ink/70" style="width: {{ $pct($g['L'], $g['total']) }}%"></div>
            <div class="bg-rose-ink/60" style="width: {{ $pct($g['P'], $g['total']) }}%"></div>
        </div>
        <div class="mt-3 grid grid-cols-2 gap-3 text-sm">
            <div><p class="flex items-center gap-1.5 text-muted"><span class="inline-block size-2.5 rounded-sm bg-sky-ink/70"></span>Laki-laki</p><p class="mt-1 text-xl font-semibold">{{ $g['L'] }} <span class="text-sm font-normal text-muted">{{ $pct($g['L'], $g['total']) }}%</span></p></div>
            <div><p class="flex items-center gap-1.5 text-muted"><span class="inline-block size-2.5 rounded-sm bg-rose-ink/60"></span>Perempuan</p><p class="mt-1 text-xl font-semibold">{{ $g['P'] }} <span class="text-sm font-normal text-muted">{{ $pct($g['P'], $g['total']) }}%</span></p></div>
        </div>
        <table class="mt-4 w-full text-sm">
            <thead class="text-[10px] text-muted uppercase"><tr><th class="py-1 text-left"></th><th class="text-right">L</th><th class="text-right">P</th></tr></thead>
            <tbody>
                <tr class="border-t border-line"><td class="py-2">Pasien baru</td><td class="text-right">{{ $g['new']['L'] }}</td><td class="text-right">{{ $g['new']['P'] }}</td></tr>
                <tr class="border-t border-line"><td class="py-2">Pasien lama</td><td class="text-right">{{ $g['old']['L'] }}</td><td class="text-right">{{ $g['old']['P'] }}</td></tr>
            </tbody>
        </table>
    </section>

    <section class="card p-5">
        <h3 class="font-semibold">Kelompok umur</h3>
        <ul class="mt-4 space-y-2.5 text-sm">
            @foreach ($v['ages'] as $a)
                <li class="grid grid-cols-[64px_minmax(0,1fr)_auto] items-center gap-2 sm:grid-cols-[110px_minmax(0,1fr)_120px] sm:gap-3">
                    <span>{{ $a['label'] }}{{ $a['label'] === \App\Support\VisitReport::UNKNOWN_AGE ? '' : ' th' }}</span>
                    <span class="flex h-3 overflow-hidden rounded-full bg-mist" style="width: {{ max(2, $pct($a['total'], $maxAge)) }}%">
                        <span class="bg-sky-ink/70" style="width: {{ $pct($a['L'], max(1, $a['total'])) }}%"></span>
                        <span class="bg-rose-ink/60" style="width: {{ $pct($a['P'], max(1, $a['total'])) }}%"></span>
                    </span>
                    <span class="text-right"><b>{{ $a['total'] }}</b> <span class="block text-[11px] text-muted sm:inline">L {{ $a['L'] }} · P {{ $a['P'] }}</span></span>
                </li>
            @endforeach
        </ul>
        <p class="mt-3 text-[11px] text-muted">Umur dihitung pada {{ $v['to']->translatedFormat('j M Y') }}. "Tidak diketahui" = tanggal lahir kosong (umumnya data impor).</p>
    </section>
</div>

<div class="mt-6 grid gap-6 md:grid-cols-2">
    <section class="card p-5">
        <h3 class="font-semibold">Pekerjaan terbanyak</h3>
        <ul class="mt-3 divide-y divide-line text-sm">
            @forelse ($v['occupations'] as $o)
                <li class="flex justify-between py-2"><span @class(['text-muted' => $o['label'] === 'Tidak diisi'])>{{ $o['label'] }}</span><b>{{ $o['count'] }}</b></li>
            @empty
                <li class="py-2 text-muted">—</li>
            @endforelse
        </ul>
    </section>
    <section class="card p-5">
        <h3 class="font-semibold">Perujuk pasien baru</h3>
        <ul class="mt-3 divide-y divide-line text-sm">
            @forelse ($v['referrers'] as $o)
                <li class="flex justify-between py-2"><span>{{ $o['label'] }}</span><b>{{ $o['count'] }}</b></li>
            @empty
                <li class="py-2 text-muted">Belum ada pasien baru rujukan di periode ini.</li>
            @endforelse
        </ul>
        <p class="mt-2 text-[11px] text-muted">Dari kolom "Dirujuk oleh" di data pasien.</p>
    </section>
</div>

{{-- Tindakan & diagnosis --}}
<h2 class="mt-8 text-lg font-semibold">Tindakan & diagnosis</h2>
<div class="mt-3 grid min-w-0 gap-6 lg:grid-cols-[320px_minmax(0,1fr)]">
    <section class="card p-5">
        <h3 class="font-semibold">Per kategori</h3>
        @php $maxCat = max(1, $v['categories']->max('qty') ?? 0); @endphp
        <ul class="mt-3 space-y-2.5 text-sm">
            @forelse ($v['categories'] as $c)
                <li>
                    <span class="flex justify-between"><span>{{ $c['category'] }}</span><b>{{ $c['qty'] }}×</b></span>
                    <span class="mt-1 block h-1.5 rounded-full bg-mist"><span class="block h-1.5 rounded-full bg-leaf-500" style="width: {{ $pct($c['qty'], $maxCat) }}%"></span></span>
                    <span class="mt-0.5 block text-[11px] text-muted">{{ $c['patients'] }} pasien · @rupiah($c['total'])</span>
                </li>
            @empty
                <li class="text-muted">Belum ada tindakan di periode ini.</li>
            @endforelse
        </ul>
    </section>
    <section class="card overflow-x-auto">
        <h3 class="px-5 pt-5 font-semibold">Tindakan terbanyak</h3>
        <table class="mt-3 w-full min-w-[520px] text-left text-sm">
            <thead class="bg-canvas/70 text-[10px] font-medium text-muted uppercase">
                <tr><th class="py-3 pl-5">Tindakan</th><th>Kategori</th><th class="text-right">Jumlah</th><th class="text-right">Pasien</th><th class="pr-5 text-right">Nilai</th></tr>
            </thead>
            <tbody>
                @forelse ($v['procedures'] as $r)
                    <tr class="border-b border-line last:border-0">
                        <td class="py-2.5 pl-5 font-medium">{{ $r['name'] }}</td>
                        <td class="text-[13px] text-muted">{{ $r['category'] ?: '—' }}</td>
                        <td class="text-right">{{ $r['qty'] }}</td>
                        <td class="text-right">{{ $r['patients'] }}</td>
                        <td class="pr-5 text-right font-semibold">@rupiah($r['total'])</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-10 text-center text-muted">Belum ada tindakan di periode ini.</td></tr>
                @endforelse
            </tbody>
        </table>
        <p class="px-5 py-3 text-[11px] text-muted">Dari tagihan kunjungan di periode ini (tidak termasuk tagihan batal & biaya admin/pendaftaran).</p>
    </section>
</div>

<section class="card mt-6 p-5">
    <h3 class="font-semibold">Diagnosis terbanyak (ICD-10)</h3>
    <ul class="mt-3 grid gap-x-8 divide-y divide-line text-sm md:grid-cols-2 md:divide-y-0">
        @forelse ($v['diagnoses'] as $d)
            <li class="flex justify-between gap-3 py-2 md:border-b md:border-line"><span><span class="text-[12px] font-semibold text-brand-600">{{ $d['code'] }}</span> {{ $d['name'] }}</span><b>{{ $d['count'] }}</b></li>
        @empty
            <li class="py-2 text-muted">Belum ada diagnosis di periode ini.</li>
        @endforelse
    </ul>
</section>

{{-- Operasional --}}
<h2 class="mt-8 text-lg font-semibold">Operasional</h2>
<div class="mt-3 grid min-w-0 gap-6 lg:grid-cols-2">
    <section class="card overflow-x-auto">
        <h3 class="px-5 pt-5 font-semibold">Per dokter</h3>
        <table class="mt-3 w-full text-left text-sm">
            <thead class="bg-canvas/70 text-[10px] font-medium text-muted uppercase">
                <tr><th class="py-3 pl-5">Dokter</th><th class="text-right">Kunjungan</th><th class="text-right">Pasien</th><th class="pr-5 text-right">Pasien baru</th></tr>
            </thead>
            <tbody>
                @forelse ($v['doctors'] as $d)
                    <tr class="border-b border-line last:border-0">
                        <td class="py-2.5 pl-5 font-medium">{{ $d['name'] }}</td>
                        <td class="text-right">{{ $d['visits'] }}</td>
                        <td class="text-right">{{ $d['patients'] }}</td>
                        <td class="pr-5 text-right">{{ $d['new'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="py-10 text-center text-muted">—</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>

    <section class="card p-5">
        <h3 class="font-semibold">Janji temu di periode ini</h3>
        @php $ap = $v['appointments']; @endphp
        <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
            @foreach ($ap['status'] as $st)
                <div class="rounded-xl bg-mist p-3"><p class="text-[11px] text-muted">{{ $st['label'] }}</p><p class="mt-1 text-lg font-semibold">{{ $st['count'] }}</p></div>
            @endforeach
        </div>
        <ul class="mt-4 space-y-1.5 text-sm">
            <li class="flex justify-between"><span>Tingkat kedatangan janji temu</span><b>{{ $ap['arrival_rate'] !== null ? $ap['arrival_rate'].'%' : '—' }}</b></li>
            <li class="flex justify-between"><span>Kontrol yang disarankan dokter → datang</span><b>{{ $ap['control_arrived'] }}/{{ $ap['control_total'] }}{{ $ap['control_rate'] !== null ? ' ('.$ap['control_rate'].'%)' : '' }}</b></li>
            <li class="flex justify-between"><span>Rata-rata tunggu sampai dipanggil</span><b>{{ $v['waiting']['avg'] !== null ? $v['waiting']['avg'].' menit' : '—' }}</b></li>
            <li class="flex justify-between"><span>Median tunggu</span><b>{{ $v['waiting']['median'] !== null ? $v['waiting']['median'].' menit' : '—' }}</b></li>
        </ul>
        <p class="mt-2 text-[11px] text-muted">Tingkat kedatangan = datang ÷ (datang + tidak datang); janji yang masih terjadwal atau dibatalkan tidak dihitung.</p>
    </section>

    <section class="card p-5">
        <h3 class="font-semibold">Hari tersibuk</h3>
        <ul class="mt-3 space-y-2 text-sm">
            @foreach ($v['weekdays'] as $d)
                <li class="grid grid-cols-[56px_minmax(0,1fr)_auto] items-center gap-2 sm:grid-cols-[70px_minmax(0,1fr)_110px] sm:gap-3">
                    <span>{{ $d['label'] }}</span>
                    <span class="h-2.5 rounded-full bg-mist"><span class="block h-2.5 rounded-full bg-brand-600/70" style="width: {{ $pct($d['count'], $maxWeek) }}%"></span></span>
                    <span class="text-right"><b>{{ $d['count'] }}</b> <span class="text-[11px] text-muted">± {{ $d['avg'] }}/hari</span></span>
                </li>
            @endforeach
        </ul>
    </section>

    <section class="card p-5">
        <h3 class="font-semibold">Jam kedatangan</h3>
        @if ($v['hours']->isEmpty())
            <p class="mt-3 text-sm text-muted">—</p>
        @else
            <div class="mt-4 flex h-36 items-end gap-1">
                @foreach ($v['hours'] as $h)
                    <div class="flex h-full flex-1 flex-col items-center justify-end" title="{{ $h['label'] }}: {{ $h['count'] }} pasien">
                        <span class="text-[10px] font-medium">{{ $h['count'] ?: '' }}</span>
                        <div class="w-full rounded-t bg-leaf-500" style="height: {{ $pct($h['count'], $maxHour) }}%"></div>
                        <span class="mt-1 text-[9px] text-muted">{{ substr($h['label'], 0, 2) }}</span>
                    </div>
                @endforeach
            </div>
            <p class="mt-2 text-[11px] text-muted">Jam pasien didaftarkan ke antrean.</p>
        @endif
    </section>
</div>

{{-- Retensi --}}
<h2 class="mt-8 text-lg font-semibold">Retensi pasien</h2>
<div class="mt-3 grid min-w-0 gap-6 lg:grid-cols-[320px_minmax(0,1fr)]">
    <section class="card p-5">
        <h3 class="font-semibold">Pasien baru yang kembali</h3>
        @php $rt = $v['retention']; @endphp
        <p class="mt-3 text-[26px] font-semibold">{{ $rt['rate'] !== null ? $rt['rate'].'%' : '—' }}</p>
        <p class="text-sm text-muted">{{ $rt['returned'] }} dari {{ $rt['new'] }} pasien baru di periode ini sudah datang lagi.</p>
        <div class="mt-5 border-t border-line pt-4">
            <h3 class="font-semibold">Lama tidak kembali</h3>
            <p class="mt-2 text-[26px] font-semibold">{{ $v['lapsed']['total'] }}</p>
            <p class="text-sm text-muted">pasien dengan kunjungan terakhir {{ \App\Support\VisitReport::LAPSED_MIN_MONTHS }}–{{ \App\Support\VisitReport::LAPSED_MAX_MONTHS }} bulan lalu. Cocok untuk diingatkan kontrol rutin.</p>
        </div>
    </section>
    <section class="card overflow-x-auto">
        <h3 class="px-5 pt-5 font-semibold">Daftar pasien lama tidak kembali <span class="text-sm font-normal text-muted">(50 teratas, paling sering datang)</span></h3>
        <table class="mt-3 w-full min-w-[520px] text-left text-sm">
            <thead class="bg-canvas/70 text-[10px] font-medium text-muted uppercase">
                <tr><th class="py-3 pl-5">Pasien</th><th>Telepon</th><th>Kunjungan terakhir</th><th class="pr-5 text-right">Total kunjungan</th></tr>
            </thead>
            <tbody>
                @forelse ($v['lapsed']['rows'] as $r)
                    <tr class="border-b border-line last:border-0">
                        <td class="py-2.5 pl-5"><p class="font-medium">{{ $r['patient']->name }}</p><p class="text-[11px] text-muted">{{ $r['patient']->rmCode() }}</p></td>
                        <td class="text-[13px] text-muted">{{ $r['patient']->maskedPhone() }}</td>
                        <td class="text-[13px]">{{ $r['last']->translatedFormat('j M Y') }}</td>
                        <td class="pr-5 text-right">{{ $r['count'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="py-10 text-center text-muted">Tidak ada pasien yang lama tidak kembali.</td></tr>
                @endforelse
            </tbody>
        </table>
        <p class="px-5 py-3 text-[11px] text-muted">Menurut cabang asal pasien; termasuk riwayat kunjungan hasil impor. Daftar lengkap ada di ekspor Excel.</p>
    </section>
</div>
