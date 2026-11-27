<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Definisi sub-rincian Lembar Kertas Kerja di dalam induk
 * 5.1.02.01 (Belanja Barang) dan 5.1.02.02 (Belanja Jasa).
 *
 * Definisi tersimpan sebagai baris di tabel `account_hierarchies`
 * (kolom group_key terisi, account_code = induk + '#' + group_key)
 * dan di-seed oleh ArkasReferenceSynchronizationService setiap
 * sinkron referensi, sehingga dapat dilihat/diubah dari data.
 * Kelas ini adalah sumber bawaan (fallback) bila baris definisi
 * belum ada di database sekolah.
 */
class KertasKerjaAccountGroups
{
    /**
     * Baris definisi untuk account_hierarchies.
     *
     * @return list<array{account_code:string,account_name:string,level:int,group_key:string,parent_code:string,match_keywords:string,match_codes:string,sort_order:int,check_order:int}>
     */
    public static function definitions(): array
    {
        return [
            // Belanja Barang (induk 5.1.02.01). Konsumsi diperiksa
            // lebih dulu: kode persisnya 5.1.02.01.01.0052 dan
            // 5.1.02.01.01.0055 (ditetapkan pengguna) atau kata kunci
            // namanya; Barang Habis Pakai sesudahnya, termasuk
            // cadangan awalan kelompok BAS 5.1.02.01.01.
            ['account_code' => '5.1.02.01#bhp', 'account_name' => 'Belanja Barang Habis Pakai', 'level' => 5, 'group_key' => 'bhp', 'parent_code' => '5.1.02.01', 'match_keywords' => 'habis pakai,pakai habis', 'match_codes' => '5.1.02.01.01', 'sort_order' => 1, 'check_order' => 2],
            ['account_code' => '5.1.02.01#konsumsi', 'account_name' => 'Belanja Konsumsi / Makan Minum', 'level' => 5, 'group_key' => 'konsumsi', 'parent_code' => '5.1.02.01', 'match_keywords' => 'makanan dan minuman,makan minum,konsumsi', 'match_codes' => '5.1.02.01.01.0052,5.1.02.01.01.0055', 'sort_order' => 2, 'check_order' => 1],
            ['account_code' => '5.1.02.01#lainnya_barang', 'account_name' => 'Belanja Barang Lainnya', 'level' => 5, 'group_key' => 'lainnya_barang', 'parent_code' => '5.1.02.01', 'match_keywords' => '', 'match_codes' => '', 'sort_order' => 99, 'check_order' => 99],
            // Belanja Jasa (induk 5.1.02.02) dari kata kunci nama.
            ['account_code' => '5.1.02.02#honor', 'account_name' => 'Belanja Honor', 'level' => 5, 'group_key' => 'honor', 'parent_code' => '5.1.02.02', 'match_keywords' => 'honor', 'match_codes' => '', 'sort_order' => 1, 'check_order' => 1],
            ['account_code' => '5.1.02.02#listrik', 'account_name' => 'Belanja Listrik', 'level' => 5, 'group_key' => 'listrik', 'parent_code' => '5.1.02.02', 'match_keywords' => 'listrik', 'match_codes' => '', 'sort_order' => 2, 'check_order' => 2],
            ['account_code' => '5.1.02.02#paket_data', 'account_name' => 'Belanja Paket Data / Internet', 'level' => 5, 'group_key' => 'paket_data', 'parent_code' => '5.1.02.02', 'match_keywords' => 'paket data,internet', 'match_codes' => '', 'sort_order' => 3, 'check_order' => 3],
            ['account_code' => '5.1.02.02#sewa', 'account_name' => 'Belanja Sewa', 'level' => 5, 'group_key' => 'sewa', 'parent_code' => '5.1.02.02', 'match_keywords' => 'sewa', 'match_codes' => '', 'sort_order' => 4, 'check_order' => 4],
            ['account_code' => '5.1.02.02#upah', 'account_name' => 'Belanja Upah', 'level' => 5, 'group_key' => 'upah', 'parent_code' => '5.1.02.02', 'match_keywords' => 'upah', 'match_codes' => '', 'sort_order' => 5, 'check_order' => 5],
            ['account_code' => '5.1.02.02#lainnya_jasa', 'account_name' => 'Belanja Jasa Lainnya', 'level' => 5, 'group_key' => 'lainnya_jasa', 'parent_code' => '5.1.02.02', 'match_keywords' => '', 'match_codes' => '', 'sort_order' => 99, 'check_order' => 99],
        ];
    }

