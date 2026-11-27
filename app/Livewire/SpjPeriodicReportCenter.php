<?php

namespace App\Livewire;

use App\Services\SpjPeriodicReportRegistry;
use App\UseCases\Spj\SpjPeriodicReportUseCase;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

class SpjPeriodicReportCenter extends Component
{
    #[Url(as: 'paket_laporan', except: 'bulan')]
    public string $scope = SpjPeriodicReportRegistry::SCOPE_MONTHLY;

    #[Url(as: 'periode_laporan', except: null)]
    public ?int $periode = null;

    /** @var list<int> Sumber dana terpilih untuk laporan (multi-pilih). */
    #[Url(as: 'dana')]
    public array $dana = [];

    public function mount(): void
    {
        $registry = $this->registry();

        if ($this->dana === []) {
            $activeFundId = (int) session('active_fund_source_id');
            $this->dana = $activeFundId > 0 ? [$activeFundId] : [];
        }

        if (! $registry->isScope($this->scope)) {
            $this->scope = SpjPeriodicReportRegistry::SCOPE_MONTHLY;
        }

        if (! $registry->periodRequired($this->scope)) {
            $this->periode = null;
        } elseif (! $registry->isValidPeriod($this->scope, $this->periode)) {
            $this->periode = null;
        }
    }

    public function setScope(string $scope): void
    {
        if (! $this->registry()->isScope($scope)) {
            return;
        }

        $this->scope = $scope;
        $this->periode = null;
    }

    public function updatedPeriode(mixed $value): void
    {
        if ($value === null || $value === '') {
            $this->periode = null;

            return;
        }

        $period = (int) $value;
        $this->periode = $this->registry()->isValidPeriod($this->scope, $period) ? $period : null;
    }

    /** @return list<array{value:int,label:string}> */
    public function periodOptions(): array
    {
        return $this->registry()->periodOptions($this->scope);
    }

    /**
     * Pilihan sumber dana yang sah untuk diteruskan ke use case dan
     * tautan cetak/PDF/Excel; null berarti konteks aktif.
     *
     * @return list<int>|null
     */
    public function selectedFundIds(): ?array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(fn ($id): int => (int) $id, $this->dana),
            fn (int $id): bool => $id > 0,
        )));

        return $ids === [] ? null : $ids;
    }

    public function render(): View
    {
        $registry = $this->registry();
        $reports = app(SpjPeriodicReportUseCase::class);
        $selectedFundIds = $this->selectedFundIds();

        return view('livewire.spj-periodic-report-center', [
            'scopeLabels' => $registry->scopeLabels(),
            'reportDefinitions' => $registry->forScope($this->scope),
            'periodRequired' => $registry->periodRequired($this->scope),
            'fundOptions' => $reports->fundOptions(),
            'selectedFundIds' => $selectedFundIds,
            'summary' => $reports->summary($this->scope, $this->periode, $selectedFundIds),
        ]);
    }

    private function registry(): SpjPeriodicReportRegistry
    {
        return app(SpjPeriodicReportRegistry::class);
    }
}
