<?php

namespace App\Livewire;

use App\Models\RkasPlan;
use App\Models\RkasPlanItem;
use App\Services\RkasPlanBalancerService;
use App\Services\RkasPlanItemService;
use App\Services\RkasPlanJuknisMapper;
use App\Services\RkasPlanService;
use App\Support\SpjDisplay;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Editor item rencana RKAS (Tahap 3): pohon Program → Sub
 * Program → Kegiatan → item dengan edit volume per bulan dan
 * harga satuan, tambah/hapus item manual, panel akumulasi
 * triwulan vs target Pagu/4, alat penyeimbang (saran pindah/
 * pecah yang dikonfirmasi operator), dan finalisasi terkunci.
 * Rencana final tampil baca-saja sampai dibuka kembali.
 */
class RkasPlanEditor extends Component
{
    #[Locked]
    public int $planId;

    /** @var array<int, array<int, string>> Volume per item per bulan (teks input). */
    public array $volumes = [];

    /** @var array<int, string> Harga satuan per item (teks pola ribuan). */
    public array $prices = [];

    public string $newActivityCode = '';

    public string $newAccountCode = '';

    public string $newDescription = '';

    public string $newUnit = '';

    public string $newUnitPrice = '';

    /** @var array<int, string> Volume item manual per bulan (teks input). */
    public array $newVolumes = [];

    public ?int $balanceFrom = null;

    public ?int $balanceTo = null;

    public function mount(int $planId, RkasPlanBalancerService $balancer): void
    {
        $this->planId = $planId;
        $this->newVolumes = array_fill(1, 12, '');
        $plan = $this->plan();
        if ($plan !== null) {
            $pair = $balancer->defaultBalancePair($plan);
            $this->balanceFrom = $pair['from'] ?? null;
            $this->balanceTo = $pair['to'] ?? null;
        }
        $this->syncItemState();
    }

    #[On('rkas-plan-changed')]
    public function refreshFromSibling(): void
    {
        $this->syncItemState();
    }

    public function closeEditor(): void
    {
        $this->dispatch('close-rkas-editor');
    }

