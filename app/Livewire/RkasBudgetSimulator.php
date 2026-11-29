<?php

namespace App\Livewire;

use App\Models\FiscalYear;
use App\Services\ArkasMirrorBudgetService;
use App\Services\RkasPaguSimulationService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

class RkasBudgetSimulator extends Component
{
    public int $yearId;

    public int $fundSourceId;

    /** @var array<string,float> */
    public array $overrides = [];

    public function mount(): void
    {
        $this->yearId = (int) session('active_fiscal_year_id');
        $this->fundSourceId = (int) session('active_fund_source_id');
    }

    #[Computed]
    public function simulation(): array
    {
        $year = (int) (FiscalYear::query()->whereKey($this->yearId)->value('year') ?: now()->year);
        // Basis simulasi mengikuti definisi bersama "revisi terakhir"
        // (LAST_UPDATE terbaru + is_delete = 0, tanpa syarat
        // pengesahan — keputusan Wilda 2026-11-29).
        $latestId = app(ArkasMirrorBudgetService::class)->latestRevisionId($this->fundSourceId, $year);
        $snapshot = app(ArkasMirrorBudgetService::class)->snapshot($this->fundSourceId, $year, $latestId !== null ? [$latestId] : null);

        $knownCodes = [];
        foreach ($snapshot['rows'] as $row) {
            $code = (string) ($row['activity_code'] ?? '');
            if ($code !== '') {
                $knownCodes[str_replace('.', '_', $code)] = $code;
            }
        }
        $overrides = [];
        foreach ($this->overrides as $sanitized => $value) {
            if ($value === '' || $value === null || ! isset($knownCodes[$sanitized])) {
                continue;
            }
            $overrides[$knownCodes[$sanitized]] = (float) $value;
        }

        return app(RkasPaguSimulationService::class)->simulate($snapshot['rows'], $overrides);
    }

    public function render(): View
    {
        return view('livewire.rkas-budget-simulator', ['simulasi' => $this->simulation])
            ->layout('components.layouts.tailwind-app');
    }
}
