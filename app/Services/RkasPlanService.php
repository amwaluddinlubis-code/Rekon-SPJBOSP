<?php

namespace App\Services;

use App\Models\FiscalYear;
use App\Models\RkasPlan;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Rencana RKAS tahun berikutnya (draf milik Rekon). Kepala
 * rencana ditetapkan manual per tahun target + sumber dana;
 * pagu wajib habis dibagi 4 agar akumulasi tiap triwulan tepat
 * sama (ketentuan dinas). Finalisasi terblokir sampai selisih
 * keempat triwulan tepat 0. Setiap mutasi sensitif tercatat
 * lewat OperationalAuditService.
 */
class RkasPlanService
{
    public function __construct(
        private readonly OperationalAuditService $audit,
        private readonly RkasPlanItemService $items,
        private readonly RkasPlanJuknisMapper $juknis,
    ) {}

    /**
     * Daftar rencana pada satu tahun target + sumber dana
     * (konteks tenant sekolah aktif lewat koneksi school).
     *
     * @return Collection<int, RkasPlan>
     */
    public function plansFor(int $fiscalYearId, ?int $fundSourceId): Collection
    {
        return RkasPlan::query()
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('fund_source_id', $fundSourceId)
            ->withCount('items')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Tahun target yang tersedia: baris fiscal_years pada
     * database sekolah (dibuat lewat Pengaturan Sekolah).
     *
     * @return Collection<int, FiscalYear>
     */
    public function targetYears(): Collection
    {
        return FiscalYear::query()->orderBy('year')->get();
    }

    /**
     * Tahun basis rekomendasi: tahun terakhir sebelum tahun
     * target pada sumber dana yang sama (boleh null).
     */
    public function baseYearFor(FiscalYear $target): ?FiscalYear
    {
        return FiscalYear::query()
            ->where('fund_source_id', $target->fund_source_id)
            ->where('year', '<', $target->year)
            ->orderByDesc('year')
            ->first();
    }

    /**
     * Buat rencana draf baru.
     *
     * @param  array{fiscal_year_id:int, pagu:float, price_increase_percent?:float|null, title?:string|null, notes?:string|null}  $data
     *
     * @throws ValidationException
     */
    public function create(array $data, int $actorId): RkasPlan
    {
        $target = FiscalYear::query()->findOrFail($data['fiscal_year_id']);
        $this->assertPaguDivisibleByFour((float) $data['pagu']);

        $plan = RkasPlan::query()->create([
            'fiscal_year_id' => $target->id,
            'fund_source_id' => $target->fund_source_id,
            'base_fiscal_year_id' => $this->baseYearFor($target)?->id,
            'pagu' => (float) $data['pagu'],
            'price_increase_percent' => (float) ($data['price_increase_percent'] ?? 0),
            'status' => RkasPlan::STATUS_DRAFT,
            'title' => $data['title'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ]);

        $this->audit->record($plan->fiscal_year_id, 'rkas_plan', $plan->id, 'create', 'Membuat rencana RKAS '.$this->label($plan).'.');

        return $plan;
    }

    /**
     * Perbarui kepala rencana (hanya status draft).
     *
     * @param  array{pagu:float, price_increase_percent?:float|null, title?:string|null, notes?:string|null}  $data
     *
     * @throws ValidationException
     */
    public function update(RkasPlan $plan, array $data, int $actorId): RkasPlan
    {
        $this->assertDraft($plan, 'diubah');
        $this->assertPaguDivisibleByFour((float) $data['pagu']);

        $plan->fill([
            'pagu' => (float) $data['pagu'],
            'price_increase_percent' => (float) ($data['price_increase_percent'] ?? 0),
            'title' => $data['title'] ?? null,
            'notes' => $data['notes'] ?? null,
            'updated_by' => $actorId,
        ])->save();

        $this->audit->record($plan->fiscal_year_id, 'rkas_plan', $plan->id, 'update', 'Memperbarui rencana RKAS '.$this->label($plan).'.');

        return $plan;
    }

    /**
     * Hapus rencana (hanya status draft; item ikut terhapus
     * lewat cascade).
     *
     * @throws ValidationException
     */
    public function delete(RkasPlan $plan, int $actorId): void
    {
        $this->assertDraft($plan, 'dihapus');

        $label = $this->label($plan);
        $fiscalYearId = $plan->fiscal_year_id;
        $planId = $plan->id;
        $plan->delete();

        $this->audit->record($fiscalYearId, 'rkas_plan', $planId, 'delete', 'Menghapus rencana RKAS '.$label.'.');
    }

    /**
     * Finalkan rencana: kelengkapan wajib lulus (item memiliki
     * rekening/satuan/harga, tidak ada triwulan kosong),
     * akumulasi keempat triwulan wajib tepat pagu/4, batas
     * juknis tidak boleh dilanggar (Honor maks 20%,
     * Pemeliharaan Sarpras maks 20%, Penyediaan Buku Modal
     * min 20% — keputusan Wilda), dan hanya satu rencana
     * final per tahun + sumber dana.
     *
     * @throws ValidationException
     */
    public function finalize(RkasPlan $plan, int $actorId): RkasPlan
    {
        $this->assertDraft($plan, 'difinalkan');
        $plan->load('items');

        $issues = $this->items->completenessIssues($plan);
        if ($issues !== []) {
            throw ValidationException::withMessages([
                'plan' => 'Rencana belum lengkap: '.implode(' ', $issues),
            ]);
        }

        if (! $plan->quartersBalanced()) {
            throw ValidationException::withMessages([
                'plan' => 'Akumulasi tiap triwulan belum sama dengan target Pagu/4; rencana belum dapat difinalkan.',
            ]);
        }

        $violations = $this->juknis->violations($plan);
        if ($violations !== []) {
            throw ValidationException::withMessages([
                'plan' => 'Rencana melanggar batas juknis: '.implode(' ', $violations),
            ]);
        }

        $otherFinal = RkasPlan::query()
            ->where('fiscal_year_id', $plan->fiscal_year_id)
            ->where('fund_source_id', $plan->fund_source_id)
            ->where('status', RkasPlan::STATUS_FINAL)
            ->where('id', '!=', $plan->id)
            ->exists();
        if ($otherFinal) {
            throw ValidationException::withMessages([
                'plan' => 'Sudah ada rencana final untuk tahun dan sumber dana ini; buka kembali rencana final tersebut terlebih dahulu.',
            ]);
        }

        $plan->fill([
            'status' => RkasPlan::STATUS_FINAL,
            'finalized_at' => now(),
            'updated_by' => $actorId,
        ])->save();

        $this->audit->record($plan->fiscal_year_id, 'rkas_plan', $plan->id, 'finalize', 'Memfinalkan rencana RKAS '.$this->label($plan).'.');

        return $plan;
    }

    /**
     * Buka kembali rencana final menjadi draft (tercatat audit).
     *
     * @throws ValidationException
     */
    public function reopen(RkasPlan $plan, int $actorId): RkasPlan
    {
        if (! $plan->isFinal()) {
            throw ValidationException::withMessages([
                'plan' => 'Hanya rencana berstatus final yang dapat dibuka kembali.',
            ]);
        }

        $plan->fill([
            'status' => RkasPlan::STATUS_DRAFT,
            'finalized_at' => null,
            'updated_by' => $actorId,
        ])->save();

        $this->audit->record($plan->fiscal_year_id, 'rkas_plan', $plan->id, 'reopen', 'Membuka kembali rencana RKAS '.$this->label($plan).' menjadi draf.');

        return $plan;
    }

    /** Pagu wajib positif dan habis dibagi 4 sampai sen. */
    public function paguDivisibleByFour(float $pagu): bool
    {
        return $pagu > 0 && (int) round($pagu * 100) % 400 === 0;
    }

    /** @throws ValidationException */
    private function assertPaguDivisibleByFour(float $pagu): void
    {
        if (! $this->paguDivisibleByFour($pagu)) {
            throw ValidationException::withMessages([
                'pagu' => 'Pagu wajib habis dibagi 4 (tidak ada sisa) agar akumulasi tiap triwulan tepat sama.',
            ]);
        }
    }

    /** @throws ValidationException */
    private function assertDraft(RkasPlan $plan, string $verb): void
    {
        if (! $plan->isDraft()) {
            throw ValidationException::withMessages([
                'plan' => 'Rencana berstatus final terkunci dan tidak dapat '.$verb.'; buka kembali terlebih dahulu.',
            ]);
        }
    }

    private function label(RkasPlan $plan): string
    {
        $plan->loadMissing('fiscalYear');
        $year = $plan->fiscalYear?->year;

        return trim(($plan->title ?: 'tanpa judul').($year !== null ? ' ('.$year.')' : ''));
    }
}
