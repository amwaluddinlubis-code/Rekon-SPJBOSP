<?php

namespace App\Services;

use App\Models\RkasPlan;
use App\Models\RkasPlanItem;
use App\Models\RkasPlanJuknisRule;
use Illuminate\Support\Facades\Schema;

/**
 * Pemetaan kode rekening → komponen juknis + perhitungan
 * persentase komponen untuk validasi Perencanaan RKAS
 * (Tahap 4). Aturan dibaca dari tabel rkas_plan_juknis_rules
 * (dapat diedit tanpa mengubah kode, pola
 * account_hierarchies); bila tabel belum ada atau kosong,
 * aturan bawaan keputusan Wilda 2026-12-05 dipakai:
 * Honor maks 20% (pola 5.1.02.02.01.002X), Pemeliharaan
 * Sarpras maks 20% (5.1.02.03.*), Penyediaan Buku bersifat
 * Modal min 20% (5.2.05.XX.XX.XX). Item yang tidak terpetakan
 * tidak dihitung ke ketiganya (pola bpkBelanjaCategory()).
 *
 * Komponen efektif satu item adalah snapshot juknis_component
 * yang disimpan saat item dibuat; item lama tanpa snapshot
 * dipetakan langsung dari kode rekeningnya agar rencana yang
 * dibuat sebelum Tahap 4 tetap tervalidasi.
 */
class RkasPlanJuknisMapper
{
    public const COMPONENT_HONOR = 'honor';

    public const COMPONENT_PEMELIHARAAN = 'pemeliharaan';

    public const COMPONENT_BUKU_MODAL = 'buku_modal';

    /** @var array<int, array{component:string, label:string, match_type:string, pattern:string, limit_percent:float, direction:string, sort_order:int}>|null */
    private ?array $rulesCache = null;

    /**
     * Aturan bawaan (sama dengan yang di-seed migrasi).
     *
     * @return array<int, array{component:string, label:string, match_type:string, pattern:string, limit_percent:float, direction:string, sort_order:int}>
     */
    public static function defaultRules(): array
    {
        return [
            [
                'component' => self::COMPONENT_HONOR,
                'label' => 'Honor',
                'match_type' => RkasPlanJuknisRule::MATCH_PREFIX,
                'pattern' => '5.1.02.02.01.002',
                'limit_percent' => 20.0,
                'direction' => RkasPlanJuknisRule::DIRECTION_MAX,
                'sort_order' => 10,
            ],
            [
                'component' => self::COMPONENT_PEMELIHARAAN,
                'label' => 'Pemeliharaan Sarpras',
                'match_type' => RkasPlanJuknisRule::MATCH_PREFIX,
                'pattern' => '5.1.02.03',
                'limit_percent' => 20.0,
                'direction' => RkasPlanJuknisRule::DIRECTION_MAX,
                'sort_order' => 20,
            ],
            [
                'component' => self::COMPONENT_BUKU_MODAL,
                'label' => 'Penyediaan Buku (Modal)',
                'match_type' => RkasPlanJuknisRule::MATCH_PREFIX,
                'pattern' => '5.2.05',
                'limit_percent' => 20.0,
                'direction' => RkasPlanJuknisRule::DIRECTION_MIN,
                'sort_order' => 30,
            ],
        ];
    }

    /**
     * Aturan aktif terurut sort_order dari database sekolah;
     * jatuh ke aturan bawaan bila tabel belum ada/kosong.
     *
     * @return array<int, array{component:string, label:string, match_type:string, pattern:string, limit_percent:float, direction:string, sort_order:int}>
     */
    public function rules(): array
    {
        if ($this->rulesCache !== null) {
            return $this->rulesCache;
        }

        $rules = [];
        if (Schema::connection('school')->hasTable('rkas_plan_juknis_rules')) {
            $rules = RkasPlanJuknisRule::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn (RkasPlanJuknisRule $rule): array => [
                    'component' => (string) $rule->component,
                    'label' => (string) $rule->label,
                    'match_type' => (string) $rule->match_type,
                    'pattern' => (string) $rule->pattern,
                    'limit_percent' => (float) $rule->limit_percent,
                    'direction' => (string) $rule->direction,
                    'sort_order' => (int) $rule->sort_order,
                ])
                ->all();
        }

