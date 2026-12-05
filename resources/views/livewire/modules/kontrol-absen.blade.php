{{-- Kontrol absen harian. Data: App\Support\AttendanceBoard + Payroll::employeesForMonth (estimasi upah per jam) --}}
@php
    use App\Support\AttendanceBoard;
    use App\Support\Format;
    use App\Support\Settings;

    $d = $board['date'];
    $s = $board['summary'];
    $jam = fn ($h) => rtrim(rtrim(number_format((float) $h, 2, ',', '.'), '0'), ',');
@endphp
<div class="w-full">
    <x-page-header :title="$item['title']" :subtitle="$item['subtitle']">
        <a href="{{ route('absensi') }}" wire:navigate class="btn-soft">Koreksi di Absensi</a>
    </x-page-header>

    {{-- Pilih tanggal --}}
    <div class="mt-7 flex flex-wrap items-center gap-2">
        <button type="button" wire:click="shiftDay(-1)" class="btn-ghost min-h-10 px-3" aria-label="Hari sebelumnya">◀</button>
        <input type="date" wire:model.live="date" class="input min-h-10 w-44" aria-label="Tanggal">
        <button type="button" wire:click="shiftDay(1)" class="btn-ghost min-h-10 px-3" aria-label="Hari berikutnya">▶</button>
        <button type="button" wire:click="goToday" class="btn-ghost min-h-10 px-3 text-xs">Hari ini</button>
        <p class="ml-auto text-xs text-muted">{{ $context->label() }} · {{ $d->translatedFormat('l, j F Y') }}</p>
    </div>

    {{-- Ringkasan --}}
    <div class="mt-6 grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6">
        @foreach ([
            ['Terjadwal', $s['scheduled'], ''],
            ['Sudah absen', $s['present'], 'text-brand-600'],
            ['Terlambat', $s['late'], $s['late'] ? 'text-amber-ink' : ''],
            ['Belum datang / tidak hadir', $s['absent'], $s['absent'] ? 'text-rose-ink' : ''],
            ['Belum clock out', $s['open'], $s['open'] ? 'text-amber-ink' : ''],
            ['Di luar jadwal', $s['unscheduled'], ''],
        ] as [$label, $value, $tone])
            <div class="card p-4">
                <p class="text-[12px] text-muted">{{ $label }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums {{ $tone }}">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    {{-- Per cabang & shift --}}
    @foreach ($board['branches'] as $b)
        <section class="card mt-6 overflow-x-auto" wire:key="kb-{{ $b['branch']->id }}">
            <div class="flex flex-wrap items-baseline justify-between gap-2 p-5 pb-2">
                <h2 class="text-lg font-semibold">{{ $b['branch']->name }}</h2>
                <p class="text-xs text-muted">Jam kerja: {{ $b['branch']->hoursLabel($d) }}</p>
            </div>
            @foreach ($b['shifts'] as $shift => $rows)
                <h3 class="px-5 pt-3 pb-1 text-[11px] font-semibold tracking-wide text-muted uppercase">Shift {{ \App\Models\DoctorShiftAttendance::SHIFT_LABELS[$shift] }}</h3>
                @if ($rows->isEmpty())
                    <p class="px-5 pb-3 text-sm text-muted">Tidak ada jadwal maupun absen.</p>
                @else
                    <table class="w-full min-w-[820px] text-left text-sm">
                        <thead class="bg-canvas/70 text-[10px] font-medium text-muted uppercase">
                            <tr>
                                <th class="py-2.5 pl-5">Nama</th><th>Jadwal</th><th>Masuk</th><th>Pulang</th><th>Status</th>
                                <th class="text-right">Jam dibayar</th><th class="pr-5 text-right">Estimasi upah</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $r)
                                @php [$label, $tone] = AttendanceBoard::STATUSES[$r['status']]; $rec = $r['record']; @endphp
                                <tr wire:key="{{ $r['key'] }}" class="border-b border-line last:border-0">
                                    <td class="py-3 pl-5">
                                        <p class="font-medium">{{ $r['name'] }}</p>
                                        <p class="text-[11px] text-muted">{{ $r['role'] }}</p>
                                    </td>
                                    <td class="text-[13px]">{{ $r['plan'] ?? '—' }}
                                        @unless ($r['scheduled'])<span class="pill ml-1 bg-indigo-soft text-[10px] text-indigo-ink">Di luar jadwal</span>@endunless
                                    </td>
                                    <td class="text-[13px] tabular-nums">
                                        @if ($rec)
                                            {{ $rec->check_in_at?->format('H:i') ?? 'dicentang' }}
                                            @if ($r['late'] > 0)<span class="block text-[11px] font-medium text-amber-ink">Terlambat {{ $r['late'] >= 60 ? intdiv($r['late'], 60).' j ' : '' }}{{ $r['late'] % 60 }} mnt</span>@endif
                                        @else — @endif
                                    </td>
                                    <td class="text-[13px] tabular-nums">{{ $rec?->check_out_at?->format('H:i') ?? '—' }}
                                        @if ($r['overtime'] > 0)<span class="block text-[11px] text-muted">Lembur {{ $jam($r['overtime'] / 60) }} jam</span>@endif
                                    </td>
                                    <td>
                                        <span class="pill {{ $tone }}">{{ $label }}</span>
                                        @if ($r['manual'])<span class="block text-[11px] text-muted">Input manual Owner</span>@endif
                                    </td>
                                    <td class="text-right text-[13px] tabular-nums">
                                        @if ($r['pay'])
                                            {{ $jam($r['pay']['minutes'] / 60) }} jam
                                            @if ($r['pay']['estimated'])<span class="block text-[11px] text-amber-ink">perkiraan dari jadwal</span>@endif
                                        @else <span class="text-muted">—</span> @endif
                                    </td>
                                    <td class="pr-5 text-right text-[13px] tabular-nums">
                                        @if ($r['pay'])
                                            {{ Format::rupiah($r['pay']['amount']) }}
                                            <span class="block text-[11px] text-muted">× {{ Format::rupiah($r['pay']['rate']) }}/jam</span>
                                        @else <span class="text-muted">—</span> @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            @endforeach
            <div class="h-2"></div>
        </section>
    @endforeach

    {{-- Bulan berjalan per asisten (angka sama dengan menu Gaji) --}}
    <section class="card mt-6 overflow-x-auto">
        <div class="p-5 pb-2">
            <h2 class="text-lg font-semibold">Upah asisten {{ $d->translatedFormat('F Y') }} s.d. hari ini</h2>
            <p class="text-xs text-muted">
                @if ($board['hourly'])
                    Jam per shift = pulang − masuk − lembur, dibulatkan turun per {{ Settings::HOUR_ROUNDING_OPTIONS[Settings::hourRounding()] }}. Semua cabang; sama dengan menu Gaji (belum termasuk fee asisten & bonus).
                @else
                    Bulan ini masih upah per shift (gaji per jam mulai {{ \Carbon\Carbon::parse(Settings::get('assistant_hourly_from').'-01')->translatedFormat('F Y') }}).
                @endif
            </p>
        </div>
        <table class="w-full min-w-[720px] text-left text-sm">
            <thead class="bg-canvas/70 text-[10px] font-medium text-muted uppercase">
                <tr>
                    <th class="py-2.5 pl-5">Asisten</th><th class="text-right">Jam dibayar</th><th class="text-right">Tarif/jam</th>
                    <th class="text-right">Upah jam</th><th class="text-right">Lembur</th><th class="pr-5 text-right">Upah + lembur</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($assistants as $a)
                    <tr wire:key="ka-{{ $a['employee']->id }}" class="border-b border-line last:border-0">
                        <td class="py-3 pl-5 font-medium">{{ $a['employee']->name }}
                            @if (($a['estimated_count'] ?? 0) > 0)<span class="block text-[11px] font-normal text-amber-ink">{{ $a['estimated_count'] }} shift perkiraan dari jadwal</span>@endif
                        </td>
                        <td class="text-right tabular-nums">{{ ($a['pay_mode'] ?? '') === 'jam' ? $jam($a['paid_hours']).' jam' : $a['shift_morning'].' pagi · '.$a['shift_evening'].' sore' }}</td>
                        <td @class(['text-right tabular-nums', 'text-rose-ink' => ($a['pay_mode'] ?? '') === 'jam' && $a['hourly_rate'] === 0])>{{ ($a['pay_mode'] ?? '') === 'jam' ? Format::rupiah($a['hourly_rate']) : '—' }}</td>
                        <td class="text-right tabular-nums">{{ Format::rupiah($a['ud']) }}</td>
                        <td class="text-right tabular-nums">{{ Format::rupiah($a['overtime']) }}
                            @if ($a['overtime_hours'] > 0)<span class="block text-[11px] text-muted">{{ $jam($a['overtime_hours']) }} jam</span>@endif
                        </td>
                        <td class="pr-5 text-right font-semibold tabular-nums">{{ Format::rupiah($a['ud'] + $a['overtime']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-5 py-6 text-center text-sm text-muted">Belum ada asisten aktif.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
</div>
