<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\FrozenSnapshots;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tabula\AbstractTable;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\ExportDriver;
use Tabula\Contracts\FrozenSnapshotStore;
use Tabula\Events\FrozenSnapshotTamperDetected;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotListResult;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotSignOff;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;
use Tabula\FrozenSnapshots\Enums\MaskedColumnPolicy;
use Tabula\FrozenSnapshots\FrozenSnapshotConfig;
use Tabula\FrozenSnapshots\FrozenSnapshotManager;
use Tabula\FrozenSnapshots\FrozenSnapshotSigner;
use Tabula\FrozenSnapshots\Storage\ArrayFrozenSnapshotBlobStorage;
use Tabula\TableConfig;
use Tabula\TableContext;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class FrozenSnapshotSecurityAndExportTest extends TestCase
{
    private const array CONTRACT_HEADERS = ['X-Tabula-Contract' => '1'];

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Config::set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        Config::set('tabula.frozen_snapshots.driver', 'database');
        Config::set('tabula.frozen_snapshots.blob.driver', 'array');

        $migration = require __DIR__.'/../../../database/migrations/create_tabula_frozen_snapshots_table.php.stub';
        $migration->up();

        Route::table('/sec-redacted', SecRedactedOrdersTable::class)->name('sec.redacted');
        Route::table('/sec-omit', SecOmitOrdersTable::class)->name('sec.omit');
        Route::table('/sec-unmasked', SecAllowUnmaskedOrdersTable::class)->name('sec.unmasked');
        Route::table('/sec-other-table', SecOtherOrdersTable::class)->name('sec.other');
        Route::table('/sec-policy', SecPolicyOrdersTable::class)->name('sec.policy');
    }

    public function test_masked_column_policies_prevent_pii_escalation_across_read_export_and_diff(): void
    {
        Order::create([
            'order_number' => '=SUM(A1)', // Also verifies formula injection sanitization on CSV export!
            'amount_cents' => 42000,
            'currency' => 'USD',
            'internal_secret' => 'TAX-99-8821',
            'notes' => 'Confidential CFO memo',
        ]);

        $admin = new GenericUser(['id' => 1, 'is_admin' => true, 'can_see_notes' => true]);
        $analyst = new GenericUser(['id' => 2, 'is_admin' => false, 'can_see_notes' => false]);

        // 1. Default MaskedColumnPolicy::Redacted redacts internal_secret in blob even for admin with revealable().
        $redactedCapture = $this->actingAs($admin)->postJson('/sec-redacted/frozen-snapshots', [
            'period_label' => 'Redacted Close',
        ], self::CONTRACT_HEADERS)->assertStatus(201);
        $redactedId = (string) $redactedCapture->json('snapshot.id');

        $blobStorage = $this->app->make(FrozenSnapshotManager::class)->blobs('array');
        $this->assertInstanceOf(ArrayFrozenSnapshotBlobStorage::class, $blobStorage);
        $rawPath = (string) DB::table('tabula_frozen_snapshots')->where('id', $redactedId)->value('storage_path');
        $rawJsonl = (string) gzdecode((string) $blobStorage->getRawBytes($rawPath));
        $this->assertStringNotContainsString('TAX-99-8821', $rawJsonl);
        $this->assertStringContainsString('•••••••8821', $rawJsonl);

        $viewRedacted = $this->actingAs($admin)->getJson("/sec-redacted/frozen-snapshots/{$redactedId}", self::CONTRACT_HEADERS)->assertOk();
        $this->assertSame('•••••••8821', $viewRedacted->json('data.0.cells.internal_secret'));
        $this->assertSame([], $viewRedacted->json('data.0._interactions') ?? []);

        // 2. MaskedColumnPolicy::Omit excludes MaskedTextCell & sensitive columns completely.
        $omitCapture = $this->actingAs($admin)->postJson('/sec-omit/frozen-snapshots', [
            'period_label' => 'Omitted Close',
        ], self::CONTRACT_HEADERS)->assertStatus(201);
        $omitId = (string) $omitCapture->json('snapshot.id');
        $omitView = $this->actingAs($admin)->getJson("/sec-omit/frozen-snapshots/{$omitId}", self::CONTRACT_HEADERS)->assertOk();
        $this->assertSame(['order_number', 'amount_cents'], array_column($omitView->json('columns'), 'key'));
        $this->assertArrayNotHasKey('internal_secret', $omitView->json('data.0.cells'));

        // 3. AllowUnmaskedIfAuthorized allows admin unmasked, but analyst gets re-masked & viewer-invisible 'notes' stripped!
        $unmaskedCapture = $this->actingAs($admin)->postJson('/sec-unmasked/frozen-snapshots', [
            'period_label' => 'Unmasked Close',
        ], self::CONTRACT_HEADERS)->assertStatus(201);
        $unmaskedId = (string) $unmaskedCapture->json('snapshot.id');

        $analystView = $this->actingAs($analyst)->getJson("/sec-unmasked/frozen-snapshots/{$unmaskedId}", self::CONTRACT_HEADERS)->assertOk();
        $this->assertSame('•••••••8821', $analystView->json('data.0.cells.internal_secret'));
        $this->assertArrayNotHasKey('notes', $analystView->json('data.0.cells'));
        $this->assertNotContains('notes', array_column($analystView->json('columns'), 'key'));

        // Analyst live diff also keeps internal_secret redacted.
        Order::query()->update(['amount_cents' => 45000]);
        $analystDiff = $this->actingAs($analyst)->getJson("/sec-unmasked/frozen-snapshots/{$unmaskedId}/diff", self::CONTRACT_HEADERS)->assertOk();
        $this->assertSame('•••••••8821', $analystDiff->json('changes.0.frozen_cells.internal_secret'));
        $this->assertSame('•••••••8821', $analystDiff->json('changes.0.live_cells.internal_secret'));

        // Analyst CSV export includes Verification Certificate, masks secret, omits 'notes', and sanitizes '=SUM(A1)'.
        $csvRes = $this->actingAs($analyst)->post("/sec-unmasked/frozen-snapshots/{$unmaskedId}/export", [
            'format' => 'csv',
        ], self::CONTRACT_HEADERS);
        $csvRes->assertOk();
        ob_start();
        $csvRes->sendContent();
        $csvBody = (string) ob_get_clean();

        $this->assertStringContainsString('FROZEN SNAPSHOT VERIFICATION CERTIFICATE', $csvBody);
        $this->assertStringContainsString('VERIFIED', $csvBody);
        $this->assertStringContainsString('•••••••8821', $csvBody);
        $this->assertStringNotContainsString('TAX-99-8821', $csvBody);
        $this->assertStringNotContainsString('Confidential CFO memo', $csvBody);
        $this->assertStringContainsString("'=SUM(A1)", $csvBody);
    }

    public function test_export_formats_csv_xlsx_pdf_fallback_and_custom_pdf_driver(): void
    {
        Order::create(['order_number' => 'EXP-1', 'amount_cents' => 1500]);

        $user = new GenericUser(['id' => 1, 'is_admin' => true, 'can_see_notes' => true]);
        $res = $this->actingAs($user)->postJson('/sec-unmasked/frozen-snapshots', [
            'period_label' => 'Export Matrix',
        ], self::CONTRACT_HEADERS)->assertStatus(201);
        $id = (string) $res->json('snapshot.id');

        // XLSX binary stream.
        $xlsxRes = $this->actingAs($user)->post("/sec-unmasked/frozen-snapshots/{$id}/export", [
            'format' => 'xlsx',
        ], self::CONTRACT_HEADERS)->assertOk();
        ob_start();
        $xlsxRes->sendContent();
        $xlsxBytes = (string) ob_get_clean();
        $this->assertStringStartsWith('PK', $xlsxBytes); // Valid ZIP/XLSX container.

        // Built-in default PdfExportDriver streams valid %PDF-1.4 when enabled by default.
        $defaultPdfRes = $this->actingAs($user)->post("/sec-unmasked/frozen-snapshots/{$id}/export", [
            'format' => 'pdf',
        ], self::CONTRACT_HEADERS)->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $defaultPdfRes->headers->get('Content-Type'));
        ob_start();
        $defaultPdfRes->sendContent();
        $defaultPdfBytes = (string) ob_get_clean();
        $this->assertStringStartsWith('%PDF-1.4', $defaultPdfBytes);
        $this->assertStringContainsString('%%EOF', $defaultPdfBytes);
        $this->assertStringContainsString('FROZEN SNAPSHOT VERIFICATION CERTIFICATE', $defaultPdfBytes);

        // Missing PDF driver + no html_print fallback -> 422 frozen_snapshot_unsupported_export_format.
        Config::set('tabula.exports.drivers.pdf.driver', null);
        Config::set('tabula.frozen_snapshots.pdf_fallback', null);
        $this->actingAs($user)->postJson("/sec-unmasked/frozen-snapshots/{$id}/export", [
            'format' => 'pdf',
        ], self::CONTRACT_HEADERS)
            ->assertStatus(422)
            ->assertJsonPath('code', 'frozen_snapshot_unsupported_export_format')
            ->assertJsonPath('error_code', 'frozen_snapshot_unsupported_export_format');

        // html_print fallback -> 200 text/html certificate.
        Config::set('tabula.frozen_snapshots.pdf_fallback', 'html_print');
        $htmlRes = $this->actingAs($user)->post("/sec-unmasked/frozen-snapshots/{$id}/export", [
            'format' => 'pdf',
        ], self::CONTRACT_HEADERS)->assertOk();
        $this->assertStringContainsString('text/html', (string) $htmlRes->headers->get('Content-Type'));
        $this->assertStringContainsString('FROZEN SNAPSHOT VERIFICATION CERTIFICATE', (string) $htmlRes->getContent());

        // Custom PDF driver via Tabula::extendExportDriver('pdf', ...)
        Tabula::extendExportDriver('pdf', static fn (): ExportDriver => new class implements ExportDriver
        {
            public function format(): string
            {
                return 'pdf';
            }

            public function extension(): string
            {
                return 'pdf';
            }

            public function mimeType(): string
            {
                return 'application/pdf';
            }

            public function stream(string $filename, array $headers, iterable $rows): StreamedResponse
            {
                return response()->streamDownload(static function (): void {
                    echo '%PDF-1.4 MOCK';
                }, "{$filename}.pdf", ['Content-Type' => 'application/pdf']);
            }

            public function writeToFile(string $localPath, array $headers, iterable $rows): void
            {
                file_put_contents($localPath, '%PDF-1.4 MOCK');
            }
        });
        $pdfRes = $this->actingAs($user)->post("/sec-unmasked/frozen-snapshots/{$id}/export", [
            'format' => 'pdf',
        ], self::CONTRACT_HEADERS)->assertOk();
        ob_start();
        $pdfRes->sendContent();
        $this->assertSame('%PDF-1.4 MOCK', ob_get_clean());
    }

    public function test_enforces_cross_tenant_and_cross_table_404_isolation_and_policy_abilities(): void
    {
        Order::create(['order_number' => 'ISO-1', 'amount_cents' => 2500]);

        $activeTenant = 'tenant-alpha';
        Tabula::resolveTenantUsing(static function () use (&$activeTenant): string {
            return $activeTenant;
        });

        try {
            $owner = new GenericUser(['id' => 1, 'role' => 'creator', 'is_admin' => true, 'can_see_notes' => true]);
            $res = $this->actingAs($owner)->postJson('/sec-redacted/frozen-snapshots', [
                'period_label' => 'Alpha Tenant Close',
            ], self::CONTRACT_HEADERS)->assertStatus(201);
            $id = (string) $res->json('snapshot.id');

            // Cross-table ID on different route returns 404 on every endpoint.
            $this->actingAs($owner)->getJson("/sec-other-table/frozen-snapshots/{$id}", self::CONTRACT_HEADERS)->assertStatus(404);
            $this->actingAs($owner)->deleteJson("/sec-other-table/frozen-snapshots/{$id}", [], self::CONTRACT_HEADERS)->assertStatus(404);

            // Cross-tenant access returns 404 across all endpoints.
            $activeTenant = 'tenant-beta';
            $this->actingAs($owner)->getJson('/sec-redacted/frozen-snapshots', self::CONTRACT_HEADERS)->assertOk()->assertJsonCount(0, 'data');
            $this->actingAs($owner)->getJson("/sec-redacted/frozen-snapshots/{$id}", self::CONTRACT_HEADERS)->assertStatus(404);
            $this->actingAs($owner)->getJson("/sec-redacted/frozen-snapshots/{$id}/status", self::CONTRACT_HEADERS)->assertStatus(404);
            $this->actingAs($owner)->postJson("/sec-redacted/frozen-snapshots/{$id}/sign-off", [], self::CONTRACT_HEADERS)->assertStatus(404);
            $this->actingAs($owner)->postJson("/sec-redacted/frozen-snapshots/{$id}/export", ['format' => 'csv'], self::CONTRACT_HEADERS)->assertStatus(404);
            $this->actingAs($owner)->getJson("/sec-redacted/frozen-snapshots/{$id}/diff", self::CONTRACT_HEADERS)->assertStatus(404);
            $this->actingAs($owner)->deleteJson("/sec-redacted/frozen-snapshots/{$id}", [], self::CONTRACT_HEADERS)->assertStatus(404);
        } finally {
            Tabula::clearTenantResolver();
        }

        // Policy abilities: Model Policy vs explicit closure precedence!
        $guestRole = new GenericUser(['id' => 10, 'role' => 'viewer']);
        $creatorRole = new GenericUser(['id' => 11, 'role' => 'creator']);
        $approverRole = new GenericUser(['id' => 12, 'role' => 'approver']);
        $adminRole = new GenericUser(['id' => 13, 'role' => 'admin']);

        // viewer cannot create -> 403, creator can create -> 201 (explicit closure overrides Policy for create!).
        $this->actingAs($guestRole)->postJson('/sec-policy/frozen-snapshots', ['period_label' => 'Denied'], self::CONTRACT_HEADERS)->assertStatus(403);
        $created = $this->actingAs($creatorRole)->postJson('/sec-policy/frozen-snapshots', ['period_label' => 'Policy Test'], self::CONTRACT_HEADERS)->assertStatus(201);
        $pid = (string) $created->json('snapshot.id');

        // Policy allows signOff ONLY for approver/admin, denies creator.
        $this->actingAs($creatorRole)->postJson("/sec-policy/frozen-snapshots/{$pid}/sign-off", [], self::CONTRACT_HEADERS)->assertStatus(403);
        $this->actingAs($approverRole)->postJson("/sec-policy/frozen-snapshots/{$pid}/sign-off", [], self::CONTRACT_HEADERS)->assertOk();

        // Policy allows delete ONLY for admin.
        $this->actingAs($approverRole)->deleteJson("/sec-policy/frozen-snapshots/{$pid}", [], self::CONTRACT_HEADERS)->assertStatus(403);
        $this->actingAs($adminRole)->deleteJson("/sec-policy/frozen-snapshots/{$pid}", [], self::CONTRACT_HEADERS)->assertOk();
    }

    public function test_tampered_snapshot_fails_closed_on_export_sign_off_and_diff_and_octane_isolation(): void
    {
        Event::fake([FrozenSnapshotTamperDetected::class]);
        Order::create(['order_number' => 'TMP-1', 'amount_cents' => 3000]);

        $creator = new GenericUser(['id' => 1, 'is_admin' => true, 'can_see_notes' => true]);
        $reviewer = new GenericUser(['id' => 2, 'is_admin' => false, 'can_see_notes' => false]);

        $res = $this->actingAs($creator)->postJson('/sec-redacted/frozen-snapshots', [
            'period_label' => 'Original Label',
        ], self::CONTRACT_HEADERS)->assertStatus(201);
        $id = (string) $res->json('snapshot.id');

        // Request 1 cleanly verifies and serves Archive View.
        $this->actingAs($reviewer)->getJson("/sec-redacted/frozen-snapshots/{$id}", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('integrity.status', 'verified');

        // Mutate period_label directly in SQLite (simulating DB tampering under Octane between requests!).
        DB::table('tabula_frozen_snapshots')->where('id', $id)->update(['period_label' => 'Fraudulent Label']);

        // Request 2 gets fresh Request cache and detects tampering cleanly: sign-off/export/diff fail closed (409)!
        $this->actingAs($reviewer)->postJson("/sec-redacted/frozen-snapshots/{$id}/sign-off", [], self::CONTRACT_HEADERS)
            ->assertStatus(409)
            ->assertJsonPath('code', 'frozen_snapshot_integrity_failed')
            ->assertJsonPath('error_code', 'frozen_snapshot_integrity_failed')
            ->assertJsonPath('integrity_status', 'tampered');

        $this->actingAs($reviewer)->postJson("/sec-redacted/frozen-snapshots/{$id}/export", ['format' => 'csv'], self::CONTRACT_HEADERS)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'frozen_snapshot_integrity_failed');

        $this->actingAs($reviewer)->getJson("/sec-redacted/frozen-snapshots/{$id}/diff", self::CONTRACT_HEADERS)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'frozen_snapshot_integrity_failed');

        // With blockTamperedReads=false on sec-redacted, Archive Mode still loads with tamper banner metadata;
        // when block_tampered_reads=true, GET show also fails closed with 409!
        $this->actingAs($reviewer)->getJson("/sec-redacted/frozen-snapshots/{$id}", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('integrity.status', 'tampered');

        Config::set('tabula.frozen_snapshots.block_tampered_reads', true);
        FrozenSnapshotSigner::flushRequestCache();
        $this->actingAs($reviewer)->getJson("/sec-redacted/frozen-snapshots/{$id}", self::CONTRACT_HEADERS)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'frozen_snapshot_integrity_failed');

        // Direct DB tampering of columns_manifest (e.g., stripping masked flag) is caught as columns_manifest_mismatch.
        DB::table('tabula_frozen_snapshots')->where('id', $id)->update([
            'period_label' => 'Original Label',
            'columns_manifest' => json_encode([
                ['key' => 'order_number', 'label' => 'Order Number', 'component' => 'tabula:text', 'align' => 'left', 'sortable' => true, 'searchable' => false, 'type' => 'string', 'masked' => false, 'component_props' => []],
                ['key' => 'internal_secret', 'label' => 'Internal Secret', 'component' => 'tabula:masked-text', 'align' => 'left', 'sortable' => false, 'searchable' => false, 'type' => 'string', 'masked' => false, 'component_props' => []],
            ], JSON_THROW_ON_ERROR),
        ]);
        FrozenSnapshotSigner::flushRequestCache();

        $this->actingAs($reviewer)->postJson("/sec-redacted/frozen-snapshots/{$id}/export", ['format' => 'csv'], self::CONTRACT_HEADERS)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'frozen_snapshot_integrity_failed')
            ->assertJsonPath('integrity_status', 'tampered');

        Event::assertDispatched(FrozenSnapshotTamperDetected::class);
    }

    public function test_enforces_cross_route_parameter_isolation_across_all_frozen_snapshot_endpoints(): void
    {
        $teamAlpha = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamBeta = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        Order::create(['team_id' => $teamAlpha->id, 'order_number' => 'ALPHA-1', 'amount_cents' => 1100]);
        Order::create(['team_id' => $teamBeta->id, 'order_number' => 'BETA-1', 'amount_cents' => 2200]);

        Config::set('tabula.routing.export_throttle', null);
        Config::set('tabula.routing.frozen_snapshot_capture_throttle', null);
        Config::set('tabula.routing.frozen_snapshot_read_throttle', null);

        Route::model('team', Team::class);
        Route::table('/sec-teams/{team}/orders', SecTeamScopedOrdersTable::class)
            ->name('sec.teams.orders')
            ->middleware(SubstituteBindings::class);

        $manager = $this->app->make(FrozenSnapshotManager::class);
        $baseTable = new SecTeamScopedOrdersTable;

        $this->assertNull($manager->resolveScopeFingerprint($baseTable));

        $modelCtxFp = $manager->resolveScopeFingerprint(
            $baseTable->withContext(TableContext::empty()->withRouteParams(['team' => $teamAlpha])),
        );
        $slugCtxFp = $manager->resolveScopeFingerprint(
            $baseTable->withContext(TableContext::empty()->withRouteParams(['team' => 'alpha'])),
        );
        $this->assertNotNull($modelCtxFp);
        $this->assertSame($modelCtxFp, $slugCtxFp);

        $orderedA = $manager->resolveScopeFingerprint(
            $baseTable->withContext(TableContext::empty()->withRouteParams([
                'b' => SecRouteScopeEnum::Open,
                'a' => ['y' => 2, 'x' => 1],
            ])),
        );
        $orderedB = $manager->resolveScopeFingerprint(
            $baseTable->withContext(TableContext::empty()->withRouteParams([
                'a' => ['x' => 1, 'y' => 2],
                'b' => 'open',
            ])),
        );
        $this->assertSame($orderedA, $orderedB);

        $creator = new GenericUser(['id' => 1, 'name' => 'Team Creator']);
        $reviewer = new GenericUser(['id' => 2, 'name' => 'Team Reviewer']);

        $captureRes = $this->actingAs($creator)->postJson('/sec-teams/alpha/orders/frozen-snapshots', [
            'period_label' => 'Alpha Q1 Close',
            'retention_days' => 0,
        ], self::CONTRACT_HEADERS)->assertStatus(201);

        $alphaId = (string) $captureRes->json('snapshot.id');

        // Team Alpha lists and accesses its own snapshot normally.
        $this->actingAs($reviewer)->getJson('/sec-teams/alpha/orders/frozen-snapshots', self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $alphaId);
        $this->actingAs($reviewer)->getJson("/sec-teams/alpha/orders/frozen-snapshots/{$alphaId}", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('data.0.cells.order_number', 'ALPHA-1');
        $this->actingAs($reviewer)->getJson("/sec-teams/alpha/orders/frozen-snapshots/{$alphaId}/status", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('status', 'ready');

        // Team Beta MUST NOT see or act on Team Alpha's snapshot across ANY endpoint.
        $this->actingAs($reviewer)->getJson('/sec-teams/beta/orders/frozen-snapshots', self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->actingAs($reviewer)->getJson("/sec-teams/beta/orders/frozen-snapshots/{$alphaId}", self::CONTRACT_HEADERS)->assertStatus(404);
        $this->actingAs($reviewer)->getJson("/sec-teams/beta/orders/frozen-snapshots/{$alphaId}/status", self::CONTRACT_HEADERS)->assertStatus(404);
        $this->actingAs($reviewer)->postJson("/sec-teams/beta/orders/frozen-snapshots/{$alphaId}/sign-off", [], self::CONTRACT_HEADERS)->assertStatus(404);
        $this->actingAs($reviewer)->postJson("/sec-teams/beta/orders/frozen-snapshots/{$alphaId}/export", ['format' => 'csv'], self::CONTRACT_HEADERS)->assertStatus(404);
        $this->actingAs($reviewer)->getJson("/sec-teams/beta/orders/frozen-snapshots/{$alphaId}/diff", self::CONTRACT_HEADERS)->assertStatus(404);
        $this->actingAs($reviewer)->deleteJson("/sec-teams/beta/orders/frozen-snapshots/{$alphaId}", [], self::CONTRACT_HEADERS)->assertStatus(404);

        // Team Alpha can still sign off, export, diff, and delete its own snapshot; max_snapshots_per_table=1 is also scoped per team.
        $this->actingAs($reviewer)->postJson("/sec-teams/alpha/orders/frozen-snapshots/{$alphaId}/sign-off", [], self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('snapshot.status', 'signed_off');
        $this->actingAs($reviewer)->postJson("/sec-teams/alpha/orders/frozen-snapshots/{$alphaId}/export", ['format' => 'csv'], self::CONTRACT_HEADERS)->assertOk();
        $this->actingAs($reviewer)->getJson("/sec-teams/alpha/orders/frozen-snapshots/{$alphaId}/diff", self::CONTRACT_HEADERS)->assertOk();

        // Team Alpha is at limit 1, Team Beta is still allowed to create 1!
        $this->actingAs($creator)->postJson('/sec-teams/alpha/orders/frozen-snapshots', [
            'period_label' => 'Alpha Exceeds',
            'retention_days' => 0,
        ], self::CONTRACT_HEADERS)->assertStatus(422)->assertJsonPath('error_code', 'frozen_snapshot_limit_exceeded');

        $betaCreate = $this->actingAs($creator)->postJson('/sec-teams/beta/orders/frozen-snapshots', [
            'period_label' => 'Beta Q1 Close',
            'retention_days' => 0,
        ], self::CONTRACT_HEADERS)->assertStatus(201);
        $betaId = (string) $betaCreate->json('snapshot.id');

        $this->actingAs($reviewer)->getJson("/sec-teams/alpha/orders/frozen-snapshots/{$betaId}", self::CONTRACT_HEADERS)->assertStatus(404);

        $this->actingAs($creator)->deleteJson("/sec-teams/alpha/orders/frozen-snapshots/{$alphaId}", [], self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('deleted', true);

        // Locked re-check inside handleSignOffForTable() also uses resolveScopeFingerprint($table) and returns 404 if locked record scope mismatches.
        $lockedMismatch = new class($this->app->make(FrozenSnapshotManager::class)->store('database'), $betaId) implements FrozenSnapshotStore
        {
            public function __construct(
                private readonly FrozenSnapshotStore $inner,
                private readonly string $targetId,
            ) {}

            public function isServerBacked(): bool
            {
                return true;
            }

            public function create(FrozenSnapshotRecord $record): FrozenSnapshotRecord
            {
                return $this->inner->create($record);
            }

            public function find(string $id, string $tableName, ?string $tenantScope): ?FrozenSnapshotRecord
            {
                return $this->inner->find($id, $tableName, $tenantScope);
            }

            public function list(string $tableName, ?string $tenantScope, array $filters = [], int $page = 1, int $perPage = 20): FrozenSnapshotListResult
            {
                return $this->inner->list($tableName, $tenantScope, $filters, $page, $perPage);
            }

            public function markCapturing(string $id, string $tableName, ?string $tenantScope): bool
            {
                return $this->inner->markCapturing($id, $tableName, $tenantScope);
            }

            public function markReady(FrozenSnapshotRecord $sealedRecord): FrozenSnapshotRecord
            {
                return $this->inner->markReady($sealedRecord);
            }

            public function markFailed(string $id, string $tableName, ?string $tenantScope, string $errorMessage): bool
            {
                return $this->inner->markFailed($id, $tableName, $tenantScope, $errorMessage);
            }

            public function appendSignOff(string $id, string $tableName, ?string $tenantScope, FrozenSnapshotSignOff $signOff, FrozenSnapshotStatus $nextStatus): FrozenSnapshotRecord
            {
                return $this->inner->appendSignOff($id, $tableName, $tenantScope, $signOff, $nextStatus);
            }

            public function recordSignOff(string $id, string $tableName, ?string $tenantScope, Closure $callback): ?FrozenSnapshotRecord
            {
                $rec = $this->inner->find($this->targetId, $tableName, $tenantScope);

                if ($rec === null) {
                    return null;
                }

                $callback($rec->with(['scopeFingerprint' => 'tampered-other-scope']));

                return $rec;
            }

            public function delete(string $id, string $tableName, ?string $tenantScope): bool
            {
                return $this->inner->delete($id, $tableName, $tenantScope);
            }

            public function pruneUnlocked(CarbonImmutable $now, CarbonImmutable $failedCutoff): array
            {
                return [];
            }
        };
        Config::set('tabula.frozen_snapshots.driver', 'locked_scope_check');
        Tabula::extendFrozenSnapshotStore('locked_scope_check', static fn () => $lockedMismatch);
        $this->actingAs($reviewer)->postJson("/sec-teams/beta/orders/frozen-snapshots/{$betaId}/sign-off", [], self::CONTRACT_HEADERS)
            ->assertStatus(404);
    }

    public function test_tampered_malformed_ndjson_returns_200_with_tamper_payload_when_block_tampered_reads_is_false(): void
    {
        Config::set('tabula.frozen_snapshots.block_tampered_reads', false);
        Order::create(['order_number' => 'GOOD-A', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'GOOD-B', 'amount_cents' => 2000]);

        $user = new GenericUser(['id' => 1, 'is_admin' => true]);
        $res = $this->actingAs($user)->postJson('/sec-redacted/frozen-snapshots', [
            'period_label' => 'Malformed Blob Recovery',
        ], self::CONTRACT_HEADERS)->assertStatus(201);
        $id = (string) $res->json('snapshot.id');

        $blobStorage = $this->app->make(FrozenSnapshotManager::class)->blobs('array');
        $this->assertInstanceOf(ArrayFrozenSnapshotBlobStorage::class, $blobStorage);
        $rawPath = (string) DB::table('tabula_frozen_snapshots')->where('id', $id)->value('storage_path');
        $originalJsonl = (string) gzdecode((string) $blobStorage->getRawBytes($rawPath));
        $validLines = array_values(array_filter(explode("\n", $originalJsonl), static fn (string $line): bool => $line !== ''));

        // Inject a malformed mid-stream line AND a truncated trailing line without newline.
        $tamperedJsonl = $validLines[0]."\n{corrupted-json-line\n".$validLines[1]."\n{\"_idx\":99,\"cells\":{\"order_number\":";
        $blobStorage->corruptBlob($rawPath, (string) gzencode($tamperedJsonl));
        FrozenSnapshotSigner::flushRequestCache();

        // Unsorted read returns HTTP 200 with integrity.status = tampered and valid rows recovered.
        $unsortedRes = $this->actingAs($user)->getJson("/sec-redacted/frozen-snapshots/{$id}", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('integrity.status', 'tampered')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.cells.order_number', 'GOOD-A')
            ->assertJsonPath('data.1.cells.order_number', 'GOOD-B');
        $this->assertCount(2, $unsortedRes->json('data'));

        // Sorted read also returns HTTP 200 with integrity.status = tampered and valid rows sorted.
        $this->actingAs($user)->getJson("/sec-redacted/frozen-snapshots/{$id}?sort=order_number:desc", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('integrity.status', 'tampered')
            ->assertJsonPath('data.0.cells.order_number', 'GOOD-B')
            ->assertJsonPath('data.1.cells.order_number', 'GOOD-A');

        // Completely corrupted non-gzipped gibberish returns HTTP 200 with empty data instead of 500.
        $blobStorage->corruptBlob($rawPath, 'not-valid-gzip-or-json-at-all');
        FrozenSnapshotSigner::flushRequestCache();

        $this->actingAs($user)->getJson("/sec-redacted/frozen-snapshots/{$id}", self::CONTRACT_HEADERS)
            ->assertOk()
            ->assertJsonPath('integrity.status', 'tampered')
            ->assertJsonCount(0, 'data');
    }
}

final class SecRedactedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
            TextColumn::make('internal_secret')
                ->component(MaskedTextCell::make()->revealable(true)->exportUnmasked(true)),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots(FrozenSnapshotConfig::make());
    }
}

final class SecOmitOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
            TextColumn::make('notes')->sensitive(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots(
            FrozenSnapshotConfig::make()->maskedColumnPolicy(MaskedColumnPolicy::Omit),
        );
    }
}

final class SecAllowUnmaskedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
            TextColumn::make('internal_secret')->component(
                MaskedTextCell::make()->exportUnmasked(static fn (Request $r): bool => (bool) data_get($r->user(), 'is_admin', false)),
            ),
            TextColumn::make('notes')->visible(static fn (Request $r): bool => (bool) data_get($r->user(), 'can_see_notes', false)),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots(
            FrozenSnapshotConfig::make()
                ->maskedColumnPolicy(MaskedColumnPolicy::AllowUnmaskedIfAuthorized)
                ->enforceViewerColumnVisibility(true)
                ->allowExport(true, ['csv', 'xlsx', 'pdf']),
        );
    }
}

final class SecOtherOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'other_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots();
    }
}

