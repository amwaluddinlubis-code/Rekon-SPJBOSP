<?php

namespace App\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Component;

class SyncedDataNavigation extends Component
{
    public array $tables = [];

    public array $counts = [];

    public string $type = 'overview';

    public string $search = '';

    public string $group = 'semua';

    public function mount(): void
    {
        $group = (string) request()->query('group', '');
        if ($group !== '') {
            $this->group = $group;
        }
    }

    public function setGroup(string $group): void
    {
        $this->group = $group;
    }

    public function updatedGroup(): void
    {
        if ($this->type !== 'overview') {
            $this->redirect(route('synced-data.index', ['group' => $this->group]));
        }
    }

    public function render(): View
    {
        $allGroups = collect($this->tables)->groupBy('group', true);
        $term = mb_strtolower(trim($this->search));

        $groups = $allGroups;
        if ($this->group !== 'semua') {
            $groups = $groups->filter(fn ($items, $name): bool => $name === $this->group);
        }
        if ($term !== '') {
            $groups = $groups->map(fn ($items) => $items->filter(fn (array $item): bool => str_contains(mb_strtolower($item['label']), $term)))->filter(fn ($items) => $items->isNotEmpty());
        }

        return view('livewire.synced-data-navigation', compact('groups', 'allGroups'));
    }
}
