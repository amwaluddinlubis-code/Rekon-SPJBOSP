<?php

namespace App\Http\Controllers;

use App\Services\KertasKerjaAccountGroups;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * CRUD definisi sub-rincian Lembar Kertas Kerja pada tabel
 * account_hierarchies (baris group_key terisi) database sekolah
 * aktif. Halaman dirender helper crud_bantu() (paket
 * laravel-tabel-form-helper): satu tabel + satu form modal,
 * menggantikan komponen Livewire sebelumnya. Perubahan di sini
 * langsung berlaku pada laporan dan tidak tertimpa sinkron
 * referensi (seed hanya menyisipkan yang belum ada). Mutasi
 * khusus Administrator.
 */
class KertasKerjaGroupController extends Controller
{
    /** Induk yang boleh menaungi sub-rincian. */
    public const PARENTS = [
        '5.1.02.01' => '5.1.02.01 — Belanja Barang',
        '5.1.02.02' => '5.1.02.02 — Belanja Jasa',
    ];

    public function index(): View
    {
        KertasKerjaAccountGroups::seedMissing();

        $rows = $this->definitionQuery()
            ->orderBy('parent_code')
            ->orderBy('sort_order')
            ->orderBy('account_name')
            ->get()
            ->map(function ($row) {
                $row = (array) $row;
                // Tampilan daftar koma diberi spasi agar teks panjang
                // bisa patah baris; pembaca definisi selalu explode+trim.
                foreach (['match_keywords', 'match_codes'] as $kolom) {
                    $row[$kolom] = collect(explode(',', (string) ($row[$kolom] ?? '')))
                        ->map(fn ($item) => trim($item))
                        ->filter(fn ($item) => $item !== '')
                        ->implode(', ');
                }

                return $row;
            })
            ->all();

        return view('periodic-reports.kertas-kerja-groups', [
            'rows' => $rows,
            'parents' => self::PARENTS,
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeAdministrator();

        $validator = Validator::make($request->all(), [
            'parent_code' => ['required', 'string', 'in:'.implode(',', array_keys(self::PARENTS))],
            'group_key' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_]+$/'],
            'account_name' => ['required', 'string', 'max:255'],
            'match_keywords' => ['nullable', 'string', 'max:1000'],
            'match_codes' => ['nullable', 'string', 'max:1000'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:255'],
            'check_order' => ['required', 'integer', 'min:0', 'max:255'],
        ], [
            'group_key.regex' => 'Kunci grup hanya boleh huruf kecil, angka, dan garis bawah.',
        ]);
        if ($validator->fails()) {
            return $this->balas(false, $validator->errors()->first());
        }
        $data = $validator->validated();

        $editingId = $request->integer('id') ?: null;
        $accountCode = $data['parent_code'].'#'.$data['group_key'];
        $duplicate = $this->definitionQuery()
            ->where('account_code', $accountCode)
            ->when($editingId !== null, fn ($query) => $query->where('id', '!=', $editingId))
            ->exists();
        if ($duplicate) {
            return $this->balas(false, 'Kunci grup ini sudah dipakai pada induk yang sama.');
        }

        $payload = [
            'account_code' => $accountCode,
            'account_name' => $data['account_name'],
            'level' => 5,
            'group_key' => $data['group_key'],
            'parent_code' => $data['parent_code'],
            'match_keywords' => $data['match_keywords'] ?? '',
            'match_codes' => $data['match_codes'] ?? '',
            'sort_order' => (int) $data['sort_order'],
            'check_order' => (int) $data['check_order'],
            'updated_at' => now(),
        ];

        if ($editingId !== null) {
            $this->definitionQuery()->where('id', $editingId)->update($payload);
            $pesan = 'Definisi sub Kertas Kerja berhasil diperbarui.';
        } else {
            $this->definitionQuery()->insert($payload + ['created_at' => now()]);
            $pesan = 'Definisi sub Kertas Kerja berhasil ditambahkan.';
        }

        return $this->balas(true, $pesan);
    }

    public function destroy(int $id): JsonResponse|RedirectResponse
    {
        $this->authorizeAdministrator();
        $this->definitionQuery()->where('id', $id)->delete();

        return $this->balas(true, 'Definisi sub Kertas Kerja berhasil dihapus.');
    }

    public function resetDefaults(): RedirectResponse
    {
        $this->authorizeAdministrator();
        $this->definitionQuery()->delete();
        KertasKerjaAccountGroups::seedMissing();

        return redirect()
            ->route('spj.periodic-reports.kk-groups')
            ->with('sukses', 'Definisi sub Kertas Kerja dikembalikan ke bawaan.');
    }

    private function definitionQuery()
    {
        return DB::connection('school')->table('account_hierarchies')->whereNotNull('group_key');
    }

    /** Balasan bercabang: JSON untuk AJAX form modal, redirect + flash untuk biasa. */
    private function balas(bool $ok, string $pesan): JsonResponse|RedirectResponse
    {
        if (request()->ajax()) {
            return response()->json(['ok' => $ok, 'pesan' => $pesan]);
        }

        return redirect()
            ->route('spj.periodic-reports.kk-groups')
            ->with($ok ? 'sukses' : 'galat', $pesan);
    }

    private function authorizeAdministrator(): void
    {
        abort_unless(auth()->user()?->isAdministrator(), 403);
    }
}
