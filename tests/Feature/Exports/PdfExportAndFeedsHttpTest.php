<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Exports;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\RedactionStrategy;
use Tabula\Events\TableFeedAccessed;
use Tabula\Events\TableFeedCreated;
use Tabula\Events\TableFeedRevoked;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\Governance\ExportGovernanceConfig;
use Tabula\Exports\Governance\ExportRedactionProfile;
use Tabula\Exports\Pdf\PdfBrandConfig;
use Tabula\Feeds\FeedConfig;
use Tabula\Filters\SelectFilter;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\GanttView;

final class PdfExportAndFeedsHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');
        config()->set('cache.default', 'array');
        Cache::store('array')->flush();
        config()->set('tabula.routing.export_throttle', null);
        config()->set('tabula.routing.feeds_read_throttle', null);
        config()->set('tabula.routing.feeds_manage_throttle', null);
        config()->set('tabula.feeds.driver', 'cache');
        config()->set('tabula.feeds.drivers.cache.cache_store', 'array');
        config()->set('tabula.automations.owner_active_resolver', null);
        Tabula::clearFakeFeeds();
    }

    protected function tearDown(): void
    {
        Tabula::clearFakeFeeds();
        config()->set('tabula.automations.owner_active_resolver', null);
        $this->travelBack();

        parent::tearDown();
    }

    public function test_sync_pdf_export_produces_valid_pdf_applies_paper_and_orientation_and_handles_empty_rows(): void
    {
        Order::create([
            'order_number' => 'PDF-101',
            'status' => 'paid',
            'amount_cents' => 25000,
            'notes' => 'Quarterly invoice',
            'internal_secret' => 'NEVER-SHOW-IN-PDF',
        ]);

        Route::table('/pdf-orders', PdfOrdersHttpTable::class)->name('pdf.orders');

        $this->getJson('/pdf-orders')
            ->assertOk()
            ->assertJsonPath('schema.exports.pdf.default_paper', 'a4')
            ->assertJsonPath('schema.exports.pdf.default_orientation', 'portrait')
            ->assertJsonPath('schema.exports.pdf.allow_orientation_selection', true)
            ->assertJsonPath('schema.exports.pdf.max_rows', 100);

        // Invalid paper/orientation values fail 422 validation.
        $this->postJson('/pdf-orders/export', [
            'format' => 'pdf',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'pdf_paper' => 'tabloid',
            'query' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['pdf_paper']);

        $this->postJson('/pdf-orders/export', [
            'format' => 'pdf',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'pdf_orientation' => 'diagonal',
            'query' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['pdf_orientation']);

        // Valid sync PDF export honoring pdf_paper=letter and pdf_orientation=landscape.
        $response = $this->postJson('/pdf-orders/export', [
            'format' => 'pdf',
            'scope' => 'filtered',
            'columns' => ['order_number', 'status', 'amount_cents'],
            'pdf_paper' => 'letter',
            'pdf_orientation' => 'landscape',
            'query' => ['filters' => ['status' => 'paid']],
        ])->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('.pdf"', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        $pdf = $response->streamedContent();
        $this->assertValidPdf($pdf);
        $this->assertStringContainsString('/MediaBox [0 0 792.00 612.00]', $pdf);
        $this->assertStringContainsString('ACME REPORTS', $pdf);
        $this->assertStringContainsString('INTERNAL COPY', $pdf);
        $this->assertStringContainsString('PDF-101', $pdf);
        $this->assertStringNotContainsString('NEVER-SHOW-IN-PDF', $pdf);

        // Empty filtered dataset still produces a valid single-page PDF.
        $emptyResponse = $this->postJson('/pdf-orders/export', [
            'format' => 'pdf',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'query' => ['filters' => ['status' => 'pending']],
        ])->assertOk();

        $emptyPdf = $emptyResponse->streamedContent();
        $this->assertValidPdf($emptyPdf);
        $this->assertStringNotContainsString('PDF-101', $emptyPdf);
    }

    public function test_pdf_export_enforces_max_rows_exceeded_422_and_dlp_redaction_strips_sensitive_values(): void
    {
        Order::create([
            'order_number' => 'DLP-1',
            'status' => 'paid',
            'amount_cents' => 1000,
            'notes' => 'CONFIDENTIAL-NOTE-1',
            'internal_secret' => 'TOP-SECRET-AAA',
        ]);
        Order::create([
            'order_number' => 'DLP-2',
            'status' => 'paid',
            'amount_cents' => 2000,
            'notes' => 'CONFIDENTIAL-NOTE-2',
            'internal_secret' => 'TOP-SECRET-BBB',
        ]);
        Order::create([
            'order_number' => 'DLP-3',
            'status' => 'pending',
            'amount_cents' => 3000,
            'notes' => 'CONFIDENTIAL-NOTE-3',
            'internal_secret' => 'TOP-SECRET-CCC',
        ]);

        Route::table('/pdf-cap-orders', PdfCappedAndDlpOrdersTable::class)->name('pdf.cap.orders');

        // 3 rows exceed maxRows(2) -> 422 pdf_max_rows_exceeded.
        $this->postJson('/pdf-cap-orders/export', [
            'format' => 'pdf',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'query' => [],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'pdf_max_rows_exceeded')
            ->assertJsonValidationErrors(['format']);

        // Explicitly requesting MaskedTextCell without exportUnmasked() fails 422.
        $this->postJson('/pdf-cap-orders/export', [
            'format' => 'pdf',
            'scope' => 'filtered',
            'columns' => ['order_number', 'internal_secret'],
            'query' => ['filters' => ['status' => 'paid']],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['columns']);

        // Explicitly requesting DLP-omitted column returns 422.
        $this->postJson('/pdf-cap-orders/export', [
            'format' => 'pdf',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents', 'notes'],
            'query' => ['filters' => ['status' => 'paid']],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['columns']);

        // Default column selection (empty columns) under DLP redaction profile silently omits restricted & sensitive columns.
        $response = $this->postJson('/pdf-cap-orders/export', [
            'format' => 'pdf',
            'scope' => 'filtered',
            'columns' => [],
            'query' => ['filters' => ['status' => 'paid']],
        ])->assertOk();

        $pdf = $response->streamedContent();
        $this->assertValidPdf($pdf);
        $this->assertStringContainsString('DLP-1', $pdf);
        $this->assertStringContainsString('DLP-2', $pdf);
        $this->assertStringNotContainsString('TOP-SECRET-AAA', $pdf);
        $this->assertStringNotContainsString('TOP-SECRET-BBB', $pdf);
        $this->assertStringNotContainsString('CONFIDENTIAL-NOTE-1', $pdf);
        $this->assertStringNotContainsString('CONFIDENTIAL-NOTE-2', $pdf);
    }

    public function test_queued_pdf_export_job_preserves_paper_orientation_and_serves_valid_signed_download(): void
    {
        Order::create([
            'order_number' => 'QPDF-1',
            'status' => 'paid',
            'amount_cents' => 5000,
        ]);

        Route::table('/pdf-queued-orders', PdfQueuedOrdersHttpTable::class)->name('pdf.queued.orders');

        $alice = new GenericUser(['id' => 11, 'name' => 'Alice']);
        $bob = new GenericUser(['id' => 22, 'name' => 'Bob']);

        // Confirm queued job captures pdfPaper & pdfOrientation and is serializable.
        Queue::fakeFor(function () use ($alice): void {
            $this->actingAs($alice)->postJson('/pdf-queued-orders/export', [
                'format' => 'pdf',
                'scope' => 'filtered',
                'columns' => ['order_number', 'amount_cents'],
                'pdf_paper' => 'legal',
                'pdf_orientation' => 'landscape',
                'query' => [],
            ])->assertStatus(202)
                ->assertJsonPath('mode', 'queued');

            Queue::assertPushed(GenerateTableExportJob::class, static function (GenerateTableExportJob $job): bool {
                $roundTripped = unserialize(serialize($job));

                return $roundTripped instanceof GenerateTableExportJob
                    && $roundTripped->format === 'pdf'
                    && $roundTripped->pdfPaper === 'legal'
                    && $roundTripped->pdfOrientation === 'landscape';
            });
        });

        // Execute end-to-end on sync queue and download generated PDF via signed URL.
        $init = $this->actingAs($alice)->postJson('/pdf-queued-orders/export', [
            'format' => 'pdf',
            'scope' => 'filtered',
            'columns' => ['order_number', 'amount_cents'],
            'pdf_paper' => 'legal',
            'pdf_orientation' => 'landscape',
            'query' => [],
        ])->assertStatus(202);

        $statusUrl = (string) $init->json('status_url');

        // Another user cannot access status.
        $this->actingAs($bob)->getJson($statusUrl)->assertForbidden();

        $status = $this->actingAs($alice)->getJson($statusUrl)->assertOk();
        $status->assertJsonPath('status', 'completed')
            ->assertJsonPath('processed_rows', 1);

        $downloadUrl = (string) $status->json('download_url');
        $this->assertNotEmpty($downloadUrl);

        $this->actingAs($bob)->getJson($downloadUrl)->assertForbidden();

        $download = $this->actingAs($alice)->get($downloadUrl)->assertOk();
        $this->assertSame('application/pdf', $download->headers->get('Content-Type'));
        $pdf = $download->streamedContent();
        $this->assertValidPdf($pdf);
        $this->assertStringContainsString('/MediaBox [0 0 1008.00 612.00]', $pdf);
        $this->assertStringContainsString('QPDF-1', $pdf);
    }

    public function test_stateless_ics_csv_and_json_feeds_work_without_auth_session_and_enforce_etag_304_and_redaction(): void
    {
        Event::fake([TableFeedCreated::class, TableFeedAccessed::class, TableFeedRevoked::class]);

        $longTitle = 'ORD-FEED-'.str_repeat('AlphaBetaGamma', 8);
        Order::create([
            'order_number' => $longTitle,
            'status' => 'open',
            'amount_cents' => 1500,
            'notes' => '=cmd|calc',
            'internal_secret' => 'FEED-SECRET-1',
            'ordered_at' => CarbonImmutable::parse('2026-12-24 10:00:00', 'UTC'),
            'due_at' => CarbonImmutable::parse('2026-12-24 12:00:00', 'UTC'),
        ]);
        Order::create([
            'order_number' => 'ORD-FEED-2',
            'status' => 'open',
            'amount_cents' => 2500,
            'notes' => '+SUM(1,2)',
            'internal_secret' => 'FEED-SECRET-2',
            'ordered_at' => CarbonImmutable::parse('2026-12-25 09:00:00', 'UTC'),
            'due_at' => CarbonImmutable::parse('2026-12-25 11:00:00', 'UTC'),
        ]);
        Order::create([
            'order_number' => 'ORD-FEED-3',
            'status' => 'open',
            'amount_cents' => 3500,
            'notes' => 'Truncated row',
            'internal_secret' => 'FEED-SECRET-3',
            'ordered_at' => CarbonImmutable::parse('2026-12-26 09:00:00', 'UTC'),
            'due_at' => CarbonImmutable::parse('2026-12-26 11:00:00', 'UTC'),
        ]);

        // Register inside ['web', 'auth'] to prove stateless feed polling excludes host auth/session/CSRF middleware.
        Route::middleware(['web', 'auth'])->group(function (): void {
            Route::table('/feed-orders', FeedOrdersHttpTable::class)->name('feed.orders');
            Route::table('/feed-gantt', FeedGanttOrdersHttpTable::class)->name('feed.gantt');
            Route::table('/feed-no-cal', FeedNoCalendarOrdersHttpTable::class)->name('feed.nocal');
        });

        $alice = new GenericUser(['id' => 101, 'name' => 'Alice']);

        // Unauthenticated cannot manage feeds.
        $this->getJson('/feed-orders/feeds')->assertUnauthorized();

        // Attempting to create a feed with sensitive/masked column fails 422.
        $this->actingAs($alice)->postJson('/feed-orders/feeds', [
            'name' => 'Leak Attempt',
            'format' => 'csv',
            'columns' => ['order_number', 'internal_secret'],
        ])->assertStatus(422)->assertJsonValidationErrors(['columns']);

        // Attempting to create an .ics feed on a table without CalendarView/GanttView/calendar() fails 422.
        $this->actingAs($alice)->postJson('/feed-no-cal/feeds', [
            'name' => 'Bad ICS',
            'format' => 'ics',
        ])->assertStatus(422)->assertJsonValidationErrors(['format']);

        // Mint ICS, CSV, and JSON feeds.
        $icsCreated = $this->actingAs($alice)->postJson('/feed-orders/feeds', [
            'name' => 'Delivery Calendar',
            'format' => 'ics',
            'ttl_days' => 30,
            'columns' => ['order_number', 'notes'],
            'query' => ['filters' => ['status' => 'open']],
        ])->assertStatus(201);

        $icsUrl = (string) $icsCreated->json('feed_url');
        $this->assertStringStartsWith('webcal://', (string) $icsCreated->json('webcal_url'));
        $this->assertArrayNotHasKey('token_hash', (array) $icsCreated->json('feed'));

        $csvCreated = $this->actingAs($alice)->postJson('/feed-orders/feeds', [
            'name' => 'Open CSV',
            'format' => 'csv',
            'columns' => ['order_number', 'notes'],
            'query' => ['filters' => ['status' => 'open']],
        ])->assertStatus(201);

        $csvUrl = (string) $csvCreated->json('feed_url');
        $this->assertArrayNotHasKey('webcal_url', $csvCreated->json());
        $this->assertArrayNotHasKey('token_hash', (array) $csvCreated->json('feed'));

        $jsonCreated = $this->actingAs($alice)->postJson('/feed-orders/feeds', [
            'name' => 'Open JSON',
            'format' => 'json',
            'columns' => ['order_number', 'notes'],
            'query' => ['filters' => ['status' => 'open']],
        ])->assertStatus(201);

        $jsonUrl = (string) $jsonCreated->json('feed_url');
        $this->assertArrayNotHasKey('webcal_url', $jsonCreated->json());
        $this->assertArrayNotHasKey('token_hash', (array) $jsonCreated->json('feed'));

        // List endpoint never leaks token_hash or raw token URLs.
        $listed = $this->actingAs($alice)->getJson('/feed-orders/feeds')->assertOk();
        $listedJson = json_encode($listed->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('token_hash', $listedJson);
        $this->assertStringNotContainsString(basename(parse_url($csvUrl, PHP_URL_PATH) ?? ''), $listedJson);
        $this->assertCount(3, $listed->json('feeds'));

        // Clear auth completely so subsequent GETs prove stateless unauthenticated access.
        $this->app['auth']->forgetGuards();

        // 1. ICS feed: CRLF, 75-octet folding, max_rows=2, security headers, ETag 304.
        $icsRes = $this->get($icsUrl)->assertOk();
        $this->assertSame('text/calendar; charset=UTF-8', $icsRes->headers->get('Content-Type'));
        $this->assertSame('nosniff', $icsRes->headers->get('X-Content-Type-Options'));
        $this->assertSame('noindex, nofollow', $icsRes->headers->get('X-Robots-Tag'));
        $this->assertSame('no-referrer', $icsRes->headers->get('Referrer-Policy'));
        $icsEtag = (string) $icsRes->headers->get('ETag');
        $this->assertStringStartsWith('W/"', $icsEtag);

        $icsBody = (string) $icsRes->getContent();
        $this->assertStringNotContainsString("\n", str_replace("\r\n", '', $icsBody));
        $this->assertStringNotContainsString("\r", str_replace("\r\n", '', $icsBody));
        $this->assertSame(2, substr_count($icsBody, "BEGIN:VEVENT\r\n"));
        $this->assertStringNotContainsString('FEED-SECRET-', $icsBody);
        foreach (explode("\r\n", rtrim($icsBody, "\r\n")) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line), "ICS line exceeded 75 octets: {$line}");
        }

        // Conditional ETag returns 304 with empty body.
        $this->withHeader('If-None-Match', $icsEtag)
            ->get($icsUrl)
            ->assertStatus(304)
            ->assertHeader('ETag', $icsEtag);
        $this->flushHeaders();

        // 2. CSV feed: formula neutralization, BOM, max_rows=2, no secret leak.
        $csvRes = $this->get($csvUrl)->assertOk();
        $this->assertSame('text/csv; charset=UTF-8', $csvRes->headers->get('Content-Type'));
        $csvBody = (string) $csvRes->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csvBody);
        $this->assertStringContainsString("'=cmd|calc", $csvBody);
        $this->assertStringContainsString("'+SUM(1,2)", $csvBody);
        $this->assertStringNotContainsString('ORD-FEED-3', $csvBody);
        $this->assertStringNotContainsString('FEED-SECRET-', $csvBody);

        // 3. JSON feed: structured envelope and ?shape=flat.
        $envelopeRes = $this->get($jsonUrl)->assertOk();
        $this->assertSame('application/json; charset=UTF-8', $envelopeRes->headers->get('Content-Type'));
        $envelopeRes->assertJsonPath('feed.table', 'feed_orders_http')
            ->assertJsonPath('feed.row_count', 2)
            ->assertJsonPath('feed.truncated', true)
            ->assertJsonCount(2, 'data');
        $this->assertStringNotContainsString('FEED-SECRET-', (string) $envelopeRes->getContent());

        $flatRes = $this->get($jsonUrl.'?shape=flat')->assertOk();
        $flatData = $flatRes->json();
        $this->assertIsList($flatData);
        $this->assertCount(2, $flatData);
        $this->assertArrayHasKey('order_number', $flatData[0]);

        // 4. GanttView getters auto-wire .ics feeds cleanly.
        $ganttFeed = $this->actingAs($alice)->postJson('/feed-gantt/feeds', [
            'name' => 'Gantt ICS',
            'format' => 'ics',
        ])->assertStatus(201);
        $this->app['auth']->forgetGuards();
        $ganttRes = $this->get((string) $ganttFeed->json('feed_url'))->assertOk();
        $this->assertSame(2, substr_count((string) $ganttRes->getContent(), "BEGIN:VEVENT\r\n"));

        Event::assertDispatched(TableFeedCreated::class);
        Event::assertDispatched(TableFeedAccessed::class, static fn (TableFeedAccessed $e): bool => $e->notModified === true);
    }

    public function test_feed_returns_410_after_revoke_or_expire_403_for_inactive_owner_and_404_for_wrong_table_or_format(): void
    {
        Order::create([
            'order_number' => 'LIFE-1',
            'status' => 'open',
            'amount_cents' => 1000,
        ]);

        Route::table('/feed-alpha', FeedOrdersHttpTable::class)->name('feed.alpha');
        Route::table('/feed-beta', FeedSecondaryOrdersHttpTable::class)->name('feed.beta');

        $alice = new GenericUser(['id' => 201, 'name' => 'Alice']);

        $created = $this->actingAs($alice)->postJson('/feed-alpha/feeds', [
            'name' => 'Alpha CSV',
            'format' => 'csv',
            'ttl_days' => 10,
            'columns' => ['order_number'],
        ])->assertStatus(201);

        $feedId = (string) $created->json('feed.id');
        $alphaUrl = (string) $created->json('feed_url');
        $path = (string) parse_url($alphaUrl, PHP_URL_PATH);
        $tokenWithExt = basename($path);
        $rawToken = pathinfo($tokenWithExt, PATHINFO_FILENAME);

        $this->app['auth']->forgetGuards();

        // Wrong table/route -> 404 feed_not_found.
        $this->get("/feed-beta/feeds/{$tokenWithExt}")
            ->assertStatus(404)
            ->assertJsonPath('code', 'feed_not_found');

        // Wrong format -> 404 feed_not_found.
        $this->get("/feed-alpha/feeds/{$rawToken}.json")
            ->assertStatus(404)
            ->assertJsonPath('code', 'feed_not_found');

        // Unknown valid-format token -> 404 feed_not_found.
        $this->get('/feed-alpha/feeds/tb_fd_'.str_repeat('a', 48).'.csv')
            ->assertStatus(404)
            ->assertJsonPath('code', 'feed_not_found');

        // Inactive owner -> 403 feed_owner_inactive.
        config()->set('tabula.automations.owner_active_resolver', static fn (string $ownerId): bool => $ownerId !== 'user:201');
        $this->get($alphaUrl)
            ->assertStatus(403)
            ->assertJsonPath('code', 'feed_owner_inactive');

        // Active owner restores access, then revoke -> 410 feed_revoked.
        config()->set('tabula.automations.owner_active_resolver', null);
        $this->get($alphaUrl)->assertOk();

        $this->actingAs($alice)->deleteJson("/feed-alpha/feeds/{$feedId}")
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('id', $feedId);

        $this->app['auth']->forgetGuards();
        $this->get($alphaUrl)
            ->assertStatus(410)
            ->assertJsonPath('code', 'feed_revoked')
            ->assertHeader('Cache-Control', 'no-store, private');

        // Expiry -> 410 feed_expired.
        $expiring = $this->actingAs($alice)->postJson('/feed-alpha/feeds', [
            'name' => 'Short Feed',
            'format' => 'csv',
            'ttl_days' => 2,
            'columns' => ['order_number'],
        ])->assertStatus(201);
        $expiringUrl = (string) $expiring->json('feed_url');

        $this->travel(3)->days();
        $this->app['auth']->forgetGuards();
        $this->get($expiringUrl)
            ->assertStatus(410)
            ->assertJsonPath('code', 'feed_expired');
    }

    public function test_tabula_prune_removes_aged_feeds_and_honors_dry_run_on_database_driver(): void
    {
        Schema::dropIfExists('tabula_data_feeds');
        $migration = require dirname(__DIR__, 3).'/database/migrations/create_tabula_data_feeds_table.php.stub';
        $migration->up();

        config()->set('tabula.feeds.driver', 'database');
        config()->set('tabula.feeds.prune_after_days', 30);

        $now = CarbonImmutable::now('UTC');
        $activeId = (string) Str::ulid();
        $recentExpiredId = (string) Str::ulid();
        $agedExpiredId = (string) Str::ulid();
        $agedRevokedId = (string) Str::ulid();

        $insert = static function (string $id, CarbonImmutable $expiresAt, ?CarbonImmutable $revokedAt) use ($now): void {
            $raw = 'tb_fd_'.bin2hex(random_bytes(24));
            DB::table('tabula_data_feeds')->insert([
                'id' => $id,
                'table_name' => 'feed_orders_http',
                'table_class' => FeedOrdersHttpTable::class,
                'route_name_prefix' => 'feed.orders',
                'route_params' => json_encode([], JSON_THROW_ON_ERROR),
                'tenant_scope' => null,
                'owner_id' => 'user:1',
                'name' => "Feed {$id}",
                'format' => 'csv',
                'token_hash' => hash('sha256', $raw),
                'token_prefix' => substr($raw, 0, 14),
                'query_state' => json_encode([], JSON_THROW_ON_ERROR),
                'columns' => json_encode(['order_number'], JSON_THROW_ON_ERROR),
                'max_rows' => 100,
                'expires_at' => $expiresAt->toDateTimeString(),
                'revoked_at' => $revokedAt?->toDateTimeString(),
                'created_at' => $now->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]);
        };

        $insert($activeId, $now->addDays(30), null);
        $insert($recentExpiredId, $now->subDays(5), null);
        $insert($agedExpiredId, $now->subDays(45), null);
        $insert($agedRevokedId, $now->addDays(10), $now->subDays(45));

        $this->assertSame(4, DB::table('tabula_data_feeds')->count());

        // --dry-run must report count without deleting any rows.
        $dryExit = Artisan::call('tabula:prune', ['--dry-run' => true]);
        $this->assertSame(0, $dryExit);
        $this->assertStringContainsString('2 feed(s)', Artisan::output());
        $this->assertSame(4, DB::table('tabula_data_feeds')->count());

        // Real run deletes aged expired and aged revoked only.
        $exit = Artisan::call('tabula:prune');
        $this->assertSame(0, $exit);
        $remainingIds = DB::table('tabula_data_feeds')->pluck('id')->all();
        $this->assertCount(2, $remainingIds);
        $this->assertContains($activeId, $remainingIds);
        $this->assertContains($recentExpiredId, $remainingIds);
        $this->assertNotContains($agedExpiredId, $remainingIds);
        $this->assertNotContains($agedRevokedId, $remainingIds);
    }

    private function assertValidPdf(string $bytes): void
    {
        $this->assertStringStartsWith('%PDF-1.4', $bytes);
        $this->assertStringContainsString("\nxref\n", $bytes);
        $this->assertStringContainsString('startxref', $bytes);
        $this->assertStringEndsWith("%%EOF\n", $bytes);
    }
}

final class PdfOrdersHttpTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            MoneyColumn::make('amount_cents', 'Amount'),
            Column::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options([
                'paid' => 'Paid',
                'pending' => 'Pending',
            ]),
        ];
    }

    public function summaries(): array
    {
        return [
            Sum::make('amount_cents')->label('Total Amount'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'pdf'])
            ->mode(ExecutionMode::Sync)
            ->watermark('INTERNAL COPY')
            ->pdf(
                PdfBrandConfig::make()
                    ->brandName('Acme Reports')
                    ->paper('a4')
                    ->orientation('portrait')
                    ->allowOrientationSelection(true)
                    ->maxRows(100)
                    ->includeActiveFilters(true)
                    ->includeSummaries(true),
            );
    }
}