final class SecFrozenOrdersPolicy
{
    public function viewAny(mixed $user): bool
    {
        return true;
    }

    public function viewFrozenSnapshot(mixed $user): bool
    {
        return true;
    }

    public function createFrozenSnapshot(mixed $user): bool
    {
        return false; // Overridden by explicit closure on FrozenSnapshotConfig!
    }

    public function signOffFrozenSnapshot(mixed $user): bool
    {
        return in_array(data_get($user, 'role'), ['approver', 'admin'], true);
    }

    public function deleteFrozenSnapshot(mixed $user): bool
    {
        return data_get($user, 'role') === 'admin';
    }
}

final class SecPolicyOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(SecFrozenOrdersPolicy::class)
            ->frozenSnapshots(
                FrozenSnapshotConfig::make()
                    ->authorizeCreate(static fn (Request $req): bool => data_get($req->user(), 'role') === 'creator'),
            );
    }
}

enum SecRouteScopeEnum: string
{
    case Open = 'open';
}

final class SecTeamScopedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        $teamParam = $this->context()->route('team');
        $teamSlug = $teamParam instanceof Team ? $teamParam->slug : (is_string($teamParam) ? $teamParam : null);

        return Order::query()->when(
            $teamSlug !== null,
            static fn (Builder $q): Builder => $q->whereHas('team', static fn (Builder $tq): Builder => $tq->where('slug', $teamSlug)),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->frozenSnapshots(
            FrozenSnapshotConfig::make()
                ->maxSnapshotsPerTable(1)
                ->retainForDays(0)
                ->disallowCreatorSignOff(true)
                ->allowLiveDiff(true)
                ->allowExport(true, ['csv']),
        );
    }
}