        return $this->rulesCache = $rules !== [] ? $rules : self::defaultRules();
    }

    /**
     * Komponen juknis untuk satu kode rekening; null bila tidak
     * terpetakan ke komponen mana pun. Aturan diperiksa
     * berurutan; kecocokan pertama yang menang.
     */
    public function componentFor(string $accountCode): ?string
    {
        $code = strtoupper(trim($accountCode, " \t\n\r\0\x0B."));
        if ($code === '') {
            return null;
        }

        foreach ($this->rules() as $rule) {
            $pattern = strtoupper(trim($rule['pattern'], " \t\n\r\0\x0B."));
            if ($pattern === '') {
                continue;
            }
            $matched = $rule['match_type'] === RkasPlanJuknisRule::MATCH_EXACT
                ? $code === $pattern
                : str_starts_with($code, $pattern);
            if ($matched) {
                return $rule['component'];
            }
        }

        return null;
    }

    /** Komponen efektif item: snapshot tersimpan, cadangan pemetaan langsung. */
    public function effectiveComponent(RkasPlanItem $item): ?string
    {
        $stored = trim((string) $item->juknis_component);
        if ($stored !== '') {
            return $stored;
        }

        return $this->componentFor((string) $item->account_code);
    }

    /** Isi snapshot juknis_component item dari kode rekeningnya. */
    public function assignComponent(RkasPlanItem $item): void
    {
        $item->juknis_component = $this->componentFor((string) $item->account_code);
    }

    /**
     * Ringkasan juknis satu rencana: jumlah + persentase per
     * komponen terhadap pagu, status pelanggaran, dan item tak
     * terpetakan. Persentase = Σ jumlah seluruh bulan item
     * berkomponen itu ÷ pagu × 100%.
     *
     * @return array{components: array<string, array{label:string, amount:float, percent:float, limit:float, direction:string, violated:bool, items:int}>, unmapped: array{amount:float, items:int}, violations: array<int, string>, passes: bool}
     */
    public function summary(RkasPlan $plan): array
    {
        $plan->loadMissing('items');
        $pagu = (float) $plan->pagu;

        $components = [];
        foreach ($this->componentLimits() as $component => $limit) {
            $components[$component] = [
                'label' => $limit['label'],
                'amount' => 0.0,
                'percent' => 0.0,
                'limit' => $limit['limit_percent'],
                'direction' => $limit['direction'],
                'violated' => false,
                'items' => 0,
            ];
        }

        $unmapped = ['amount' => 0.0, 'items' => 0];
        foreach ($plan->items as $item) {
            $component = $this->effectiveComponent($item);
            if ($component !== null && isset($components[$component])) {
                $components[$component]['amount'] += $item->totalAmount();
                $components[$component]['items']++;
            } else {
                $unmapped['amount'] += $item->totalAmount();
                $unmapped['items']++;
            }
        }

        $violations = [];
        foreach ($components as $component => &$row) {
            $row['amount'] = round($row['amount'], 2);
            $row['percent'] = $pagu > 0 ? round($row['amount'] / $pagu * 100, 2) : 0.0;
            $row['violated'] = $row['direction'] === RkasPlanJuknisRule::DIRECTION_MIN
                ? $row['percent'] < $row['limit'] - 0.005
                : $row['percent'] > $row['limit'] + 0.005;
            if ($row['violated']) {
                $violations[] = $this->violationMessage($row);
            }
        }
        unset($row);
        $unmapped['amount'] = round($unmapped['amount'], 2);

        return [
            'components' => $components,
            'unmapped' => $unmapped,
            'violations' => $violations,
            'passes' => $violations === [],
        ];
    }

    /**
     * Pesan pelanggaran juknis yang memblokir finalisasi.
     *
     * @return array<int, string>
     */
    public function violations(RkasPlan $plan): array
    {
        return $this->summary($plan)['violations'];
    }

    /**
     * Batas per komponen dari aturan pertama tiap komponen.
     *
     * @return array<string, array{label:string, limit_percent:float, direction:string}>
     */
    private function componentLimits(): array
    {
        $limits = [];
        foreach ($this->rules() as $rule) {
            if (! isset($limits[$rule['component']])) {
                $limits[$rule['component']] = [
                    'label' => $rule['label'],
                    'limit_percent' => $rule['limit_percent'],
                    'direction' => $rule['direction'],
                ];
            }
        }

        return $limits;
    }

    /** @param  array{label:string, percent:float, limit:float, direction:string}  $row */
    private function violationMessage(array $row): string
    {
        $percent = number_format($row['percent'], 2, ',', '.');
        $limit = rtrim(rtrim(number_format($row['limit'], 2, ',', '.'), '0'), ',');

        return $row['direction'] === RkasPlanJuknisRule::DIRECTION_MIN
            ? $row['label'].' '.$percent.'% di bawah batas min '.$limit.'%.'
            : $row['label'].' '.$percent.'% melebihi batas maks '.$limit.'%.';
    }
}