final class PdfCappedAndDlpOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount'),
            TextColumn::make('notes', 'Notes'),
            Column::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options([
                'paid' => 'Paid',
                'pending' => 'Pending',
            ]),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['pdf'])
            ->mode(ExecutionMode::Sync)
            ->pdf(
                PdfBrandConfig::make()
                    ->maxRows(2)
                    ->includeSummaries(true),
            )
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('pdf_safe')
                            ->label('PDF Safe')
                            ->columns([
                                'notes' => RedactionStrategy::Omit,
                                'internal_secret' => RedactionStrategy::Omit,
                            ]),
                    ])
                    ->resolveRedactionProfile(static fn (): string => 'pdf_safe'),
            );
    }
}

final class PdfQueuedOrdersHttpTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            MoneyColumn::make('amount_cents', 'Amount'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['pdf'])
            ->mode(ExecutionMode::Queued)
            ->pdf(
                PdfBrandConfig::make()
                    ->allowOrientationSelection(true),
            );
    }
}

final class FeedOrdersHttpTable extends AbstractTable
{
    public function name(): string
    {
        return 'feed_orders_http';
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function configure(TableConfig $config): void
    {
        $config->feeds(
            FeedConfig::make(['ics', 'csv', 'json'])
                ->maxRows(2)
                ->cacheTtlSeconds(120),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
            TextColumn::make('notes', 'Notes'),
            Column::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options([
                'open' => 'Open',
                'paid' => 'Paid',
            ]),
        ];
    }

    public function viewModes(): array
    {
        return [
            CalendarView::make()
                ->dateColumn('ordered_at')
                ->endDateColumn('due_at')
                ->titleColumn('order_number')
                ->toneColumn('status'),
        ];
    }
}

final class FeedSecondaryOrdersHttpTable extends AbstractTable
{
    public function name(): string
    {
        return 'feed_secondary_orders_http';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->feeds(FeedConfig::make(['csv', 'json']));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class FeedGanttOrdersHttpTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function configure(TableConfig $config): void
    {
        $config->feeds(FeedConfig::make(['ics'])->maxRows(2));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }

    public function viewModes(): array
    {
        return [
            GanttView::make()
                ->startDateColumn('ordered_at')
                ->endDateColumn('due_at')
                ->titleColumn('order_number')
                ->subtitleColumn('status'),
        ];
    }
}

final class FeedNoCalendarOrdersHttpTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->feeds(FeedConfig::make(['ics', 'csv']));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}
