@php use App\Support\Format; @endphp
<div class="w-full">
    <x-page-header :title="$item['title']" :subtitle="$item['subtitle']">
        @if ($canImport)
            <button type="button" wire:click="openImport" class="btn-soft">Impor dari Excel</button>
        @endif
        @if ($canRegister)
            <button type="button" wire:click="create" class="btn-primary">+ &nbsp;Pasien baru</button>
        @endif
    </x-page-header>

    <div @class(['mt-7 grid gap-6', 'lg:grid-cols-[minmax(0,1fr)_380px]' => $detail])>
        <section class="card overflow-hidden">
            <div class="flex flex-col gap-2 border-b border-line p-4 sm:flex-row lg:px-5">
                <input type="search" wire:model.live.debounce.300ms="search" class="input" placeholder="Cari nama, no. RM, atau nomor telepon…">
                <select wire:model.live="filter" class="input sm:w-[200px]" aria-label="Filter pasien">
                    <option value="">Semua pasien</option>
                    <option value="rujukan">Rujukan drg luar</option>
                </select>
                <select wire:model.live="branchFilter" class="input sm:w-[170px]" aria-label="Filter cabang pasien">
                    <option value="">Semua cabang</option>
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}">Pasien {{ $b->shortName() }}</option>
                    @endforeach
                </select>
            </div>

            <div class="hidden md:block">
                <table class="w-full text-left text-sm">
                    <thead class="bg-canvas/70 text-[10px] font-medium text-muted uppercase">
                        <tr>
                            <th class="py-3.5 pl-5">Pasien</th>
                            <th class="py-3.5">Umur</th>
                            <th class="py-3.5">Telepon</th>
                            <th class="py-3.5">Kunjungan terakhir</th>
                            <th class="py-3.5 pr-5"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($patients as $p)
                            <tr wire:key="p-{{ $p->id }}" @class(['border-b border-line last:border-0', 'bg-leaf-50' => $detail?->id === $p->id])>
                                <td class="py-3.5 pl-5">
                                    <p class="font-semibold">{{ $p->name }}
                                        @if ($p->branch)<span class="pill ml-1 align-middle {{ $p->branch->badgeClass() }}">{{ $p->branch->shortName() }}</span>@endif
                                    </p>
                                    <p class="mt-0.5 text-[11px] text-muted">
                                        {{ $p->rmCode() }}
                                        @if ($p->hasAllergy())<span class="ml-1 text-rose-ink">• Alergi {{ $p->allergies }}</span>@endif
                                        @if ($p->referred_by)<span class="ml-1 text-sky-ink">• Rujukan {{ $p->referred_by }}</span>@endif
                                    </p>
                                </td>
                                <td class="text-[13px]">{{ $p->ageLabel(true) }} · {{ $p->gender }}</td>
                                <td class="text-[13px]">{{ $p->maskedPhone() }}</td>
                                <td class="text-[13px]">
                                    @if ($p->latestVisit)
                                        {{ $p->latestVisit->visit_date->translatedFormat('j M Y') }} · {{ $p->latestVisit->branch->shortName() }}
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                                <td class="pr-5">
                                    <div class="flex items-center justify-end gap-1">
                                        <button type="button" wire:click="open({{ $p->id }})" title="Lihat detail" aria-label="Lihat detail {{ $p->name }}"
                                            class="grid size-9 place-items-center rounded-lg text-muted transition hover:bg-mist hover:text-brand-600">
                                            <svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M2.1 12.3a1 1 0 0 1 0-.6C3.6 7.6 7.5 5 12 5s8.4 2.6 9.9 6.7a1 1 0 0 1 0 .6C20.4 16.4 16.5 19 12 19s-8.4-2.6-9.9-6.7Z"/>
                                                <circle cx="12" cy="12" r="3"/>
                                            </svg>
                                        </button>
                                        @if ($canRegister)
                                            <button type="button" wire:click="edit({{ $p->id }})" title="Ubah data" aria-label="Ubah data {{ $p->name }}"
                                                class="grid size-9 place-items-center rounded-lg text-muted transition hover:bg-mist hover:text-brand-600">
                                                <svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <path d="M12 20h9"/>
                                                    <path d="M16.4 3.6a2.1 2.1 0 1 1 3 3L7 19l-4 1 1-4Z"/>
                                                </svg>
                                            </button>
                                        @endif
                                        @if ($canDelete)
                                            <button type="button" wire:click="askDelete({{ $p->id }})" title="Hapus pasien" aria-label="Hapus {{ $p->name }}"
                                                class="grid size-9 place-items-center rounded-lg text-muted transition hover:bg-rose-soft hover:text-rose-ink">
                                                <svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6"/>
                                                </svg>
                                            </button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="py-12 text-center text-muted">{{ $search ? 'Tidak ada pasien yang cocok.' : 'Belum ada pasien.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <ul class="divide-y divide-line md:hidden">
                @forelse ($patients as $p)
                    <li wire:key="pm-{{ $p->id }}">
                        <button type="button" wire:click="open({{ $p->id }})" class="flex w-full items-center justify-between gap-3 px-4 py-3.5 text-left">
                            <span class="min-w-0">
                                <span class="flex items-center gap-1.5">
                                    <span class="truncate font-semibold">{{ $p->name }}</span>
                                    @if ($p->branch)<span class="pill shrink-0 {{ $p->branch->badgeClass() }}">{{ $p->branch->shortName() }}</span>@endif
                                </span>
                                <span class="mt-0.5 block text-[11px] text-muted">{{ $p->rmCode() }} · {{ $p->ageLabel(true) }} @if ($p->hasAllergy())<span class="text-rose-ink">• Alergi</span>@endif</span>
                            </span>
                            <span class="text-muted" aria-hidden="true">→</span>
                        </button>
                    </li>
                @empty
                    <li class="py-10 text-center text-sm text-muted">Tidak ada pasien.</li>
                @endforelse
            </ul>

            @if ($patients->hasPages())
                <div class="border-t border-line p-4">{{ $patients->links() }}</div>
            @endif
        </section>

        @if ($detail)
            <aside class="card p-5 lg:sticky lg:top-[96px] lg:max-h-[calc(100dvh-120px)] lg:overflow-y-auto">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <p class="text-[11px] text-muted">{{ $detail->rmCode() }}
                            @if ($detail->branch)<span class="pill ml-1 {{ $detail->branch->badgeClass() }}">Pasien {{ $detail->branch->shortName() }}</span>@endif
                        </p>
                        <h2 class="mt-1 text-xl font-semibold">{{ $detail->name }}</h2>
                        <p class="mt-1 text-sm text-muted">{{ $detail->genderLabel() }} · {{ $detail->ageLabel() }}</p>
                    </div>
                    <button type="button" wire:click="close" class="btn-ghost min-h-9 px-3" aria-label="Tutup">✕</button>
                </div>

                @if ($detail->hasAllergy())
                    <p class="mt-4 rounded-lg bg-rose-soft px-3 py-2 text-sm font-medium text-rose-ink">Alergi: {{ $detail->allergies }}</p>
                @endif

                @if ($detail->referred_by)
                    <p class="mt-3 rounded-lg bg-sky-soft px-3 py-2 text-sm font-medium text-sky-ink">Pasien rujukan: {{ $detail->referred_by }}</p>
                @endif

                <dl class="mt-4 grid grid-cols-[110px_1fr] gap-y-2 text-sm">
                    <dt class="text-muted">Tempat, tgl lahir</dt>
                    <dd>{{ $detail->birthLabel() }}</dd>
                    <dt class="text-muted">Telepon</dt>
                    <dd>{{ $reveal ? ($detail->phone ?: '—') : $detail->maskedPhone() }}</dd>
                    <dt class="text-muted">NIK</dt>
                    <dd>{{ $detail->nik ? ($reveal ? $detail->nik : $detail->maskedNik()) : '—' }}</dd>
                    <dt class="text-muted">Alamat</dt>
                    <dd>{{ $detail->address ?: '—' }}</dd>
                    <dt class="text-muted">Pekerjaan</dt>
                    <dd>{{ $detail->occupation ?: '—' }}</dd>
                    <dt class="text-muted">Kontak darurat</dt>
                    <dd>{{ $detail->emergency_contact ?: '—' }}</dd>
                </dl>
                <button type="button" wire:click="toggleReveal" class="mt-2 text-xs text-brand-600 hover:underline">{{ $reveal ? 'Samarkan lagi' : 'Tampilkan telepon & NIK (tercatat di audit)' }}</button>

                <div class="mt-5 flex flex-wrap gap-2">
                    @if ($canRegister)
                        <a href="{{ route('antrean', ['pasien' => $detail->id]) }}" wire:navigate class="btn-primary flex-1">Daftarkan ke antrean</a>
                        <button type="button" wire:click="edit({{ $detail->id }})" class="btn-ghost">Ubah data</button>
                    @endif
                    @if ($canDelete)
                        <button type="button" wire:click="askDelete({{ $detail->id }})" class="btn-ghost text-rose-ink">Hapus</button>
                    @endif
                </div>

                <h3 class="mt-7 font-semibold">Riwayat kunjungan <span class="text-xs font-normal text-muted">(semua cabang)</span></h3>
                <ol class="mt-3 space-y-3">
                    @forelse ($history as $v)
                        <li wire:key="h-{{ $v->id }}" class="rounded-xl bg-mist p-3.5 text-[13px]">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-semibold">{{ $v->visit_date->translatedFormat('j M Y') }}</span>
                                <span class="pill {{ $v->branch->badgeClass() }}">{{ $v->branch->shortName() }}</span>
                            </div>
                            <p class="mt-1 text-muted">{{ $v->doctor->name }} · <span class="badge min-w-0 px-2 py-0.5 {{ $v->status->badgeClass() }}">{{ $v->status->label() }}</span></p>
                            @if ($v->diagnoses->isNotEmpty())
                                <p class="mt-1.5">{{ $v->diagnoses->map(fn ($d) => $d->icd10_code.' '.($d->icd10?->name_id ?? ''))->implode('; ') }}</p>
                            @endif
                            @if ($v->invoice && $v->invoice->items->isNotEmpty())
                                <p class="mt-1 text-muted">{{ $v->invoice->items->pluck('name')->implode(', ') }}</p>
                            @endif
                            @if ($v->medicalRecord?->plan)
                                <p class="mt-1 text-muted italic">{{ \Illuminate\Support\Str::limit($v->medicalRecord->plan, 120) }}</p>
                            @endif
                        </li>
                    @empty
                        <li class="text-sm text-muted">Belum pernah berkunjung.</li>
                    @endforelse
                </ol>

                @if ($legacy->isNotEmpty())
                    <h3 class="mt-7 font-semibold">Kunjungan lama <span class="text-xs font-normal text-muted">(catatan sebelum aplikasi · {{ $legacy->count() }}×)</span></h3>
                    <p class="mt-1 text-xs text-muted">Hanya tanggal dari data Excel lama, tanpa tindakan atau tagihan.</p>
                    <ul class="mt-3 flex flex-wrap gap-1.5">
                        @foreach ($legacy as $lv)
                            <li wire:key="lv-{{ $lv->id }}" class="rounded-lg bg-mist px-2.5 py-1 text-xs">
                                {{ $lv->visit_date->translatedFormat('j M Y') }}@if ($lv->branch) <span class="text-muted">· {{ $lv->branch->shortName() }}</span>@endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </aside>
        @endif
    </div>

    @if ($showForm)
        <x-modal :title="$editingId ? 'Ubah data pasien' : 'Pasien baru'" wide>
            <form wire:submit="save" class="grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <label class="label">Nama lengkap</label>
                    <input type="text" wire:model="patient.name" class="input" autofocus>
                    <x-error for="patient.name" />
                </div>
                <div class="sm:col-span-2">
                    <label class="label">No. rekam medis <span class="font-normal text-muted">(kosongkan = otomatis huruf awal nama + nomor, mis. B-043)</span></label>
                    <input type="text" wire:model="patient.medical_record_number" class="input uppercase" maxlength="20" placeholder="Otomatis">
                    <x-error for="patient.medical_record_number" />
                </div>
                <div>
                    <label class="label">Cabang pasien</label>
                    <select wire:model="patient.branch_id" class="input">
                        @foreach ($branches as $b)
                            <option value="{{ $b->id }}">{{ $b->name }}</option>
                        @endforeach
                    </select>
                    <x-error for="patient.branch_id" />
                </div>
                <div>
                    <label class="label">Jenis kelamin</label>
                    <select wire:model="patient.gender" class="input">
                        <option value="P">Perempuan</option>
                        <option value="L">Laki-laki</option>
                    </select>
                </div>
                <div>
                    <label class="label">Tempat lahir <span class="font-normal text-muted">(opsional)</span></label>
                    <input type="text" wire:model="patient.birth_place" class="input" maxlength="100">
                    <x-error for="patient.birth_place" />
                </div>
                <div>
                    <label class="label">Tanggal lahir <span class="font-normal text-muted">(opsional)</span></label>
                    <input type="date" wire:model="patient.birth_date" class="input" max="{{ today()->toDateString() }}">
                    <x-error for="patient.birth_date" />
                </div>
                <div>
                    <label class="label">Nomor telepon / WA <span class="font-normal text-muted">(opsional)</span></label>
                    <input type="tel" wire:model="patient.phone" class="input" inputmode="tel">
                    <x-error for="patient.phone" />
                </div>
                <div>
                    <label class="label">NIK <span class="font-normal text-muted">(opsional)</span></label>
                    <input type="text" wire:model="patient.nik" class="input" inputmode="numeric" maxlength="16">
                    <x-error for="patient.nik" />
                </div>
                <div class="sm:col-span-2">
                    <label class="label">Alergi obat / bahan</label>
                    <input type="text" wire:model="patient.allergies" class="input" placeholder="Tidak ada">
                    <x-error for="patient.allergies" />
                </div>
                <div class="sm:col-span-2">
                    <label class="label">Dirujuk oleh <span class="font-normal text-muted">(opsional, mis. drg. Budi – Klinik Sehat)</span></label>
                    <input type="text" wire:model="patient.referred_by" class="input" maxlength="255" placeholder="Kosongkan bila bukan pasien rujukan">
                    <x-error for="patient.referred_by" />
                </div>
                <div class="sm:col-span-2">
                    <label class="label">Alamat</label>
                    <textarea wire:model="patient.address" rows="2" class="input py-2.5"></textarea>
                </div>
                <div>
                    <label class="label">Pekerjaan</label>
                    <input type="text" wire:model="patient.occupation" class="input">
                </div>
                <div>
                    <label class="label">Kontak darurat</label>
                    <input type="text" wire:model="patient.emergency_contact" class="input" placeholder="Nama · nomor">
                </div>
                <div class="flex justify-end gap-2 sm:col-span-2">
                    <button type="button" wire:click="closeForm" class="btn-ghost">Batal</button>
                    <button class="btn-primary">Simpan</button>
                </div>
            </form>
        </x-modal>
    @endif

    @if ($showImport)
        <x-modal title="Impor pasien dari Excel" close="closeImport">
            @if ($importResult)
                @php $s = $importResult['stats']; @endphp
                <div class="rounded-xl bg-leaf-50 p-4 text-sm text-brand-800">
                    <p class="font-semibold">Impor selesai.</p>
                    <ul class="mt-2 space-y-1">
                        <li>Pasien baru diimpor: <b>{{ $s['baru'] }}</b></li>
                        <li>Dilewati (No. RM sudah ada): {{ $s['dilewati'] }}</li>
                        <li>No. RM ganda → nomor baru: {{ $s['rm_baru'] }}</li>
                        <li>NIK tidak valid/ganda → dikosongkan: {{ $s['nik_kosong'] }}</li>
                        <li>Tanggal lahir tidak diketahui: {{ $s['tgl_lahir_kosong'] }}</li>
                    </ul>
                </div>
                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="downloadImportReport" class="btn-soft">Unduh laporan detail (CSV)</button>
                    <button type="button" wire:click="closeImport" class="btn-primary">Selesai</button>
                </div>
            @else
                <form wire:submit="importPatients" class="grid gap-4">
                    <p class="text-sm text-muted">Pilih file <b>Data Pasien.xlsx</b> hasil ekspor dari Assist.id. No. RM yang sudah ada otomatis dilewati, jadi aman diulang.</p>
                    <div>
                        <label class="label">File Excel (.xlsx)</label>
                        <input type="file" wire:model="importFile" accept=".xlsx,.xls" class="input py-2.5">
                        <x-error for="importFile" />
                        <p wire:loading wire:target="importFile" class="mt-1.5 text-sm text-muted">Mengunggah…</p>
                    </div>
                    <div class="flex justify-end gap-2">
                        <button type="button" wire:click="closeImport" class="btn-ghost">Batal</button>
                        <button class="btn-primary" wire:loading.attr="disabled" wire:target="importFile,importPatients">
                            <span wire:loading.remove wire:target="importPatients">Impor</span>
                            <span wire:loading wire:target="importPatients">Memproses…</span>
                        </button>
                    </div>
                </form>
            @endif
        </x-modal>
    @endif

    @if ($deleting && $canDelete)
        <x-modal :title="$deleteBlockers ? 'Pasien tidak bisa dihapus' : 'Hapus data pasien?'" close="cancelDelete">
            @if ($deleteBlockers)
                <div class="rounded-xl bg-amber-soft p-4 text-sm text-amber-ink">
                    <p><b>{{ $deleting->name }}</b> ({{ $deleting->rmCode() }}) sudah punya riwayat, jadi tidak bisa dihapus agar rekam medis dan transaksi tetap utuh:</p>
                    <ul class="mt-2 list-disc space-y-0.5 pl-5">@foreach ($deleteBlockers as $reason)<li>{{ $reason }}</li>@endforeach</ul>
                </div>
                <p class="mt-3 text-sm text-muted">Bila ini data dobel, perbaiki datanya lewat "Ubah data".</p>
                <div class="mt-5 flex justify-end">
                    <button type="button" wire:click="cancelDelete" class="btn-primary">Mengerti</button>
                </div>
            @else
                <p class="text-sm">Data <b>{{ $deleting->name }}</b> ({{ $deleting->rmCode() }}) akan dihapus permanen.</p>
                @if ($deleteCascade['janji'] || $deleteCascade['antrean'])
                    <div class="mt-3 rounded-xl bg-amber-soft p-3 text-sm text-amber-ink">
                        Ikut terhapus:
                        <ul class="mt-1 list-disc pl-5">
                            @if ($deleteCascade['janji'])<li>{{ $deleteCascade['janji'] }} janji temu (beserta acaranya di Google Calendar)</li>@endif
                            @if ($deleteCascade['antrean'])<li>{{ $deleteCascade['antrean'] }} antrean yang belum diperiksa</li>@endif
                        </ul>
                    </div>
                @endif
                <p class="mt-2 text-sm text-muted">Yakin? Data yang dihapus tidak bisa dikembalikan. Pakai untuk data salah input atau dobel.</p>
                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" wire:click="cancelDelete" class="btn-ghost">Batal</button>
                    <button type="button" wire:click="confirmDelete" wire:loading.attr="disabled" class="btn-primary bg-rose-ink hover:bg-rose-ink/90">Hapus permanen</button>
                </div>
            @endif
        </x-modal>
    @endif
</div>
