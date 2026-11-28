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
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            ->withCount('items')
            ->withSum('items', 'requested_amount')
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
        $document->load('items');

        $candidates = collect($this->service->candidates(
            (int) $document->fiscal_year_id,
            $document->fund_source_id === null ? null : (int) $document->fund_source_id,
            $document->months(),
            (int) $document->id,
        ))->reject(fn (array $candidate): bool => $document->items->contains('source_rapbs_id', $candidate['source_rapbs_id']))
            ->values();

        return view('periodic-reports.rpd.show', [
            'document' => $document,
            'candidates' => $candidates,
            'recap' => $this->service->recap($document),
            'categories' => RpdDisbursementService::CATEGORIES,
            'monthNames' => RkasReportService::MONTH_NAMES,
            'recipients' => RpdRecipient::query()->orderBy('name')->get(),
        ]);
    }

    public function updateHeader(Request $request, int $id): RedirectResponse
    {
        $document = $this->findDocument($id);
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

    public function addItems(Request $request, int $id): RedirectResponse
    {
        $document = $this->findDocument($id);
        $validated = $request->validate([
            'pilih' => ['array'],
            'pilih.*' => ['string'],
            'jumlah' => ['array'],
            'jumlah.*' => ['nullable', 'numeric', 'min:0'],
        ]);

        $selections = [];
        foreach ((array) ($validated['pilih'] ?? []) as $rapbsId) {
            $selections[] = [
                'rapbs_id' => (string) $rapbsId,
                'amount' => (float) ($validated['jumlah'][$rapbsId] ?? 0),
            ];
        }
        if ($selections === []) {
            return redirect()
                ->route('spj.periodic-reports.rpd.show', $document->id)
                ->with('galat', 'Centang dulu item yang akan ditambahkan.');
        }

        $result = $this->service->addItems($document, $selections);
        if ($result['added'] > 0) {
            $this->audit->record($this->context->fiscalYearId(), 'rpd_document', $document->id, 'add_items', 'Menambahkan '.$result['added'].' item ke RPD Pengajuan '.$document->quarter_label.'.');
        }

        $redirect = redirect()->route('spj.periodic-reports.rpd.show', $document->id);
        if ($result['added'] > 0) {
            $redirect->with('sukses', $result['added'].' item ditambahkan ke dokumen.');
        }
        if ($result['errors'] !== []) {
            $redirect->with('galat', implode(' ', $result['errors']));
        }

        return $redirect;
    }

    public function updateItem(Request $request, int $id, int $itemId): RedirectResponse
    {
        $document = $this->findDocument($id);
        $item = $document->items()->findOrFail($itemId);
        $data = $request->validate([
            'requested_amount' => ['required', 'numeric', 'min:0'],
            'category_key' => ['required', 'string', 'in:'.implode(',', array_keys(RpdDisbursementService::CATEGORIES))],
            'payment_type' => ['required', 'string', 'in:tunai,non_tunai'],
            'recipient_account_number' => ['nullable', 'string', 'max:80'],
            'recipient_account_name' => ['nullable', 'string', 'max:255'],
        ]);

        $error = $this->service->updateItem($document, $item, $data);
        if ($error !== null) {
            return redirect()
                ->route('spj.periodic-reports.rpd.show', $document->id)
                ->with('galat', $error);
        }

        return redirect()
            ->route('spj.periodic-reports.rpd.show', $document->id)
            ->with('sukses', 'Item "'.$item->description.'" diperbarui.');
    }

    public function removeItem(int $id, int $itemId): RedirectResponse
    {
        $document = $this->findDocument($id);
        $item = $document->items()->findOrFail($itemId);
        $description = $item->description;
        $item->delete();
        $this->audit->record($this->context->fiscalYearId(), 'rpd_document', $document->id, 'remove_item', 'Menghapus item "'.$description.'" dari RPD Pengajuan '.$document->quarter_label.'.');

        return redirect()
            ->route('spj.periodic-reports.rpd.show', $document->id)
            ->with('sukses', 'Item "'.$description.'" dihapus dari dokumen.');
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
        $document->load('items');

        return view('periodic-reports.rpd.print', $this->documentPayload($document));
    }

    public function excel(int $id, RpdDisbursementExcelService $excel): Response
    {
        $document = $this->findDocument($id);
        $document->load('items');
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
        ];
    }
}
