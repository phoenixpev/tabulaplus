<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Attachments;

use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tabula\AbstractTable;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\DryRun\DryRunConfig;
use Tabula\Ai\AiBatchEditStager;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiDiagnosticValueRedactor;
use Tabula\Ai\AiPrefillSchemaBuilder;
use Tabula\Ai\AiRowDrillDownResolver;
use Tabula\Ai\AiRowPinResolver;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiBatchEditDriverResponse;
use Tabula\Ai\DTO\AiRowDrillDownRule;
use Tabula\Ai\DTO\AiRowPinRule;
use Tabula\Attachments\AttachmentRecord;
use Tabula\Attachments\AttachmentService;
use Tabula\Columns\AttachmentColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Details\RowDetail;
use Tabula\Enums\AttachmentScanStatus;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\RedactionStrategy;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Events\TableAttachmentQuarantined;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\Governance\ExportRedactionPlan;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\RowLockManager;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\TestCase;
use ZipArchive;

final class TableAttachmentSecurityAndEmbedTest extends TestCase
{
    private const string PNG_1X1_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();

        Schema::create('sec_att_orders', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id')->default(1);
            $table->string('order_number');
            $table->text('docs')->nullable();
            $table->text('public_docs')->nullable();
            $table->text('secret_docs')->nullable();
            $table->timestamps();
        });

        Schema::create('sec_att_docs', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->string('original_name');
            $table->string('extension')->nullable();
            $table->string('mime_type');
            $table->unsignedBigInteger('size_bytes');
            $table->string('disk')->default('private');
            $table->string('storage_path');
            $table->string('scan_status')->default('clean');
            $table->timestamps();
        });

        Storage::fake('private');
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_signed_urls_reject_expiry_tampering_and_cross_actor_replay(): void
    {
        $userA = $this->makeUser(1, 'Alice');
        $userB = $this->makeUser(2, 'Bob');
        $order = SecAttOrder::create(['owner_id' => 1, 'order_number' => 'SEC-1']);

        Route::table('/sec-orders', SecAttachmentOrdersTable::class)->name('sec_orders');
        Route::getRoutes()->refreshNameLookups();

        $listRes = $this->actingAs($userA)->getJson('/sec-orders')->assertOk();
        $rowKey = (string) $listRes->json('data.0._key');

        $pngBytes = base64_decode(self::PNG_1X1_BASE64, true);
        $this->assertIsString($pngBytes);
        $file = UploadedFile::fake()->createWithContent('photo.png', $pngBytes);

        $upRes = $this->actingAs($userA)
            ->post("/sec-orders/attachments/{$rowKey}/docs", ['file' => $file], ['Accept' => 'application/json'])
            ->assertCreated();

        $previewUrl = (string) $upRes->json('uploaded.0.preview_url');
        $downloadUrl = (string) $upRes->json('uploaded.0.download_url');
        $thumbUrl = (string) $upRes->json('uploaded.0.thumbnail_url');

        // 1. Cross-user replay of signed URLs fails 403 actor_sig mismatch!
        $this->actingAs($userB)->get($previewUrl)->assertStatus(403);
        $this->actingAs($userB)->get($downloadUrl)->assertStatus(403);
        $this->actingAs($userB)->get($thumbUrl)->assertStatus(403);

        // 2. Tampered query string (?embed=1 or tampered actor_sig) fails 403!
        $this->actingAs($userA)->get($previewUrl.'&embed=1')->assertStatus(403);
        $tamperedSig = preg_replace('/signature=[a-f0-9]+/i', 'signature=0000000', $previewUrl);
        $this->actingAs($userA)->get((string) $tamperedSig)->assertStatus(403);

        // 3. Tampered rowKey returns 403
        $this->actingAs($userA)
            ->getJson('/sec-orders/attachments/tb1_tampered_key/docs')
            ->assertStatus(403);

        // 4. Expired URL returns 403
        Carbon::setTestNow(Carbon::now()->addSeconds(400));
        $this->actingAs($userA)->get($previewUrl)->assertStatus(403);
    }

    public function test_active_content_svg_html_is_rejected_by_default_and_sandbox_downloaded_when_opted_in(): void
    {
        $user = $this->makeUser(1, 'Alice');
        SecAttOrder::create(['owner_id' => 1, 'order_number' => 'XSS-1']);

        Route::table('/xss-orders', ActiveContentSvgOptInTable::class)->name('xss_orders');
        Route::table('/default-xss-orders', SecAttachmentOrdersTable::class)->name('default_xss_orders');
        Route::getRoutes()->refreshNameLookups();

        // 1. Default allowlist rejects HTML & SVG uploads with 422 attachment_mime_rejected
        $defaultRes = $this->actingAs($user)->getJson('/default-xss-orders')->assertOk();
        $defaultRowKey = (string) $defaultRes->json('data.0._key');

        $htmlFile = UploadedFile::fake()->createWithContent('evil.pdf', '<html><script>alert(1)</script></html>');
        $this->actingAs($user)
            ->post("/default-xss-orders/attachments/{$defaultRowKey}/docs", ['file' => $htmlFile], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'attachment_mime_rejected');

        // 2. Explicitly opted-in SVG stores safely, marks can_preview=false + generic, and /download or /preview forces attachment+CSP sandbox+nosniff
        $xssRes = $this->actingAs($user)->getJson('/xss-orders')->assertOk();
        $rowKey = (string) $xssRes->json('data.0._key');

        $svgFile = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $upRes = $this->actingAs($user)
            ->post("/xss-orders/attachments/{$rowKey}/docs", ['file' => $svgFile], ['Accept' => 'application/json'])
            ->assertCreated();

        $item = $upRes->json('uploaded.0');
        $this->assertFalse($item['can_preview']);
        $this->assertTrue($item['can_download']);
        $this->assertSame('generic', $item['preview_kind']);
        $this->assertNull($item['thumbnail_url']);

        // Even hitting the signed preview route directly with crafted preview URL or download URL enforces attachment + CSP sandbox!
        $registry = $this->app->make(TableRouteRegistry::class);
        $table = $this->app->make(ActiveContentSvgOptInTable::class)->forRoutePrefix('xss_orders');
        $config = $table->resolveConfig();
        $req = Request::create('/xss-orders');
        $req->setUserResolver(static fn () => $user);

        $craftedPreview = $registry->buildSignedAttachmentUrl($table, $config, $req, 'docs', $rowKey, (string) $item['id'], 'preview', 300);
        $this->assertNotNull($craftedPreview);

        $previewRes = $this->actingAs($user)->get($craftedPreview)->assertOk();
        $this->assertStringContainsString('attachment', (string) $previewRes->headers->get('Content-Disposition'));
        $this->assertSame("default-src 'none'; sandbox", $previewRes->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $previewRes->headers->get('X-Content-Type-Options'));
    }

    public function test_malware_scanner_quarantine_and_strict_423_gates(): void
    {
        $user = $this->makeUser(1, 'Alice');
        $order = SecAttOrder::create(['owner_id' => 1, 'order_number' => 'SCAN-1']);

        Route::table('/scan-strict-orders', StrictScanOrdersTable::class)->name('scan_strict');
        Route::table('/scan-keep-orders', QuarantineRetainOrdersTable::class)->name('scan_keep');
        Route::table('/scan-lenient-orders', NonStrictPendingOrdersTable::class)->name('scan_lenient');
        Route::getRoutes()->refreshNameLookups();

        $fakeScanner = Tabula::fakeAttachmentScanner()
            ->quarantineFilename('virus.pdf', 'Eicar-Test-Signature')
            ->pendingFilename('slow.pdf')
            ->failFilename('broken.pdf', 'Scanner offline');

        Event::fake([TableAttachmentQuarantined::class]);

        // 1. Default deleteQuarantinedOnUpload(true): virus rejected 422 attachment_quarantined and never persisted
        $strictList = $this->actingAs($user)->getJson('/scan-strict-orders')->assertOk();
        $strictRowKey = (string) $strictList->json('data.0._key');

        $virusFile = UploadedFile::fake()->createWithContent('virus.pdf', "%PDF-1.4\nvirus\n%%EOF");
        $this->actingAs($user)
            ->post("/scan-strict-orders/attachments/{$strictRowKey}/docs", ['file' => $virusFile], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'attachment_quarantined');

        Event::assertDispatched(TableAttachmentQuarantined::class);
        $this->assertSame([], json_decode((string) $order->fresh()?->docs, true) ?? []);

        // 2. Scanner error in strict mode fails 422 attachment_scan_failed
        $brokenFile = UploadedFile::fake()->createWithContent('broken.pdf', "%PDF-1.4\nbroken\n%%EOF");
        $this->actingAs($user)
            ->post("/scan-strict-orders/attachments/{$strictRowKey}/docs", ['file' => $brokenFile], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'attachment_scan_failed');

        // 3. Pending upload stored with pending status, then preview & download fail closed 423 attachment_scan_pending
        $pendingFile = UploadedFile::fake()->createWithContent('slow.pdf', "%PDF-1.4\nslow\n%%EOF");
        $pendUp = $this->actingAs($user)
            ->post("/scan-strict-orders/attachments/{$strictRowKey}/docs", ['file' => $pendingFile], ['Accept' => 'application/json'])
            ->assertCreated();

        $pendId = (string) $pendUp->json('uploaded.0.id');
        $this->assertSame('pending', $pendUp->json('uploaded.0.scan_status'));
        $this->assertFalse($pendUp->json('uploaded.0.can_preview'));
        $this->assertFalse($pendUp->json('uploaded.0.can_download'));

        $registry = $this->app->make(TableRouteRegistry::class);
        $strictTable = $this->app->make(StrictScanOrdersTable::class)->forRoutePrefix('scan_strict');
        $authReq = Request::create('/scan-strict-orders');
        $authReq->setUserResolver(static fn () => $user);

        $pendPreviewUrl = $registry->buildSignedAttachmentUrl($strictTable, $strictTable->resolveConfig(), $authReq, 'docs', $strictRowKey, $pendId, 'preview', 300);
        $this->assertNotNull($pendPreviewUrl);
        $this->actingAs($user)->get($pendPreviewUrl)->assertStatus(423)->assertJsonPath('code', 'attachment_scan_pending');

        // 4. Non-strict mode allows download of pending file (forced Content-Disposition: attachment)
        $lenientList = $this->actingAs($user)->getJson('/scan-lenient-orders')->assertOk();
        $lenientRowKey = (string) $lenientList->json('data.0._key');
        $lenientTable = $this->app->make(NonStrictPendingOrdersTable::class)->forRoutePrefix('scan_lenient');
        $lenientDlUrl = $registry->buildSignedAttachmentUrl($lenientTable, $lenientTable->resolveConfig(), $authReq, 'docs', $lenientRowKey, $pendId, 'download', 300);
        $this->assertNotNull($lenientDlUrl);
        $this->actingAs($user)->get($lenientDlUrl)->assertOk();

        // 5. deleteQuarantinedOnUpload(false) retains quarantined item cleanly but blocks preview & download with 423 attachment_quarantined
        $keepList = $this->actingAs($user)->getJson('/scan-keep-orders')->assertOk();
        $keepRowKey = (string) $keepList->json('data.0._key');
        $virusRetain = UploadedFile::fake()->createWithContent('virus.pdf', "%PDF-1.4\nvirus2\n%%EOF");
        $keepUp = $this->actingAs($user)
            ->post("/scan-keep-orders/attachments/{$keepRowKey}/docs", ['file' => $virusRetain], ['Accept' => 'application/json'])
            ->assertCreated();

        $quarId = (string) $keepUp->json('uploaded.0.id');
        $this->assertSame('quarantined', $keepUp->json('uploaded.0.scan_status'));
        $keepTable = $this->app->make(QuarantineRetainOrdersTable::class)->forRoutePrefix('scan_keep');
        $quarDlUrl = $registry->buildSignedAttachmentUrl($keepTable, $keepTable->resolveConfig(), $authReq, 'docs', $keepRowKey, $quarId, 'download', 300);
        $this->assertNotNull($quarDlUrl);
        $this->actingAs($user)->get($quarDlUrl)->assertStatus(423)->assertJsonPath('code', 'attachment_quarantined');
    }

    public function test_policy_precedence_row_lock_423_and_idempotency_file_hashing(): void
    {
        $owner = $this->makeUser(1, 'Owner');
        $other = $this->makeUser(2, 'Other');
        $order = SecAttOrder::create(['owner_id' => 1, 'order_number' => 'LOCK-1']);

        Gate::policy(SecAttOrder::class, SecAttOrderPolicy::class);
        Route::table('/policy-orders', PolicyLockedIdempotentTable::class)->name('policy_orders');
        Route::getRoutes()->refreshNameLookups();

        // Owner sees upload & delete enabled by ModelPolicy
        $ownerList = $this->actingAs($owner)->getJson('/policy-orders')->assertOk();
        $rowKeyOwner = (string) $ownerList->json('data.0._key');
        $this->assertTrue($ownerList->json('data.0.cells.docs.can_upload'));

        // Non-owner cannot upload on owner's row (403), EXCEPT public_docs overrides via authorizeUpload closure precedence!
        $otherList = $this->actingAs($other)->getJson('/policy-orders')->assertOk();
        $rowKeyOther = (string) $otherList->json('data.0._key');
        $this->assertFalse($otherList->json('data.0.cells.docs.can_upload'));
        $this->assertTrue($otherList->json('data.0.cells.public_docs.can_upload'));

        $fileA = UploadedFile::fake()->createWithContent('doc-a.pdf', "%PDF-1.4\nFileA\n%%EOF");
        $this->actingAs($other)
            ->post("/policy-orders/attachments/{$rowKeyOther}/docs", ['file' => $fileA], ['Accept' => 'application/json'])
            ->assertStatus(403);

        // Idempotency replay with same file returns cached 201 Idempotent-Replayed, whereas DIFFERENT file fails 422 idempotency_key_reused!
        $up1 = $this->actingAs($owner)
            ->post("/policy-orders/attachments/{$rowKeyOwner}/docs", ['file' => $fileA], [
                'Accept' => 'application/json',
                'Idempotency-Key' => 'idem-att-1',
            ])
            ->assertCreated();
        $itemId = (string) $up1->json('uploaded.0.id');

        $upReplay = $this->actingAs($owner)
            ->post("/policy-orders/attachments/{$rowKeyOwner}/docs", ['file' => UploadedFile::fake()->createWithContent('doc-a.pdf', "%PDF-1.4\nFileA\n%%EOF")], [
                'Accept' => 'application/json',
                'Idempotency-Key' => 'idem-att-1',
            ])
            ->assertCreated();
        $upReplay->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(1, $upReplay->json('cell_value.count'));

        $fileB = UploadedFile::fake()->createWithContent('doc-b.pdf', "%PDF-1.4\nFileB-Different\n%%EOF");
        $this->actingAs($owner)
            ->post("/policy-orders/attachments/{$rowKeyOwner}/docs", ['file' => $fileB], [
                'Accept' => 'application/json',
                'Idempotency-Key' => 'idem-att-1',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'idempotency_key_reused');

        // RowLockManager active lock by Owner blocks Other user on public_docs upload & delete with 423 attachment_row_locked!
        $lockManager = $this->app->make(RowLockManager::class);
        $lockReq = Request::create('/policy-orders');
        $lockReq->setUserResolver(static fn () => $owner);
        $lockResult = $lockManager->acquire('policy_att_orders', $order->id, $lockReq, 60, true);
        $this->assertSame('acquired', $lockResult['status']);

        $this->actingAs($other)
            ->post("/policy-orders/attachments/{$rowKeyOther}/public_docs", ['file' => $fileB], ['Accept' => 'application/json'])
            ->assertStatus(423)
            ->assertJsonPath('code', 'attachment_row_locked')
            ->assertJsonPath('locked_by.name', 'Owner')
            ->assertJsonPath('row._key', $rowKeyOther);

        // Put an item in public_docs cleanly as Owner, then check Other gets 423 attachment_row_locked on DELETE too
        $pubUp = $this->actingAs($owner)
            ->post("/policy-orders/attachments/{$rowKeyOwner}/public_docs", ['file' => $fileB], ['Accept' => 'application/json'])
            ->assertCreated();
        $pubId = (string) $pubUp->json('uploaded.0.id');

        $this->actingAs($other)
            ->deleteJson("/policy-orders/attachments/{$rowKeyOther}/public_docs/{$pubId}")
            ->assertStatus(423)
            ->assertJsonPath('code', 'attachment_row_locked')
            ->assertJsonPath('locked_by.name', 'Owner');

        // Lock holder (Owner) can delete cleanly
        $this->actingAs($owner)
            ->deleteJson("/policy-orders/attachments/{$rowKeyOwner}/docs/{$itemId}")
            ->assertOk()
            ->assertJsonPath('cell_value.count', 0);
    }

    public function test_public_embed_hardening_and_response_cache_actor_isolation_and_ttl_clamp(): void
    {
        $owner = $this->makeUser(1, 'Owner');
        $other = $this->makeUser(2, 'Other');
        $order = SecAttOrder::create(['owner_id' => 1, 'order_number' => 'EMB-1']);

        Route::table('/embed-att-orders', PublicEmbedAndCacheTable::class)->name('embed_att');
        Route::getRoutes()->refreshNameLookups();

        $pngBytes = base64_decode(self::PNG_1X1_BASE64, true);
        $this->assertIsString($pngBytes);

        // Seed files across 3 columns: docs (default strip), public_docs (allowPublicEmbedPreview), secret_docs (sensitive)
        $list = $this->actingAs($owner)->getJson('/embed-att-orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');

        foreach (['docs', 'public_docs', 'secret_docs'] as $col) {
            $file = UploadedFile::fake()->createWithContent("{$col}.png", $pngBytes);
            $this->actingAs($owner)
                ->post("/embed-att-orders/attachments/{$rowKey}/{$col}", ['file' => $file], ['Accept' => 'application/json'])
                ->assertCreated();
        }

        // 1. Public Embed check as guest!
        $registry = $this->app->make(TableRouteRegistry::class);
        $table = $this->app->make(PublicEmbedAndCacheTable::class)->forRoutePrefix('embed_att');
        $embedUrl = $registry->embedSignedUrl($table, $table->resolveConfig());
        $this->assertNotNull($embedUrl);

        $embedRes = $this->getJson((string) $embedUrl)->assertOk();
        $embedRes->assertJsonPath('schema.capabilities.attachments', true)
            ->assertJsonPath('schema.capabilities.attachments_upload', false)
            ->assertJsonPath('schema.capabilities.attachments_delete', false)
            ->assertJsonPath('endpoints.attachments', null)
            ->assertJsonPath('endpoints.attachments_upload', null)
            ->assertJsonPath('endpoints.attachments_delete', null);

        // Sensitive column is completely omitted even if it declared allowPublicEmbedPreview(true)
        $embedCols = collect($embedRes->json('schema.columns'))->pluck('key')->all();
        $this->assertNotContains('secret_docs', $embedCols);
        $this->assertArrayNotHasKey('secret_docs', $embedRes->json('data.0.cells'));

        // Default column ('docs') strips thumbnail_url / preview_url / download_url / upload / delete
        $defaultItem = $embedRes->json('data.0.cells.docs.items.0');
        $this->assertNull($defaultItem['thumbnail_url']);
        $this->assertNull($defaultItem['preview_url']);
        $this->assertNull($defaultItem['download_url']);
        $this->assertFalse($defaultItem['can_preview']);
        $this->assertFalse($defaultItem['can_download']);

        // Opted-in non-sensitive column ('public_docs') gets signed embed=1 preview/thumbnail URLs readable by guest!
        $pubCell = $embedRes->json('data.0.cells.public_docs');
        $this->assertFalse($pubCell['can_upload']);
        $this->assertFalse($pubCell['can_delete']);
        $pubThumbUrl = (string) $pubCell['items'][0]['thumbnail_url'];
        $pubPreviewUrl = (string) $pubCell['items'][0]['preview_url'];
        $this->assertStringContainsString('embed=1', $pubThumbUrl);
        $this->assertStringContainsString('embed=1', $pubPreviewUrl);
        $this->get($pubThumbUrl)->assertOk();
        $this->get($pubPreviewUrl)->assertOk();

        // Manually crafted embed=1 URL for non-opted-in 'docs' column returns 403 Forbidden!
        $docsItemId = (string) $embedRes->json('data.0.cells.docs.items.0.id');
        $embedRowKey = (string) $embedRes->json('data.0._key');
        $guestReq = Request::create('/embed-att-orders');
        $forgedEmbedDocs = $registry->buildSignedAttachmentUrl($table, $table->resolveConfig(), $guestReq, 'docs', $embedRowKey, $docsItemId, 'preview', 120, isEmbed: true);
        $this->assertNotNull($forgedEmbedDocs);
        $this->get($forgedEmbedDocs)->assertStatus(403);

        // 2. Response cache enforces per-actor isolation even when varyByUser: false, AND clamps TTL <= half signedUrlTtlSeconds (60s for 120s)!
        Cache::flush();
        $resOwner = $this->actingAs($owner)->getJson('/embed-att-orders')->assertOk();
        $resOther = $this->actingAs($other)->getJson('/embed-att-orders')->assertOk();

        $ownerThumb = (string) $resOwner->json('data.0.cells.public_docs.items.0.thumbnail_url');
        $otherThumb = (string) $resOther->json('data.0.cells.public_docs.items.0.thumbnail_url');

        $this->assertNotEmpty($ownerThumb);
        $this->assertNotEmpty($otherThumb);
        $this->assertNotSame($ownerThumb, $otherThumb);

        // Verify TTL clamping by checking cache expiration with Carbon time travel (+65s exceeds half of 120s = 60s -> recomputes!)
        Carbon::setTestNow(Carbon::now()->addSeconds(65));
        $resOwnerAfterClamp = $this->actingAs($owner)->getJson('/embed-att-orders')->assertOk();
        $ownerThumbRefreshed = (string) $resOwnerAfterClamp->json('data.0.cells.public_docs.items.0.thumbnail_url');
        $this->assertNotSame($ownerThumb, $ownerThumbRefreshed);
    }

    public function test_policy_resolver_denies_attachment_mutations_without_model_policy_or_gates(): void
    {
        $viewer = $this->makeUser(1, 'Viewer');
        $other = $this->makeUser(2, 'Other');
        SecAttNoPolicyOrder::create(['owner_id' => 1, 'order_number' => 'NOPOL-1']);

        $fakeAttachments = Tabula::fakeAttachments();
        $fakeAttachments->seed(1, 'docs', new AttachmentRecord(
            id: '01SEEDNOPOL',
            name: 'statement.pdf',
            extension: 'pdf',
            mimeType: 'application/pdf',
            sizeBytes: 15,
            disk: 'array',
            path: 'mem/01SEEDNOPOL.pdf',
        ), "%PDF-1.4\nhello\n%%EOF");

        Route::table('/ds-nopolicy-att', DataSourceUsePolicyNoPolicyClassTable::class)->name('ds_nopolicy_att');
        Route::table('/eloquent-nopolicy-att', EloquentUsePolicyNoPolicyClassTable::class)->name('eloquent_nopolicy_att');
        Route::getRoutes()->refreshNameLookups();

        // 1. CollectionDataSource with usePolicy() + authorize() => true (no policy class, no gates): view/download allowed, upload/delete denied!
        $dsList = $this->actingAs($viewer)->getJson('/ds-nopolicy-att')->assertOk();
        $dsRowKey = (string) $dsList->json('data.0._key');
        $dsList->assertJsonPath('schema.capabilities.attachments', true)
            ->assertJsonPath('schema.capabilities.attachments_upload', false)
            ->assertJsonPath('schema.capabilities.attachments_delete', false)
            ->assertJsonPath('endpoints.attachments_upload', null)
            ->assertJsonPath('endpoints.attachments_delete', null)
            ->assertJsonPath('data.0.cells.docs.can_upload', false)
            ->assertJsonPath('data.0.cells.docs.can_delete', false);

        $file = UploadedFile::fake()->createWithContent('try.pdf', "%PDF-1.4\ntry\n%%EOF");
        $this->actingAs($viewer)
            ->post("/ds-nopolicy-att/attachments/{$dsRowKey}/docs", ['file' => $file], ['Accept' => 'application/json'])
            ->assertStatus(403);
        $this->actingAs($viewer)
            ->deleteJson("/ds-nopolicy-att/attachments/{$dsRowKey}/docs/01SEEDNOPOL")
            ->assertStatus(403);

        // 2. Eloquent table with usePolicy() + viewAny Gate (NO Model Policy, NO upload/delete/update Gate): upload & delete denied!
        Gate::define('viewAny', static fn ($user): bool => $user !== null);

        $eloqList = $this->actingAs($viewer)->getJson('/eloquent-nopolicy-att')->assertOk();
        $eloqRowKey = (string) $eloqList->json('data.0._key');
        $eloqList->assertJsonPath('schema.capabilities.attachments', true)
            ->assertJsonPath('schema.capabilities.attachments_upload', false)
            ->assertJsonPath('schema.capabilities.attachments_delete', false)
            ->assertJsonPath('endpoints.attachments_upload', null)
            ->assertJsonPath('endpoints.attachments_delete', null)
            ->assertJsonPath('data.0.cells.docs.can_upload', false)
            ->assertJsonPath('data.0.cells.docs.can_delete', false);

        $this->actingAs($viewer)
            ->post("/eloquent-nopolicy-att/attachments/{$eloqRowKey}/docs", ['file' => $file], ['Accept' => 'application/json'])
            ->assertStatus(403);

        // 3. Registering an explicit 'uploadAttachment' Gate enables upload ONLY for permitted users while keeping delete denied.
        Gate::define('uploadAttachment', static fn ($user, mixed $target = null): bool => (int) $user->getAuthIdentifier() === 1);

        $viewerList = $this->actingAs($viewer)->getJson('/eloquent-nopolicy-att')->assertOk();
        $viewerList->assertJsonPath('schema.capabilities.attachments_upload', true)
            ->assertJsonPath('schema.capabilities.attachments_delete', false)
            ->assertJsonPath('data.0.cells.docs.can_upload', true)
            ->assertJsonPath('data.0.cells.docs.can_delete', false);

        $upRes = $this->actingAs($viewer)
            ->post("/eloquent-nopolicy-att/attachments/{$eloqRowKey}/docs", ['file' => $file], ['Accept' => 'application/json'])
            ->assertCreated();
        $uploadedId = (string) $upRes->json('uploaded.0.id');

        $otherRowKey = (string) $this->actingAs($other)->getJson('/eloquent-nopolicy-att')->assertOk()->json('data.0._key');
        $this->actingAs($other)
            ->post("/eloquent-nopolicy-att/attachments/{$otherRowKey}/docs", ['file' => $file], ['Accept' => 'application/json'])
            ->assertStatus(403);
        $this->actingAs($viewer)
            ->deleteJson("/eloquent-nopolicy-att/attachments/{$eloqRowKey}/docs/{$uploadedId}")
            ->assertStatus(403);
    }

    public function test_typed_row_and_item_scoped_closures_work_across_schema_row_and_endpoints(): void
    {
        $owner = $this->makeUser(1, 'Owner');
        $other = $this->makeUser(2, 'Other');

        Storage::disk('private')->put('seed/normal.txt', 'normal-content');
        Storage::disk('private')->put('seed/locked.txt', 'locked-content');
        Storage::disk('private')->put('seed/nodl-noprev.txt', 'secret-content');
        Storage::disk('private')->put('seed/other.txt', 'other-content');

        $ownedOrder = SecAttOrder::create([
            'owner_id' => 1,
            'order_number' => 'TYPED-1',
            'docs' => json_encode([
                [
                    'id' => '01NORMAL',
                    'name' => 'normal.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 14,
                    'disk' => 'private',
                    'path' => 'seed/normal.txt',
                    'scan_status' => 'clean',
                ],
                [
                    'id' => '01LOCKED',
                    'name' => 'locked.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 14,
                    'disk' => 'private',
                    'path' => 'seed/locked.txt',
                    'scan_status' => 'clean',
                ],
                [
                    'id' => '01NODLNOPREV',
                    'name' => 'nodl-noprev.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 14,
                    'disk' => 'private',
                    'path' => 'seed/nodl-noprev.txt',
                    'scan_status' => 'clean',
                ],
            ], JSON_THROW_ON_ERROR),
        ]);
        $otherOrder = SecAttOrder::create([
            'owner_id' => 2,
            'order_number' => 'TYPED-2',
            'docs' => json_encode([
                [
                    'id' => '01OTHER',
                    'name' => 'other.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 13,
                    'disk' => 'private',
                    'path' => 'seed/other.txt',
                    'scan_status' => 'clean',
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        Route::table('/typed-closures-att', TypedClosuresAttachmentTable::class)->name('typed_closures_att');
        Route::getRoutes()->refreshNameLookups();

        $listRes = $this->actingAs($owner)->getJson('/typed-closures-att')->assertOk();
        $listRes->assertJsonPath('schema.capabilities.attachments', true)
            ->assertJsonPath('schema.capabilities.attachments_upload', true)
            ->assertJsonPath('schema.capabilities.attachments_delete', true)
            ->assertJsonPath('endpoints.attachments', '/typed-closures-att/attachments/{rowKey}/{column}')
            ->assertJsonPath('endpoints.attachments_upload', '/typed-closures-att/attachments/{rowKey}/{column}')
            ->assertJsonPath('endpoints.attachments_delete', '/typed-closures-att/attachments/{rowKey}/{column}/{attachmentId}');

        $rows = collect($listRes->json('data'))->keyBy('cells.order_number');
        $ownedRow = $rows->get('TYPED-1');
        $otherRow = $rows->get('TYPED-2');
        $this->assertIsArray($ownedRow);
        $this->assertIsArray($otherRow);

        $this->assertTrue($ownedRow['cells']['docs']['can_upload']);
        $this->assertTrue($ownedRow['cells']['docs']['can_delete']);
        $this->assertFalse($otherRow['cells']['docs']['can_upload']);
        // Non-nullable AttachmentRecord closure defers to per-item evaluation, denying items on otherRow
        $this->assertFalse($otherRow['cells']['docs']['items'][0]['can_delete']);

        $ownedItems = collect($ownedRow['cells']['docs']['items'])->keyBy('id');
        $this->assertTrue($ownedItems->get('01NORMAL')['can_delete']);
        $this->assertTrue($ownedItems->get('01NORMAL')['can_download']);
        $this->assertTrue($ownedItems->get('01NORMAL')['can_preview']);
        $this->assertFalse($ownedItems->get('01LOCKED')['can_delete']);
        $this->assertFalse($ownedItems->get('01NODLNOPREV')['can_download']);
        $this->assertFalse($ownedItems->get('01NODLNOPREV')['can_preview']);

        $ownedRowKey = (string) $ownedRow['_key'];
        $otherRowKey = (string) $otherRow['_key'];

        // Upload enforced per row
        $txtUpload = UploadedFile::fake()->createWithContent('extra.txt', 'hello');
        $this->actingAs($owner)
            ->post("/typed-closures-att/attachments/{$otherRowKey}/docs", ['file' => $txtUpload], ['Accept' => 'application/json'])
            ->assertStatus(403);
        $this->actingAs($owner)
            ->post("/typed-closures-att/attachments/{$ownedRowKey}/docs", ['file' => $txtUpload], ['Accept' => 'application/json'])
            ->assertCreated();

        // Delete enforced per item (including across rows)
        $this->actingAs($owner)
            ->deleteJson("/typed-closures-att/attachments/{$otherRowKey}/docs/01OTHER")
            ->assertStatus(403);
        $this->actingAs($owner)
            ->deleteJson("/typed-closures-att/attachments/{$ownedRowKey}/docs/01LOCKED")
            ->assertStatus(403);
        $this->actingAs($owner)
            ->deleteJson("/typed-closures-att/attachments/{$ownedRowKey}/docs/01NORMAL")
            ->assertOk();

        // Signed preview & download still enforce allowPreview / allowDownload closures
        $registry = $this->app->make(TableRouteRegistry::class);
        $table = $this->app->make(TypedClosuresAttachmentTable::class)->forRoutePrefix('typed_closures_att');
        $req = Request::create('/typed-closures-att');
        $req->setUserResolver(static fn () => $owner);

        $blockedPreview = $registry->buildSignedAttachmentUrl($table, $table->resolveConfig(), $req, 'docs', $ownedRowKey, '01NODLNOPREV', 'preview', 300);
        $blockedDownload = $registry->buildSignedAttachmentUrl($table, $table->resolveConfig(), $req, 'docs', $ownedRowKey, '01NODLNOPREV', 'download', 300);
        $allowedPreview = $registry->buildSignedAttachmentUrl($table, $table->resolveConfig(), $req, 'docs', $ownedRowKey, '01LOCKED', 'preview', 300);

        $this->actingAs($owner)->get((string) $blockedPreview)->assertStatus(403);
        $this->actingAs($owner)->get((string) $blockedDownload)->assertStatus(403);
        $this->actingAs($owner)->get((string) $allowedPreview)->assertOk();
    }

    public function test_attachment_service_reloads_fresh_db_state_inside_mutex_for_upload_and_delete(): void
    {
        $user = $this->makeUser(1, 'Alice');
        $req = Request::create('/orders');
        $req->setUserResolver(static fn () => $user);

        /** @var AttachmentService $service */
        $service = $this->app->make(AttachmentService::class);

        // 1. RelationAttachmentProvider: stale eager-loaded $row sees newly committed DB rows inside upload mutex
        $relOrder = SecAttOrder::create(['owner_id' => 1, 'order_number' => 'MUTEX-REL']);
        $relTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return SecAttOrder::query();
            }

            public function columns(): array
            {
                return [
                    AttachmentColumn::make('docs')
                        ->relation('documents')
                        ->disk('private')
                        ->maxFiles(2)
                        ->allowUpload()
                        ->allowDelete(),
                ];
            }
        };
        $relConfig = $relTable->resolveConfig();
        $relCol = $relTable->columns()[0];
        /** @var AttachmentCell $relCell */
        $relCell = $relCol->getComponent();

        // Pre-load eager relation with 0 records (simulating TableAttachmentController::loadScopedRow)
        $staleRelOrder = SecAttOrder::with('documents')->findOrFail($relOrder->id);
        $this->assertTrue($staleRelOrder->relationLoaded('documents'));
        $this->assertCount(0, $staleRelOrder->getRelation('documents'));

        // Simulate concurrent requests committing 2 records (maxFiles = 2) before upload acquires mutex
        Storage::disk('private')->put('concurrent/c1.txt', 'one');
        Storage::disk('private')->put('concurrent/c2.txt', 'two');
        SecAttDoc::create([
            'order_id' => $relOrder->id,
            'original_name' => 'c1.txt',
            'extension' => 'txt',
            'mime_type' => 'text/plain',
            'size_bytes' => 3,
            'disk' => 'private',
            'storage_path' => 'concurrent/c1.txt',
            'scan_status' => 'clean',
        ]);
        $doc2 = SecAttDoc::create([
            'order_id' => $relOrder->id,
            'original_name' => 'c2.txt',
            'extension' => 'txt',
            'mime_type' => 'text/plain',
            'size_bytes' => 3,
            'disk' => 'private',
            'storage_path' => 'concurrent/c2.txt',
            'scan_status' => 'clean',
        ]);

        $thirdFile = UploadedFile::fake()->createWithContent('c3.txt', 'three');

        try {
            $service->upload($relTable, $relConfig, $relCol, $relCell, $staleRelOrder, $relOrder->id, 'tb1_k', [$thirdFile], $req);
            $this->fail('Expected 422 attachment_limit_exceeded after reloading fresh relation state inside mutex.');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
            $body = json_decode((string) $e->getResponse()->getContent(), true);
            $this->assertSame('attachment_limit_exceeded', $body['code']);
        }

        // Verify both upload() and delete() acquire the same row+column mutex lock key
        $acquiredMutexKeys = [];
        $baseStore = new ArrayStore;
        $spyStore = new class($baseStore, $acquiredMutexKeys) extends ArrayStore implements LockProvider
        {
            /** @param list<string> $acquiredMutexKeys */
            public function __construct(
                private readonly ArrayStore $inner,
                private array &$acquiredMutexKeys,
            ) {}

            public function lock($name, $seconds = 0, $owner = null): Lock
            {
                $this->acquiredMutexKeys[] = $name;

                return $this->inner->lock($name, $seconds, $owner);
            }
        };

        $origLockingStore = config('tabula.locking.cache_store');
        Cache::extend('att_mutex_spy', static fn () => Cache::repository($spyStore));
        config()->set('cache.stores.att_mutex_spy', ['driver' => 'att_mutex_spy']);
        config()->set('tabula.locking.cache_store', 'att_mutex_spy');

        try {
            $expectedMutexKey = 'tabula:attachment-upload:'.hash('sha256', "{$relTable->name()}|{$relOrder->id}|{$relCol->getKey()}");

            $deletedCellValue = $service->delete($relTable, $relConfig, $relCol, $relCell, $staleRelOrder, $relOrder->id, 'tb1_k', (string) $doc2->id, $req);
            $this->assertIsArray($deletedCellValue);
            $this->assertSame(1, $deletedCellValue['count']);
            $this->assertNull(SecAttDoc::find($doc2->id));
            $this->assertSame([$expectedMutexKey], $acquiredMutexKeys);

            // Now upload 1 file cleanly inside the mutex (1 + 1 = 2 <= maxFiles) and confirm same mutex key is acquired
            $secondFile = UploadedFile::fake()->createWithContent('c2-new.txt', 'two-new');
            $upResult = $service->upload($relTable, $relConfig, $relCol, $relCell, $staleRelOrder, $relOrder->id, 'tb1_k', [$secondFile], $req);
            $this->assertSame(2, $upResult['cell_value']['count']);
            $this->assertSame([$expectedMutexKey, $expectedMutexKey], $acquiredMutexKeys);
        } finally {
            config()->set('tabula.locking.cache_store', $origLockingStore);
        }

        // 2. JsonColumnAttachmentProvider: stale in-memory attributes reloaded inside mutex
        $jsonOrder = SecAttOrder::create(['owner_id' => 1, 'order_number' => 'MUTEX-JSON', 'docs' => json_encode([], JSON_THROW_ON_ERROR)]);
        $jsonTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return SecAttOrder::query();
            }

            public function columns(): array
            {
                return [
                    AttachmentColumn::make('docs')
                        ->jsonColumn('docs')
                        ->disk('private')
                        ->maxFiles(1)
                        ->allowUpload()
                        ->allowDelete(),
                ];
            }
        };
        $jsonConfig = $jsonTable->resolveConfig();
        $jsonCol = $jsonTable->columns()[0];
        /** @var AttachmentCell $jsonCell */
        $jsonCell = $jsonCol->getComponent();

        $staleJsonOrder = SecAttOrder::findOrFail($jsonOrder->id);
        SecAttOrder::whereKey($jsonOrder->id)->update([
            'docs' => json_encode([[
                'id' => '01EXIST',
                'name' => 'existing.txt',
                'extension' => 'txt',
                'mime_type' => 'text/plain',
                'size_bytes' => 5,
                'disk' => 'private',
                'path' => 'concurrent/existing.txt',
                'scan_status' => 'clean',
            ]], JSON_THROW_ON_ERROR),
        ]);

        try {
            $service->upload($jsonTable, $jsonConfig, $jsonCol, $jsonCell, $staleJsonOrder, $jsonOrder->id, 'tb1_j', [$thirdFile], $req);
            $this->fail('Expected 422 attachment_limit_exceeded for stale JsonColumn model.');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }

        // 3. Concurrently deleted row aborts cleanly with 404 inside mutex
        SecAttOrder::whereKey($jsonOrder->id)->delete();

        try {
            $service->upload($jsonTable, $jsonConfig, $jsonCol, $jsonCell, $staleJsonOrder, $jsonOrder->id, 'tb1_j', [$thirdFile], $req);
            $this->fail('Expected 404 when row was concurrently deleted before upload mutex.');
        } catch (HttpResponseException $e) {
            $this->assertSame(404, $e->getResponse()->getStatusCode());
        }

        try {
            $service->delete($jsonTable, $jsonConfig, $jsonCol, $jsonCell, $staleJsonOrder, $jsonOrder->id, 'tb1_j', '01EXIST', $req);
            $this->fail('Expected 404 when row was concurrently deleted before delete mutex.');
        } catch (HttpResponseException $e) {
            $this->assertSame(404, $e->getResponse()->getStatusCode());
        }
    }

    public function test_blind_upload_and_delete_never_leak_hidden_attachments_or_action_urls(): void
    {
        $user = $this->makeUser(1, 'Uploader');
        $other = $this->makeUser(2, 'Viewer');

        Storage::disk('private')->put('seed/hidden-1.txt', 'secret-1');
        Storage::disk('private')->put('seed/hidden-2.txt', 'secret-2');
        Storage::disk('private')->put('seed/visible-1.txt', 'public-1');

        $order = SecAttOrder::create([
            'owner_id' => 1,
            'order_number' => 'BLIND-1',
            'docs' => json_encode([
                [
                    'id' => '01HIDDEN1',
                    'name' => 'hidden-1.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/hidden-1.txt',
                    'scan_status' => 'clean',
                ],
                [
                    'id' => '01HIDDEN2',
                    'name' => 'hidden-2.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/hidden-2.txt',
                    'scan_status' => 'clean',
                ],
            ], JSON_THROW_ON_ERROR),
            'public_docs' => json_encode([
                [
                    'id' => '01ITEMHIDDEN',
                    'name' => 'secret-item.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/hidden-1.txt',
                    'scan_status' => 'clean',
                ],
                [
                    'id' => '01ITEMPUB',
                    'name' => 'visible-1.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/visible-1.txt',
                    'scan_status' => 'clean',
                ],
            ], JSON_THROW_ON_ERROR),
            'secret_docs' => json_encode([
                [
                    'id' => '01POLHIDDEN',
                    'name' => 'policy-hidden.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/hidden-2.txt',
                    'scan_status' => 'clean',
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        Gate::policy(SecAttOrder::class, BlindUploadDeletePolicy::class);
        Route::table('/blind-att-orders', BlindUploadDeleteTable::class)->name('blind_att');
        Route::getRoutes()->refreshNameLookups();

        // 1. Initial table list withholds hidden attachments from blind-upload/delete columns and filters item-scoped view
        $listRes = $this->actingAs($user)->getJson('/blind-att-orders')->assertOk();
        $rowKey = (string) $listRes->json('data.0._key');

        $listRes->assertJsonPath('data.0.cells.docs.count', 0)
            ->assertJsonPath('data.0.cells.docs.items', [])
            ->assertJsonPath('data.0.cells.docs.can_upload', true)
            ->assertJsonPath('data.0.cells.docs.can_delete', true)
            ->assertJsonPath('data.0.cells.secret_docs.count', 0)
            ->assertJsonPath('data.0.cells.secret_docs.items', [])
            ->assertJsonPath('data.0.cells.secret_docs.can_upload', true)
            ->assertJsonPath('data.0.cells.secret_docs.can_delete', true)
            ->assertJsonPath('data.0.cells.public_docs.count', 1)
            ->assertJsonPath('data.0.cells.public_docs.items.0.id', '01ITEMPUB');

        // Index endpoint denies blind-upload/delete columns
        $this->actingAs($user)->getJson("/blind-att-orders/attachments/{$rowKey}/docs")->assertStatus(403);
        $this->actingAs($user)->getJson("/blind-att-orders/attachments/{$rowKey}/secret_docs")->assertStatus(403);

        // 2. Blind upload via authorizeView(false): cell_value stays empty and uploaded omits preview_url & download_url
        $pngBytes = base64_decode(self::PNG_1X1_BASE64, true);
        $this->assertIsString($pngBytes);
        $blindFile = UploadedFile::fake()->createWithContent('blind-upload.png', $pngBytes);

        $upRes = $this->actingAs($user)
            ->post("/blind-att-orders/attachments/{$rowKey}/docs", ['file' => $blindFile], ['Accept' => 'application/json'])
            ->assertCreated();

        $upRes->assertJsonPath('cell_value.count', 0)
            ->assertJsonPath('cell_value.items', [])
            ->assertJsonPath('uploaded.0.can_preview', false)
            ->assertJsonPath('uploaded.0.can_download', false)
            ->assertJsonPath('uploaded.0.thumbnail_url', null);
        $this->assertArrayNotHasKey('preview_url', $upRes->json('uploaded.0'));
        $this->assertArrayNotHasKey('download_url', $upRes->json('uploaded.0'));

        // 3. Blind delete via authorizeView(false): remaining hidden attachments are NOT leaked in cell_value
        $delRes = $this->actingAs($user)
            ->deleteJson("/blind-att-orders/attachments/{$rowKey}/docs/01HIDDEN1")
            ->assertOk();

        $delRes->assertJsonPath('cell_value.count', 0)
            ->assertJsonPath('cell_value.items', [])
            ->assertJsonPath('cell_value.can_delete', true);

        // 4. Policy viewAttachments(): false enforces the same isolation on upload & delete
        $polUp = $this->actingAs($other)
            ->post("/blind-att-orders/attachments/{$rowKey}/secret_docs", ['file' => UploadedFile::fake()->createWithContent('pol.png', $pngBytes)], ['Accept' => 'application/json'])
            ->assertCreated();

        $polUp->assertJsonPath('cell_value.count', 0)
            ->assertJsonPath('cell_value.items', [])
            ->assertJsonPath('uploaded.0.can_preview', false)
            ->assertJsonPath('uploaded.0.can_download', false)
            ->assertJsonPath('uploaded.0.thumbnail_url', null);
        $this->assertArrayNotHasKey('preview_url', $polUp->json('uploaded.0'));
        $this->assertArrayNotHasKey('download_url', $polUp->json('uploaded.0'));

        $this->actingAs($other)
            ->deleteJson("/blind-att-orders/attachments/{$rowKey}/secret_docs/01POLHIDDEN")
            ->assertOk()
            ->assertJsonPath('cell_value.count', 0)
            ->assertJsonPath('cell_value.items', []);

        // 5. Item-scoped authorizeView filters hidden items from upload/delete cell_value and index, and omits null preview/download URLs
        $itemUp = $this->actingAs($user)
            ->post("/blind-att-orders/attachments/{$rowKey}/public_docs", ['file' => UploadedFile::fake()->createWithContent('secret-new.txt', 'secret-new')], ['Accept' => 'application/json'])
            ->assertCreated();

        $itemUp->assertJsonPath('uploaded.0.can_preview', false)
            ->assertJsonPath('uploaded.0.can_download', false)
            ->assertJsonPath('uploaded.0.thumbnail_url', null)
            ->assertJsonPath('cell_value.count', 1)
            ->assertJsonPath('cell_value.items.0.id', '01ITEMPUB');
        $this->assertArrayNotHasKey('preview_url', $itemUp->json('uploaded.0'));
        $this->assertArrayNotHasKey('download_url', $itemUp->json('uploaded.0'));

        // Visible item with allowPreview(false) / allowDownload(true) omits preview_url while preserving download_url
        $partialUp = $this->actingAs($user)
            ->post("/blind-att-orders/attachments/{$rowKey}/public_docs", ['file' => UploadedFile::fake()->createWithContent('noprev-item.txt', 'noprev-content')], ['Accept' => 'application/json'])
            ->assertCreated();
        $partialUp->assertJsonPath('uploaded.0.can_preview', false)
            ->assertJsonPath('uploaded.0.can_download', true);
        $this->assertArrayNotHasKey('preview_url', $partialUp->json('uploaded.0'));
        $this->assertIsString($partialUp->json('uploaded.0.download_url'));

        $pubIndex = $this->actingAs($user)
            ->getJson("/blind-att-orders/attachments/{$rowKey}/public_docs")
            ->assertOk();
        $this->assertCount(2, $pubIndex->json('items'));
        $this->assertSame('01ITEMPUB', $pubIndex->json('items.0.id'));
    }

    public function test_public_embed_enforces_explicit_view_preview_and_download_authorizations(): void
    {
        $owner = $this->makeUser(1, 'Owner');
        $pngBytes = base64_decode(self::PNG_1X1_BASE64, true);
        $this->assertIsString($pngBytes);

        Storage::disk('private')->put('embed/open.png', $pngBytes);
        Storage::disk('private')->put('embed/hidden.png', $pngBytes);
        Storage::disk('private')->put('embed/noprev.png', $pngBytes);
        Storage::disk('private')->put('embed/nodl.png', $pngBytes);
        Storage::disk('private')->put('embed/nodl-auth.png', $pngBytes);

        $makeEntry = static fn (string $id, string $name, string $path): array => [
            'id' => $id,
            'name' => $name,
            'extension' => 'png',
            'mime_type' => 'image/png',
            'size_bytes' => strlen($pngBytes),
            'disk' => 'private',
            'path' => $path,
            'scan_status' => 'clean',
        ];

        $order = SecAttOrder::create([
            'owner_id' => 1,
            'order_number' => 'EMB-AUTH-1',
            'docs' => json_encode([
                $makeEntry('01EMBBLOCKED', 'blocked.png', 'embed/open.png'),
            ], JSON_THROW_ON_ERROR),
            'public_docs' => json_encode([
                $makeEntry('01EMBHIDDEN', 'hidden.png', 'embed/hidden.png'),
                $makeEntry('01EMBNOPREV', 'noprev.png', 'embed/noprev.png'),
                $makeEntry('01EMBNODL', 'nodl.png', 'embed/nodl.png'),
                $makeEntry('01EMBOPEN', 'open.png', 'embed/open.png'),
            ], JSON_THROW_ON_ERROR),
            'secret_docs' => json_encode([
                $makeEntry('01EMBAUTHDL', 'nodl-auth.png', 'embed/nodl-auth.png'),
            ], JSON_THROW_ON_ERROR),
        ]);

        Route::table('/embed-auth-orders', PublicEmbedExplicitAuthTable::class)->name('embed_auth');
        Route::getRoutes()->refreshNameLookups();

        $registry = $this->app->make(TableRouteRegistry::class);
        $table = $this->app->make(PublicEmbedExplicitAuthTable::class)->forRoutePrefix('embed_auth');
        $config = $table->resolveConfig();
        $embedUrl = $registry->embedSignedUrl($table, $config);
        $this->assertNotNull($embedUrl);

        $embedRes = $this->getJson((string) $embedUrl)->assertOk();
        $rowKey = (string) $embedRes->json('data.0._key');

        // 1. authorizeView(false) returns null for the embed cell
        $this->assertNull($embedRes->json('data.0.cells.docs'));

        // 2. Item-level authorizeView excludes hidden.png, allowPreview excludes noprev.png, allowDownload excludes nodl.png
        $pubCell = $embedRes->json('data.0.cells.public_docs');
        $this->assertIsArray($pubCell);
        $this->assertSame(3, $pubCell['count']);

        $itemsById = collect($pubCell['items'])->keyBy('id');
        $this->assertFalse($itemsById->has('01EMBHIDDEN'));

        $noPrev = $itemsById->get('01EMBNOPREV');
        $this->assertIsArray($noPrev);
        $this->assertFalse($noPrev['can_preview']);
        $this->assertNull($noPrev['preview_url']);
        $this->assertNull($noPrev['thumbnail_url']);
        $this->assertTrue($noPrev['can_download']);
        $this->assertNotNull($noPrev['download_url']);

        $noDl = $itemsById->get('01EMBNODL');
        $this->assertIsArray($noDl);
        $this->assertTrue($noDl['can_preview']);
        $this->assertNotNull($noDl['preview_url']);
        $this->assertNotNull($noDl['thumbnail_url']);
        $this->assertFalse($noDl['can_download']);
        $this->assertNull($noDl['download_url']);

        $openItem = $itemsById->get('01EMBOPEN');
        $this->assertIsArray($openItem);
        $this->assertTrue($openItem['can_preview']);
        $this->assertTrue($openItem['can_download']);
        $this->assertNotNull($openItem['thumbnail_url']);

        // 3. authorizeDownload(Closure) enforced on embed cell
        $authDlItem = $embedRes->json('data.0.cells.secret_docs.items.0');
        $this->assertIsArray($authDlItem);
        $this->assertFalse($authDlItem['can_download']);
        $this->assertNull($authDlItem['download_url']);

        // 4. Forged/crafted ?embed=1 stream URLs return 403 when explicit callbacks deny
        $guestReq = Request::create('/embed-auth-orders');

        foreach (['preview', 'thumbnail', 'download'] as $mode) {
            $forgedBlockedView = $registry->buildSignedAttachmentUrl($table, $config, $guestReq, 'docs', $rowKey, '01EMBBLOCKED', $mode, 120, isEmbed: true);
            $this->assertNotNull($forgedBlockedView);
            $this->get($forgedBlockedView)->assertStatus(403);

            $forgedHiddenItem = $registry->buildSignedAttachmentUrl($table, $config, $guestReq, 'public_docs', $rowKey, '01EMBHIDDEN', $mode, 120, isEmbed: true);
            $this->assertNotNull($forgedHiddenItem);
            $this->get($forgedHiddenItem)->assertStatus(403);
        }

        $forgedNoPrevPreview = $registry->buildSignedAttachmentUrl($table, $config, $guestReq, 'public_docs', $rowKey, '01EMBNOPREV', 'preview', 120, isEmbed: true);
        $forgedNoPrevThumb = $registry->buildSignedAttachmentUrl($table, $config, $guestReq, 'public_docs', $rowKey, '01EMBNOPREV', 'thumbnail', 120, isEmbed: true);
        $this->get((string) $forgedNoPrevPreview)->assertStatus(403);
        $this->get((string) $forgedNoPrevThumb)->assertStatus(403);
        $this->get((string) $noPrev['download_url'])->assertOk();

        $forgedNoDlDownload = $registry->buildSignedAttachmentUrl($table, $config, $guestReq, 'public_docs', $rowKey, '01EMBNODL', 'download', 120, isEmbed: true);
        $this->get((string) $forgedNoDlDownload)->assertStatus(403);
        $this->get((string) $noDl['preview_url'])->assertOk();

        $forgedAuthDl = $registry->buildSignedAttachmentUrl($table, $config, $guestReq, 'secret_docs', $rowKey, '01EMBAUTHDL', 'download', 120, isEmbed: true);
        $this->get((string) $forgedAuthDl)->assertStatus(403);

        $this->get((string) $openItem['preview_url'])->assertOk();
        $this->get((string) $openItem['thumbnail_url'])->assertOk();
        $this->get((string) $openItem['download_url'])->assertOk();

        // 5. hardenCellValueForEmbed() preserves prior item denials & enforces request-level denials directly
        /** @var AttachmentService $service */
        $service = $this->app->make(AttachmentService::class);
        $openCol = collect($table->columns())->first(static fn ($c) => $c->getKey() === 'public_docs');
        $this->assertNotNull($openCol);
        /** @var AttachmentCell $openCell */
        $openCell = $openCol->getComponent();

        $preDeniedHardened = $service->hardenCellValueForEmbed([
            'count' => 1,
            'can_upload' => true,
            'can_delete' => true,
            'items' => [[
                'id' => '01EMBDENIED',
                'name' => 'denied.png',
                'mime_type' => 'image/png',
                'scan_status' => AttachmentScanStatus::Clean->value,
                'can_preview' => false,
                'can_download' => false,
                'can_delete' => true,
            ]],
        ], $openCol, $openCell, $config, $table, $rowKey, $guestReq);

        $this->assertIsArray($preDeniedHardened);
        $this->assertFalse($preDeniedHardened['items'][0]['can_preview']);
        $this->assertNull($preDeniedHardened['items'][0]['preview_url']);
        $this->assertNull($preDeniedHardened['items'][0]['thumbnail_url']);
        $this->assertFalse($preDeniedHardened['items'][0]['can_download']);
        $this->assertNull($preDeniedHardened['items'][0]['download_url']);
        $this->assertFalse($preDeniedHardened['items'][0]['can_delete']);

        // Request-level callbacks in hardenCellValueForEmbed()
        $reqDeniedViewCell = AttachmentColumn::make('public_docs')
            ->allowPublicEmbedPreview(true)
            ->authorizeView(static fn (Request $req): bool => false);
        $this->assertNull($service->hardenCellValueForEmbed([
            'count' => 1,
            'items' => [['id' => '01X', 'mime_type' => 'image/png', 'scan_status' => 'clean']],
        ], $reqDeniedViewCell, $reqDeniedViewCell->getComponent(), $config, $table, $rowKey, $guestReq));

        $reqDeniedPrevDlCol = AttachmentColumn::make('public_docs')
            ->allowPublicEmbedPreview(true)
            ->allowPreview(static fn (Request $req): bool => false)
            ->authorizeDownload(static fn (Request $req): bool => false);
        $reqDeniedHardened = $service->hardenCellValueForEmbed([
            'count' => 1,
            'items' => [['id' => '01X', 'mime_type' => 'image/png', 'scan_status' => 'clean', 'can_preview' => true, 'can_download' => true]],
        ], $reqDeniedPrevDlCol, $reqDeniedPrevDlCol->getComponent(), $config, $table, $rowKey, $guestReq);

        $this->assertIsArray($reqDeniedHardened);
        $this->assertFalse($reqDeniedHardened['items'][0]['can_preview']);
        $this->assertNull($reqDeniedHardened['items'][0]['preview_url']);
        $this->assertNull($reqDeniedHardened['items'][0]['thumbnail_url']);
        $this->assertFalse($reqDeniedHardened['items'][0]['can_download']);
        $this->assertNull($reqDeniedHardened['items'][0]['download_url']);
    }

    public function test_blind_upload_and_view_restricted_attachments_do_not_leak_in_exports(): void
    {
        $user = $this->makeUser(1, 'Alice');

        $order = SecAttOrder::create([
            'owner_id' => 1,
            'order_number' => 'EXP-BLIND-1',
            'docs' => json_encode([
                [
                    'id' => '01EXP_HID1',
                    'name' => 'hidden-1.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/hidden-1.txt',
                    'scan_status' => 'clean',
                ],
                [
                    'id' => '01EXP_HID2',
                    'name' => 'hidden-2.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/hidden-2.txt',
                    'scan_status' => 'clean',
                ],
            ], JSON_THROW_ON_ERROR),
            'public_docs' => json_encode([
                [
                    'id' => '01EXP_ITEM_SEC',
                    'name' => 'secret-item.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/secret-item.txt',
                    'scan_status' => 'clean',
                ],
                [
                    'id' => '01EXP_ITEM_VIS',
                    'name' => 'visible-1.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/visible-1.txt',
                    'scan_status' => 'clean',
                ],
            ], JSON_THROW_ON_ERROR),
            'secret_docs' => json_encode([
                [
                    'id' => '01EXP_POL_HID',
                    'name' => 'policy-hidden.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/policy-hidden.txt',
                    'scan_status' => 'clean',
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        Gate::policy(SecAttOrder::class, BlindUploadDeletePolicy::class);
        Route::table('/blind-exp-orders', BlindUploadExportAndAiTable::class)->name('blind_exp');
        Route::getRoutes()->refreshNameLookups();

        // 1. Default CSV export omits authorizeView(false) column, suppresses policy-denied filenames, and filters item-scoped closures.
        $csvRes = $this->actingAs($user)->post('/blind-exp-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
        ], ['Accept' => 'application/json'])->assertOk();

        $csv = $csvRes->streamedContent();
        $this->assertStringContainsString('EXP-BLIND-1', $csv);
        $this->assertStringContainsString('visible-1.txt', $csv);
        $this->assertStringNotContainsString('hidden-1.txt', $csv);
        $this->assertStringNotContainsString('hidden-2.txt', $csv);
        $this->assertStringNotContainsString('policy-hidden.txt', $csv);
        $this->assertStringNotContainsString('secret-item.txt', $csv);
        $csvHeader = str_getcsv(str_replace("\xEF\xBB\xBF", '', explode("\n", $csv)[0] ?? ''), escape: '\\');
        $this->assertNotContains('Docs', $csvHeader);

        // 2. Explicit strict request for blind-upload column rejects with 422 on columns.
        $this->actingAs($user)->postJson('/blind-exp-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'docs'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['columns'])
            ->assertJsonPath('errors.columns.0', 'Attachment column [docs] cannot be exported without view authorization.');

        // 3. XLSX export with XlsxMultiSelectMode::Slots never leaks hidden filenames across sharedStrings/sheets.
        $xlsxRes = $this->actingAs($user)->post('/blind-exp-orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'layout' => XlsxMultiSelectMode::Slots->value,
        ], ['Accept' => 'application/json'])->assertOk();

        $xlsxPath = tempnam(sys_get_temp_dir(), 'att_sec_xlsx_');
        $this->assertIsString($xlsxPath);
        file_put_contents($xlsxPath, $xlsxRes->streamedContent());

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($xlsxPath) === true);

            try {
                $combinedXml = (string) $zip->getFromName('xl/sharedStrings.xml')
                    .(string) $zip->getFromName('xl/worksheets/sheet1.xml');

                $this->assertStringContainsString('visible-1.txt', $combinedXml);
                $this->assertStringNotContainsString('hidden-1.txt', $combinedXml);
                $this->assertStringNotContainsString('hidden-2.txt', $combinedXml);
                $this->assertStringNotContainsString('policy-hidden.txt', $combinedXml);
                $this->assertStringNotContainsString('secret-item.txt', $combinedXml);
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($xlsxPath);
        }

        // 4. ExportRunner::extractRow() and prepareWorkbookExport() with non-Allow redaction strategies fail closed on unauthorized AttachmentCell rows.
        $table = $this->app->make(BlindUploadExportAndAiTable::class)->forRoutePrefix('blind_exp');
        $config = $table->resolveConfig();
        $req = Request::create('/blind-exp-orders/export', 'POST');
        $req->setUserResolver(static fn () => $user);
        $builder = TableBuilder::resolve($table, $config, $req);
        $colsByKey = [];

        foreach ($builder->columns() as $col) {
            $colsByKey[$col->getKey()] = $col;
        }

        $redactionPlan = new ExportRedactionPlan(
            columnStrategies: [
                'docs' => RedactionStrategy::StaticPlaceholder->value,
                'secret_docs' => 'custom',
                'public_docs' => RedactionStrategy::Allow->value,
            ],
            placeholder: '[REDACTED]',
        );

        $rowValues = ExportRunner::extractRow(
            row: $order,
            columns: [
                $colsByKey['order_number'],
                $colsByKey['docs'],
                $colsByKey['public_docs'],
                $colsByKey['secret_docs'],
            ],
            request: $req,
            redactionPlan: $redactionPlan,
            table: $table,
            config: $config,
        );

        $this->assertSame(['EXP-BLIND-1', null, 'visible-1.txt', null], $rowValues);

        // Slots workbook extraction with StaticPlaceholder redaction strategy on unauthorized AttachmentCell also fails closed ([]).
        $queryCtx = ExportRunner::buildQueryContext($table, $config, new TableQueryState, $req, $builder);
        $preparedSlots = ExportRunner::prepareWorkbookExport(
            table: $table,
            config: $config,
            exportConfig: $table->export(),
            queryContext: $queryCtx,
            exportColumns: [$colsByKey['order_number'], $colsByKey['public_docs'], $colsByKey['secret_docs']],
            request: $req,
            format: 'xlsx',
            scope: 'filtered',
            rawIds: [],
            excludedIds: [],
            query: $table->query(),
            preloadedPageModels: null,
            chunkSize: 100,
            requestedLayout: XlsxMultiSelectMode::Slots,
            redactionPlan: new ExportRedactionPlan(
                columnStrategies: [
                    'secret_docs' => RedactionStrategy::StaticPlaceholder->value,
                    'public_docs' => RedactionStrategy::Allow->value,
                ],
                placeholder: '[REDACTED]',
            ),
            builder: $builder,
        );

        $slotsRows = iterator_to_array($preparedSlots['rows'], false);
        $this->assertCount(1, $slotsRows);
        $serializedSlotRow = json_encode($slotsRows[0], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('visible-1.txt', $serializedSlotRow);
        $this->assertStringNotContainsString('secret-item.txt', $serializedSlotRow);
        $this->assertStringNotContainsString('policy-hidden.txt', $serializedSlotRow);
        $this->assertStringNotContainsString('[REDACTED]', $serializedSlotRow);

        // 5. Standalone AttachmentCell & Column export/serialization fail closed when restricted or missing context.
        $docsCol = $colsByKey['docs'];
        $publicCol = $colsByKey['public_docs'];
        $secretCol = $colsByKey['secret_docs'];
        /** @var AttachmentCell<SecAttOrder> $docsCell */
        $docsCell = $docsCol->getComponent();
        /** @var AttachmentCell<SecAttOrder> $publicCell */
        $publicCell = $publicCol->getComponent();

        $this->assertSame('', $docsCell->serializeValue($order->docs, $order));
        $this->assertSame('', $publicCell->serializeValue($order->public_docs, $order));
        $this->assertSame('', $docsCell->formatColumnForExport($docsCol, $order, $req));
        $this->assertSame([], $docsCell->extractExportFilenames($docsCol, $order, $req));
        $this->assertSame('visible-1.txt', $publicCell->formatColumnForExport($publicCol, $order, $req));
        $this->assertSame(['visible-1.txt'], $publicCell->extractExportFilenames($publicCol, $order, $req));

        // Broken/throwing provider with explicit view auth must fail closed (never fall back to raw column attribute).
        $brokenAuthCol = AttachmentColumn::make('public_docs')
            ->provider('missing_attachment_provider')
            ->authorizeView(static fn (Request $r, SecAttOrder $row, AttachmentRecord $item): bool => $item->name === 'visible-1.txt');
        /** @var AttachmentCell<SecAttOrder> $brokenAuthCell */
        $brokenAuthCell = $brokenAuthCol->getComponent();
        $this->assertSame('', $brokenAuthCell->formatColumnForExport($brokenAuthCol, $order, $req));
        $this->assertSame([], $brokenAuthCell->extractExportFilenames($brokenAuthCol, $order, $req));

        // Standalone Column with TableConfig(usePolicy) and $table = null fails closed.
        $this->assertSame('', $secretCol->formatForExport($order, $req, null, $config));
        $this->assertSame([], $secretCol->extractExportValues($order, $req, null, $config));
        $this->assertSame('', $secretCol->formatForExport($order, $req, $table, $config));
        $this->assertSame([], $secretCol->extractExportValues($order, $req, $table, $config));
        $this->assertSame('visible-1.txt', $publicCol->formatForExport($order, $req, $table, $config));
        $this->assertSame(['visible-1.txt'], $publicCol->extractExportValues($order, $req, $table, $config));

        // Custom exportFormatter with explicit authorizeView receives only filtered authorized AttachmentRecord items, or never runs if denied.
        $formatterRan = false;
        $deniedFormatterCol = AttachmentColumn::make('docs')
            ->jsonColumn('docs')
            ->authorizeView(false)
            ->exportFormat(static function () use (&$formatterRan): string {
                $formatterRan = true;

                return 'LEAKED';
            });
        $this->assertSame('', $deniedFormatterCol->formatForExport($order, $req));
        $this->assertSame([], $deniedFormatterCol->extractExportValues($order, $req));
        $this->assertFalse($formatterRan);

        $receivedNames = [];
        $scopedFormatterCol = AttachmentColumn::make('public_docs')
            ->jsonColumn('public_docs')
            ->authorizeView(static fn (Request $r, SecAttOrder $row, AttachmentRecord $item): bool => ! str_starts_with($item->name, 'secret-'))
            ->exportFormat(static function (mixed $records) use (&$receivedNames): string {
                $receivedNames = array_map(static fn (AttachmentRecord $rec): string => $rec->name, is_array($records) ? $records : []);

                return implode('|', $receivedNames);
            });
        $this->assertSame('visible-1.txt', $scopedFormatterCol->formatForExport($order, $req, $table, $config));
        $this->assertSame(['visible-1.txt'], $receivedNames);
        $this->assertSame(['visible-1.txt'], $scopedFormatterCol->extractExportValues($order, $req, $table, $config));
    }

    public function test_blind_upload_and_view_restricted_attachments_do_not_leak_in_ai_dry_run_and_standalone_serializers(): void
    {
        $user = $this->makeUser(1, 'Alice');

        $order = SecAttOrder::create([
            'owner_id' => 1,
            'order_number' => 'AI-BLIND-1',
            'docs' => json_encode([
                [
                    'id' => '01AI_HID1',
                    'name' => 'hidden-1.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/hidden-1.txt',
                    'scan_status' => 'clean',
                ],
                [
                    'id' => '01AI_HID2',
                    'name' => 'hidden-2.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/hidden-2.txt',
                    'scan_status' => 'clean',
                ],
            ], JSON_THROW_ON_ERROR),
            'public_docs' => json_encode([
                [
                    'id' => '01AI_ITEM_SEC',
                    'name' => 'secret-item.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/secret-item.txt',
                    'scan_status' => 'clean',
                ],
                [
                    'id' => '01AI_ITEM_VIS',
                    'name' => 'visible-1.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/visible-1.txt',
                    'scan_status' => 'clean',
                ],
            ], JSON_THROW_ON_ERROR),
            'secret_docs' => json_encode([
                [
                    'id' => '01AI_POL_HID',
                    'name' => 'policy-hidden.txt',
                    'extension' => 'txt',
                    'mime_type' => 'text/plain',
                    'size_bytes' => 8,
                    'disk' => 'private',
                    'path' => 'seed/policy-hidden.txt',
                    'scan_status' => 'clean',
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        Gate::policy(SecAttOrder::class, BlindUploadDeletePolicy::class);
        Route::table('/blind-ai-orders', BlindUploadExportAndAiTable::class)->name('blind_ai');
        Route::getRoutes()->refreshNameLookups();

        $table = $this->app->make(BlindUploadExportAndAiTable::class)->forRoutePrefix('blind_ai');
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();
        $this->assertNotNull($aiConfig);

        $req = Request::create('/blind-ai-orders/ai/query', 'POST');
        $req->setUserResolver(static fn () => $user);
        $builder = TableBuilder::resolve($table, $config, $req);
        $colsByKey = [];

        foreach ($builder->columns() as $col) {
            $colsByKey[$col->getKey()] = $col;
        }

        // 1. AiRowPinResolver
        /** @var AiRowPinResolver $pinResolver */
        $pinResolver = $this->app->make(AiRowPinResolver::class);
        $pinProposal = $pinResolver->resolve(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            rule: new AiRowPinRule(
                unpin: false,
                unpinAll: false,
                position: 'top',
                limit: 5,
                requestedLimit: 5,
                clamped: false,
                rulePatch: [],
                validatedQueryState: new TableQueryState(page: 1, perPage: 5),
                ruleChips: [],
            ),
            request: $req,
        );

        $pinJson = json_encode($pinProposal->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('visible-1.txt', $pinJson);
        $this->assertStringNotContainsString('hidden-1.txt', $pinJson);
        $this->assertStringNotContainsString('hidden-2.txt', $pinJson);
        $this->assertStringNotContainsString('policy-hidden.txt', $pinJson);
        $this->assertStringNotContainsString('secret-item.txt', $pinJson);

        // Fail-closed reflection check when $table/$config are omitted on AiRowPinResolver::formatSafeColumnValue()
        $pinFormatRef = new ReflectionMethod($pinResolver, 'formatSafeColumnValue');
        $this->assertNull($pinFormatRef->invoke($pinResolver, $colsByKey['public_docs'], $order, $req));

        // 2. AiRowDrillDownResolver
        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $req);
        /** @var AiRowDrillDownResolver $drillResolver */
        $drillResolver = $this->app->make(AiRowDrillDownResolver::class);
        $drillProposal = $drillResolver->resolve(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            rule: new AiRowDrillDownRule(
                action: 'open_detail',
                detailTab: null,
                subTableKey: null,
                targetLinkedTables: [],
                rulePatch: [],
                validatedQueryState: new TableQueryState(page: 1, perPage: 5),
                ruleChips: [],
            ),
            request: $req,
        );

        $drillJson = json_encode($drillProposal->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('visible-1.txt', $drillJson);
        $this->assertStringNotContainsString('hidden-1.txt', $drillJson);
        $this->assertStringNotContainsString('hidden-2.txt', $drillJson);
        $this->assertStringNotContainsString('policy-hidden.txt', $drillJson);
        $this->assertStringNotContainsString('secret-item.txt', $drillJson);

        // Fail-closed reflection check when $table/$config are omitted on AiRowDrillDownResolver::formatSafeColumnValue()
        $drillFormatRef = new ReflectionMethod($drillResolver, 'formatSafeColumnValue');
        $this->assertNull($drillFormatRef->invoke($drillResolver, $colsByKey['public_docs'], $order, $req));

        // 3. AiDiagnosticValueRedactor
        /** @var AiDiagnosticValueRedactor $baseRedactor */
        $baseRedactor = $this->app->make(AiDiagnosticValueRedactor::class);
        $redactor = $baseRedactor->forTable($table, $config, $aiConfig, $req);

        $this->assertTrue($redactor->isSensitiveTarget('docs'));
        $this->assertSame(['value' => null, 'redacted' => true], $redactor->formatValueForColumn($order, $colsByKey['docs'], 'docs'));
        $this->assertSame(['value' => null, 'redacted' => true], $redactor->formatValueForColumn($order, $colsByKey['secret_docs'], 'secret_docs'));
        $this->assertSame(['value' => 'visible-1.txt', 'redacted' => false], $redactor->formatValueForColumn($order, $colsByKey['public_docs'], 'public_docs'));
        $this->assertSame(['value' => null, 'redacted' => true], $redactor->formatCohortValue($order, 'docs', $order->docs));
        $this->assertSame(['value' => null, 'redacted' => true], $redactor->formatCohortValue($order, 'secret_docs', $order->secret_docs));

        // Fail-closed without $table/$config/$request context
        $contextlessRedactor = new AiDiagnosticValueRedactor($builder, $aiConfig, $req);
        $this->assertSame(['value' => null, 'redacted' => true], $contextlessRedactor->formatValueForColumn($order, $colsByKey['public_docs'], 'public_docs'));
        $this->assertSame(['value' => null, 'redacted' => true], (new AiDiagnosticValueRedactor)->formatValueForColumn($order, $colsByKey['public_docs'], 'public_docs'));

        // 4. ActionDryRunExecutor
        $dryRunRes = $this->actingAs($user)->postJson('/blind-ai-orders/action/preview', [
            'scope' => 'bulk',
            'action' => 'tag_order',
            'select_all_matching' => true,
            'query' => [],
            'excluded_keys' => [],
            'input' => [],
        ])->assertOk();

        $dryRunCols = array_column((array) $dryRunRes->json('sample_columns'), 'key');
        $this->assertNotContains('docs', $dryRunCols);
        $dryRunJson = json_encode($dryRunRes->json('sample_rows'), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('visible-1.txt', $dryRunJson);
        $this->assertStringNotContainsString('hidden-1.txt', $dryRunJson);
        $this->assertStringNotContainsString('hidden-2.txt', $dryRunJson);
        $this->assertStringNotContainsString('policy-hidden.txt', $dryRunJson);
        $this->assertStringNotContainsString('secret-item.txt', $dryRunJson);

        // 5. AiActionResolver
        $fakeAi = Tabula::fakeAi();
        $fakeAi->fakeActionResponse([
            'action_key' => 'tag_order',
            'scope' => 'bulk',
            'target_mode' => 'query',
            'target_query' => ['search' => 'AI-BLIND-1'],
            'input_values' => [],
            'explanation' => 'Tag matching orders.',
            'confidence' => 0.95,
        ]);

        $aiActionRes = $this->actingAs($user)->postJson('/blind-ai-orders/ai/action/propose', [
            'prompt' => 'Tag all orders',
        ])->assertOk();

        $aiActionCols = array_column((array) $aiActionRes->json('affected_items.columns'), 'key');
        $this->assertNotContains('docs', $aiActionCols);
        $aiActionJson = json_encode($aiActionRes->json('affected_items.rows'), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('visible-1.txt', $aiActionJson);
        $this->assertStringNotContainsString('hidden-1.txt', $aiActionJson);
        $this->assertStringNotContainsString('hidden-2.txt', $aiActionJson);
        $this->assertStringNotContainsString('policy-hidden.txt', $aiActionJson);
        $this->assertStringNotContainsString('secret-item.txt', $aiActionJson);

        // 6. AiSchemaSanitizer::extractRedactedSampleRows()
        /** @var TableQueryEngine $engine */
        $engine = $this->app->make(TableQueryEngine::class);
        $execution = $engine->execute($table, $config, new TableQueryState, $req);
        $sampleRows = $sanitizer->extractRedactedSampleRows($table, $config, $aiConfig, $execution, $req);
        $this->assertCount(1, $sampleRows);
        $this->assertArrayNotHasKey('docs', $sampleRows[0]);
        $this->assertSame('visible-1.txt', $sampleRows[0]['public_docs'] ?? null);
        $this->assertSame('', $sampleRows[0]['secret_docs'] ?? null);
        $sampleJson = json_encode($sampleRows, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('hidden-1.txt', $sampleJson);
        $this->assertStringNotContainsString('hidden-2.txt', $sampleJson);
        $this->assertStringNotContainsString('policy-hidden.txt', $sampleJson);
        $this->assertStringNotContainsString('secret-item.txt', $sampleJson);
        $this->assertStringNotContainsString('seed/', $sampleJson);

        // 7. AiPrefillSchemaBuilder::buildExportSchema() omits authorizeView(false) column
        /** @var AiPrefillSchemaBuilder $prefillBuilder */
        $prefillBuilder = $this->app->make(AiPrefillSchemaBuilder::class);
        $exportPrefill = $prefillBuilder->buildExportSchema($table, $config, $aiConfig, $builder, $req);
        $this->assertIsArray($exportPrefill);
        $prefillKeys = array_column((array) ($exportPrefill['columns'] ?? []), 'key');
        $this->assertNotContains('docs', $prefillKeys);

        // 8. AiBatchEditStager::resolveSafeLabelColumns() excludes AttachmentCell so validation_skipped row_label never leaks hidden filenames
        /** @var AiBatchEditStager $batchStager */
        $batchStager = $this->app->make(AiBatchEditStager::class);
        $batchAiConfig = (clone $aiConfig)->excludeColumns(['order_number']);
        $batchSchema = $sanitizer->buildSchema($table, $config, $batchAiConfig, $req);
        $editableCols = $sanitizer->buildEditableColumns($table, $config, $batchAiConfig, $req);
        $batchResult = $batchStager->stage(
            table: $table,
            config: $config,
            aiConfig: $batchAiConfig,
            schema: $batchSchema,
            editableColumns: $editableCols,
            driverResponse: new AiBatchEditDriverResponse(
                targetScope: 'query',
                targetQuery: ['search' => 'AI-BLIND-1'],
                edits: [
                    ['column_key' => 'owner_id', 'interaction' => 'toggle', 'value' => 'not-a-boolean'],
                ],
                explanation: 'Attempt invalid edit.',
            ),
            rawCurrentState: [],
            selectedRowKeys: [],
            decodedSelectedIds: [],
            request: $req,
        );
        $batchJson = json_encode($batchResult->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('hidden-1.txt', $batchJson);
        $this->assertStringNotContainsString('policy-hidden.txt', $batchJson);
        $this->assertStringNotContainsString('secret-item.txt', $batchJson);
        $this->assertSame('Row', $batchResult->validationSkipped[0]['row_label'] ?? null);
    }

    private function makeUser(int $id, string $name): Authenticatable
    {
        return new class($id, $name) extends Authenticatable
        {
            public function __construct(int $id, string $name)
            {
                $this->id = $id;
                $this->name = $name;
            }

            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): mixed
            {
                return $this->attributes['id'];
            }
        };
    }
}

final class SecAttOrder extends Model
{
    protected $table = 'sec_att_orders';

    protected $guarded = [];

    /** @return HasMany<SecAttDoc, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(SecAttDoc::class, 'order_id');
    }
}

final class SecAttNoPolicyOrder extends Model
{
    protected $table = 'sec_att_orders';

    protected $guarded = [];
}

final class SecAttDoc extends Model
{
    protected $table = 'sec_att_docs';

    protected $guarded = [];
}

final class SecAttOrderPolicy
{
    public function viewAny($user): bool
    {
        return $user !== null;
    }

    public function view($user, SecAttOrder $order): bool
    {
        return $user !== null;
    }

    public function update($user, SecAttOrder $order): bool
    {
        return $user !== null && (int) $user->getAuthIdentifier() === (int) $order->owner_id;
    }
}

final class SecAttachmentOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecAttOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('docs')->jsonColumn('docs')->disk('private')->allowUpload()->allowDelete(),
        ];
    }
}

final class ActiveContentSvgOptInTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecAttOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('docs')
                ->jsonColumn('docs')
                ->disk('private')
                ->acceptedMimes(['image/svg+xml'])
                ->allowUpload()
                ->allowDelete(),
        ];
    }
}

final class StrictScanOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecAttOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('docs')
                ->jsonColumn('docs')
                ->disk('private')
                ->scanner('fake')
                ->blockUnscanned(true)
                ->deleteQuarantinedOnUpload(true)
                ->allowUpload(),
        ];
    }
}

final class QuarantineRetainOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecAttOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('docs')
                ->jsonColumn('docs')
                ->disk('private')
                ->scanner('fake')
                ->blockUnscanned(true)
                ->deleteQuarantinedOnUpload(false)
                ->allowUpload(),
        ];
    }
}

final class NonStrictPendingOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecAttOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('docs')
                ->jsonColumn('docs')
                ->disk('private')
                ->scanner('fake')
                ->blockUnscanned(false)
                ->allowUpload(),
        ];
    }
}

final class PolicyLockedIdempotentTable extends AbstractTable
{
    public function name(): string
    {
        return 'policy_att_orders';
    }

    public function query(): Builder
    {
        return SecAttOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('docs')->jsonColumn('docs')->disk('private')->allowUpload()->allowDelete(),
            AttachmentColumn::make('public_docs')
                ->jsonColumn('public_docs')
                ->disk('private')
                ->allowUpload()
                ->allowDelete()
                ->authorizeUpload(static fn (Request $req): bool => $req->user() !== null)
                ->authorizeDelete(static fn (Request $req): bool => $req->user() !== null),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy()
            ->lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors: true);
    }
}

final class PublicEmbedAndCacheTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function query(): Builder
    {
        return SecAttOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('docs')
                ->jsonColumn('docs')
                ->disk('private')
                ->signedUrlTtlSeconds(120)
                ->allowUpload(),
            AttachmentColumn::make('public_docs')
                ->jsonColumn('public_docs')
                ->disk('private')
                ->signedUrlTtlSeconds(120)
                ->allowPublicEmbedPreview(true)
                ->allowUpload(),
            AttachmentColumn::make('secret_docs')
                ->jsonColumn('secret_docs')
                ->disk('private')
                ->sensitive()
                ->allowPublicEmbedPreview(true)
                ->allowUpload(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->cache(ttlSeconds: 600, varyByUser: false);
    }
}

final class DataSourceUsePolicyNoPolicyClassTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make([
            ['id' => 1, 'order_number' => 'DS-1'],
        ]);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('docs')->arrayProvider()->allowUpload()->allowDelete(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy();
    }
}

final class EloquentUsePolicyNoPolicyClassTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecAttNoPolicyOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('docs')->jsonColumn('docs')->disk('private')->allowUpload()->allowDelete(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy();
    }
}

final class TypedClosuresAttachmentTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecAttOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('docs')
                ->jsonColumn('docs')
                ->disk('private')
                ->allowUpload(static fn (Request $req, SecAttOrder $row): bool => (int) $row->owner_id === (int) $req->user()?->getAuthIdentifier())
                ->allowDelete(static fn (Request $req, SecAttOrder $row, AttachmentRecord $item): bool => (int) $row->owner_id === (int) $req->user()?->getAuthIdentifier() && ! str_contains($item->name, 'locked'))
                ->allowDownload(static fn (Request $req, SecAttOrder $row, AttachmentRecord $item): bool => ! str_contains($item->name, 'nodl'))
                ->allowPreview(static fn (Request $req, SecAttOrder $row, AttachmentRecord $item): bool => ! str_contains($item->name, 'noprev')),
        ];
    }
}

final class BlindUploadDeletePolicy
{
    public function viewAny($user): bool
    {
        return $user !== null;
    }

    public function view($user, SecAttOrder $order): bool
    {
        return $user !== null;
    }

    public function viewAttachments($user, SecAttOrder $order): bool
    {
        return false;
    }

    public function uploadAttachment($user, SecAttOrder $order): bool
    {
        return $user !== null;
    }

    public function deleteAttachment($user, SecAttOrder $order): bool
    {
        return $user !== null;
    }
}

final class BlindUploadDeleteTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecAttOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('docs')
                ->jsonColumn('docs')
                ->disk('private')
                ->authorizeView(false)
                ->allowUpload(true)
                ->allowDelete(true),
            AttachmentColumn::make('public_docs')
                ->jsonColumn('public_docs')
                ->disk('private')
                ->authorizeView(static fn (Request $req, SecAttOrder $row, AttachmentRecord $item): bool => ! str_starts_with($item->name, 'secret-'))
                ->allowPreview(static fn (Request $req, SecAttOrder $row, AttachmentRecord $item): bool => ! str_starts_with($item->name, 'noprev-'))
                ->allowUpload(true)
                ->allowDelete(true),
            AttachmentColumn::make('secret_docs')
                ->jsonColumn('secret_docs')
                ->disk('private')
                ->allowUpload(true)
                ->allowDelete(true),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy();
    }
}

final class PublicEmbedExplicitAuthTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function query(): Builder
    {
        return SecAttOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('docs')
                ->jsonColumn('docs')
                ->disk('private')
                ->allowPublicEmbedPreview(true)
                ->authorizeView(false),
            AttachmentColumn::make('public_docs')
                ->jsonColumn('public_docs')
                ->disk('private')
                ->allowPublicEmbedPreview(true)
                ->authorizeView(static fn (Request $req, SecAttOrder $row, AttachmentRecord $item): bool => $item->name !== 'hidden.png')
                ->allowPreview(static fn (Request $req, SecAttOrder $row, AttachmentRecord $item): bool => $item->name !== 'noprev.png')
                ->allowDownload(static fn (Request $req, SecAttOrder $row, AttachmentRecord $item): bool => $item->name !== 'nodl.png'),
            AttachmentColumn::make('secret_docs')
                ->jsonColumn('secret_docs')
                ->disk('private')
                ->allowPublicEmbedPreview(true)
                ->authorizeDownload(static fn (Request $req, SecAttOrder $row, AttachmentRecord $item): bool => $item->name !== 'nodl-auth.png'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(true);
    }
}

final class BlindUploadExportAndAiTable extends AbstractTable
{
    public function query(): Builder
    {
        return SecAttOrder::query();
    }

    public function rowComponent(): ?ExpandableRow
    {
        return ExpandableRow::make()
            ->presentation(DetailPresentation::SlideOver)
            ->detail(static function (RowDetail $detail): void {
                $detail->keyValue(['Order' => 'Info']);
            });
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')
                ->searchable(),
            TextColumn::make('owner_id')
                ->exportable(false)
                ->component(ToggleCell::make()->authorize(true)),
            AttachmentColumn::make('docs')
                ->jsonColumn('docs')
                ->disk('private')
                ->authorizeView(false)
                ->allowUpload(true)
                ->allowDelete(true),
            AttachmentColumn::make('public_docs')
                ->jsonColumn('public_docs')
                ->disk('private')
                ->authorizeView(static fn (Request $req, SecAttOrder $row, AttachmentRecord $item): bool => ! str_starts_with($item->name, 'secret-'))
                ->exportSlots(minSlots: 2, maxSlots: 2, autoExpand: true)
                ->allowUpload(true)
                ->allowDelete(true),
            AttachmentColumn::make('secret_docs')
                ->jsonColumn('secret_docs')
                ->disk('private')
                ->allowUpload(true)
                ->allowDelete(true),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('tag_order', 'Tag Order')
                ->authorize(true)
                ->aiCallable()
                ->dryRun(DryRunConfig::make()->sampleColumns(['order_number', 'docs', 'public_docs', 'secret_docs']))
                ->handle(static fn (): ActionResult => ActionResult::success('Tagged.')),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->allowColumnSelection(true)
            ->multiSelectMode(XlsxMultiSelectMode::Delimited)
            ->allowMultiSelectModeSelection([XlsxMultiSelectMode::Delimited, XlsxMultiSelectMode::Slots]);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy()
            ->allowBatchCellEditing(true)
            ->ai(
                AiConfig::make()
                    ->pinRows(true)
                    ->pinRowSummaryColumns(['docs', 'public_docs', 'secret_docs'])
                    ->rowDrillDown(true)
                    ->rowDrillDownSummaryColumns(['docs', 'public_docs', 'secret_docs'])
                    ->actions(true)
                    ->bulkActions(true)
                    ->actionPreviewColumns(['order_number', 'docs', 'public_docs', 'secret_docs'])
                    ->batchEdits(true)
                    ->exportPrefill(true)
                    ->allowRowSample(true),
            );
    }
}