    /**
     * Susun struktur aturan dari baris definisi (dari database atau
     * bawaan): per induk — urutan tampil, nama baris Lainnya, dan
     * daftar periksa berurutan [nama, kata kunci, kode/awalan].
     *
     * @param  list<array<string,mixed>>  $definitions
     * @return array<string,array{display:list<string>,lainnya:string,match:list<array{0:string,1:list<string>,2:list<string>}>}>
     */
    public static function rulesFromDefinitions(array $definitions): array
    {
        $split = fn (mixed $value): array => array_values(array_filter(array_map(
            fn (string $part): string => trim($part),
            explode(',', (string) ($value ?? '')),
        ), fn (string $part): bool => $part !== ''));

        $byParent = [];
        foreach ($definitions as $definition) {
            $parent = (string) ($definition['parent_code'] ?? '');
            if ($parent === '') {
                continue;
            }
            $byParent[$parent][] = $definition;
        }

        $rules = [];
        foreach ($byParent as $parent => $rows) {
            $lainnya = null;
            $displayRows = [];
            $matchRows = [];
            foreach ($rows as $row) {
                if (str_starts_with((string) ($row['group_key'] ?? ''), 'lainnya')) {
                    $lainnya = (string) ($row['account_name'] ?? 'Lainnya');

                    continue;
                }
                $displayRows[] = $row;
                $matchRows[] = $row;
            }
            usort($displayRows, fn (array $a, array $b): int => ((int) ($a['sort_order'] ?? 0)) <=> ((int) ($b['sort_order'] ?? 0)));
            usort($matchRows, fn (array $a, array $b): int => ((int) ($a['check_order'] ?? 0)) <=> ((int) ($b['check_order'] ?? 0)));

            $rules[$parent] = [
                'display' => array_map(fn (array $row): string => (string) $row['account_name'], $displayRows),
                'lainnya' => $lainnya ?? 'Lainnya',
                'match' => array_map(fn (array $row): array => [
                    (string) $row['account_name'],
                    $split($row['match_keywords'] ?? ''),
                    $split($row['match_codes'] ?? ''),
                ], $matchRows),
            ];
        }

        return $rules;
    }

    /**
     * Aturan bawaan (sama dengan definisi yang di-seed ke database).
     *
     * @return array<string,array{display:list<string>,lainnya:string,match:list<array{0:string,1:list<string>,2:list<string>}>}>
     */
    public static function defaultRules(): array
    {
        return self::rulesFromDefinitions(self::definitions());
    }

    /**
     * Sisipkan baris definisi bawaan yang BELUM ada di tabel
     * account_hierarchies database sekolah aktif. Baris yang sudah
     * ada tidak diubah, agar hasil pengelolaan pengguna (halaman
     * CRUD) tidak tertimpa sinkron referensi berikutnya.
     */
    public static function seedMissing(): void
    {
        $schema = Schema::connection('school');
        if (! $schema->hasTable('account_hierarchies') || ! $schema->hasColumn('account_hierarchies', 'group_key')) {
            return;
        }
        foreach (self::definitions() as $definition) {
            $exists = DB::connection('school')->table('account_hierarchies')
                ->where('account_code', $definition['account_code'])
                ->exists();
            if ($exists) {
                continue;
            }
            DB::connection('school')->table('account_hierarchies')
                ->insert($definition + ['created_at' => now(), 'updated_at' => now()]);
        }
    }
}
