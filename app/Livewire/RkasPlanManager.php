<?php

namespace App\Livewire;

use App\Models\RkasPlan;
use App\Services\RkasPlanRecommendationService;
use App\Services\RkasPlanService;
use App\Support\SpjDisplay;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Daftar + form rencana RKAS tahun berikutnya pada sekolah
 * aktif. Rencana dipilih per tahun target + sumber dana;
 * pagu wajib habis dibagi 4 (target akumulasi triwulan sama
 * rata). Rekomendasi item disalin dari data tahun sebelumnya
 * (Tahap 2); editor item per bulan + penyeimbang triwulan
 * dibuka lewat komponen RkasPlanEditor (Tahap 3).
 */
class RkasPlanManager extends Component
{
    public ?int $fiscalYearId = null;

    public ?int $editingId = null;

    public string $pagu = '';

    public string $priceIncreasePercent = '0';

    public string $title = '';

    public string $notes = '';

    public ?int $editorPlanId = null;

    public ?int $increasePlanId = null;

    public string $increasePercent = '';

    /** @var array{before:float, after:float, items:int}|null */
    public ?array $increasePreview = null;

    public function mount(RkasPlanService $plans): void
    {
        $activeYearId = (int) session('active_fiscal_year_id');
        $years = $plans->targetYears();
        $active = $years->firstWhere('id', $activeYearId);
        $next = $active !== null
            ? $years->first(fn ($year): bool => $year->year > $active->year && $year->fund_source_id === $active->fund_source_id)
            : null;
        $this->fiscalYearId = ($next ?? $active ?? $years->last())?->id;
    }

    public function startCreate(): void
    {
        $this->resetForm();
    }

    public function openEditor(int $id): void
    {
        if ($this->planQuery()->find($id) !== null) {
            $this->editorPlanId = $id;
        }
    }

    #[On('close-rkas-editor')]
    public function closeEditor(): void
    {
        $this->editorPlanId = null;
    }

    #[On('rkas-plan-changed')]
    public function refreshPlans(): void
    {
        // Render ulang daftar rencana sesudah perubahan di editor.
    }

    public function edit(int $id): void
    {
        $plan = $this->planQuery()->find($id);
        if ($plan === null) {
            return;
        }
        $this->editingId = $plan->id;
        $this->pagu = number_format((float) $plan->pagu, 0, ',', '.');
        $this->priceIncreasePercent = rtrim(rtrim(number_format((float) $plan->price_increase_percent, 2, '.', ''), '0'), '.');
        $this->title = (string) ($plan->title ?? '');
        $this->notes = (string) ($plan->notes ?? '');
        $this->resetValidation();
    }

    public function save(RkasPlanService $plans): void
    {
        $data = $this->validate([
            'fiscalYearId' => ['required', 'integer'],
            'pagu' => ['required', 'string'],
            'priceIncreasePercent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'title' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $pagu = $this->parseAmount($data['pagu']);
        if ($pagu === null) {
            $this->addError('pagu', 'Pagu harus berupa angka.');

            return;
        }

        try {
            if ($this->editingId !== null) {
                $plan = $this->planQuery()->findOrFail($this->editingId);
                $plans->update($plan, [
                    'pagu' => $pagu,
                    'price_increase_percent' => (float) ($data['priceIncreasePercent'] ?? 0),
                    'title' => $data['title'] ?: null,
                    'notes' => $data['notes'] ?: null,
                ], (int) auth()->id());
                session()->flash('success', 'Rencana RKAS berhasil diperbarui.');
            } else {
                $plans->create([
                    'fiscal_year_id' => (int) $data['fiscalYearId'],
                    'pagu' => $pagu,
                    'price_increase_percent' => (float) ($data['priceIncreasePercent'] ?? 0),
                    'title' => $data['title'] ?: null,
                    'notes' => $data['notes'] ?: null,
                ], (int) auth()->id());
                session()->flash('success', 'Rencana RKAS berhasil dibuat.');
            }
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($field === 'plan' ? 'pagu' : $field, $messages[0]);
            }

            return;
        }

        $this->resetForm();
        $this->dispatch('rkas-plan-changed');
    }

    public function delete(int $id, RkasPlanService $plans): void
    {
        $plan = $this->planQuery()->find($id);
        if ($plan === null) {
            return;
        }
        try {
            $plans->delete($plan, (int) auth()->id());
            session()->flash('success', 'Rencana RKAS berhasil dihapus.');
            if ($this->editorPlanId === $id) {
                $this->editorPlanId = null;
            }
            $this->dispatch('rkas-plan-changed');
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['plan'][0] ?? 'Rencana tidak dapat dihapus.');
        }
        if ($this->editingId === $id) {
            $this->resetForm();
        }
    }

