<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\School;
use App\Models\SiplahDocument;
use App\Models\SiplahOrder;
use App\Models\SiplahPairingCode;
use App\Models\SiplahPendingSession;
use App\Models\SiplahSession;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Services\Siplah\SiplahApiException;
use App\Services\Siplah\SiplahDocumentService;
use App\Services\Siplah\SiplahPairingException;
use App\Services\Siplah\SiplahPairingService;
use App\Services\Siplah\SiplahPendingSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SeedsArkasMirror;
use Tests\TestCase;

class SiplahIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use SeedsArkasMirror;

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

        $this->school = School::query()->create(['npsn' => '10000001', 'name' => 'SD Uji SiPLah']);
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

    public function test_pairing_code_is_hashed_one_time_and_session_cookies_are_encrypted_and_hidden(): void
    {
        $pairing = app(SiplahPairingService::class);
        $created = $pairing->create($this->operator);

        $record = SiplahPairingCode::query()->sole();
        $this->assertSame(hash('sha256', preg_replace('/[^A-Z0-9]/', '', $created['code'])), $record->code_hash);
        $this->assertStringNotContainsString($created['code'], (string) $record->code_hash);
        $this->assertArrayNotHasKey('code_hash', $record->toArray());

        $session = $pairing->consume($record, [
            ['name' => 'api_siplah_session', 'value' => 'rahasia-sesi-123', 'domain' => '.tokoladang.co.id'],
            ['name' => 'XSRF-TOKEN', 'value' => 'token%3Dabc', 'domain' => 'siplah.tokoladang.co.id'],
        ], ['account_name' => 'Sekolah Uji', 'account_email' => 'uji@example.test']);

        $this->assertTrue($session->isConnected());
        $this->assertSame('Sekolah Uji', $session->account_name);
        $this->assertSame('uji@example.test', $session->account_email);
        $this->assertArrayNotHasKey('cookies', $session->toArray());

        $raw = (string) DB::table('siplah_sessions')->where('id', $session->id)->value('cookies');
        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString('rahasia-sesi-123', $raw);
        $this->assertStringNotContainsString('token%3Dabc', $raw);
        $this->assertCount(2, $session->cookies);

        $this->expectException(SiplahPairingException::class);
        try {
            $pairing->consume($record->fresh(), [
                ['name' => 'api_siplah_session', 'value' => 'rahasia-sesi-123'],
            ]);
        } finally {
            $this->assertNotNull($record->fresh()->consumed_at);
        }
    }

    public function test_expired_pairing_code_is_rejected(): void
    {
        $created = app(SiplahPairingService::class)->create($this->operator);
        $this->travel(11)->minutes();

        $this->expectException(SiplahPairingException::class);
        app(SiplahPairingService::class)->findValid($created['code']);
    }

    public function test_helper_endpoint_rejects_unauthenticated_upstream_cookie_and_does_not_consume_code(): void
    {
        $created = app(SiplahPairingService::class)->create($this->operator);
        // Cookie tanpa XSRF membuat klien menyegarkan CSRF lebih dulu;
        // endpoint itu wajib ikut dipalsukan agar tes tidak menyentuh
        // jaringan nyata dan hasilnya tidak tergantung koneksi.
        Http::preventStrayRequests();
        Http::fake([
            'https://siplah.tokoladang.co.id/api/public/csrf-cookie' => Http::response('', 204, [
                'Set-Cookie' => 'XSRF-TOKEN=token-uji; Path=/; Secure',
            ]),
            'https://siplah.tokoladang.co.id/api/buyer/profile' => Http::response(['message' => 'Unauthenticated'], 401),
        ]);

        $this->postJson('/siplah/helper/session', [
            'code' => $created['code'],
            'cookies' => [
                ['name' => 'api_siplah_session', 'value' => 'belum-login', 'domain' => 'siplah.tokoladang.co.id'],
            ],
        ])->assertStatus(409)->assertJson([
            'ok' => false,
            'status' => 'not_authenticated',
        ]);

        $this->assertNull(SiplahPairingCode::query()->sole()->consumed_at);
        $this->assertSame(0, SiplahSession::query()->count());
    }

    public function test_helper_endpoint_stores_encrypted_session_and_consumes_code(): void
    {
        $created = app(SiplahPairingService::class)->create($this->operator);
        Http::fake([
            'https://siplah.tokoladang.co.id/api/buyer/profile' => Http::response([
                'data' => ['name' => 'Bendahara SD Uji', 'email' => 'bendahara@example.test'],
            ]),
        ]);

        $response = $this->postJson('/siplah/helper/session', [
            'code' => $created['code'],
            'cookies' => [
                ['name' => 'api_siplah_session', 'value' => 'sesi-valid-rahasia', 'domain' => '.tokoladang.co.id', 'secure' => true, 'http_only' => true],
                ['name' => 'XSRF-TOKEN', 'value' => 'xsrf%3Dvalid', 'domain' => 'siplah.tokoladang.co.id'],
            ],
        ]);

        $response->assertOk()->assertJson(['ok' => true, 'status' => 'connected']);
        $response->assertDontSee('sesi-valid-rahasia');
        $response->assertDontSee('bendahara@example.test');

        $session = SiplahSession::query()->sole();
        $this->assertTrue($session->isConnected());
        $this->assertSame('Bendahara SD Uji', $session->account_name);
        $this->assertSame('bendahara@example.test', $session->account_email);
        $this->assertNotNull(SiplahPairingCode::query()->sole()->consumed_at);
        $this->assertStringNotContainsString('sesi-valid-rahasia', (string) DB::table('siplah_sessions')->value('cookies'));
    }

    public function test_helper_endpoint_rejects_disallowed_cookie_or_domain(): void
    {
        $created = app(SiplahPairingService::class)->create($this->operator);

        $this->postJson('/siplah/helper/session', [
            'code' => $created['code'],
            'cookies' => [
                ['name' => 'api_siplah_session', 'value' => 'x', 'domain' => 'evil.example.test'],
            ],
        ])->assertStatus(422)->assertJson(['status' => 'invalid_code']);

        $this->postJson('/siplah/helper/session', [
            'code' => $created['code'],
            'cookies' => [
                ['name' => 'api_siplah_session', 'value' => 'x', 'domain' => 'tokoladang.co.id'],
                ['name' => 'cookie_lain', 'value' => 'tidak-boleh', 'domain' => 'tokoladang.co.id'],
            ],
        ])->assertStatus(422)->assertJson(['status' => 'invalid_code']);

        $this->assertNull(SiplahPairingCode::query()->sole()->consumed_at);
        $this->assertSame(0, SiplahSession::query()->count());
    }

    public function test_reverse_pairing_pending_code_is_claimed_by_logged_in_operator_once(): void
    {
        Http::fake([
            'https://siplah.tokoladang.co.id/api/buyer/profile' => Http::response([
                'data' => ['name' => 'Bendahara SD Uji', 'email' => 'bendahara@example.test'],
            ]),
        ]);

        $response = $this->postJson('/siplah/helper/pending', [
            'cookies' => [
                ['name' => 'api_siplah_session', 'value' => 'sesi-terbalik-rahasia', 'domain' => '.tokoladang.co.id', 'secure' => true, 'http_only' => true],
                ['name' => 'XSRF-TOKEN', 'value' => 'xsrf%3Dterbalik', 'domain' => 'siplah.tokoladang.co.id'],
            ],
        ]);

        $response->assertOk()->assertJson(['ok' => true, 'status' => 'pending']);
        $response->assertDontSee('sesi-terbalik-rahasia');
        $response->assertDontSee('bendahara@example.test');
        $code = (string) $response->json('code');
        $claimToken = (string) $response->json('claim_token');
        $this->assertMatchesRegularExpression('/^[A-HJ-KM-NP-Z2-9]{4}-[A-HJ-KM-NP-Z2-9]{4}$/', $code);
        $this->assertNotSame('', $claimToken);
        $this->assertSame(0, SiplahSession::query()->count());
        $this->assertStringNotContainsString('sesi-terbalik-rahasia', (string) DB::table('siplah_pending_sessions')->value('cookies'));
        $this->assertArrayNotHasKey('cookies', SiplahPendingSession::query()->sole()->toArray());

        $this->postJson('/siplah/helper/pending/status', ['claim_token' => $claimToken])
            ->assertOk()->assertJson(['ok' => true, 'status' => 'pending']);

        // Kode salah tidak mengklaim apa pun.
        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post('/siplah/klaim', ['code' => 'AAAA-AAAA'])
            ->assertRedirect(route('siplah.index'))
            ->assertSessionHas('error');
        $this->assertSame(0, SiplahSession::query()->count());

        // Klaim menerima huruf kecil tanpa tanda hubung.
        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post('/siplah/klaim', ['code' => strtolower(str_replace('-', '', $code))])
            ->assertRedirect(route('siplah.index'))
            ->assertSessionHas('success');

        $session = SiplahSession::query()->sole();
        $this->assertSame($this->operator->id, $session->user_id);
        $this->assertTrue($session->isConnected());
        $this->assertSame('Bendahara SD Uji', $session->account_name);
        $this->assertStringNotContainsString('sesi-terbalik-rahasia', (string) DB::table('siplah_sessions')->value('cookies'));

        $pending = SiplahPendingSession::query()->sole();
        $this->assertNotNull($pending->claimed_at);
        $this->assertSame($this->operator->id, $pending->claimed_by);
        $this->assertNull(DB::table('siplah_pending_sessions')->value('cookies'));

        $this->postJson('/siplah/helper/pending/status', ['claim_token' => $claimToken])
            ->assertOk()->assertJson(['ok' => true, 'status' => 'claimed']);

        // Kode yang sama tidak dapat diklaim dua kali.
        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post('/siplah/klaim', ['code' => $code])
            ->assertRedirect(route('siplah.index'))
            ->assertSessionHas('error');
        $this->assertSame(1, SiplahSession::query()->count());
    }

    public function test_reverse_pairing_rejects_unauthenticated_cookie_and_expired_code(): void
    {
        // Cookie tanpa XSRF membuat klien menyegarkan CSRF lebih dulu;
        // endpoint itu wajib ikut dipalsukan agar tes tidak menyentuh
        // jaringan nyata dan hasilnya tidak tergantung koneksi.
        Http::preventStrayRequests();
        Http::fake([
            'https://siplah.tokoladang.co.id/api/public/csrf-cookie' => Http::response('', 204, [
                'Set-Cookie' => 'XSRF-TOKEN=token-uji; Path=/; Secure',
            ]),
            'https://siplah.tokoladang.co.id/api/buyer/profile' => Http::response(['message' => 'Unauthenticated'], 401),
        ]);

        $this->postJson('/siplah/helper/pending', [
            'cookies' => [
                ['name' => 'api_siplah_session', 'value' => 'belum-login', 'domain' => 'siplah.tokoladang.co.id'],
            ],
        ])->assertStatus(409)->assertJson(['ok' => false, 'status' => 'not_authenticated']);
        $this->assertSame(0, SiplahPendingSession::query()->count());

        $pending = app(SiplahPendingSessionService::class)->create([
            ['name' => 'api_siplah_session', 'value' => 'sesi-kedaluwarsa', 'domain' => '.tokoladang.co.id'],
        ], ['account_name' => 'Sekolah Uji']);
        SiplahPendingSession::query()->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/siplah/helper/pending/status', ['claim_token' => $pending['claim_token']])
            ->assertOk()->assertJson(['ok' => true, 'status' => 'expired']);

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post('/siplah/klaim', ['code' => $pending['code']])
            ->assertRedirect(route('siplah.index'))
            ->assertSessionHas('error');
        $this->assertSame(0, SiplahSession::query()->count());
    }

    public function test_write_routes_require_operator_or_administrator_and_active_context(): void
    {
        $this->assertContains('operator-or-administrator', Route::getRoutes()->getByName('siplah.connect')->gatherMiddleware());
        foreach (['siplah.disconnect', 'siplah.pull', 'siplah.refresh', 'siplah.link', 'siplah.claim', 'siplah.destroy-data', 'siplah.destroy-order'] as $routeName) {
            $route = Route::getRoutes()->getByName($routeName);
            $this->assertNotNull($route);
            $this->assertContains('operator-or-administrator', $route->gatherMiddleware(), $routeName.' tidak dibatasi operator/administrator.');
        }

        foreach (['siplah.index', 'siplah.show', 'siplah.documents.show'] as $routeName) {
            $middleware = Route::getRoutes()->getByName($routeName)->gatherMiddleware();
            $this->assertContains('web', $middleware);
            $this->assertContains('auth', $middleware);
            $this->assertContains('active-school', $middleware);
            $this->assertContains('active-year', $middleware);
        }
    }

    public function test_pull_uses_encrypted_cookie_headers_upserts_orders_and_paginates(): void
    {
        $session = $this->connectSession($this->operator);
        $seenHeaders = [];

        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) use (&$seenHeaders) {
            if (str_contains($request->url(), '/buyer/orders')) {
                $seenHeaders[] = [
                    'cookie' => $request->header('Cookie')[0] ?? '',
                    'xsrf' => $request->header('X-XSRF-TOKEN')[0] ?? '',
                    'origin' => $request->header('Origin')[0] ?? '',
                    'referer' => $request->header('Referer')[0] ?? '',
                ];
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $page = (int) ($query['page'] ?? 1);

                if ($page === 1) {
                    return Http::response([
                        'data' => [
                            [
                                'id' => 501,
                                'order_no' => 'SIPL-2026-001',
                                'order_date' => '2026-02-10 08:00:00',
                                'purchase_status' => 'paid',
                                'merchant' => ['name' => 'Toko Jaya', 'address' => 'Jl. Uji 1', 'npwp' => 'NPWP-1'],
                                'marketplace_displayname' => 'SiPLah Lokal',
                                'total_price' => 150000,
                                'tax_price' => 15000,
                                'shipping_cost' => 5000,
                            ],
                            [
                                'id' => 502,
                                'order_no' => 'SIPL-2026-002',
                                'order_date' => '2026-02-11',
                                'purchase_status' => 'delivered',
                                'merchant_name' => 'Toko Kedua',
                                'total_price' => 200000,
                            ],
                        ],
                        'last_page' => 2,
                        'per_page' => 2,
                    ]);
                }

                return Http::response([
                    'data' => [
                        [
                            'id' => 503,
                            'order_no' => 'SIPL-2026-003',
                            'order_date' => '2026-02-12',
                            'purchase_status' => 'nego',
                            'merchant' => ['name' => 'Toko Ketiga'],
                            'total_price' => 75000,
                        ],
                    ],
                    'last_page' => 2,
                    'per_page' => 2,
                ]);
            }

            return Http::response([], 404);
        });

        $response = $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post(route('siplah.pull'), ['q' => 'kertas', 'status' => 'paid']);

        $response->assertRedirect(route('siplah.index', ['q' => 'kertas', 'status' => 'paid']));
        $response->assertSessionHas('success');
        $response->assertDontSee('rahasia-sesi');
        $response->assertDontSee('xsrf%3Dtoken');

        $this->assertCount(2, $seenHeaders);
        foreach ($seenHeaders as $headers) {
            $this->assertStringContainsString('api_siplah_session=rahasia-sesi', $headers['cookie']);
            $this->assertStringContainsString('XSRF-TOKEN=xsrf%3Dtoken', $headers['cookie']);
            $this->assertSame('xsrf=token', $headers['xsrf']);
            $this->assertSame('https://siplah.tokoladang.co.id', $headers['origin']);
            $this->assertSame('https://siplah.tokoladang.co.id/', $headers['referer']);
        }

        $orders = SiplahOrder::query()->where('school_id', $this->school->id)->orderBy('siplah_order_id')->get();
        $this->assertCount(3, $orders);
        $first = $orders->first();
        $this->assertSame('SIPL-2026-001', $first->order_no);
        $this->assertSame('2026-02-10', $first->order_date->format('Y-m-d'));
        $this->assertSame('paid', $first->status_key);
        $this->assertSame('Dibayar', $first->status_label);
        $this->assertSame('Toko Jaya', $first->merchant_name);
        $this->assertSame('NPWP-1', $first->merchant_npwp);
        $this->assertSame('SiPLah Lokal', $first->marketplace_name);
        $this->assertSame('150000.00', $first->total_price);
        $this->assertSame('15000.00', $first->tax_price);
        $this->assertSame('5000.00', $first->shipping_cost);
        $this->assertSame(501, $first->summary['id']);

        $this->assertSame('Pesanan Terkirim', $orders->firstWhere('siplah_order_id', '502')->status_label);
        $this->assertSame('Dalam Proses Negosiasi', $orders->firstWhere('siplah_order_id', '503')->status_label);

        // Tarik ulang tidak menduplikasi pesanan dan mempertahankan detail tersimpan.
        $first->forceFill(['detail' => ['order_no' => 'SIPL-2026-001', 'items' => []], 'detail_synced_at' => now()])->save();
        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post(route('siplah.pull'))
            ->assertRedirect(route('siplah.index'));

        $this->assertSame(3, SiplahOrder::query()->count());
        $this->assertSame('SIPL-2026-001', $first->fresh()->detail['order_no']);
        $this->assertTrue($session->fresh()->isConnected());
    }

    public function test_pull_fills_missing_merchant_name_from_detail_and_tolerates_detail_failure(): void
    {
        $this->connectSession($this->operator);

        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) {
            $url = $request->url();

            if (str_contains($url, '/buyer/orders/601/details')) {
                return Http::response([
                    'data' => [
                        'id' => 601,
                        'order_no' => 'SIPL-2026-601',
                        'purchase_status' => 'paid',
                        'merchant' => ['name' => 'WADAH ILMU', 'address' => 'Jl. Detail 1'],
                        'total_price' => 225225,
                        'customer_order_items' => [],
                    ],
                ]);
            }

            if (str_contains($url, '/buyer/orders/602/details')) {
                return Http::response(['message' => 'Server Error'], 500);
            }

            if (str_contains($url, '/buyer/orders')) {
                // Respons daftar nyata sering tanpa merchant sama sekali.
                return Http::response([
                    'data' => [
                        [
                            'id' => 601,
                            'order_no' => 'SIPL-2026-601',
                            'order_date' => '2026-12-02',
                            'purchase_status' => 'paid',
                            'total_price' => 225225,
                        ],
                        [
                            'id' => 602,
                            'order_no' => 'SIPL-2026-602',
                            'order_date' => '2026-12-02',
                            'purchase_status' => 'paid',
                            'total_price' => 360355,
                        ],
                    ],
                    'last_page' => 1,
                    'per_page' => 10,
                ]);
            }

            return Http::response([], 404);
        });

        $response = $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post(route('siplah.pull'));

        $response->assertRedirect(route('siplah.index'));
        $response->assertSessionHas('success', fn (string $message): bool => str_contains($message, '2 pesanan dibaca')
            && str_contains($message, 'dilengkapi dari detail untuk 1 pesanan')
            && str_contains($message, '1 pesanan belum dapat dilengkapi'));

        $filled = SiplahOrder::query()->where('siplah_order_id', '601')->sole();
        $this->assertSame('WADAH ILMU', $filled->merchant_name);
        $this->assertSame('Jl. Detail 1', $filled->merchant_address);
        $this->assertNotNull($filled->detail_synced_at);

        $unfilled = SiplahOrder::query()->where('siplah_order_id', '602')->sole();
        $this->assertNull($unfilled->merchant_name);
    }

    public function test_pull_stops_detail_fill_on_upstream_403(): void
    {
        $this->connectSession($this->operator);
        config(['spj.siplah.detail_fill_delay_ms' => 0]);
        $detailCalls = 0;

        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) use (&$detailCalls) {
            $url = $request->url();

            if (str_contains($url, '/details')) {
                $detailCalls++;

                return Http::response(['message' => 'Forbidden'], 403);
            }

            if (str_contains($url, '/buyer/orders')) {
                return Http::response([
                    'data' => [
                        ['id' => 701, 'order_no' => 'SIPL-2026-701', 'order_date' => '2026-12-02', 'purchase_status' => 'paid', 'total_price' => 100000],
                        ['id' => 702, 'order_no' => 'SIPL-2026-702', 'order_date' => '2026-12-02', 'purchase_status' => 'paid', 'total_price' => 200000],
                        ['id' => 703, 'order_no' => 'SIPL-2026-703', 'order_date' => '2026-12-02', 'purchase_status' => 'paid', 'total_price' => 300000],
                    ],
                    'last_page' => 1,
                    'per_page' => 10,
                ]);
            }

            return Http::response([], 404);
        });

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post(route('siplah.pull'))
            ->assertRedirect(route('siplah.index'));

        // Penolakan 403 menghentikan pelengkapan sisanya, bukan
        // menembak detail berikutnya beruntun.
        $this->assertSame(1, $detailCalls);
        $this->assertSame(3, SiplahOrder::query()->whereNull('merchant_name')->count());
    }

    public function test_pull_detail_fill_respects_time_budget(): void
    {
        $this->connectSession($this->operator);
        config(['spj.siplah.detail_fill_budget_seconds' => 0]);
        $detailCalls = 0;

        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) use (&$detailCalls) {
            if (str_contains($request->url(), '/details')) {
                $detailCalls++;

                return Http::response(['data' => ['merchant' => ['name' => 'Toko Uji']]]);
            }

            return Http::response([
                'data' => [
                    ['id' => 711, 'order_no' => 'SIPL-2026-711', 'order_date' => '2026-12-02', 'purchase_status' => 'paid', 'total_price' => 100000],
                    ['id' => 712, 'order_no' => 'SIPL-2026-712', 'order_date' => '2026-12-02', 'purchase_status' => 'paid', 'total_price' => 200000],
                ],
                'last_page' => 1,
                'per_page' => 10,
            ]);
        });

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post(route('siplah.pull'))
            ->assertRedirect(route('siplah.index'))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, '2 pesanan menunggu dilengkapi'));

        $this->assertSame(0, $detailCalls);
        $this->assertSame(2, SiplahOrder::query()->count());
    }

    public function test_pull_refreshes_missing_xsrf_cookie_before_calling_orders(): void
    {
        $this->connectSession($this->operator, [
            ['name' => 'api_siplah_session', 'value' => 'rahasia-sesi', 'domain' => '.tokoladang.co.id'],
        ]);

        $refreshCount = 0;
        $orderXsrf = null;
        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) use (&$refreshCount, &$orderXsrf) {
            if (str_contains($request->url(), '/public/csrf-cookie')) {
                $refreshCount++;

                return Http::response('', 204, [
                    'Set-Cookie' => 'XSRF-TOKEN=token-baru%3D1; Path=/; Domain=.tokoladang.co.id; Secure',
                ]);
            }

            if (str_contains($request->url(), '/buyer/orders')) {
                $orderXsrf = $request->header('X-XSRF-TOKEN')[0] ?? null;

                return Http::response(['data' => [], 'last_page' => 1]);
            }

            return Http::response([], 404);
        });

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post(route('siplah.pull'))
            ->assertRedirect(route('siplah.index'))
            ->assertSessionHas('success');

        $this->assertSame(1, $refreshCount);
        $this->assertSame('token-baru=1', $orderXsrf);
        $this->assertSame(0, SiplahOrder::query()->count());
    }

    public function test_pull_marks_session_expired_when_upstream_returns_401(): void
    {
        $session = $this->connectSession($this->operator);
        Http::fake([
            'https://siplah.tokoladang.co.id/api/buyer/orders*' => Http::response(['message' => 'Unauthenticated'], 401),
        ]);

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post(route('siplah.pull'))
            ->assertRedirect(route('siplah.index'))
            ->assertSessionHas('error');

        $session->refresh();
        $this->assertSame(SiplahSession::STATUS_EXPIRED, $session->status);
        $this->assertFalse($session->isConnected());
        $this->assertNull($session->cookies);
    }

    public function test_show_page_renders_cached_detail_and_never_exposes_session_cookies(): void
    {
        $order = $this->createOrder($this->school->id, 601, 'SIPL-2026-601', [
            'detail' => [
                'siplah_order_id' => '601',
                'order_no' => 'SIPL-2026-601',
                'order_date' => '2026-02-10',
                'status_key' => 'paid',
                'status_label' => 'Dibayar',
                'total_price' => 150000,
                'tax_price' => 15000,
                'shipping_cost' => 5000,
                'marketplace_name' => 'SiPLah Lokal',
                'merchant' => ['name' => 'Toko Jaya', 'address' => 'Jl. Uji 1', 'npwp' => 'NPWP-1'],
                'invoice_number' => 'INV-601',
                'invoice_date' => '2026-02-10',
                'invoice_status' => 'LUNAS',
                'payment_reference' => 'PAY-601',
                'payment_date' => '2026-02-11 10:00:00',
                'is_dq_passed' => true,
                'items' => [[
                    'name' => 'Kertas A4',
                    'mpid' => 'MPID-1',
                    'quantity' => 2,
                    'received_quantity' => 2,
                    'unit_price' => 75000,
                    'dpp' => 150000,
                    'ppn' => 15000,
                ]],
                'documents' => [],
            ],
            'detail_synced_at' => now(),
        ]);
        $this->connectSession($this->viewer);

        $response = $this->actingAs($this->viewer)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.show', ['orderId' => $order->id]));

        $response->assertOk();
        $response->assertSee('SIPL-2026-601');
        $response->assertSee('Toko Jaya');
        $response->assertSee('Kertas A4');
        $response->assertDontSee('rahasia-sesi');
        $response->assertDontSee('xsrf%3Dtoken');
    }

    public function test_document_proxy_caches_pdf_and_serves_it_offline_with_strict_type_checks(): void
    {
        $order = $this->createOrder($this->school->id, 701, 'SIPL-2026-701', [
            'detail' => [
                'order_no' => 'SIPL-2026-701',
                'documents' => [
                    'bast-upload' => '/storage/bast.pdf',
                    'payment-proof' => 'https://evil.example.test/payment.pdf',
                    'tax-invoice' => 'https://api-siplah.tokoladang.co.id/storage/tax.pdf',
                ],
                'items' => [],
            ],
            'detail_synced_at' => now(),
        ]);
        $this->connectSession($this->operator);

        Http::preventStrayRequests();
        Http::fake([
            'https://api-siplah.tokoladang.co.id/document/SIPL-2026-701/po?user=buyer' => Http::response(
                "%PDF-1.4\nisi-dokumen-uji",
                200,
                ['Content-Type' => 'application/pdf']
            ),
        ]);

        $response = $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.documents.show', ['orderId' => $order->id, 'slug' => 'po']));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Content-Disposition', 'inline; filename="SIPLah-SIPL-2026-701-po.pdf"');
        $this->assertSame("%PDF-1.4\nisi-dokumen-uji", $response->getContent());

        $document = SiplahDocument::query()->sole();
        $this->assertSame('CACHED', $document->status);
        $this->assertSame('application/pdf', $document->mime_type);
        Storage::disk('local')->assertExists((string) $document->file_path);

        // Sesesi putus: berkas tersimpan tetap bisa diunduh tanpa upstream.
        SiplahSession::query()->delete();
        Http::fake(fn () => throw new \RuntimeException('Upstream tidak boleh dipanggil untuk dokumen tersimpan.'));

        $offline = $this->actingAs($this->viewer)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.documents.show', ['orderId' => $order->id, 'slug' => 'po', 'download' => 1]));

        $offline->assertOk();
        $offline->assertHeader('Content-Disposition', 'attachment; filename="SIPLah-SIPL-2026-701-po.pdf"');
        $this->assertSame("%PDF-1.4\nisi-dokumen-uji", $offline->getContent());

        // Domain unggahan di luar allowlist tidak pernah dianggap tersedia.
        $this->actingAs($this->viewer)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.documents.show', ['orderId' => $order->id, 'slug' => 'payment-proof']))
            ->assertRedirect(route('siplah.show', ['orderId' => $order->id]))
            ->assertSessionHas('error');
    }

    public function test_document_proxy_rejects_html_disguised_as_pdf_and_unknown_slug(): void
    {
        $order = $this->createOrder($this->school->id, 702, 'SIPL-2026-702', [
            'detail' => ['order_no' => 'SIPL-2026-702', 'documents' => [], 'items' => []],
            'detail_synced_at' => now(),
        ]);
        $this->connectSession($this->operator);

        Http::fake([
            'https://api-siplah.tokoladang.co.id/document/SIPL-2026-702/po?user=buyer' => Http::response(
                '<html><body>Halaman login SiPLah</body></html>',
                200,
                ['Content-Type' => 'application/pdf']
            ),
        ]);

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.documents.show', ['orderId' => $order->id, 'slug' => 'po']))
            ->assertRedirect(route('siplah.show', ['orderId' => $order->id]))
            ->assertSessionHas('error');

        $this->assertSame(0, SiplahDocument::query()->count());

        $this->expectException(SiplahApiException::class);
        try {
            app(SiplahDocumentService::class)->ensureCached($order, 'rahasia', null);
        } finally {
            $this->assertSame(0, SiplahDocument::query()->count());
        }
    }

    public function test_documents_and_orders_are_isolated_per_active_school(): void
    {
        $otherSchool = School::query()->create(['npsn' => '10000002', 'name' => 'SD Lain']);
        $order = $this->createOrder($this->school->id, 703, 'SIPL-2026-703', [
            'detail' => ['order_no' => 'SIPL-2026-703', 'documents' => [], 'items' => []],
            'detail_synced_at' => now(),
        ]);
        $otherOrder = $this->createOrder($otherSchool->id, 704, 'SIPL-2026-704', [
            'detail' => ['order_no' => 'SIPL-2026-704', 'documents' => [], 'items' => []],
            'detail_synced_at' => now(),
        ]);

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.show', ['orderId' => $order->id]))
            ->assertOk()
            ->assertDontSee('SIPL-2026-704');

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.show', ['orderId' => $otherOrder->id]))
            ->assertNotFound();
    }

    public function test_link_overlay_fills_existing_transaction_without_creating_rows_and_rejects_other_category_or_context(): void
    {
        $transaction = $this->mirrorTransaction([
            'fiscal_year_id' => 1,
            'fund_source_id' => 1,
            'no_bukti' => 'BK-001',
            'transaction_date' => '2026-02-12',
            'description' => 'Belanja kertas',
            'gross_amount' => 150000,
            'tax_total' => 0,
            'net_amount' => 150000,
            'source_key' => 'TEST-LINK-1',
            'source_status' => 'ACTIVE',
            'spj_category' => 'BARANG',
        ]);
        $this->mirrorItem($transaction, [
            'description' => 'Kertas A4', 'item_description' => 'Kertas A4', 'quantity' => 1,
            'unit' => 'rim', 'unit_price' => 75000, 'amount' => 75000,
        ]);
        $this->mirrorItem($transaction, [
            'description' => 'Map Plastik', 'item_description' => 'Map Plastik', 'quantity' => 5,
            'unit' => 'buah', 'unit_price' => 15000, 'amount' => 75000,
        ]);

        $order = $this->createOrder($this->school->id, 801, 'SIPL-2026-801', [
            'detail' => [
                'siplah_order_id' => '801',
                'order_no' => 'SIPL-2026-801',
                'order_date' => '2026-02-10',
                'status_key' => 'paid',
                'status_label' => 'Dibayar',
                'total_price' => 150000,
                'tax_price' => 15000,
                'shipping_cost' => 5000,
                'marketplace_name' => 'SiPLah Lokal',
                'merchant' => ['name' => 'Toko Jaya', 'address' => 'Jl. Uji 1', 'npwp' => 'NPWP-1', 'owner' => 'Pemilik Toko'],
                'invoice_number' => 'INV-801',
                'invoice_date' => '2026-02-10',
                'invoice_status' => 'LUNAS',
                'payment_reference' => 'PAY-801',
                'payment_date' => '2026-02-11 10:00:00',
                'is_dq_passed' => true,
                'items' => [
                    [
                        'name' => '  kertas   a4 ',
                        'mpid' => 'MPID-KERTAS',
                        'quantity' => 1,
                        'received_quantity' => 1,
                        'unit_price' => 75000,
                        'dpp' => 75000,
                        'ppn' => 7500,
                    ],
                    [
                        'name' => 'Barang Lain',
                        'mpid' => 'MPID-LAIN',
                        'quantity' => 5,
                        'received_quantity' => 5,
                        'unit_price' => 15000,
                        'dpp' => 75000,
                        'ppn' => 7500,
                    ],
                ],
                'documents' => [],
            ],
            'detail_synced_at' => now(),
        ]);

        $transactionCount = Transaction::query()->count();
        $itemCount = TransactionItem::query()->count();

        $response = $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post(route('siplah.link', ['orderId' => $order->id]), ['transaction_id' => $transaction->id]);

        $response->assertRedirect(route('siplah.show', ['orderId' => $order->id]));
        $response->assertSessionHas('success');

        $this->assertSame($transactionCount, Transaction::query()->count());
        $this->assertSame($itemCount, TransactionItem::query()->count());

        $transaction->refresh()->load('items');
        $this->assertTrue($transaction->is_siplah);
        $this->assertSame('BARANG', $transaction->spj_category);
        $this->assertSame('siplah', $transaction->payment_method);
        $this->assertSame('SIPL-2026-801', $transaction->siplah_order_number);
        $this->assertSame('801', $transaction->siplah_transaction_id);
        $this->assertSame('SiPLah Lokal', $transaction->siplah_marketplace);
        $this->assertSame('Jl. Uji 1', $transaction->siplah_merchant_address);
        $this->assertSame('Toko Jaya', $transaction->vendor_name);
        $this->assertSame('NPWP-1', $transaction->vendor_npwp);
        $this->assertSame('Pemilik Toko', $transaction->vendor_owner);
        $this->assertSame('INV-801', $transaction->invoice_number);
        $this->assertSame('2026-02-10', $transaction->invoice_date?->format('Y-m-d'));
        $this->assertSame('LUNAS', $transaction->invoice_status);
        $this->assertSame('PAY-801', $transaction->payment_reference);
        $this->assertSame('2026-02-11 10:00:00', $transaction->siplah_payment_date?->format('Y-m-d H:i:s'));
        $this->assertTrue($transaction->siplah_dq_passed);
        $this->assertSame('801', $transaction->siplah_metadata['siplahResponse']['transaction_id']);
        $this->assertSame('SIPL-2026-801', $transaction->siplah_metadata['siplahOrderLink']['order_no']);
        $this->assertSame(1, $transaction->siplah_metadata['siplahOrderLink']['items_mapped']);
        $this->assertSame(2, $transaction->siplah_metadata['siplahOrderLink']['items_total']);

        $matched = $transaction->items->firstWhere('item_description', 'Kertas A4');
        $this->assertSame('kertas   a4', $matched->siplah_item_name);
        $this->assertSame('MPID-KERTAS', $matched->siplah_item_mpid);
        $this->assertSame('1.00', $matched->siplah_mapped_quantity);
        $this->assertSame('1.00', $matched->siplah_quantity_received);
        $this->assertSame('75000.00', $matched->siplah_unit_price);
        $this->assertSame('75000.00', $matched->siplah_unit_dpp);
        $this->assertSame('7500.00', $matched->siplah_unit_ppn);
        $this->assertSame('MPID-KERTAS', $matched->siplah_item_metadata['mpid']);

        $unmatched = $transaction->items->firstWhere('item_description', 'Map Plastik');
        $this->assertNull($unmatched->siplah_item_name);
        $this->assertNull($unmatched->siplah_item_mpid);

        $order->refresh();
        $this->assertSame($transaction->id, $order->linked_transaction_id);
        $this->assertSame($this->operator->id, $order->linked_by);
        $this->assertNotNull($order->linked_at);

        // Kategori bukan BARANG ditolak tanpa mengubah transaksi/pesanan.
        $honor = $this->mirrorTransaction([
            'fiscal_year_id' => 1,
            'fund_source_id' => 1,
            'no_bukti' => 'BK-002',
            'transaction_date' => '2026-02-12',
            'description' => 'Honor',
            'gross_amount' => 100000,
            'source_key' => 'TEST-LINK-2',
            'source_status' => 'ACTIVE',
            'spj_category' => 'HONOR',
            'is_siplah' => false,
            'siplah_order_number' => null,
        ]);
        $firstOrder = $this->createOrder($this->school->id, 802, 'SIPL-2026-802', [
            'detail' => [
                'order_no' => 'SIPL-2026-802',
                'merchant' => ['name' => 'Toko Jaya'],
                'items' => [],
            ],
            'detail_synced_at' => now(),
        ]);

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post(route('siplah.link', ['orderId' => $firstOrder->id]), ['transaction_id' => $honor->id])
            ->assertRedirect(route('siplah.show', ['orderId' => $firstOrder->id]))
            ->assertSessionHas('error');

        $honor->refresh();
        $this->assertFalse($honor->is_siplah);
        $this->assertSame('HONOR', $honor->spj_category);
        $this->assertNull($honor->siplah_order_number);
        $this->assertNull($firstOrder->fresh()->linked_transaction_id);

        // Transaksi tahun anggaran lain ditolak oleh ActiveSpjContext.
        $otherYear = FiscalYear::query()->create(['id' => 2, 'year' => 2025, 'fund_source' => 'BOSP', 'fund_source_id' => 1]);
        $otherTransaction = $this->mirrorTransaction([
            'fiscal_year_id' => $otherYear->id,
            'fund_source_id' => 1,
            'no_bukti' => 'BK-003',
            'transaction_date' => '2025-02-12',
            'description' => 'Tahun lain',
            'gross_amount' => 100000,
            'source_key' => 'TEST-LINK-3',
            'source_status' => 'ACTIVE',
            'spj_category' => 'BARANG',
        ]);

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post(route('siplah.link', ['orderId' => $firstOrder->id]), ['transaction_id' => $otherTransaction->id])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertFalse($otherTransaction->fresh()->is_siplah);
        $this->assertNull($firstOrder->fresh()->linked_transaction_id);
    }

    public function test_show_refreshes_stale_detail_once_and_normalizes_items_and_document_links(): void
    {
        $order = $this->createOrder($this->school->id, 901, 'SIPL-2026-901', [
            'detail' => null,
            'detail_synced_at' => null,
        ]);
        $this->connectSession($this->operator);
        $detailCalls = 0;

        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) use (&$detailCalls) {
            if (str_contains($request->url(), '/buyer/orders/901/details')) {
                $detailCalls++;
                $this->assertStringContainsString('api_siplah_session=rahasia-sesi', $request->header('Cookie')[0] ?? '');

                return Http::response([
                    'data' => [
                        'id' => 901,
                        'order_no' => 'SIPL-2026-901',
                        'order_date' => '2026-02-10 09:00:00',
                        'purchase_status' => 'delivered',
                        'invoice_number' => 'INV-901',
                        'invoice_date' => '2026-02-10',
                        'invoice_status' => 'LUNAS',
                        'payment_reference' => 'PAY-901',
                        'payment_date' => '2026-02-11 11:30:00',
                        'is_dq_passed' => '1',
                        'total_price' => 150000,
                        'tax_price' => 15000,
                        'shipping_cost' => 5000,
                        'marketplace' => ['displayname' => 'SiPLah Lokal'],
                        'merchant' => ['name' => 'Toko Jaya', 'address' => 'Jl. Uji 1', 'npwp' => 'NPWP-1', 'owner' => 'Pemilik Toko'],
                        'invoice_file' => '/storage/bast-901.pdf',
                        'paymentFile' => '/storage/bayar-901.pdf',
                        'tax_invoice_file' => '/storage/pajak-901.pdf',
                        'customer_order_items' => [[
                            'id' => 11,
                            'product_info' => ['name' => 'Kertas A4', 'mpid' => 'MPID-901'],
                            'quantity' => 2,
                            'unit_item_price' => 75000,
                            'unit_item_dpp' => 150000,
                            'unit_item_ppn' => 15000,
                            'tax_price' => 15000,
                            'bast' => ['quantity' => 2],
                            'product_image' => 'https://api-siplah.tokoladang.co.id/storage/kertas.jpg',
                        ]],
                    ],
                ]);
            }

            return Http::response([], 404);
        });

        $response = $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.show', ['orderId' => $order->id]));

        $response->assertOk();
        $response->assertSee('SIPL-2026-901');
        $response->assertSee('Kertas A4');
        $this->assertSame(1, $detailCalls);

        $order->refresh();
        $this->assertNotNull($order->detail_synced_at);
        $this->assertSame('delivered', $order->status_key);
        $this->assertSame('Pesanan Terkirim', $order->status_label);
        $this->assertSame('INV-901', $order->detail['invoice_number']);
        $this->assertSame('/storage/bast-901.pdf', $order->detail['documents']['bast-upload']);
        $this->assertSame('/storage/bayar-901.pdf', $order->detail['documents']['payment-proof']);
        $this->assertSame('/storage/pajak-901.pdf', $order->detail['documents']['tax-invoice']);
        $this->assertTrue($order->detail['is_dq_passed']);
        $this->assertSame('Toko Jaya', $order->merchant_name);
        $this->assertSame('Pemilik Toko', $order->detail['merchant']['owner']);
        $this->assertSame('MPID-901', $order->detail['items'][0]['mpid']);
        $this->assertSame('2.00', number_format((float) $order->detail['items'][0]['received_quantity'], 2, '.', ''));
        $this->assertSame('Kertas A4', $order->detail['items'][0]['name']);

        // Permintaan berikutnya dalam jendela segar tidak memanggil upstream lagi.
        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.show', ['orderId' => $order->id]))
            ->assertOk();
        $this->assertSame(1, $detailCalls);

        $catalog = collect(app(SiplahDocumentService::class)->catalog($order))->keyBy('slug');
        $this->assertTrue($catalog['po']['available']);
        $this->assertTrue($catalog['bast-upload']['available']);
        $this->assertTrue($catalog['payment-proof']['available']);
        $this->assertTrue($catalog['tax-invoice']['available']);
        $this->assertFalse($catalog['po']['cached']);
    }

    /** @param array<string, mixed> $overrides */
    public function test_destroy_pulled_data_deletes_unlinked_orders_and_cached_files_but_keeps_linked(): void
    {
        Storage::fake('local');

        $unlinked = $this->createOrder($this->school->id, 801, 'SIPL-2026-801');
        $linked = $this->createOrder($this->school->id, 802, 'SIPL-2026-802', [
            'linked_transaction_id' => 999,
            'linked_at' => now(),
            'linked_by' => $this->operator->id,
        ]);
        $schoolLain = School::query()->create(['npsn' => '10000002', 'name' => 'SD Uji Lain']);
        $otherSchool = $this->createOrder($schoolLain->id, 803, 'SIPL-2026-803');

        Storage::disk('local')->put('siplah/801/invoice.pdf', '%PDF-uji');
        $document = SiplahDocument::query()->create([
            'order_id' => $unlinked->id,
            'slug' => 'invoice',
            'status' => 'CACHED',
            'file_path' => 'siplah/801/invoice.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 8,
            'fetched_at' => now(),
        ]);

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post(route('siplah.destroy-data'))
            ->assertRedirect(route('siplah.index'))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, '1 pesanan')
                && str_contains($message, '1 dokumen')
                && str_contains($message, '1 pesanan yang sudah tertaut'));

        $this->assertNull(SiplahOrder::query()->find($unlinked->id));
        $this->assertNull(SiplahDocument::query()->find($document->id));
        Storage::disk('local')->assertMissing('siplah/801/invoice.pdf');
        $this->assertNotNull(SiplahOrder::query()->find($linked->id));
        $this->assertNotNull(SiplahOrder::query()->find($otherSchool->id));

        // Hapus per pesanan: yang tertaut ditolak, yang bebas terhapus.
        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post(route('siplah.destroy-order', ['orderId' => $linked->id]))
            ->assertRedirect(route('siplah.index'))
            ->assertSessionHas('error');
        $this->assertNotNull(SiplahOrder::query()->find($linked->id));

        $single = $this->createOrder($this->school->id, 804, 'SIPL-2026-804');
        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->post(route('siplah.destroy-order', ['orderId' => $single->id]))
            ->assertRedirect(route('siplah.index'))
            ->assertSessionHas('success');
        $this->assertNull(SiplahOrder::query()->find($single->id));
    }

    public function test_index_filters_by_period_and_link_status(): void
    {
        $this->createOrder($this->school->id, 901, 'SIPL-2026-901', ['order_date' => '2026-01-15']);
        $this->createOrder($this->school->id, 902, 'SIPL-2026-902', [
            'order_date' => '2026-06-15',
            'merchant_name' => null,
        ]);
        $this->createOrder($this->school->id, 903, 'SIPL-2026-903', [
            'order_date' => '2026-06-20',
            'linked_transaction_id' => 999,
        ]);

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.index', ['date_from' => '2026-06-01', 'date_to' => '2026-06-30']))
            ->assertOk()
            ->assertSee('SIPL-2026-902')
            ->assertSee('SIPL-2026-903')
            ->assertDontSee('SIPL-2026-901')
            ->assertSee('2 pesanan');

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.index', ['linked' => 'penyedia-kosong']))
            ->assertOk()
            ->assertSee('SIPL-2026-902')
            ->assertDontSee('SIPL-2026-903');

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.index', ['linked' => 'tertaut']))
            ->assertOk()
            ->assertSee('SIPL-2026-903')
            ->assertDontSee('SIPL-2026-901');
    }

    public function test_linked_order_links_to_transaction_and_back(): void
    {
        $order = $this->createOrder($this->school->id, 951, 'SIPL-2026-951', [
            'linked_transaction_id' => 4242,
            'linked_at' => now(),
            'linked_by' => $this->operator->id,
        ]);

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.index'))
            ->assertOk()
            ->assertSee(route('transactions.show', 4242), false);

        $this->actingAs($this->operator)
            ->withoutMiddleware()
            ->withSession($this->activeSession())
            ->get(route('siplah.show', ['orderId' => $order->id]))
            ->assertOk()
            ->assertSee(route('transactions.show', 4242), false);

        // Arah sebaliknya: header detail transaksi memuat tautan ke
        // rincian pesanan SiPLah tertaut.
        $header = file_get_contents(resource_path('views/transactions/partials/detail/overview-header.blade.php'));
        $this->assertStringContainsString("route('siplah.show'", $header);
        $this->assertStringContainsString('linked_transaction_id', $header);
    }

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
            'merchant_address' => 'Jl. Uji 1',
            'merchant_npwp' => 'NPWP-1',
            'marketplace_name' => 'SiPLah Lokal',
            'total_price' => 150000,
            'tax_price' => 15000,
            'shipping_cost' => 5000,
            'summary' => ['id' => $siplahId],
            'last_synced_at' => now(),
        ], $overrides));
    }

    /** @param array<int, array<string, mixed>>|null $cookies */
    private function connectSession(User $user, ?array $cookies = null): SiplahSession
    {
        return SiplahSession::query()->create([
            'user_id' => $user->id,
            'cookies' => $cookies ?? [
                ['name' => 'api_siplah_session', 'value' => 'rahasia-sesi', 'domain' => '.tokoladang.co.id', 'path' => '/', 'secure' => true, 'http_only' => true, 'expires' => null],
                ['name' => 'XSRF-TOKEN', 'value' => 'xsrf%3Dtoken', 'domain' => 'siplah.tokoladang.co.id', 'path' => '/', 'secure' => true, 'http_only' => false, 'expires' => null],
            ],
            'status' => SiplahSession::STATUS_CONNECTED,
            'account_name' => 'Operator Uji',
            'account_email' => 'operator@example.test',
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
