@props([
    'label' => null,
    'for' => null,
    'hint' => null,
    'error' => null,
    'required' => false,
    'id' => null,
])

{{-- Bila pemanggil tidak mengoper `for`, generate id laluaitkan ke kontrol
     pertama di dalam slot. Ini menutup celah aksesibilitas yang ditemukan pada
     browser QA 2026-10-05: label terlihat tetapi klik label tidak memfokuskan
     input dan screen reader tidak membacakan kontrol. --}}
@php
    $controlId = $for ?: $id;
    $needsGeneratedId = $label !== null && $controlId === null;
    if ($needsGeneratedId) {
        static $fieldSequence = 0;
        $fieldSequence++;
        $controlId = 'ui-field-'.$fieldSequence;
    }
@endphp

<div {{ $attributes->class(['ui-field min-w-0 space-y-1.5']) }}>
    @if ($label)
        <div class="ui-field-label-row flex items-center gap-1.5">
            <label @if ($controlId) for="{{ $controlId }}" @endif
                class="ui-field-label block text-sm font-semibold text-[var(--ui-fg-strong)]">
                {{ $label }}
                @if ($required)
                    <span class="text-rose-600" aria-hidden="true">*</span><span class="sr-only"> wajib</span>
                @endif
            </label>
            @if ($hint)
                <button type="button" class="ui-hint-button" data-hint-button
                    data-hint-title="{{ $label }}" data-hint-text="{{ $hint }}"
                    aria-label="Petunjuk: {{ $label }}" title="Petunjuk">?</button>
            @endif
        </div>
    @elseif ($hint)
        <div class="flex justify-end">
            <button type="button" class="ui-hint-button" data-hint-button
                data-hint-title="Petunjuk" data-hint-text="{{ $hint }}"
                aria-label="Petunjuk" title="Petunjuk">?</button>
        </div>
    @endif

    @if ($needsGeneratedId)
        <span data-ui-field-bind-id="{{ $controlId }}" hidden aria-hidden="true"></span>
    @endif

    {{ $slot }}

    @if ($error)
        <p class="text-xs font-medium text-rose-600">{{ $error }}</p>
    @endif
</div>
