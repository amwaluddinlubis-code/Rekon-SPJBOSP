@props(['status', 'label' => null, 'size' => 'sm'])

@php
    $normalizedStatus = strtoupper(trim((string) $status));

    $statusMeta = match ($normalizedStatus) {
        'DRAFT', 'BELUM_LENGKAP' => [
            'label' => 'Belum lengkap',
            'class' => 'border-amber-300 bg-amber-100 text-amber-800',
        ],
        'READY', 'SIAP', 'DISIAPKAN' => [
            'label' => 'Siap diproses',
            'class' => 'border-sky-300 bg-sky-100 text-sky-800',
        ],
        'NUMBERED', 'BERNOMOR' => [
            'label' => 'Sudah bernomor',
            'class' => 'border-indigo-300 bg-indigo-100 text-indigo-800',
        ],
        'PRINTED', 'DICETAK' => [
            'label' => 'Sudah dicetak',
            'class' => 'border-violet-300 bg-violet-100 text-violet-800',
        ],
        'FINAL', 'ARCHIVED', 'ARSIP' => [
            'label' => 'Final',
            'class' => 'border-emerald-300 bg-emerald-100 text-emerald-800',
        ],
        'CANCELLED', 'CANCELED' => ['label' => 'Dibatalkan', 'class' => 'border-rose-300 bg-rose-100 text-rose-800'],
        'SOURCE_MISSING' => [
            'label' => 'Tidak muncul di sinkronisasi',
            'class' => 'border-rose-300 bg-rose-100 text-rose-800',
        ],
        'RECONCILIATION', 'REQUIRES_RECONCILIATION' => [
            'label' => 'Perlu rekonsiliasi',
            'class' => 'border-orange-300 bg-orange-100 text-orange-800',
        ],
        'ACTIVE' => ['label' => 'Aktif', 'class' => 'border-emerald-300 bg-emerald-100 text-emerald-800'],
        'INACTIVE' => [
            'label' => 'Tidak aktif',
            'class' => 'border-[var(--ui-line)] bg-[var(--ui-surface-soft)] text-[var(--ui-fg-muted)]',
        ],
        'DITETAPKAN' => ['label' => 'Sudah ditetapkan', 'class' => 'border-emerald-300 bg-emerald-100 text-emerald-800'],
        'PENDING' => ['label' => 'Menunggu diproses', 'class' => 'border-amber-300 bg-amber-100 text-amber-800'],
        'PROCESSING', 'RUNNING' => ['label' => 'Sedang diproses', 'class' => 'border-sky-300 bg-sky-100 text-sky-800'],
        'COMPLETED', 'SUCCESS', 'SUCCEEDED' => [
            'label' => 'Selesai',
            'class' => 'border-emerald-300 bg-emerald-100 text-emerald-800',
        ],
        'FAILED', 'ERROR' => ['label' => 'Gagal', 'class' => 'border-rose-300 bg-rose-100 text-rose-800'],
        'LOCKED' => [
            'label' => 'Terkunci',
            'class' => 'border-[var(--ui-line-strong)] bg-[var(--ui-surface-soft)] text-[var(--ui-fg-strong)]',
        ],
        'UNLOCKED' => ['label' => 'Dapat diedit', 'class' => 'border-sky-300 bg-sky-100 text-sky-800'],
        'REPLACED' => [
            'label' => 'Diganti',
            'class' => 'border-[var(--ui-line)] bg-[var(--ui-surface-soft)] text-[var(--ui-fg-muted)]',
        ],
        'GENERATED' => ['label' => 'Dokumen dibuat', 'class' => 'border-indigo-300 bg-indigo-100 text-indigo-800'],
        default => [
            'label' => str($normalizedStatus)->replace('_', ' ')->lower()->ucfirst()->toString(),
            'class' => 'border-[var(--ui-line)] bg-[var(--ui-surface-soft)] text-[var(--ui-fg-muted)]',
        ],
    };

    $sizeClass = $size === 'xs' ? 'px-2 py-0.5 text-[11px]' : 'px-2.5 py-1 text-xs';
@endphp

<span
    {{ $attributes->class(['ui-status-badge inline-flex items-center whitespace-nowrap rounded-full border font-bold', $sizeClass, $statusMeta['class']]) }}
    data-status="{{ $normalizedStatus }}"
    title="Status sistem: {{ $normalizedStatus }}">
    {{ $label ?: $statusMeta['label'] }}
</span>
