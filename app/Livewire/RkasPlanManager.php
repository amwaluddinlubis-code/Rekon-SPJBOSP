<?php

namespace App\Livewire;

use App\Models\RkasPlan;
use App\Services\RkasPlanService;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * Daftar + form rencana RKAS tahun berikutnya pada sekolah
 * aktif. Rencana dipilih per tahun target + sumber dana;
 * pagu wajib habis dibagi 4 (target akumulasi triwulan sama
 * rata). Editor item menyusul pada tahap berikutnya.
 */
class RkasPlanManager extends Component
{
    public ?int $fiscalYearId = null;

    public ?int $editingId = null;

    public string $pagu = '';

    public string $priceIncreasePercent = '0';

    public string $title = '';

    public string $notes = '';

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
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['plan'][0] ?? 'Rencana tidak dapat dibuka kembali.');
        }
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function render(RkasPlanService $plans): View
    {
        $years = $plans->targetYears();
        $selectedYear = $years->firstWhere('id', $this->fiscalYearId);
        $list = $selectedYear !== null
            ? $plans->plansFor($selectedYear->id, $selectedYear->fund_source_id)
            : collect();

        return view('livewire.rkas-plan-manager', [
            'years' => $years,
            'plans' => $list,
            'selectedYear' => $selectedYear,
        ]);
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