    public function finalize(int $id, RkasPlanService $plans): void
    {
        $plan = $this->planQuery()->find($id);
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

    public function reopen(int $id, RkasPlanService $plans): void
    {
        $plan = $this->planQuery()->find($id);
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

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function copyRecommendation(int $id, RkasPlanRecommendationService $recommendations): void
    {
        $plan = $this->planQuery()->find($id);
        if ($plan === null) {
            return;
        }
        try {
            $result = $recommendations->copyFromBaseYear($plan, (int) auth()->id());
            session()->flash('success', $result['items'].' item rekomendasi disalin dari tahun '.$result['base_year'].
                ' (total '.SpjDisplay::rupiah($result['total']).
                ($result['zero_absorption'] > 0 ? '; '.$result['zero_absorption'].' item serapan 0% tahun lalu' : '').').');
            $this->dispatch('rkas-plan-changed');
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['plan'][0] ?? 'Rekomendasi tidak dapat disalin.');
        }
    }

    public function startIncrease(int $id): void
    {
        $plan = $this->planQuery()->find($id);
        if ($plan === null) {
            return;
        }
        $this->increasePlanId = $plan->id;
        $this->increasePercent = rtrim(rtrim(number_format((float) $plan->price_increase_percent, 2, '.', ''), '0'), '.');
        $this->increasePreview = null;
        $this->resetValidation();
    }

    public function previewIncrease(RkasPlanRecommendationService $recommendations): void
    {
        $plan = $this->increasePlan();
        if ($plan === null) {
            return;
        }
        $this->validate(['increasePercent' => ['required', 'numeric', 'min:0', 'max:100']]);
        $this->increasePreview = $recommendations->previewPriceIncrease($plan, (float) $this->increasePercent);
    }

    public function applyIncrease(RkasPlanRecommendationService $recommendations): void
    {
        $plan = $this->increasePlan();
        if ($plan === null) {
            return;
        }
        $this->validate(['increasePercent' => ['required', 'numeric', 'min:0', 'max:100']]);
        try {
            $result = $recommendations->applyPriceIncrease($plan, (float) $this->increasePercent, (int) auth()->id());
            session()->flash('success', 'Faktor kenaikan diterapkan ke '.$result['items'].' item tahun lalu (total '.
                SpjDisplay::rupiah($result['before']).' menjadi '.SpjDisplay::rupiah($result['after']).').');
            $this->cancelIncrease();
            $this->dispatch('rkas-plan-changed');
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['plan'][0] ?? 'Faktor kenaikan tidak dapat diterapkan.');
        }
    }

    public function cancelIncrease(): void
    {
        $this->increasePlanId = null;
        $this->increasePercent = '';
        $this->increasePreview = null;
        $this->resetValidation();
    }

    public function render(RkasPlanService $plans): View
    {
        $years = $plans->targetYears();
        $selectedYear = $years->firstWhere('id', $this->fiscalYearId);
        $list = $selectedYear !== null
            ? $plans->plansFor($selectedYear->id, $selectedYear->fund_source_id)
            : collect();
        $list->load(['items', 'baseFiscalYear']);

        return view('livewire.rkas-plan-manager', [
            'years' => $years,
            'plans' => $list,
            'selectedYear' => $selectedYear,
            'increasePlan' => $this->increasePlanId !== null ? $list->firstWhere('id', $this->increasePlanId) : null,
        ]);
    }

    private function increasePlan(): ?RkasPlan
    {
        return $this->increasePlanId !== null ? $this->planQuery()->find($this->increasePlanId) : null;
    }

    private function planQuery()
    {
        return RkasPlan::query()->where('fiscal_year_id', $this->fiscalYearId);
    }

    private function resetForm(): void
    {
        $this->editingId = null;
        $this->pagu = '';
        $this->priceIncreasePercent = '0';
        $this->title = '';
        $this->notes = '';
        $this->resetValidation();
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
