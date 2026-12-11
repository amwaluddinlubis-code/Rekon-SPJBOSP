@php
    $accounting = fn ($value) => number_format((float) $value, 0, ',', '.');
    $taxComponents = ['Bruto' => 'gross_amount', 'PPN' => 'ppn', 'PPh 21' => 'pph21', 'PPh 22' => 'pph22', 'PPh 23' => 'pph23', 'PPh 4(2)' => 'pph4', 'SSPD / Pajak Daerah' => 'sspd'];
@endphp
<section data-spj-tax-reference class="rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-soft)] p-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-sm font-bold text-[var(--ui-fg-strong)]">Rincian Pajak</h3>
        <span class="text-[11px] font-medium text-[var(--ui-fg-muted)]">Readonly · sumber ARKAS/BKU</span>
    </div>
    <dl class="mt-3 grid gap-x-6 gap-y-1 sm:grid-cols-2">
        @foreach ($taxComponents as $label => $field)
            @php($taxValue = (float) $transaction->sourceValue($field))
            <div class="flex items-baseline justify-between gap-3 border-b border-dashed border-[var(--ui-line)] py-1.5">
                <dt class="text-xs font-semibold uppercase tracking-wide text-[var(--ui-fg-muted)]">{{ $label }}</dt>
                <dd class="font-mono text-sm font-bold {{ $taxValue == 0 ? 'text-[var(--ui-fg-muted)]' : 'text-[var(--ui-fg-strong)]' }}">{{ $accounting($taxValue) }}</dd>
            </div>
        @endforeach
    </dl>
    <dl class="mt-3 grid gap-2 border-t-2 border-[var(--ui-line-strong)] pt-3 sm:grid-cols-2">
        <div class="flex items-baseline justify-between gap-3 rounded-md border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-3 py-2.5">
            <dt class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg-muted)]">Total Pajak</dt>
            <dd class="font-mono text-base font-extrabold text-[var(--ui-fg-strong)]">{{ $accounting($transaction->sourceValue('tax_total')) }}</dd>
        </div>
        <div class="flex items-baseline justify-between gap-3 rounded-md border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-3 py-2.5">
            <dt class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg-muted)]">Nilai Dibayarkan</dt>
            <dd class="font-mono text-base font-extrabold text-[var(--theme-content-accent)]">{{ $accounting($transaction->sourceValue('net_amount')) }}</dd>
        </div>
    </dl>
</section>
