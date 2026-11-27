<?php

namespace App\Livewire;

use App\Services\KertasKerjaAccountGroups;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

/**
 * CRUD definisi sub-rincian Lembar Kertas Kerja pada tabel
 * account_hierarchies (baris group_key terisi) database sekolah
 * aktif. Perubahan di sini langsung berlaku pada laporan dan
 * tidak tertimpa sinkron referensi (seed hanya menyisipkan yang
 * belum ada).
 */
class KertasKerjaGroupManager extends Component
{
    /** Induk yang boleh menaungi sub-rincian. */
    public const PARENTS = [
        '5.1.02.01' => '5.1.02.01 — Belanja Barang',
        '5.1.02.02' => '5.1.02.02 — Belanja Jasa',
    ];

    public ?int $editingId = null;

    public string $parentCode = '5.1.02.01';

    public string $groupKey = '';

    public string $accountName = '';

    public string $matchKeywords = '';

    public string $matchCodes = '';

    public int $sortOrder = 1;

    public int $checkOrder = 1;

    public function mount(): void
    {
        KertasKerjaAccountGroups::seedMissing();
    }

    public function startCreate(): void
    {
        $this->resetForm();
    }

    public function edit(int $id): void
    {
        $row = $this->definitionQuery()->find($id);
        if ($row === null) {
            return;
        }
        $this->editingId = (int) $row->id;
        $this->parentCode = (string) $row->parent_code;
        $this->groupKey = (string) $row->group_key;
        $this->accountName = (string) $row->account_name;
        $this->matchKeywords = (string) ($row->match_keywords ?? '');
        $this->matchCodes = (string) ($row->match_codes ?? '');
        $this->sortOrder = (int) $row->sort_order;
        $this->checkOrder = (int) $row->check_order;
        $this->resetValidation();
    }

    public function save(): void
    {
        $this->authorizeAdministrator();
        $data = $this->validate([
            'parentCode' => ['required', 'string', 'in:'.implode(',', array_keys(self::PARENTS))],
            'groupKey' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_]+$/'],
            'accountName' => ['required', 'string', 'max:255'],
            'matchKeywords' => ['nullable', 'string', 'max:1000'],
            'matchCodes' => ['nullable', 'string', 'max:1000'],
            'sortOrder' => ['required', 'integer', 'min:0', 'max:255'],
            'checkOrder' => ['required', 'integer', 'min:0', 'max:255'],
        ]);

        $accountCode = $data['parentCode'].'#'.$data['groupKey'];
        $duplicate = $this->definitionQuery()
            ->where('account_code', $accountCode)
            ->when($this->editingId !== null, fn ($query) => $query->where('id', '!=', $this->editingId))
            ->exists();
        if ($duplicate) {
            $this->addError('groupKey', 'Kunci grup ini sudah dipakai pada induk yang sama.');

            return;
        }

        $payload = [
            'account_code' => $accountCode,
            'account_name' => $data['accountName'],
            'level' => 5,
            'group_key' => $data['groupKey'],
            'parent_code' => $data['parentCode'],
            'match_keywords' => $data['matchKeywords'] ?? '',
            'match_codes' => $data['matchCodes'] ?? '',
            'sort_order' => $data['sortOrder'],
            'check_order' => $data['checkOrder'],
            'updated_at' => now(),
        ];

        if ($this->editingId !== null) {
            $this->definitionQuery()->where('id', $this->editingId)->update($payload);
            session()->flash('success', 'Definisi sub Kertas Kerja berhasil diperbarui.');
        } else {
            $this->definitionQuery()->insert($payload + ['created_at' => now()]);
            session()->flash('success', 'Definisi sub Kertas Kerja berhasil ditambahkan.');
        }
        $this->resetForm();
    }

    public function delete(int $id): void
    {
        $this->authorizeAdministrator();
        $this->definitionQuery()->where('id', $id)->delete();
        if ($this->editingId === $id) {
            $this->resetForm();
        }
        session()->flash('success', 'Definisi sub Kertas Kerja berhasil dihapus.');
    }

    public function resetDefaults(): void
    {
        $this->authorizeAdministrator();
        $this->definitionQuery()->delete();
        KertasKerjaAccountGroups::seedMissing();
        $this->resetForm();
        session()->flash('success', 'Definisi sub Kertas Kerja dikembalikan ke bawaan.');
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function render(): View
    {
        $groups = $this->definitionQuery()
            ->orderBy('parent_code')
            ->orderBy('sort_order')
            ->orderBy('account_name')
            ->get()
            ->groupBy('parent_code');

        return view('livewire.kertas-kerja-group-manager', [
            'groups' => $groups,
            'parents' => self::PARENTS,
        ]);
    }

    private function definitionQuery()
    {
        return DB::connection('school')->table('account_hierarchies')->whereNotNull('group_key');
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'groupKey', 'accountName', 'matchKeywords', 'matchCodes']);
        $this->parentCode = '5.1.02.01';
        $this->sortOrder = 1;
        $this->checkOrder = 1;
        $this->resetValidation();
    }

    private function authorizeAdministrator(): void
    {
        abort_unless(auth()->user()?->isAdministrator(), 403);
    }
}
