{{-- Modal "Ganti dokter" kunjungan (trait GantiDokter). $gantiDokterData: visit, procedures, doctors. --}}
@if ($gantiDokterData)
    @php($gv = $gantiDokterData['visit'])
    <x-modal title="Ganti dokter" close="tutupGantiDokter">
        <form wire:submit="simpanGantiDokter" class="space-y-4">
            <p class="rounded-lg bg-leaf-50 px-4 py-3 text-sm">
                <b>{{ $gv->patient->name }}</b> · {{ $gv->visit_date->translatedFormat('j M Y') }} · {{ $gv->branch->shortName() }}<br>
                <span class="text-muted">Dokter sekarang: {{ $gv->doctor->name }}</span>
            </p>
            <div>
                <label class="label">Dokter yang benar</label>
                <select wire:model="gantiDokter.doctor_id" class="input">
                    <option value="">Pilih dokter…</option>
                    @foreach ($gantiDokterData['doctors'] as $d)
                        <option value="{{ $d->id }}">{{ $d->name }}</option>
                    @endforeach
                </select>
                <x-error for="gantiDokter.doctor_id" />
            </div>
            <div>
                <label class="label">Alasan</label>
                <input type="text" wire:model="gantiDokter.reason" maxlength="255" class="input" placeholder="Mis. salah pilih dokter saat pendaftaran">
                <x-error for="gantiDokter.reason" />
            </div>
            <p class="rounded-xl bg-amber-soft px-3 py-2 text-[13px] text-amber-ink">
                Ikut pindah ke dokter baru: kunjungan, rekam medis (tercatat sebagai versi baru),
                {{ $gantiDokterData['procedures'] ? $gantiDokterData['procedures'].' tindakan di tagihan beserta bagi hasil/gajinya,' : '' }}
                dan janji kontrol dari kunjungan ini. Harga, pembayaran, kwitansi, asisten, dan order lab tidak berubah.
            </p>
            <div class="flex justify-end gap-2">
                <button type="button" wire:click="tutupGantiDokter" class="btn-ghost">Batal</button>
                <button class="btn-primary" wire:loading.attr="disabled">Ganti dokter</button>
            </div>
        </form>
    </x-modal>
@endif
