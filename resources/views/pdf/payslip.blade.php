@php
    use App\Support\Format;
    $pct = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
    $isDoctor = $type === 'doctor';
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Slip gaji {{ $payee->name }} {{ $month->translatedFormat('F Y') }}</title>
    <style>
        @page { margin: 14mm 12mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #26352b; line-height: 1.45; }
        .head { border-bottom: 2px solid #34583c; padding-bottom: 6px; margin-bottom: 10px; }
        .clinic { font-size: 15px; font-weight: bold; color: #34583c; }
        .muted { color: #6d776b; }
        h1 { font-size: 13px; margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 3px 4px; text-align: left; vertical-align: top; }
        th { font-size: 8px; text-transform: uppercase; color: #6d776b; border-bottom: 1px solid #e2e7dd; }
        .r { text-align: right; }
        .lines td { border-bottom: 1px solid #f1f3ef; }
        .sum td { padding: 4px; }
        .total td { font-size: 12px; font-weight: bold; color: #34583c; border-top: 2px solid #34583c; padding-top: 6px; }
        .sec { margin-top: 12px; font-size: 9px; font-weight: bold; text-transform: uppercase; color: #34583c; }
        .sign { margin-top: 26px; }
        .sign td { width: 50%; text-align: center; }
    </style>
</head>
<body>
<div class="head">
    <table>
        <tr>
            <td><div class="clinic">{{ $clinic->name }}</div><div class="muted">Slip gaji — rahasia</div></td>
            <td class="r"><h1>{{ $month->translatedFormat('F Y') }}</h1><div class="muted">Dicetak {{ now()->translatedFormat('j M Y H.i') }}</div></td>
        </tr>
    </table>
</div>

<table>
    <tr>
        <td style="width:55%"><strong style="font-size:11px">{{ $payee->name }}</strong><br>
            <span class="muted">{{ $isDoctor ? 'Dokter gigi'.($payee->sip_number ? ' • '.$payee->sip_number : '') : $payee->position }}</span></td>
        <td class="r muted">Cabang utama: {{ $branches->get($payee->primary_branch_id)?->name ?? '—' }}</td>
    </tr>
</table>

@if ($isDoctor)
    <div class="sec">Rincian tindakan (lintas cabang)</div>
    @if ($row['lines']->isEmpty())
        <p class="muted">Belum ada tindakan pada periode ini.</p>
    @else
        <table class="lines">
            <tr><th>Tanggal</th><th>Cabang</th><th>Pasien</th><th>Tindakan</th><th class="r">Kotor</th><th class="r">Diskon</th><th class="r">Modal + bahan</th><th class="r">Tarif</th><th class="r">Fee dokter</th><th class="r">Klinik</th></tr>
            @foreach ($row['lines'] as $l)
                <tr>
                    <td>{{ $l['date']?->format('d/m') }}{{ $l['shift'] ? ' S'.$l['shift'] : '' }}</td>
                    <td>{{ $branches->get($l['branch_id'])?->shortName() }}</td>
                    <td>{{ $l['patient'] }}@if ($l['rm'])<br><span class="muted">{{ $l['rm'] }}</span>@endif</td>
                    <td>{{ $l['name'] }}{{ $l['quantity'] > 1 ? ' ×'.$l['quantity'] : '' }}@if ($l['carry'] > 0)<br><span class="muted">+ tahap awal (cetak/DP) {{ Format::rupiah($l['carry']) }}</span>@endif</td>
                    <td class="r">{{ Format::rupiah($l['gross']) }}</td>
                    <td class="r">{{ $l['discount'] ? '−'.Format::rupiah($l['discount']) : '—' }}</td>
                    <td class="r">{{ $l['cost'] ? '−'.Format::rupiah($l['cost']) : '—' }}</td>
                    <td class="r">{{ $pct($l['percent']) }}%</td>
                    <td class="r">{{ $l['sitting'] ? 'UD' : Format::rupiah($l['share']) }}</td>
                    <td class="r">{{ Format::rupiah($l['net'] - $l['share']) }}</td>
                </tr>
            @endforeach
        </table>
        <p class="muted">Klinik = harga setelah diskon − fee dokter (belum dikurangi modal, bahan, lab, dan fee asisten). UD = shift uang duduk, fee tindakan 0.</p>
    @endif
@endif

@if (! $isDoctor && $row['role'] === 'asisten')
    <div class="sec">Rincian tindakan didampingi (lintas cabang)</div>
    @if ($row['lines']->isEmpty())
        <p class="muted">Belum ada tindakan yang didampingi pada periode ini.</p>
    @else
        <table class="lines">
            <tr><th>Tanggal</th><th>Cabang</th><th>Pasien</th><th>Tindakan</th><th>Dokter</th><th class="r">Harga stl. diskon</th><th class="r">Aturan</th><th class="r">Fee asisten</th></tr>
            @foreach ($row['lines'] as $l)
                <tr>
                    <td>{{ $l['date']->format('d/m') }}</td>
                    <td>{{ $branches->get($l['branch_id'])?->shortName() }}</td>
                    <td>{{ $l['patient'] }}@if ($l['rm'])<br><span class="muted">{{ $l['rm'] }}</span>@endif</td>
                    <td>{{ $l['name'] }}{{ $l['quantity'] > 1 ? ' ×'.$l['quantity'] : '' }}</td>
                    <td>{{ $l['doctor'] ?? '—' }}</td>
                    <td class="r">{{ Format::rupiah($l['base']) }}</td>
                    <td class="r">{{ $l['rule'] === 'nominal' ? 'Nominal' : $pct($l['percent']).'%' }}</td>
                    <td class="r">{{ Format::rupiah($l['fee']) }}</td>
                </tr>
            @endforeach
        </table>
    @endif
@endif

<div class="sec">Ringkasan</div>
<table class="sum">
    @if ($isDoctor)
        <tr><td>Tindakan kotor ({{ $row['count'] }} tindakan)</td><td class="r">{{ Format::rupiah($row['gross']) }}</td></tr>
        @if ($row['lab'] > 0)
            <tr><td class="muted">Potongan order lab (biaya lab {{ Format::rupiah($row['lab']) }} × fee)</td><td class="r muted">−{{ Format::rupiah($row['lab_deduction']) }}</td></tr>
        @endif
        <tr><td>Fee tindakan (setelah diskon, biaya modal, bahan & lab)</td><td class="r">{{ Format::rupiah($row['share']) }}</td></tr>
    @endif
    <tr><td>Gaji pokok</td><td class="r">{{ Format::rupiah($row['base']) }}</td></tr>
    @if (($row['sitting'] ?? 0) > 0)
        <tr><td>Uang duduk ({{ $row['sitting_shifts'] }} shift, kotor di bawah ambang)</td><td class="r">{{ Format::rupiah($row['sitting']) }}</td></tr>
    @endif
    @if (($row['pay_mode'] ?? '') === 'jam')
        <tr><td>Upah per jam ({{ $pct($row['paid_hours']) }} jam × {{ Format::rupiah($row['hourly_rate']) }})</td><td class="r">{{ Format::rupiah($row['ud']) }}</td></tr>
    @elseif (! empty($row['from_attendance']))
        @if ($row['shift_morning'] > 0)
            <tr><td>Upah shift pagi ({{ $row['shift_morning'] }} × {{ Format::rupiah($row['rate_morning']) }})</td><td class="r">{{ Format::rupiah($row['shift_morning'] * $row['rate_morning']) }}</td></tr>
        @endif
        @if ($row['shift_evening'] > 0)
            <tr><td>Upah shift sore ({{ $row['shift_evening'] }} × {{ Format::rupiah($row['rate_evening']) }})</td><td class="r">{{ Format::rupiah($row['shift_evening'] * $row['rate_evening']) }}</td></tr>
        @endif
    @elseif ($row['ud'] - ($row['sitting'] ?? 0) > 0)
        <tr><td>Uang duduk ({{ $pct($row['hours']) }} jam)</td><td class="r">{{ Format::rupiah($row['ud'] - ($row['sitting'] ?? 0)) }}</td></tr>
    @endif
    @if (! $isDoctor && $row['role'] === 'asisten')
        <tr><td>Fee asisten ({{ $row['assisted_count'] }} tindakan didampingi)</td><td class="r">{{ Format::rupiah($row['assistant_share']) }}</td></tr>
    @endif
    @if (! $isDoctor && $row['overtime'] > 0)
        <tr><td>Lembur ({{ $pct($row['overtime_hours']) }} jam)</td><td class="r">{{ Format::rupiah($row['overtime']) }}</td></tr>
    @endif
    @forelse ($row['adjustments'] as $a)
        <tr><td>{{ $a->typeLabel() }}{{ $a->note ? ' — '.$a->note : '' }}</td><td class="r">{{ $a->type === 'potongan' ? '−' : '' }}{{ Format::rupiah($a->amount) }}</td></tr>
    @empty
        <tr><td class="muted">Tanpa bonus & potongan</td><td></td></tr>
    @endforelse
    <tr class="total"><td>Total diterima</td><td class="r">{{ Format::rupiah($row['total']) }}</td></tr>
    <tr><td colspan="2" class="muted"><em>Terbilang: {{ ucfirst(Format::terbilang($row['total'])) }} rupiah</em></td></tr>
</table>

<table class="sign">
    <tr>
        <td>Diterima oleh<br><br><br><br><strong>{{ $payee->name }}</strong></td>
        <td>Disetujui<br><br><br><br><strong>Owner {{ $clinic->name }}</strong></td>
    </tr>
</table>
</body>
</html>
