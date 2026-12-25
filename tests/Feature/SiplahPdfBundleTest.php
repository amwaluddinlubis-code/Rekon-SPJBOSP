<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\School;
use App\Models\SiplahDocument;
use App\Models\SiplahOrder;
use App\Models\SiplahSession;
use App\Models\User;
use App\Services\Siplah\SiplahPdfBundleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;
use Tests\TestCase;

class SiplahPdfBundleTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private User $operator;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config()->set('spj.siplah.api_base', 'https://siplah.tokoladang.co.id/api');
        config()->set('spj.siplah.document_base', 'https://api-siplah.tokoladang.co.id');

        config()->set('database.connections.school.database', ':memory:');
        config()->set('database.connections.school.journal_mode', null);
        DB::purge('school');
        Artisan::call('migrate', [
            '--database' => 'school',
            '--path' => 'database/migrations/school',
            '--force' => true,
        ]);

        FundSource::query()->create(['id' => 1, 'code' => 'BOSP', 'name' => 'BOSP']);
        FiscalYear::query()->create(['id' => 1, 'year' => 2026, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);

        $this->school = School::query()->create(['npsn' => '10000011', 'name' => 'SD Uji Paket SiPLah']);
        $this->operator = User::factory()->create([
            'school_id' => $this->school->id,
            'role' => User::ROLE_OPERATOR,
        ]);
        $this->viewer = User::factory()->create([
            'school_id' => $this->school->id,
            'role' => User::ROLE_VIEWER,
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('school');
        parent::tearDown();
    }

    public function test_bundle_merges_cached_pdfs_in_requested_order_and_returns_single_pdf(): void
    {
        $order = $this->createOrder($this->school->id, 901, 'SIPL-2026-901');
        $this->cacheDocument($order, 'po', 'Surat Pesanan 901');
        $this->cacheDocument($order, 'kuitansi', 'Kuitansi 901');
        $this->cacheDocument($order, 'shp', 'SHP 901');
        $this->cacheDocument($order, 'bast-image', 'Gambar BAST 901');
        $this->cacheDocument($order, 'invoice', 'Invoice 901');
        $this->cacheDocument($order, 'bast', 'BAST 901');

        Http::preventStrayRequests();

        $result = app(SiplahPdfBundleService::class)->build($order, null);
        $this->assertSame(['kuitansi', 'invoice', 'bast', 'bast-image', 'shp', 'po'], array_column($result['included'], 'slug'));
        $this->assertSame([1, 1, 1, 1, 1, 1], array_column($result['included'], 'pages'));
        $this->assertSame([], $result['skipped']);
        $this->assertSame(6, $result['pages']);
        $this->assertStringStartsWith('%PDF-', (string) $result['contents']);

        $response = $this->actingAs($this->viewer)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.documents.bundle', ['orderId' => $order->id]));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $response->assertHeader('Content-Disposition', 'attachment; filename="SIPLah-SIPL-2026-901-paket-dokumen.pdf"');

        $contents = $response->getContent();
        $this->assertIsString($contents);
        $this->assertStringStartsWith('%PDF-', $contents);
        $this->assertSame(6, $this->countPdfPages($contents));
        $this->assertFalse(session()->has('warning'));
    }

    public function test_bundle_fetches_only_missing_document_from_upstream_when_session_connected(): void
    {
        $order = $this->createOrder($this->school->id, 902, 'SIPL-2026-902');
        foreach (['kuitansi', 'invoice', 'bast', 'bast-image', 'shp'] as $slug) {
            $this->cacheDocument($order, $slug, 'Dokumen '.$slug.' 902');
        }
        $this->connectSession($this->operator);

        Http::preventStrayRequests();
        $requests = [];
        Http::fake(function (HttpRequest $request) use (&$requests) {
            $requests[] = $request->url();

            return Http::response($this->pdf('Surat Pesanan 902'), 200, [
                'Content-Type' => 'application/pdf',
            ]);
        });

        $response = $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.documents.bundle', ['orderId' => $order->id]));

        $response->assertOk();
        $this->assertCount(1, $requests);
        $this->assertSame('https://api-siplah.tokoladang.co.id/document/SIPL-2026-902/po?user=buyer', $requests[0]);

        $document = SiplahDocument::query()
            ->where('order_id', $order->id)
            ->where('slug', 'po')
            ->sole();
        $this->assertSame('CACHED', $document->status);
        $this->assertSame('application/pdf', $document->mime_type);
        Storage::disk('local')->assertExists((string) $document->file_path);
        $this->assertSame(6, $this->countPdfPages((string) $response->getContent()));
        $this->assertFalse(session()->has('warning'));
    }

    public function test_bundle_merges_cached_subset_offline_and_warns_about_missing_documents(): void
    {
        $order = $this->createOrder($this->school->id, 903, 'SIPL-2026-903');
        $this->cacheDocument($order, 'invoice', 'Invoice 903');
        $this->cacheDocument($order, 'po', 'Surat Pesanan 903');

        Http::preventStrayRequests();

        $response = $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.documents.bundle', ['orderId' => $order->id]));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(2, $this->countPdfPages((string) $response->getContent()));
        $response->assertSessionHas('warning');
        $warning = (string) session('warning');
        $this->assertStringContainsString('2 halaman', $warning);
        $this->assertStringContainsString('Kuitansi', $warning);
        $this->assertStringContainsString('Gambar BAST', $warning);
        $this->assertStringNotContainsString('Invoice (', $warning);
        $this->assertStringNotContainsString('Surat Pesanan (', $warning);
        $this->assertSame(0, SiplahDocument::query()->where('order_id', $order->id)->where('slug', 'kuitansi')->count());
    }

    public function test_bundle_without_cached_documents_or_connected_session_redirects_with_error(): void
    {
        $order = $this->createOrder($this->school->id, 904, 'SIPL-2026-904');
        Http::preventStrayRequests();

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.documents.bundle', ['orderId' => $order->id]))
            ->assertRedirect(route('siplah.show', ['orderId' => $order->id]))
            ->assertSessionHas('error');

        $this->assertStringContainsString('belum dapat dibuat', (string) session('error'));
        $this->assertSame(0, SiplahDocument::query()->count());
    }

    public function test_bundle_skips_non_pdf_and_corrupt_files_but_keeps_other_pages(): void
    {
        $order = $this->createOrder($this->school->id, 905, 'SIPL-2026-905');
        $this->cacheDocument($order, 'kuitansi', 'Kuitansi 905');
        $this->cacheDocument($order, 'invoice', 'Invoice 905');
        $this->cacheDocument($order, 'bast', 'Gambar palsu', 'image/png', "\x89PNG\r\n\x1A\nbukan-pdf");
        $this->cacheDocument($order, 'bast-image', 'Gambar BAST 905');
        $this->cacheDocument($order, 'shp', 'SHP 905');
        $this->cacheDocument($order, 'po', 'Rusak', 'application/pdf', '%PDF-1.4 rusak-total');

        $result = app(SiplahPdfBundleService::class)->build($order, null);
        $this->assertSame(['kuitansi', 'invoice', 'bast-image', 'shp'], array_column($result['included'], 'slug'));
        $this->assertSame(['bast', 'po'], array_column($result['skipped'], 'slug'));
        $this->assertSame('dokumen bukan PDF', $result['skipped'][0]['reason']);
        $this->assertSame('PDF tidak dapat dibaca', $result['skipped'][1]['reason']);

        $response = $this->actingAs($this->viewer)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.documents.bundle', ['orderId' => $order->id]));

        $response->assertOk();
        $this->assertSame(4, $this->countPdfPages((string) $response->getContent()));
        $response->assertSessionHas('warning');
        $warning = (string) session('warning');
        $this->assertStringContainsString('BAST (dokumen bukan PDF)', $warning);
        $this->assertStringContainsString('Surat Pesanan (PDF tidak dapat dibaca)', $warning);
    }

    public function test_bundle_respects_school_isolation_and_route_middleware(): void
    {
        $otherSchool = School::query()->create(['npsn' => '10000012', 'name' => 'SD Lain Paket']);
        $otherOrder = $this->createOrder($otherSchool->id, 906, 'SIPL-2026-906');
        $this->cacheDocument($otherOrder, 'invoice', 'Invoice sekolah lain');
        Http::preventStrayRequests();

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.documents.bundle', ['orderId' => $otherOrder->id]))
            ->assertNotFound();

        $middleware = Route::getRoutes()->getByName('siplah.documents.bundle')->gatherMiddleware();
        foreach (['web', 'auth', 'active-school', 'active-year', 'spj-active-context', 'throttle:30,1'] as $expected) {
            $this->assertContains($expected, $middleware);
        }
    }

    public function test_show_page_renders_bundle_download_button(): void
    {
        $order = $this->createOrder($this->school->id, 907, 'SIPL-2026-907', [
            'detail' => ['order_no' => 'SIPL-2026-907', 'items' => [], 'documents' => []],
            'detail_synced_at' => now(),
        ]);

        $response = $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.show', ['orderId' => $order->id]));

        $response->assertOk();
        $response->assertSee('Unduh Paket PDF');
        $response->assertSee(route('siplah.documents.bundle', ['orderId' => $order->id]), false);
    }

    /** @param array<string, mixed> $overrides */
    private function createOrder(int $schoolId, int $siplahId, string $orderNo, array $overrides = []): SiplahOrder
    {
        return SiplahOrder::query()->create(array_merge([
            'school_id' => $schoolId,
            'user_id' => $this->operator->id,
            'siplah_order_id' => (string) $siplahId,
            'order_no' => $orderNo,
            'order_date' => '2026-02-10',
            'status_key' => 'paid',
            'status_label' => 'Dibayar',
            'merchant_name' => 'Toko Jaya',
            'total_price' => 150000,
            'summary' => ['id' => $siplahId],
            'last_synced_at' => now(),
        ], $overrides));
    }

    private function cacheDocument(
        SiplahOrder $order,
        string $slug,
        string $marker,
        string $mime = 'application/pdf',
        ?string $contents = null
    ): SiplahDocument {
        $body = $contents ?? $this->pdf($marker);
        $extension = match ($mime) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            default => 'bin',
        };
        $path = 'siplah/'.$order->school_id.'/'.$order->id.'/'.$slug.'.'.$extension;
        Storage::disk('local')->put($path, $body);

        return SiplahDocument::query()->create([
            'order_id' => $order->id,
            'slug' => $slug,
            'status' => 'CACHED',
            'file_path' => $path,
            'mime_type' => $mime,
            'file_size' => strlen($body),
            'fetched_at' => now(),
        ]);
    }

    private function pdf(string $marker, string $orientation = 'P'): string
    {
        $pdf = new \FPDF($orientation);
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 12);
        $pdf->Cell(0, 10, $marker);

        return $pdf->Output('S');
    }

    private function countPdfPages(string $contents): int
    {
        $path = tempnam(sys_get_temp_dir(), 'siplah-bundle-');
        $this->assertIsString($path);
        file_put_contents($path, $contents);

        try {
            return (new Fpdi)->setSourceFile($path);
        } finally {
            @unlink($path);
        }
    }

    private function connectSession(User $user): SiplahSession
    {
        return SiplahSession::query()->create([
            'user_id' => $user->id,
            'cookies' => [
                ['name' => 'api_siplah_session', 'value' => 'rahasia-sesi', 'domain' => '.tokoladang.co.id', 'path' => '/', 'secure' => true, 'http_only' => true, 'expires' => null],
                ['name' => 'XSRF-TOKEN', 'value' => 'xsrf%3Dtoken', 'domain' => 'siplah.tokoladang.co.id', 'path' => '/', 'secure' => true, 'http_only' => false, 'expires' => null],
            ],
            'status' => SiplahSession::STATUS_CONNECTED,
            'connected_at' => now(),
            'last_used_at' => now(),
        ]);
    }

    /** @return array<string, int> */
    private function activeSession(): array
    {
        return [
            'active_school_id' => $this->school->id,
            'active_fiscal_year_id' => 1,
            'active_fund_source_id' => 1,
        ];
    }
}
