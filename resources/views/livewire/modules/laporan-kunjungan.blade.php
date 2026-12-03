<div class="w-full">
    <x-page-header :title="$item['title']" :subtitle="$item['subtitle']">
        <button type="button" wire:click="export" class="btn-soft">Ekspor Excel</button>
    </x-page-header>

    <div class="mt-7 flex flex-wrap items-end gap-3">
        <div>
            <label class="label text-xs">Dari</label>
            <input type="date" wire:model.live="from" class="input min-h-10">
        </div>
        <div>
            <label class="label text-xs">Sampai</label>
            <input type="date" wire:model.live="to" class="input min-h-10">
        </div>
        <div class="flex flex-wrap gap-2">
            @foreach (['bulan' => 'Bulan ini', 'bulan-lalu' => 'Bulan lalu', '3-bulan' => '3 bulan', 'tahun' => 'Tahun ini'] as $k => $l)
                <button type="button" wire:click="preset('{{ $k }}')" class="btn-ghost min-h-10 px-3 text-xs">{{ $l }}</button>
            @endforeach
        </div>
        <p class="ml-auto text-xs text-muted">{{ $context->label() }} · {{ $v['from']->translatedFormat('j M Y') }} – {{ $v['to']->translatedFormat('j M Y') }}</p>
    </div>

    @include('livewire.modules.partials.laporan-kunjungan')
</div>
