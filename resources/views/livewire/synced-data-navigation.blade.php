@php
    $groupOptions = collect([['value' => 'semua', 'label' => 'Semua ('.$allGroups->sum(fn ($items) => $items->count()).')']])
        ->merge($allGroups->map(fn ($items, $name) => ['value' => $name, 'label' => $name.' ('.$items->count().')'])->values())
        ->all();
@endphp

<div class="space-y-4">
    <nav class="rounded-2xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-3 shadow" aria-label="Navigasi kelompok data interaktif">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <x-ui.input wire:model.live.debounce.250ms="search" placeholder="Cari tabel..." class="sm:max-w-xs" />
            <div class="w-full sm:w-80">
                <x-ui.searchable-select id="synced-data-group" wire-model="group"
                    :options="$groupOptions"
                    placeholder="Pilih kelompok" search-placeholder="Cari kelompok..." />
            </div>
        </div>
    </nav>

    @if($type === 'overview')
        <section class="overflow-hidden rounded-2xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] shadow">
            @forelse($groups as $name => $items)
                <div class="flex flex-wrap items-center justify-between gap-2 bg-[var(--ui-surface-soft)] px-4 py-2">
                    <h2 class="text-sm font-bold text-[var(--ui-fg-strong)]">{{ $name }}</h2>
                    <span class="text-xs font-semibold text-[var(--ui-fg-muted)]">{{ $items->count() }} tabel · {{ number_format($items->keys()->sum(fn ($key) => $counts[$key]), 0, ',', '.') }} baris</span>
                </div>
                <div class="divide-y divide-[var(--ui-line)]">
                    @foreach($items as $key => $item)
                        <a href="{{ route('synced-data.show', $key) }}" class="group flex items-center justify-between gap-3 px-4 py-1.5 transition hover:bg-[var(--ui-surface-soft)]">
                            <span class="min-w-0 truncate text-sm font-semibold text-[var(--ui-fg-strong)] group-hover:text-[var(--theme-content-accent)]">{{ $item['label'] }}</span>
                            <span class="flex shrink-0 items-center gap-3">
                                <span class="text-sm font-bold tabular-nums text-[var(--ui-fg-strong)]">{{ number_format($counts[$key], 0, ',', '.') }}</span>
                                <span class="text-xs font-bold text-[var(--theme-content-accent)]">Lihat data →</span>
                            </span>
                        </a>
                    @endforeach
                </div>
            @empty
                <p class="px-4 py-6 text-center text-sm text-[var(--ui-fg-muted)]">Tidak ada tabel yang cocok dengan pencarian.</p>
            @endforelse
        </section>
    @endif
</div>