    public function updatedVolumes(mixed $value, string $key): void
    {
        [$itemId, $month] = array_pad(explode('.', $key, 2), 2, null);
        $item = $this->itemById((int) $itemId);
        if ($item === null || $month === null) {
            $this->syncItemState();

            return;
        }

        $volume = $this->parseDecimal((string) $value);
        if ($volume === null || $volume < 0) {
            session()->flash('error', 'Volume bulan harus berupa angka tidak negatif.');
            $this->syncItemState();

            return;
        }

        try {
            app(RkasPlanItemService::class)->updateItem($item, (int) $month, $volume, null, (int) auth()->id());
            $this->dispatch('rkas-plan-changed');
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['plan'][0] ?? $exception->errors()['item'][0] ?? 'Volume tidak dapat diubah.');
            $this->syncItemState();
        }
    }

    public function updatedPrices(mixed $value, string $key): void
    {
        $item = $this->itemById((int) $key);
        if ($item === null) {
            $this->syncItemState();

            return;
        }

        $price = $this->parseAmount((string) $value);
        if ($price === null || $price <= 0) {
            session()->flash('error', 'Harga satuan harus berupa angka lebih dari 0.');
            $this->syncItemState();

            return;
        }

        try {
            app(RkasPlanItemService::class)->updateItem($item, null, null, $price, (int) auth()->id());
            $this->dispatch('rkas-plan-changed');
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['plan'][0] ?? $exception->errors()['item'][0] ?? 'Harga satuan tidak dapat diubah.');
            $this->syncItemState();
        }
    }

    public function addItem(RkasPlanItemService $items): void
    {
        $plan = $this->plan();
        if ($plan === null) {
            return;
        }

        $this->validate([
            'newActivityCode' => ['required', 'string'],
            'newAccountCode' => ['required', 'string'],
            'newDescription' => ['required', 'string', 'max:255'],
            'newUnit' => ['required', 'string', 'max:40'],
            'newUnitPrice' => ['required', 'string'],
        ]);

        $price = $this->parseAmount($this->newUnitPrice);
        if ($price === null) {
            $this->addError('newUnitPrice', 'Harga satuan harus berupa angka.');

            return;
        }

        $volumes = [];
        foreach ($this->newVolumes as $month => $text) {
            if (trim((string) $text) === '') {
                $volumes[(int) $month] = 0.0;

                continue;
            }
            $volume = $this->parseDecimal((string) $text);
            if ($volume === null || $volume < 0) {
                $this->addError('newVolumes', 'Volume bulan '.$month.' harus berupa angka tidak negatif.');

                return;
            }
            $volumes[(int) $month] = $volume;
        }

        try {
            $items->addManualItem($plan, [
                'activity_code' => $this->newActivityCode,
                'account_code' => $this->newAccountCode,
                'description' => $this->newDescription,
                'unit' => $this->newUnit,
                'unit_price' => $price,
                'volumes' => $volumes,
            ], (int) auth()->id());
            session()->flash('success', 'Item manual ditambahkan ke rencana.');
            $this->resetNewItem();
            $this->syncItemState();
            $this->dispatch('rkas-plan-changed');
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['item'][0] ?? $exception->errors()['plan'][0] ?? 'Item manual tidak dapat ditambahkan.');
        }
    }

    public function deleteItem(int $id, RkasPlanItemService $items): void
    {
        $item = $this->itemById($id);
        if ($item === null) {
            return;
        }
        try {
            $items->deleteItem($item, (int) auth()->id());
            session()->flash('success', 'Item dihapus dari rencana.');
            $this->syncItemState();
            $this->dispatch('rkas-plan-changed');
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['plan'][0] ?? 'Item tidak dapat dihapus.');
        }
    }

    public function applyMoveSuggestion(RkasPlanBalancerService $balancer): void
    {
        $plan = $this->plan();
        if ($plan === null || $this->balanceFrom === null || $this->balanceTo === null) {
            return;
        }
        $suggestion = $balancer->suggestMove($plan, $this->balanceFrom, $this->balanceTo);
        if ($suggestion === null) {
            session()->flash('error', 'Tidak ada saran pindah item yang pas untuk pasangan triwulan ini.');

            return;
        }
        try {
            $balancer->applyMove($plan, $suggestion['item_id'], $suggestion['from'], $suggestion['to'], (int) auth()->id());
            session()->flash('success', 'Item "'.$suggestion['description'].'" dipindah dari triwulan '.$suggestion['from'].' ke triwulan '.$suggestion['to'].' ('.SpjDisplay::rupiah($suggestion['amount']).').');
            $this->syncItemState();
            $this->dispatch('rkas-plan-changed');
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['plan'][0] ?? 'Saran pindah tidak dapat diterapkan.');
        }
    }

    public function applySplitSuggestion(RkasPlanBalancerService $balancer): void
    {
        $plan = $this->plan();
        if ($plan === null || $this->balanceFrom === null || $this->balanceTo === null) {
            return;
        }
        $suggestion = $balancer->suggestSplit($plan, $this->balanceFrom, $this->balanceTo);
        if ($suggestion === null) {
            session()->flash('error', 'Tidak ada saran pecah item untuk pasangan triwulan ini.');

            return;
        }
        try {
            $balancer->applySplit($plan, $suggestion['item_id'], $suggestion['from'], $suggestion['to'], (int) auth()->id());
            session()->flash('success', 'Item "'.$suggestion['description'].'" dipecah: volume '.number_format($suggestion['volume'], 2, ',', '.').' '.$suggestion['unit'].' ('.SpjDisplay::rupiah($suggestion['amount']).') dipindah dari triwulan '.$suggestion['from'].' ke triwulan '.$suggestion['to'].'.');
            $this->syncItemState();
            $this->dispatch('rkas-plan-changed');
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['plan'][0] ?? 'Saran pecah tidak dapat diterapkan.');
        }
    }

    public function finalize(RkasPlanService $plans): void
    {
        $plan = $this->plan();
        if ($plan === null) {
            return;
        }
        try {
            $plans->finalize($plan, (int) auth()->id());
            session()->flash('success', 'Rencana RKAS difinalkan dan terkunci.');
            $this->dispatch('rkas-plan-changed');
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['plan'][0] ?? 'Rencana belum dapat difinalkan.');
        }
    }

    public function reopen(RkasPlanService $plans): void
    {
        $plan = $this->plan();
        if ($plan === null) {
            return;
        }
        try {
            $plans->reopen($plan, (int) auth()->id());
            session()->flash('success', 'Rencana RKAS dibuka kembali menjadi draf.');
            $this->dispatch('rkas-plan-changed');
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['plan'][0] ?? 'Rencana tidak dapat dibuka kembali.');
        }
    }

    public function render(RkasPlanBalancerService $balancer, RkasPlanItemService $items, RkasPlanJuknisMapper $juknis): View
    {
        $plan = $this->plan();
        $summary = $plan !== null ? $balancer->quarterSummary($plan) : null;
        $issues = $plan !== null ? $items->completenessIssues($plan) : [];
        $juknisSummary = $plan !== null ? $juknis->summary($plan) : null;
        $master = $plan !== null ? $items->masterOptions($plan) : ['activities' => [], 'accounts' => []];

        $moveSuggestion = null;
        $splitSuggestion = null;
        $largestItems = collect();
        if ($plan !== null && $plan->isDraft() && $this->balanceFrom !== null && $this->balanceTo !== null) {
            $moveSuggestion = $balancer->suggestMove($plan, $this->balanceFrom, $this->balanceTo);
            $splitSuggestion = $balancer->suggestSplit($plan, $this->balanceFrom, $this->balanceTo);
            $largestItems = $balancer->largestItemsInQuarter($plan, $this->balanceFrom);
        }

        return view('livewire.rkas-plan-editor', [
            'plan' => $plan,
            'tree' => $plan !== null ? $this->buildTree($plan) : [],
            'summary' => $summary,
            'issues' => $issues,
            'juknis' => $juknisSummary,
            'master' => $master,
            'moveSuggestion' => $moveSuggestion,
            'splitSuggestion' => $splitSuggestion,
            'largestItems' => $largestItems,
            'canFinalize' => $plan !== null && $plan->isDraft() && $issues === [] && $plan->quartersBalanced() && ($juknisSummary['passes'] ?? false),
        ]);
    }

    private function plan(): ?RkasPlan
    {
        return RkasPlan::query()->with(['items' => fn ($query) => $query->orderBy('sort_order')->orderBy('id'), 'baseFiscalYear', 'fiscalYear'])->find($this->planId);
    }

    private function itemById(int $id): ?RkasPlanItem
    {
        return RkasPlanItem::query()->where('rkas_plan_id', $this->planId)->find($id);
    }

    /** Segarkan teks input volume/harga dari database. */
    private function syncItemState(): void
    {
        $plan = $this->plan();
        $this->volumes = [];
        $this->prices = [];
        if ($plan === null) {
            return;
        }
        foreach ($plan->items as $item) {
            $this->prices[$item->id] = rtrim(rtrim(number_format((float) $item->unit_price, 2, ',', '.'), '0'), ',');
            for ($month = 1; $month <= 12; $month++) {
                $volume = $item->monthVolume($month);
                $this->volumes[$item->id][$month] = $volume > 0 ? rtrim(rtrim(number_format($volume, 2, ',', '.'), '0'), ',') : '';
            }
        }
    }

    /**
     * Pohon Program → Sub Program → Kegiatan → item dari
     * snapshot hierarki pada baris rencana.
     *
     * @return array<int, array{code:string, name:string, subs:array<int, array{code:string, name:string, activities:array<int, array{code:string, name:string, items:array<int, RkasPlanItem>}>}>}>
     */
    private function buildTree(RkasPlan $plan): array
    {
        $tree = [];
        foreach ($plan->items as $item) {
            $programCode = (string) $item->program_code;
            $subCode = (string) $item->sub_program_code;
            $activityCode = (string) $item->activity_code;

            if (! isset($tree[$programCode])) {
                $tree[$programCode] = ['code' => $programCode, 'name' => (string) $item->program_name, 'subs' => []];
            }
            if (! isset($tree[$programCode]['subs'][$subCode])) {
                $tree[$programCode]['subs'][$subCode] = ['code' => $subCode, 'name' => (string) $item->sub_program_name, 'activities' => []];
            }
            if (! isset($tree[$programCode]['subs'][$subCode]['activities'][$activityCode])) {
                $tree[$programCode]['subs'][$subCode]['activities'][$activityCode] = ['code' => $activityCode, 'name' => (string) $item->activity_name, 'items' => []];
            }
            $tree[$programCode]['subs'][$subCode]['activities'][$activityCode]['items'][] = $item;
        }

        foreach ($tree as &$program) {
            foreach ($program['subs'] as &$sub) {
                $sub['activities'] = array_values($sub['activities']);
            }
            $program['subs'] = array_values($program['subs']);
        }

        return array_values($tree);
    }

    private function resetNewItem(): void
    {
        $this->newActivityCode = '';
        $this->newAccountCode = '';
        $this->newDescription = '';
        $this->newUnit = '';
        $this->newUnitPrice = '';
        $this->newVolumes = array_fill(1, 12, '');
        $this->resetValidation();
    }

    /** Terima desimal id-ID (1,5) maupun polos (1.5). */
    private function parseDecimal(string $value): ?float
    {
        $clean = trim($value);
        if ($clean === '') {
            return 0.0;
        }
        if (str_contains($clean, ',')) {
            $clean = str_replace('.', '', $clean);
            $clean = str_replace(',', '.', $clean);
        }

        return is_numeric($clean) ? (float) $clean : null;
    }

    /** Terima pola ribuan id-ID (1.000.000) maupun angka polos. */
    private function parseAmount(string $value): ?float
    {
        $clean = preg_replace('/[^\d,.-]/', '', trim($value)) ?? '';
        if ($clean === '' || $clean === '-') {
            return null;
        }
        if (str_contains($clean, ',')) {
            $clean = str_replace('.', '', $clean);
            $clean = str_replace(',', '.', $clean);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $clean) === 1) {
            $clean = str_replace('.', '', $clean);
        }

        return is_numeric($clean) ? (float) $clean : null;
    }
}
