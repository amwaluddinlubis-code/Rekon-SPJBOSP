<?php

namespace App\Http\Controllers;

use App\Models\RkasPlan;
use App\Services\OperationalAuditService;
use App\Services\RkasPlanExcelService;
use App\Support\ActiveSpjContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class RkasPlanController extends Controller
{
    public function __construct(
        private readonly ActiveSpjContext $context,
        private readonly OperationalAuditService $audit,
    ) {}

    public function __invoke(): View
    {
        return view('rkas-plan.index');
    }

    /**
     * Unduh Excel rencana RKAS (Kertas Kerja + Input ARKAS).
     * Rencana hanya dapat diakses pada database sekolah aktif;
     * ekspor tercatat audit.
     */
    public function excel(int $id, RkasPlanExcelService $excel): Response
    {
        $plan = RkasPlan::query()
            ->with(['items' => fn ($query) => $query->orderBy('sort_order')->orderBy('id'), 'fiscalYear', 'fundSource'])
            ->findOrFail($id);
        $school = $this->context->school();
        $profile = DB::connection('school')->table('school_profiles')
            ->where('fiscal_year_id', $plan->fiscal_year_id)
            ->first();

        $path = $excel->export($plan, $school, $profile);
        $this->audit->record(
            $plan->fiscal_year_id,
            'rkas_plan',
            $plan->id,
            'export',
            'Mengekspor rencana RKAS '.($plan->title ?: 'tanpa judul').' ('.($plan->isFinal() ? 'final' : 'draf').') ke Excel.'
        );

        $fileName = 'RENCANA-RKAS-'.($plan->fiscalYear?->year ?? '').'-'.($plan->fundSource?->name ?? 'DANA').'.xlsx';
        $fileName = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $fileName) ?? 'RENCANA-RKAS.xlsx';

        return response()->download(
            $path,
            $fileName,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        )->deleteFileAfterSend(true);
    }
}
