<?php

namespace App\Livewire;

use App\Support\SpjDisplay;
use App\UseCases\Spj\SpjWorkspaceUseCase;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class SpjPreparationFilter extends Component
{
    use WithPagination;

    #[Url(except: 'semua')]
    public string $mode = 'semua';

    #[Url(except: null)]
    public ?int $periode = null;

    #[Url(except: '')]
    public string $spj_category = '';

    #[Url(except: 'all')]
    public string $state = 'all';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 15)]
    public int|string $perPage = 15;

    public function mount(): void
    {
        $mode = (string) request('mode', 'semua');
        $periode = request()->integer('periode') ?: null;
        if (! in_array($mode, array_keys($this->modes()), true)) {
            $mode = 'semua';
        }

        // Kompatibilitas URL lama ?month= / ?quarter=.
        if ($mode === 'semua' && $periode === null) {
            $month = request()->integer('month') ?: null;
            $quarter = request()->integer('quarter') ?: null;
            if ($month) {
                $mode = 'bulan';
                $periode = $month;
            } elseif ($quarter) {
                $mode = 'triwulan';
                $periode = $quarter;
            }
        }

        $this->mode = $mode;
        $this->periode = $periode;
        $this->spj_category = trim((string) request('spj_category', ''));
        $state = (string) request('state', 'all');
        $this->state = in_array($state, $this->allowedStates(), true) ? $state : 'all';
        $this->search = trim((string) request('search', ''));
        $this->perPage = $this->normalizePerPage(request('perPage', 15));
    }

    public function updating($property): void
    {
        if (in_array($property, ['mode', 'periode', 'spj_category', 'state', 'perPage', 'search'], true)) {
            $this->resetPage();
        }
    }

    public function modes(): array
    {
        return SpjDisplay::periodModes();
    }

    public function setMode(string $modeOption): void
    {
        $this->mode = $modeOption;
        $this->periode = null;
        $this->resetPage();
    }

    public function setQueueState(string $state): void
    {
        if (! in_array($state, $this->allowedStates(), true)) {
            return;
        }

        $this->state = $state;
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset(['mode', 'periode', 'spj_category', 'state', 'perPage', 'search']);
        $this->resetPage();
    }

    /**
     * Isi modal rincian barang; null selama modal tertutup. Nilai uang dan
     * volume disimpan mentah lalu diformat di Blade, sama seperti panel
     * Rincian Paket di halaman paket.
     *
     * @var array{no_bukti: string, tanggal: string, kategori: string, uraian: string, penerima: string, items: list<array{deskripsi: string, volume: mixed, satuan: string, harga: mixed, rek: string, jumlah: mixed}>, total: float}|null
     */
    public ?array $itemsModal = null;

    public function openItems(int $transactionId): void
    {
        $transaction = app(SpjWorkspaceUseCase::class)->preparationTransactionWithItems($transactionId);

        if ($transaction === null) {
            $this->itemsModal = null;

            return;
        }

        $items = $transaction->items->map(function ($item) use ($transaction): array {
            $description = $item->item_description
                ?: ($transaction->is_siplah
                    ? ($item->siplah_item_name ?: $item->sourceValue('description'))
                    : $item->sourceValue('description'));

            return [
                'deskripsi' => (string) ($description ?: 'Tanpa uraian'),
                'volume' => $item->sourceValue('quantity'),
                'satuan' => (string) ($item->sourceValue('unit') ?: '—'),
                'harga' => $item->sourceValue('unit_price'),
                'rek' => (string) ($item->sourceValue('account_code') ?: $transaction->sourceValue('account_code') ?: '—'),
                'jumlah' => $item->sourceValue('amount'),
            ];
        })->all();

        $this->itemsModal = [
            'no_bukti' => (string) ($transaction->sourceValue('no_bukti') ?: '-'),
            'tanggal' => $transaction->sourceCarbon()?->translatedFormat('d F Y') ?? '',
            'kategori' => SpjDisplay::typeLabel($transaction->spj_category),
            'uraian' => (string) ($transaction->payment_description ?: $transaction->sourceValue('description') ?: 'Tanpa uraian'),
            'penerima' => (string) ($transaction->sourceValue('recipient_name') ?: 'Penerima belum diisi'),
            'items' => $items,
            'total' => (float) collect($items)->sum('jumlah'),
        ];
    }

    public function closeItems(): void
    {
        $this->itemsModal = null;
    }

    public function render(): View
    {
        $data = app(SpjWorkspaceUseCase::class)->preparationData($this->filters(), $this->resolvedPerPage());

        return view('livewire.spj-preparation-filter', [
            'transactions' => $data['transactions'],
            'workQueueCounts' => $data['workQueueCounts'],
            'spjTypes' => $data['spjTypes'],
        ]);
    }

    /** @return array{mode: string, periode: int|null, spj_category: string|null, state: string, search: string|null} */
    private function filters(): array
    {
        return [
            'mode' => $this->mode,
            'periode' => $this->periode,
            'spj_category' => $this->spj_category === '' ? null : $this->spj_category,
            'state' => $this->state,
            'search' => $this->search === '' ? null : $this->search,
        ];
    }

    private function resolvedPerPage(): int
    {
        return HasSpjListFilter::resolvedPerPageValue($this->perPage, [15, 25, 50, 100, 10000]);
    }

    private function normalizePerPage(mixed $raw): int|string
    {
        return HasSpjListFilter::normalizePerPageValue($raw, [15, 25, 50, 100], true);
    }

    /** @return list<string> */
    private function allowedStates(): array
    {
        return ['all', 'attention', 'needs_details', 'unprepared', 'draft', 'ready', 'numbered'];
    }
}
