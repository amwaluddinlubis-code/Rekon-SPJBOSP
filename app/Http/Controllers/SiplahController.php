<?php

namespace App\Http\Controllers;

use App\Models\SiplahDocument;
use App\Models\SiplahOrder;
use App\Models\SiplahPairingCode;
use App\Models\SiplahSession;
use App\Models\Transaction;
use App\Services\Siplah\SiplahApiException;
use App\Services\Siplah\SiplahDocumentService;
use App\Services\Siplah\SiplahLinkException;
use App\Services\Siplah\SiplahOrderNormalizer;
use App\Services\Siplah\SiplahOverlayService;
use App\Services\Siplah\SiplahPairingException;
use App\Services\Siplah\SiplahPairingService;
use App\Services\Siplah\SiplahPdfBundleService;
use App\Services\Siplah\SiplahPendingSessionService;
use App\Services\Siplah\SiplahSessionExpiredException;
use App\Services\Siplah\SiplahSyncService;
use App\Support\ActiveSpjContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class SiplahController
{
    public function index(Request $request, ActiveSpjContext $context): View
    {
        $schoolId = $context->schoolId();
        $q = trim((string) $request->query('q', ''));
        $status = trim((string) $request->query('status', ''));
        $linked = trim((string) $request->query('linked', ''));
        $periode = trim((string) $request->query('periode', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        // Preset periode mengisi rentang tanggal bila tanggal kustom
        // tidak diisi manual.
        if ($dateFrom === '' && $dateTo === '') {
            $today = Carbon::today();
            [$dateFrom, $dateTo] = match ($periode) {
                'bulan-ini' => [$today->copy()->startOfMonth()->toDateString(), $today->copy()->endOfMonth()->toDateString()],
                'triwulan-ini' => [$today->copy()->startOfQuarter()->toDateString(), $today->copy()->endOfQuarter()->toDateString()],
                'semester-ini' => $today->month <= 6
                    ? [$today->copy()->startOfYear()->toDateString(), $today->copy()->month(6)->endOfMonth()->toDateString()]
                    : [$today->copy()->month(7)->startOfMonth()->toDateString(), $today->copy()->endOfYear()->toDateString()],
                'tahun-ini' => [$today->copy()->startOfYear()->toDateString(), $today->copy()->endOfYear()->toDateString()],
                default => ['', ''],
            };
        }

        $ordersQuery = SiplahOrder::query()->where('school_id', $schoolId);
        if ($q !== '') {
            $ordersQuery->where(function ($query) use ($q): void {
                $query->where('order_no', 'like', '%'.$q.'%')
                    ->orWhere('merchant_name', 'like', '%'.$q.'%');
            });
        }
        if ($status !== '') {
            $ordersQuery->where('status_key', $status);
        }
        if ($dateFrom !== '') {
            $ordersQuery->whereDate('order_date', '>=', $dateFrom);
        }
        if ($dateTo !== '') {
            $ordersQuery->whereDate('order_date', '<=', $dateTo);
        }
        if ($linked === 'tertaut') {
            $ordersQuery->whereNotNull('linked_transaction_id');
        } elseif ($linked === 'belum') {
            $ordersQuery->whereNull('linked_transaction_id');
        } elseif ($linked === 'penyedia-kosong') {
            $ordersQuery->where(fn ($query) => $query->whereNull('merchant_name')->orWhere('merchant_name', ''));
        }

        $filteredCount = (clone $ordersQuery)->count();
        $filteredTotal = (float) (clone $ordersQuery)->sum('total_price');

        $orders = $ordersQuery
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $session = $this->userSession();
        $lastSyncedAt = SiplahOrder::query()->where('school_id', $schoolId)->max('last_synced_at');

        return view('siplah.index', [
            'orders' => $orders,
            'session' => $session,
            'connected' => $session?->isConnected() ?? false,
            'q' => $q,
            'status' => $status,
            'linked' => $linked,
            'periode' => $periode,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'filteredCount' => $filteredCount,
            'filteredTotal' => $filteredTotal,
            'statusOptions' => SiplahOrderNormalizer::statusOptions(),
            'totalOrders' => SiplahOrder::query()->where('school_id', $schoolId)->count(),
            'totalValue' => (float) SiplahOrder::query()->where('school_id', $schoolId)->sum('total_price'),
            'linkedOrders' => SiplahOrder::query()->where('school_id', $schoolId)->whereNotNull('linked_transaction_id')->count(),
            'missingMerchant' => SiplahOrder::query()->where('school_id', $schoolId)
                ->where(fn ($query) => $query->whereNull('merchant_name')->orWhere('merchant_name', ''))
                ->count(),
            'lastSyncedAt' => filled($lastSyncedAt) ? Carbon::parse($lastSyncedAt) : null,
            'cachedDocuments' => SiplahDocument::query()
                ->whereHas('order', fn ($query) => $query->where('school_id', $schoolId))
                ->where('status', 'CACHED')
                ->count(),
        ]);
    }

    public function connect(Request $request, SiplahPairingService $pairing): RedirectResponse
    {
        $result = $pairing->create($request->user());
        $server = rtrim(url('/'), '/');
        $command = 'ARKASBridge.exe --command siplah-login --server "'.$server.'" --code "'.$result['code'].'"';

        return redirect()->route('siplah.index')->with('siplah_pairing', [
            'server' => $server,
            'command' => $command,
            'expires_at' => $result['expires_at']->toIso8601String(),
            'expires_at_label' => $result['expires_at']->timezone(config('app.timezone'))->translatedFormat('d F Y H:i'),
        ]);
    }

    /**
     * Pairing terbalik: klaim sesi yang dititipkan helper dengan kode pendek
     * yang ditampilkan jendela helper sesudah login SiPLah selesai.
     */
    public function claim(Request $request, SiplahPendingSessionService $pendingSessions): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
        ]);

        try {
            $session = $pendingSessions->claim($request->user(), $data['code']);
        } catch (SiplahPairingException $exception) {
            return redirect()->route('siplah.index')->with('error', $exception->getMessage());
        }

        $account = $session->account_name ?: 'Akun SiPLah';

        return redirect()->route('siplah.index')->with(
            'success',
            $account.' berhasil terhubung. Tarik pesanan untuk mengisi salinan lokal.'
        );
    }

    public function disconnect(Request $request): RedirectResponse
    {
        SiplahPairingCode::query()->where('user_id', $request->user()->id)->whereNull('consumed_at')->delete();
        SiplahSession::query()->where('user_id', $request->user()->id)->delete();

        return redirect()->route('siplah.index')->with(
            'success',
            'Akun SiPLah diputuskan dari sesi ini. Salinan pesanan dan dokumen yang sudah tersimpan tetap tersedia.'
        );
    }

    public function pull(Request $request, ActiveSpjContext $context, SiplahSyncService $sync): RedirectResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'max:60'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $filters = array_filter($filters, static fn (mixed $value): bool => $value !== null && $value !== '');

        $session = $this->userSession();
        if ($session === null || ! $session->isConnected()) {
            return redirect()->route('siplah.index', $filters)
                ->with('error', 'Akun SiPLah belum terhubung. Hubungkan akun terlebih dahulu untuk menarik pesanan.');
        }

        try {
            $result = $sync->pull($context->schoolId(), $request->user()->id, $session, $filters);
        } catch (SiplahSessionExpiredException $exception) {
            return redirect()->route('siplah.index', $filters)->with('error', $exception->getMessage());
        } catch (SiplahApiException $exception) {
            return redirect()->route('siplah.index', $filters)->with('error', $exception->getMessage());
        }

        $message = "Penarikan pesanan SiPLah selesai: {$result['orders']} pesanan dibaca dari {$result['pages']} halaman.";
        if (($result['detail_filled'] ?? 0) > 0) {
            $message .= " Nama penyedia dilengkapi dari detail untuk {$result['detail_filled']} pesanan.";
        }
        if (($result['detail_failed'] ?? 0) > 0) {
            $message .= " {$result['detail_failed']} pesanan belum dapat dilengkapi penyedianya; buka Rinciannya untuk menyegarkan detail.";
        }
        if (($result['detail_remaining'] ?? 0) > 0) {
            $message .= " {$result['detail_remaining']} pesanan menunggu dilengkapi penyedianya; klik Tarik Pesanan lagi untuk melanjutkannya.";
        }

        return redirect()->route('siplah.index', $filters)->with('success', $message);
    }

    public function destroyData(Request $request, ActiveSpjContext $context, SiplahSyncService $sync): RedirectResponse
    {
        $result = $sync->deletePulledData($context->schoolId());

        $message = "Data tarikan SiPLah dihapus: {$result['deleted_orders']} pesanan dan {$result['deleted_documents']} dokumen ter-cache.";
        if ($result['skipped_linked'] > 0) {
            $message .= " {$result['skipped_linked']} pesanan yang sudah tertaut ke transaksi SPJ dipertahankan.";
        }

        return redirect()->route('siplah.index')->with('success', $message);
    }

    public function destroyOrder(Request $request, int $orderId, ActiveSpjContext $context, SiplahSyncService $sync): RedirectResponse
    {
        $order = $this->findOrder($context, $orderId);

        if (! $sync->deletePulledOrder($order)) {
            return redirect()->route('siplah.index')->with(
                'error',
                "Pesanan {$order->order_no} sudah tertaut ke transaksi SPJ sehingga tidak dapat dihapus."
            );
        }

        return redirect()->route('siplah.index')->with(
            'success',
            "Pesanan {$order->order_no} dan dokumen ter-cache-nya dihapus dari salinan lokal."
        );
    }

    public function show(
        Request $request,
        int $orderId,
        ActiveSpjContext $context,
        SiplahSyncService $sync,
        SiplahDocumentService $documents
    ): View {
        $order = $this->findOrder($context, $orderId);
        $session = $this->userSession();
        $warning = null;

        if ($session !== null && $session->isConnected() && $this->detailIsStale($order)) {
            try {
                $order = $sync->refreshDetail($order, $session);
            } catch (SiplahSessionExpiredException $exception) {
                $warning = $exception->getMessage();
            } catch (SiplahApiException $exception) {
                $warning = 'Detail pesanan belum dapat disegarkan: '.$exception->getMessage();
            }
            $session = $this->userSession();
        }

        $transactions = Transaction::query()
            ->forSpjContext($context)
            ->where(function ($query): void {
                $query->whereNull('spj_category')->orWhere('spj_category', 'BARANG');
            })
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'no_bukti' => (string) ($transaction->sourceValue('no_bukti') ?? '-'),
                'description' => (string) ($transaction->payment_description ?: $transaction->sourceValue('description') ?: 'Transaksi'),
                'amount' => (float) ($transaction->sourceValue('gross_amount') ?? 0),
            ])
            ->values();

        return view('siplah.show', [
            'order' => $order,
            'documents' => $documents->catalog($order),
            'transactions' => $transactions,
            'connected' => $session?->isConnected() ?? false,
            'warning' => $warning,
        ]);
    }

    public function refresh(
        int $orderId,
        ActiveSpjContext $context,
        SiplahSyncService $sync
    ): RedirectResponse {
        $order = $this->findOrder($context, $orderId);
        $session = $this->userSession();
        if ($session === null || ! $session->isConnected()) {
            return redirect()->route('siplah.show', ['orderId' => $order->id])
                ->with('error', 'Akun SiPLah belum terhubung. Hubungkan ulang akun untuk menyegarkan detail pesanan.');
        }

        try {
            $sync->refreshDetail($order, $session);
        } catch (SiplahSessionExpiredException|SiplahApiException $exception) {
            return redirect()->route('siplah.show', ['orderId' => $order->id])->with('error', $exception->getMessage());
        }

        return redirect()->route('siplah.show', ['orderId' => $order->id])
            ->with('success', 'Detail pesanan SiPLah berhasil disegarkan.');
    }

    public function link(
        Request $request,
        int $orderId,
        ActiveSpjContext $context,
        SiplahSyncService $sync,
        SiplahOverlayService $overlay
    ): RedirectResponse {
        $data = $request->validate([
            'transaction_id' => ['required', 'integer', 'min:1'],
        ]);

        $order = $this->findOrder($context, $orderId);
        $transaction = Transaction::query()->find($data['transaction_id']);
        if ($transaction === null || ! $context->matchesTransaction($transaction)) {
            return back()->withInput()->with('error', 'Transaksi tidak ditemukan pada tahun anggaran dan sumber dana yang sedang aktif.');
        }

        if (! is_array($order->detail) || $order->detail === []) {
            $session = $this->userSession();
            if ($session !== null && $session->isConnected()) {
                try {
                    $order = $sync->refreshDetail($order, $session);
                } catch (SiplahSessionExpiredException|SiplahApiException $exception) {
                    return redirect()->route('siplah.show', ['orderId' => $order->id])->with('error', $exception->getMessage());
                }
            }
        }

        try {
            $result = $overlay->link($order, $transaction, (int) $request->user()->id);
        } catch (SiplahLinkException $exception) {
            return redirect()->route('siplah.show', ['orderId' => $order->id])->with('error', $exception->getMessage());
        }

        return redirect()->route('siplah.show', ['orderId' => $order->id])->with(
            'success',
            "Pesanan {$order->order_no} ditautkan ke transaksi. {$result['items_mapped']} dari {$result['items_total']} rincian barang dipetakan sebagai overlay SIPLah tanpa membuat baris BKU/ARKAS baru."
        );
    }

    public function document(
        Request $request,
        int $orderId,
        string $slug,
        ActiveSpjContext $context,
        SiplahDocumentService $documents
    ) {
        $order = $this->findOrder($context, $orderId);

        try {
            $document = $documents->ensureCached($order, $slug, $this->userSession());
        } catch (SiplahSessionExpiredException|SiplahApiException $exception) {
            return redirect()->route('siplah.show', ['orderId' => $order->id])->with('error', $exception->getMessage());
        }

        $contents = Storage::disk('local')->get((string) $document->file_path);
        if (! is_string($contents) || $contents === '') {
            return redirect()->route('siplah.show', ['orderId' => $order->id])
                ->with('error', 'Berkas dokumen SIPLah tidak ditemukan pada penyimpanan lokal.');
        }

        $filename = $documents->downloadFilename($order, $document);
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($contents, 200, [
            'Content-Type' => (string) $document->mime_type,
            'Content-Length' => (string) strlen($contents),
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function bundle(
        int $orderId,
        ActiveSpjContext $context,
        SiplahPdfBundleService $bundles
    ) {
        $order = $this->findOrder($context, $orderId);

        try {
            $result = $bundles->build($order, $this->userSession());
        } catch (SiplahApiException $exception) {
            return redirect()->route('siplah.show', ['orderId' => $order->id])
                ->with('error', $exception->getMessage());
        }

        if ($result['contents'] === null) {
            $details = implode('; ', array_map(
                static fn (array $item): string => $item['label'].': '.$item['reason'],
                $result['skipped']
            ));

            return redirect()->route('siplah.show', ['orderId' => $order->id])
                ->with('error', 'Paket PDF SiPLah belum dapat dibuat karena belum ada dokumen yang tersedia. '.$details);
        }

        if ($result['skipped'] !== []) {
            $skipped = implode(', ', array_map(
                static fn (array $item): string => $item['label'].' ('.$item['reason'].')',
                $result['skipped']
            ));
            session()->flash(
                'warning',
                'Paket PDF berisi '.$result['pages'].' halaman dari '.count($result['included']).' dari '.count(SiplahPdfBundleService::PACKAGE_DOCUMENTS).' dokumen. Dilewati: '.$skipped.'.'
            );
        }

        $contents = $result['contents'];

        return response($contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) strlen($contents),
            'Content-Disposition' => 'attachment; filename="'.$result['filename'].'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function findOrder(ActiveSpjContext $context, int $orderId): SiplahOrder
    {
        return SiplahOrder::query()
            ->where('school_id', $context->schoolId())
            ->findOrFail($orderId);
    }

    private function userSession(): ?SiplahSession
    {
        return SiplahSession::query()->where('user_id', auth()->id())->first();
    }

    private function detailIsStale(SiplahOrder $order): bool
    {
        if (! is_array($order->detail) || $order->detail === [] || $order->detail_synced_at === null) {
            return true;
        }

        $minutes = max(1, (int) config('spj.siplah.detail_refresh_minutes', 10));

        return $order->detail_synced_at->lt(now()->subMinutes($minutes));
    }
}
