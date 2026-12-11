<div>
    @php
        $transaction = $transaction;
        $spjDescriptionsDirty = false;
    @endphp
    <div class="txn-detail-page flex flex-col gap-3" x-data="{ spjDescriptionsDirty: false }">
        @include('transactions.partials.detail.overview-header')
        @include('transactions.partials.detail.overview-status')
        @include('transactions.partials.detail.source-reconciliation')
        @include('transactions.partials.detail.items')
    </div>
</div>
