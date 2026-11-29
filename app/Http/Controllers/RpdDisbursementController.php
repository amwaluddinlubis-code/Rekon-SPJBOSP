<?php

namespace App\Http\Controllers;

use App\Models\FiscalYear;
use App\Models\RpdDocument;
use App\Models\RpdRecipient;
use App\Services\OperationalAuditService;
use App\Services\RkasReportService;
use App\Services\RpdDisbursementExcelService;
use App\Services\RpdDisbursementService;
use App\Support\ActiveSpjContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * RPD Pengajuan Pencairan (format dinas "Rincian Penggunaan
 * Dana"): dokumen tersimpan yang disusun dengan memilih item
 * RPD per triwulan yang masih bersisa (belum terealisasi di BKU
 * dan belum diajukan dokumen lain), dengan jumlah penarikan
 * custom — pola Rencana Belanja. Berbeda dari laporan RPD BOS
 * berkala yang tercetak langsung dari cermin.
 *
 * Konteks dokumen selalu tahun anggaran + sumber dana aktif.
 */
class RpdDisbursementController extends Controller
{
    public function __construct(
        private readonly ActiveSpjContext $context,
        private readonly RpdDisbursementService $service,
        private readonly OperationalAuditService $audit,
    ) {}

    public function index(): View
    {
        $documents = RpdDocument::query()
            ->where('fiscal_year_id', $this->context->fiscalYearId())
            ->where('fund_source_id', $this->context->fundSourceId())
            ->withCount('plans')
            ->withSum('plans', 'amount')
            ->orderByDesc('id')
            ->get();

        $school = $this->context->school();

        return view('periodic-reports.rpd.index', [
            'documents' => $documents,
            'monthNames' => RkasReportService::MONTH_NAMES,
            'defaultPlace' => $school->desa ?: $school->district,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'quarter_label' => ['required', 'string', 'max:40'],
            'start_month' => ['required', 'integer', 'in:1,4,7,10'],
            'sign_place' => ['nullable', 'string', 'max:120'],
            'sign_date' => ['nullable', 'date'],
        ]);

        $document = $this->service->createDocument($data);
        $this->audit->record($this->context->fiscalYearId(), 'rpd_document', $document->id, 'create', 'Membuat dokumen RPD Pengajuan '.$document->quarter_label.'.');

        return redirect()
            ->route('spj.periodic-reports.rpd.show', $document->id)
            ->with('sukses', 'Dokumen RPD Pengajuan dibuat. Pilih item yang masih bersisa untuk diajukan.');
    }

    public function show(int $id): View
    {
        $document = $this->findDocument($id);
        $document->load(['plans.items']);

        $candidates = $this->service->candidates(
            (int) $document->fiscal_year_id,
            $document->fund_source_id === null ? null : (int) $document->fund_source_id,
            $document->months(),
        );
        $recap = $this->service->recap($document);
        $rkasTotal = array_sum($document->monthNeeds());

        return view('periodic-reports.rpd.show', [
            'document' => $document,
            'candidates' => $candidates,
            'validation' => $this->service->validatePlanItems($document),
            'recap' => $recap,
            'categories' => RpdDisbursementService::CATEGORIES,
            'monthNames' => RkasReportService::MONTH_NAMES,
            'recipients' => RpdRecipient::query()->orderBy('name')->get(),
            'rkasTotal' => $rkasTotal,
            'unplanned' => $rkasTotal - $recap['grand'],
        ]);
    }

    public function updateHeader(Request $request, int $id): RedirectResponse
    {
        $document = $this->findDocument($id);
        // Isian kebutuhan tampil berpola ribuan ("1.000.000") di
        // panel Kepala Dokumen; terima juga angka murni dan simpan
        // selalu angka murni (semantik parseAccounting halaman SPJ).
        foreach (['need_month_1', 'need_month_2', 'need_month_3'] as $field) {
            if ($request->has($field)) {
                $request->merge([$field => preg_replace('/[^0-9]/', '', (string) $request->input($field))]);
            }
        }
        $data = $request->validate([
            'quarter_label' => ['required', 'string', 'max:40'],
            'need_month_1' => ['required', 'numeric', 'min:0'],
            'need_month_2' => ['required', 'numeric', 'min:0'],
            'need_month_3' => ['required', 'numeric', 'min:0'],
            'sign_place' => ['nullable', 'string', 'max:120'],
            'sign_date' => ['nullable', 'date'],
        ]);
        $document->update($data);

        return redirect()
            ->route('spj.periodic-reports.rpd.show', $document->id)
            ->with('sukses', 'Kepala dokumen RPD diperbarui.');
    }

    public function refreshNeeds(int $id): RedirectResponse
    {
        $document = $this->findDocument($id);
        $this->service->refreshNeeds($document);

        return redirect()
            ->route('spj.periodic-reports.rpd.show', $document->id)
            ->with('sukses', 'Kebutuhan RKAS per bulan disegarkan dari data ARKAS terbaru.');
    }

    /**
     * Langkah 2 alur Rencana Belanja: pilihan dari pemilih
     * disusun ulang di server (total dihitung dari volume ×
     * harga satuan RKAS) lalu ditampilkan pada form item
     * terpilih untuk dilengkapi rincian belanja manual,
     * penerima, dan cara bayar.
     */
    public function planForm(Request $request, int $id): View|RedirectResponse
    {
        $document = $this->findDocument($id);
        $staged = $this->service->stageSelection($document, $this->selectionsFromRequest($request));
        if ($staged['errors'] !== [] || $staged['items'] === []) {
            return redirect()
                ->route('spj.periodic-reports.rpd.show', $document->id)
                ->with('galat', $staged['errors'] !== [] ? implode(' ', $staged['errors']) : 'Pilih dulu item belanja dan isi jumlah rencananya.');
        }

        return view('periodic-reports.rpd.plan-form', [
            'document' => $document,
            'plan' => null,
            'stagedItems' => $staged['items'],
            'moreCandidates' => $this->moreCandidates($document, $staged['items']),
            'categoryKey' => $this->service->deriveCategory($staged['items']),
            'defaultPayment' => $this->service->defaultPaymentFor($staged['items']),
            'categories' => RpdDisbursementService::CATEGORIES,
            'recipients' => RpdRecipient::query()->orderBy('name')->get(),
        ]);
    }

    public function storePlan(Request $request, int $id): RedirectResponse
    {
        $document = $this->findDocument($id);
        $fields = $this->planFields($request);
        $staged = $this->service->stageSelection($document, $this->selectionsFromRequest($request));
        if ($staged['errors'] !== [] || $staged['items'] === []) {
            return redirect()
                ->route('spj.periodic-reports.rpd.show', $document->id)
                ->with('galat', $staged['errors'] !== [] ? implode(' ', $staged['errors']) : 'Item terpilih tidak valid lagi.');
        }

        $plan = $this->service->createPlan($document, $staged['items'], $fields);
        $this->audit->record($this->context->fiscalYearId(), 'rpd_document', $document->id, 'add_plan', 'Menambahkan rencana belanja "'.$plan->description.'" (Rp '.number_format((float) $plan->amount, 0, ',', '.').') ke RPD Pengajuan '.$document->quarter_label.'.');

        return redirect()
            ->route('spj.periodic-reports.rpd.show', $document->id)
            ->with('sukses', 'Rencana belanja "'.$plan->description.'" tersimpan. Klik Tambah untuk menyusun rencana berikutnya.');
    }

    public function editPlan(int $id, int $planId): View
    {
        $document = $this->findDocument($id);
        $plan = $document->plans()->with('items')->findOrFail($planId);
        $selections = $plan->items->map(fn ($item): array => [
            'rapbs_id' => (string) $item->source_rapbs_id,
            'volume' => (float) $item->volume,
            'amount' => (float) $item->requested_amount,
        ])->all();
        $staged = $this->service->stageSelection($document, $selections, (int) $plan->id);

        return view('periodic-reports.rpd.plan-form', [
            'document' => $document,
            'plan' => $plan,
            'stagedItems' => $staged['items'],
            'moreCandidates' => $this->moreCandidates($document, $staged['items'], (int) $plan->id),
            'categoryKey' => $plan->category_key,
            'defaultPayment' => $plan->payment_type,
            'categories' => RpdDisbursementService::CATEGORIES,
            'recipients' => RpdRecipient::query()->orderBy('name')->get(),
        ]);
    }

    /**
     * Kandidat item yang belum masuk daftar terpilih, untuk
     * bagian "Tambah Item Lagi" pada form rencana.
     *
     * @param  list<array<string, mixed>>  $stagedItems
     * @return list<array<string, mixed>>
     */
    private function moreCandidates(RpdDocument $document, array $stagedItems, ?int $excludePlanId = null): array
    {
        $stagedIds = collect($stagedItems)->pluck('source_rapbs_id')->all();

        return collect($this->service->candidates(
            (int) $document->fiscal_year_id,
            $document->fund_source_id === null ? null : (int) $document->fund_source_id,
            $document->months(),
            $excludePlanId,
        ))->reject(fn (array $candidate): bool => in_array($candidate['source_rapbs_id'], $stagedIds, true))->values()->all();
    }

    public function updatePlan(Request $request, int $id, int $planId): RedirectResponse
    {
        $document = $this->findDocument($id);
        $plan = $document->plans()->findOrFail($planId);
        $fields = $this->planFields($request);
        $staged = $this->service->stageSelection($document, $this->selectionsFromRequest($request), (int) $plan->id);
        if ($staged['errors'] !== [] || $staged['items'] === []) {
            return redirect()
                ->route('spj.periodic-reports.rpd.show', $document->id)
                ->with('galat', $staged['errors'] !== [] ? implode(' ', $staged['errors']) : 'Item terpilih tidak valid lagi.');
        }

        $this->service->updatePlan($document, $plan, $staged['items'], $fields);
        $this->audit->record($this->context->fiscalYearId(), 'rpd_document', $document->id, 'update_plan', 'Memperbarui rencana belanja "'.$plan->description.'" pada RPD Pengajuan '.$document->quarter_label.'.');

        return redirect()
            ->route('spj.periodic-reports.rpd.show', $document->id)
            ->with('sukses', 'Rencana belanja "'.$plan->description.'" diperbarui.');
    }

    public function destroyPlan(int $id, int $planId): RedirectResponse
    {
        $document = $this->findDocument($id);
        $plan = $document->plans()->findOrFail($planId);
        $description = $plan->description;
        $plan->delete();
        $this->audit->record($this->context->fiscalYearId(), 'rpd_document', $document->id, 'remove_plan', 'Menghapus rencana belanja "'.$description.'" dari RPD Pengajuan '.$document->quarter_label.'.');

        return redirect()
            ->route('spj.periodic-reports.rpd.show', $document->id)
            ->with('sukses', 'Rencana belanja "'.$description.'" dihapus. Alokasi itemnya bebas dipakai rencana lain.');
    }

    /**
     * Simpan urutan baris rencana satu grup kategori hasil
     * seret & letakkan pada halaman dokumen (permintaan JSON).
     */
    public function reorderPlans(Request $request, int $id): JsonResponse
    {
        $document = $this->findDocument($id);
        $validated = $request->validate([
            'kategori' => ['required', 'string'],
            'urutan' => ['required', 'array', 'min:1'],
            'urutan.*' => ['integer'],
        ]);

        try {
            $this->service->reorderPlans($document, $validated['kategori'], $validated['urutan']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'pesan' => $e->getMessage()], 422);
        }

        $this->audit->record($this->context->fiscalYearId(), 'rpd_document', $document->id, 'reorder_plans', 'Mengubah urutan baris rencana belanja grup '.$validated['kategori'].' pada RPD Pengajuan '.$document->quarter_label.'.');

        return response()->json(['ok' => true]);
    }

    /**
     * Pilihan pemilih dari request: daftar rapbs tercentang
     * beserta volume rencana dan jumlah langsung (untuk item
     * tanpa harga satuan RKAS).
     *
     * @return list<array{rapbs_id:string,volume:float,amount:float}>
     */
    private function selectionsFromRequest(Request $request): array
    {
        $validated = $request->validate([
            'pilih' => ['array'],
            'pilih.*' => ['string'],
            'volume' => ['array'],
            'volume.*' => ['nullable', 'numeric', 'min:0'],
            'jumlah' => ['array'],
            'jumlah.*' => ['nullable', 'numeric', 'min:0'],
        ]);

        $selections = [];
        foreach ((array) ($validated['pilih'] ?? []) as $rapbsId) {
            $selections[] = [
                'rapbs_id' => (string) $rapbsId,
                'volume' => (float) ($validated['volume'][$rapbsId] ?? 0),
                'amount' => (float) ($validated['jumlah'][$rapbsId] ?? 0),
            ];
        }

        return $selections;
    }

    /** @return array{description:string,payment_type:string,recipient_account_number:?string,recipient_account_name:?string} */
    private function planFields(Request $request): array
    {
        return $request->validate([
            'description' => ['required', 'string', 'max:255'],
            'payment_type' => ['required', 'string', 'in:tunai,non_tunai'],
            'recipient_account_number' => ['nullable', 'string', 'max:80'],
            'recipient_account_name' => ['nullable', 'string', 'max:255'],
        ]);
    }

    public function destroy(int $id): RedirectResponse
    {
        $document = $this->findDocument($id);
        $label = $document->quarter_label;
        $document->delete();
        $this->audit->record($this->context->fiscalYearId(), 'rpd_document', $id, 'delete', 'Menghapus dokumen RPD Pengajuan '.$label.'.');

        return redirect()
            ->route('spj.periodic-reports.rpd.index')
            ->with('sukses', 'Dokumen RPD Pengajuan '.$label.' dihapus. Klaim itemnya bebas dipakai dokumen lain.');
    }

    public function print(int $id): View
    {
        $document = $this->findDocument($id);
        $document->load(['plans.items']);

        return view('periodic-reports.rpd.print', $this->documentPayload($document));
    }

    public function excel(int $id, RpdDisbursementExcelService $excel): Response
    {
        $document = $this->findDocument($id);
        $document->load(['plans.items']);
        $payload = $this->documentPayload($document);
        $path = $excel->export($payload);

        $fileName = 'RPD_'.$document->quarter_label.'_'.$payload['year']->year.'.xlsx';
        $fileName = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $fileName) ?? 'RPD.xlsx';

        return response()->download(
            $path,
            $fileName,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend(true);
    }

    /**
     * Cetak HTML Tabel Rencana Belanja persis seperti halaman
     * kerja (kelompok kategori + subtotal, baris rencana, rincian
     * item) — keluaran terpisah dari Cetak Format Dinas.
     */
    public function printPlans(int $id): View
    {
        $document = $this->findDocument($id);
        $document->load(['plans.items']);

        return view('periodic-reports.rpd.print-plans', $this->documentPayload($document));
    }

    /** Excel Tabel Rencana Belanja seperti halaman kerja (terpisah dari Softcopy Dinas). */
    public function excelPlans(int $id, RpdDisbursementExcelService $excel): Response
    {
        $document = $this->findDocument($id);
        $document->load(['plans.items']);
        $payload = $this->documentPayload($document);
        $path = $excel->exportPlans($payload);

        $fileName = 'Rencana_Belanja_RPD_'.$document->quarter_label.'_'.$payload['year']->year.'.xlsx';
        $fileName = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $fileName) ?? 'Rencana_Belanja_RPD.xlsx';

        return response()->download(
            $path,
            $fileName,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend(true);
    }

    /** Dokumen hanya dapat diakses dalam konteks tahun + sumber dana aktif. */
    private function findDocument(int $id): RpdDocument
    {
        return RpdDocument::query()
            ->where('fiscal_year_id', $this->context->fiscalYearId())
            ->where('fund_source_id', $this->context->fundSourceId())
            ->findOrFail($id);
    }

    /** @return array<string,mixed> */
    private function documentPayload(RpdDocument $document): array
    {
        $school = $this->context->school();
        $profile = DB::connection('school')->table('school_profiles')
            ->where('fiscal_year_id', $document->fiscal_year_id)
            ->first();

        return [
            'document' => $document,
            'school' => $school,
            'profile' => $profile,
            'year' => FiscalYear::query()->find($document->fiscal_year_id),
            'recap' => $this->service->recap($document),
            'categories' => RpdDisbursementService::CATEGORIES,
            'monthNames' => RkasReportService::MONTH_NAMES,
            'letterhead' => $this->letterheadDataUri($school->letterhead_path),
        ];
    }

    /** Kop surat sekolah (pengaturan) sebagai data URI untuk cetak; pola SpjPdfService. */
    private function letterheadDataUri(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }
        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            return null;
        }
        $absolutePath = $disk->path($path);
        $mime = mime_content_type($absolutePath) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($absolutePath));
    }
}
