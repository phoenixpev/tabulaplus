<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\RowDetail;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\RedactionStrategy;
use Tabula\Events\TableExportApprovalRequested;
use Tabula\Events\TableExportApproved;
use Tabula\Events\TableExportDownloaded;
use Tabula\Events\TableExportRejected;
use Tabula\Exceptions\ExportApprovalConflictException;
use Tabula\Exports\DatabaseExportStatusStore;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\Governance\ExportApprovalConfig;
use Tabula\Exports\Governance\ExportApprovalManager;
use Tabula\Exports\Governance\ExportApprovalRecord;
use Tabula\Exports\Governance\ExportAuditContext;
use Tabula\Exports\Governance\ExportGovernanceConfig;
use Tabula\Exports\Governance\ExportQuotaConfig;
use Tabula\Exports\Governance\ExportRedactionProfile;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\TableContext;
use Tabula\Testing\InteractsWithTables;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ExportGovernanceApprovalTest extends TestCase
{
    use InteractsWithTables;

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);

        $approvalMigration = require __DIR__.'/../../database/migrations/create_tabula_export_approvals_table.php.stub';
        $approvalMigration->up();
    }

    protected function tearDown(): void
    {
        ApprovalOrdersTable::$requesterAllowed = true;
        ApprovalOrdersTable::$approverIds = [20];
        config()->set('tabula.exports.governance.tenant_resolver', null);

        parent::tearDown();
    }

    public function test_approval_lifecycle_separation_of_duties_idempotency_and_requester_context_across_cache_and_database_stores(): void
    {
        $c = Customer::create(['name' => 'Secret Client', 'email' => 'secret@client.test']);
        Order::create([
            'customer_id' => $c->id,
            'order_number' => 'APR-1',
            'status' => 'pending',
            'amount_cents' => 1000,
            'internal_secret' => 'RAW-SECRET-1',
        ]);
        Order::create([
            'customer_id' => $c->id,
            'order_number' => 'APR-2',
            'status' => 'pending',
            'amount_cents' => 2000,
            'internal_secret' => 'RAW-SECRET-2',
        ]);

        Route::table('/approval-orders', ApprovalOrdersTable::class)->name('approval.orders');
        Route::table('/no-approval-orders', PlainNoApprovalTable::class)->name('no.approval.orders');

        $requester = new GenericUser(['id' => 10, 'role' => 'analyst']);
        $approver = new TestNotifiableUser(['id' => 20, 'role' => 'approver', 'email' => 'approver@acme.test']);
        $selfApprover = new GenericUser(['id' => 10, 'role' => 'analyst']); // same actor id, even if added to approverIds later
        $outsider = new GenericUser(['id' => 30, 'role' => 'viewer']);

        foreach (['cache', 'database'] as $driver) {
            config()->set('tabula.exports.governance.approval_store', $driver);
            $tenant = 'tenant-a';
            config()->set('tabula.exports.governance.tenant_resolver', static function () use (&$tenant): string {
                return $tenant;
            });

            Queue::fake();
            Notification::fake();
            Event::fake([TableExportApprovalRequested::class, TableExportApproved::class, TableExportRejected::class, TableExportDownloaded::class]);

            // 1. Triggering export exceeding rowThreshold returns 202 pending_approval and dispatches ZERO jobs.
            $init = $this->actingAs($requester)->postJson('/approval-orders/export', [
                'format' => 'xlsx',
                'scope' => 'filtered',
                'columns' => ['order_number', 'email', 'internal_secret'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ], ['Idempotency-Key' => "apr-idem-{$driver}"]);

            $init->assertStatus(202)
                ->assertJsonPath('mode', 'pending_approval')
                ->assertJsonPath('status', 'pending_approval')
                ->assertJsonPath('poll_interval_ms', 10000)
                ->assertJsonPath('approval.status', 'pending_approval');

            $exportId = (string) $init->json('export_id');
            $statusUrl = (string) $init->json('status_url');

            Queue::assertNothingPushed();
            Event::assertDispatched(TableExportApprovalRequested::class, static fn (TableExportApprovalRequested $e): bool => $e->exportId === $exportId);
            Notification::assertSentTo($approver, TestExportApprovalNotification::class);

            // Idempotency-Key replay returns exact same 202 pending_approval without duplicate notification or approval.
            $this->actingAs($requester)->postJson('/approval-orders/export', [
                'format' => 'xlsx',
                'scope' => 'filtered',
                'columns' => ['order_number', 'email', 'internal_secret'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ], ['Idempotency-Key' => "apr-idem-{$driver}"])
                ->assertStatus(202)
                ->assertHeader('Idempotent-Replayed', 'true')
                ->assertJsonPath('export_id', $exportId);

            Notification::assertCount(1);

            if ($driver === 'database') {
                $rawRow = DB::table('tabula_export_approvals')->where('id', $exportId)->first();
                $this->assertNotNull($rawRow);
                $this->assertStringNotContainsString('xlsx-secret-pass', (string) $rawRow->payload);
            }

            // 2. Non-approver gets 403; self-approver (even when added to approver list) gets 403 export_self_approval_forbidden; cross-tenant approver gets 404.
            $this->actingAs($outsider)->postJson("/approval-orders/export/{$exportId}/approve")->assertStatus(403);

            ApprovalOrdersTable::$approverIds = [10, 20];
            $this->actingAs($selfApprover)->postJson("/approval-orders/export/{$exportId}/approve")
                ->assertStatus(403)
                ->assertJsonPath('code', 'export_self_approval_forbidden');
            ApprovalOrdersTable::$approverIds = [20];

            $tenant = 'tenant-b';
            $this->actingAs($approver)->postJson("/approval-orders/export/{$exportId}/approve")->assertStatus(404);
            $this->actingAs($approver)->getJson($statusUrl)->assertStatus(404);
            $tenant = 'tenant-a';

            // Non-approval table returns 404 on approve/reject.
            $this->actingAs($approver)->postJson("/no-approval-orders/export/{$exportId}/approve")->assertStatus(404);
            $this->actingAs($approver)->postJson("/no-approval-orders/export/{$exportId}/reject")->assertStatus(404);

            // 3. Approver polls status: allowed, but download_url is null.
            $this->actingAs($approver)->getJson($statusUrl)
                ->assertOk()
                ->assertJsonPath('status', 'pending_approval')
                ->assertJsonPath('download_url', null)
                ->assertJsonPath('approval.can_approve', true);

            // 4. Approver approves -> 200, TableExportApproved fired, GenerateTableExportJob pushed with requester context & frozen redaction plan.
            $this->actingAs($approver)->postJson("/approval-orders/export/{$exportId}/approve", [
                'note' => 'Approved for audit #77',
            ])->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('status', 'pending')
                ->assertJsonPath('approval.status', 'approved');

            Event::assertDispatched(TableExportApproved::class, static fn (TableExportApproved $e): bool => $e->exportId === $exportId && $e->note === 'Approved for audit #77');

            // Second approve or reject returns 409 export_approval_already_resolved and pushes zero extra jobs.
            $this->actingAs($approver)->postJson("/approval-orders/export/{$exportId}/approve")
                ->assertStatus(409)
                ->assertJsonPath('code', 'export_approval_already_resolved');
            $this->actingAs($approver)->postJson("/approval-orders/export/{$exportId}/reject", ['reason' => 'Too late'])
                ->assertStatus(409)
                ->assertJsonPath('code', 'export_approval_already_resolved');

            Queue::assertPushed(GenerateTableExportJob::class, 1);
            /** @var GenerateTableExportJob $job */
            $job = unserialize(serialize(Queue::pushedJobs()[GenerateTableExportJob::class][0]['job']));
            $this->assertSame('user:10', $job->executionContext->actorId);

            // Run job -> completes with requester's masked redaction plan (NOT approver's)!
            $this->app->call([$job, 'handle']);

            // Non-owner approver polling after completion STILL receives download_url: null!
            $this->actingAs($approver)->getJson($statusUrl)
                ->assertOk()
                ->assertJsonPath('status', 'completed')
                ->assertJsonPath('download_url', null);

            // Owner polls completed status and downloads signed artifact.
            $ownerStatus = $this->actingAs($requester)->getJson($statusUrl)->assertOk();
            $downloadUrl = (string) $ownerStatus->json('download_url');
            $this->assertNotEmpty($downloadUrl);

            $this->actingAs($requester)->get($downloadUrl)->assertOk();
            Event::assertDispatched(TableExportDownloaded::class, static fn (TableExportDownloaded $e): bool => $e->exportId === $exportId && $e->audit !== null);
        }
    }

    public function test_rejection_blocks_download_requires_reason_when_configured_and_revoked_requester_fails_closed(): void
    {
        Order::create(['order_number' => 'REJ-1', 'status' => 'pending', 'internal_secret' => 'SEC-1']);
        Order::create(['order_number' => 'REJ-2', 'status' => 'pending', 'internal_secret' => 'SEC-2']);

        Route::table('/approval-orders', ApprovalOrdersTable::class)->name('approval.orders');

        $requester = new GenericUser(['id' => 11, 'role' => 'analyst']);
        $approver = new TestNotifiableUser(['id' => 20, 'role' => 'approver', 'email' => 'approver@acme.test']);

        Event::fake([TableExportRejected::class]);
        Queue::fake();

        $init = $this->actingAs($requester)->postJson('/approval-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202);

        $exportId = (string) $init->json('export_id');

        // Empty rejection reason fails 422 when requireRejectionReason(true).
        $this->actingAs($approver)->postJson("/approval-orders/export/{$exportId}/reject", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        // Rejection via PendingTableTest helper.
        $this->actingAs($approver)
            ->table(ApprovalOrdersTable::class)
            ->rejectExport($exportId, 'Scope too wide')
            ->assertOk()
            ->baseResponse()
            ->assertJsonPath('status', 'rejected')
            ->assertJsonPath('approval.rejection_reason', 'Scope too wide');

        Event::assertDispatched(TableExportRejected::class, static fn (TableExportRejected $e): bool => $e->reason === 'Scope too wide');
        Queue::assertNothingPushed();

        // Direct signed download URL on non-completed (rejected) export returns 403.
        $signedDownload = URL::temporarySignedRoute('approval.orders.export.download', now()->addMinutes(10), [
            'exportId' => $exportId,
        ]);
        $this->actingAs($requester)->getJson($signedDownload)->assertStatus(403);

        // PHP service API approve() + requester permission revocation causes job to fail closed.
        $init2 = $this->actingAs($requester)->postJson('/approval-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202);

        $exportId2 = (string) $init2->json('export_id');
        $approverRequest = Request::create('/', 'POST');
        $approverRequest->setUserResolver(static fn (): GenericUser => $approver);

        $approvedRecord = $this->app->make(ExportApprovalManager::class)->approve($exportId2, $approverRequest, note: 'Ticket #99');
        $this->assertSame('approved', $approvedRecord->status->value);

        // Calling approve again via manager throws ExportApprovalConflictException.
        try {
            $this->app->make(ExportApprovalManager::class)->approve($exportId2, $approverRequest);
            $this->fail('Expected ExportApprovalConflictException.');
        } catch (ExportApprovalConflictException) {
            $this->addToAssertionCount(1);
        }

        // Revoke requester export permission before job runs.
        ApprovalOrdersTable::$requesterAllowed = false;
        $job2 = Queue::pushedJobs()[GenerateTableExportJob::class][0]['job'];

        try {
            $this->app->call([$job2, 'handle']);
            $this->fail('Expected AuthorizationException when requester loses permission.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $this->actingAs($requester)->getJson((string) $init2->json('status_url'))->assertStatus(403);

        ApprovalOrdersTable::$requesterAllowed = true;
        $this->actingAs($requester)->getJson((string) $init2->json('status_url'))
            ->assertOk()
            ->assertJsonPath('status', 'failed');
    }

    public function test_unmasked_sensitive_column_trigger_and_scoped_sub_table_approval_routes_work(): void
    {
        $customer = Customer::create(['name' => 'Scoped Co', 'email' => 'scoped@co.test']);
        $order = Order::create(['customer_id' => $customer->id, 'order_number' => 'SC-1', 'status' => 'pending', 'internal_secret' => 'TOP-SEC']);

        Route::table('/parent-approval', ParentScopedApprovalTable::class)->name('parent.approval');

        $requester = new GenericUser(['id' => 10, 'role' => 'compliance-officer']);
        $approver = new GenericUser(['id' => 20, 'role' => 'approver']);

        $list = $this->actingAs($requester)->getJson('/parent-approval')->assertOk();
        $rowKey = (string) $list->json('data.0._key');
        $detail = $this->actingAs($requester)->getJson("/parent-approval/row/{$rowKey}/details")->assertOk();
        $scopedExportUrl = (string) $detail->json('sub_tables.orders.endpoints.export');
        $this->assertNotEmpty($scopedExportUrl);

        // endpointsFor() excludes export.approve & export.reject.
        $this->assertArrayNotHasKey('export_approve', $list->json('endpoints'));
        $this->assertArrayNotHasKey('export_reject', $list->json('endpoints'));

        Queue::fake();

        // Exporting unmasked sensitive column triggers whenUnmaskedSensitiveColumns(true).
        $init = $this->actingAs($requester)->postJson($scopedExportUrl, [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'internal_secret'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202)->assertJsonPath('mode', 'pending_approval');

        $approveUrl = str_replace('/export', '/export/'.$init->json('export_id').'/approve', $scopedExportUrl);
        $this->actingAs($approver)->postJson($approveUrl, ['note' => 'Scoped ok'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('approval.status', 'approved');
    }

    public function test_database_status_store_without_meta_column_and_unmounted_pending_table_test_support(): void
    {
        Schema::create('tabula_exports', static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128);
            $table->string('owner_id', 128);
            $table->string('status', 32);
            $table->string('format', 16);
            $table->string('disk', 64)->nullable();
            $table->string('path', 255)->nullable();
            $table->string('filename', 255)->nullable();
            $table->integer('processed_rows')->default(0);
            $table->integer('total_rows')->nullable();
            $table->text('download_url')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        config()->set('tabula.exports.queue.status_store', 'database');
        config()->set('tabula.exports.governance.approval_store', 'database');

        Order::create(['order_number' => 'DB-ST-1', 'status' => 'pending', 'internal_secret' => 'S1']);
        Order::create(['order_number' => 'DB-ST-2', 'status' => 'pending', 'internal_secret' => 'S2']);

        $requester = new GenericUser(['id' => 10, 'role' => 'analyst']);
        $approver = new TestNotifiableUser(['id' => 20, 'role' => 'approver', 'email' => 'approver@acme.test']);

        Queue::fake();

        // Notice ApprovalOrdersTable is NOT mounted via Route::table() in this test -> exercises unmounted PendingTableTest paths!
        $init = $this->actingAs($requester)
            ->table(ApprovalOrdersTable::class)
            ->export(format: 'csv', scope: 'filtered', columns: ['order_number']);

        $init->baseResponse()->assertStatus(202)->assertJsonPath('mode', 'pending_approval');
        $exportId = (string) $init->baseResponse()->json('export_id');

        $this->assertDatabaseHas('tabula_exports', [
            'id' => $exportId,
            'status' => 'pending_approval',
        ]);

        // Unmounted approveExport() dispatches job and preserves status_store metadata cleanly!
        $approveRes = $this->actingAs($approver)
            ->table(ApprovalOrdersTable::class)
            ->approveExport($exportId, 'DB status ok');
        $approveRes->baseResponse()->assertOk()->assertJsonPath('approval.status', 'approved');

        $job = Queue::pushedJobs()[GenerateTableExportJob::class][0]['job'];
        $this->app->call([$job, 'handle']);

        $this->assertDatabaseHas('tabula_exports', [
            'id' => $exportId,
            'status' => 'completed',
        ]);

        // Second request + unmounted rejectExport().
        $init2 = $this->actingAs($requester)
            ->table(ApprovalOrdersTable::class)
            ->export(format: 'csv', scope: 'filtered', columns: ['order_number']);
        $init2->baseResponse()->assertStatus(202);
        $exportId2 = (string) $init2->baseResponse()->json('export_id');

        $rejectRes = $this->actingAs($approver)
            ->table(ApprovalOrdersTable::class)
            ->rejectExport($exportId2, 'Not needed');
        $rejectRes->baseResponse()->assertOk()->assertJsonPath('approval.status', 'rejected');

        $this->assertDatabaseHas('tabula_exports', [
            'id' => $exportId2,
            'status' => 'rejected',
        ]);
    }

    public function test_sensitive_column_trigger_require_when_lazy_expiry_and_requester_notification(): void
    {
        Order::create(['order_number' => 'TRG-1', 'status' => 'pending', 'internal_secret' => 'SEC-TRG']);

        Route::table('/trigger-approval', TriggerVariantsApprovalTable::class)->name('trigger.approval');

        $requester = new GenericUser(['id' => 15, 'role' => 'analyst', 'email' => 'requester@acme.test']);
        $approver = new GenericUser(['id' => 25, 'role' => 'approver']);

        Notification::fake();
        Queue::fake();

        // 1. Exporting non-sensitive column alone executes directly without approval.
        $this->actingAs($requester)->postJson('/trigger-approval/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202)->assertJsonPath('mode', 'queued');

        // 2. Exporting sensitive column triggers whenSensitiveColumns(true).
        $pending = $this->actingAs($requester)->postJson('/trigger-approval/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'notes'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202)->assertJsonPath('mode', 'pending_approval');

        $exportId = (string) $pending->json('export_id');

        // Approving sends requester notification via notifyRequester().
        $this->actingAs($approver)->postJson("/trigger-approval/export/{$exportId}/approve", ['note' => 'Looks good'])
            ->assertOk()
            ->assertJsonPath('approval.status', 'approved');

        Notification::assertSentOnDemand(TestRequesterDecisionNotification::class, static function (TestRequesterDecisionNotification $n, array $channels, AnonymousNotifiable $notifiable): bool {
            return $n->status === 'approved'
                && $n->note === 'Looks good'
                && $notifiable->routes['mail'] === 'requester@acme.test';
        });

        // 3. Exporting 'status' triggers requireWhen closure and lazily transitions to expired when polled past TTL.
        $pendingExp = $this->actingAs($requester)->postJson('/trigger-approval/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'status'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202)->assertJsonPath('mode', 'pending_approval');

        $expId = (string) $pendingExp->json('export_id');
        $this->travel(15)->minutes();

        $this->actingAs($requester)->getJson((string) $pendingExp->json('status_url'))
            ->assertOk()
            ->assertJsonPath('status', 'expired')
            ->assertJsonPath('approval.status', 'expired');

        $this->actingAs($approver)->postJson("/trigger-approval/export/{$expId}/approve")
            ->assertStatus(409)
            ->assertJsonPath('code', 'export_approval_already_resolved');
    }

    public function test_cross_scope_route_params_sub_table_parents_and_table_class_idor_are_blocked_with_404(): void
    {
        $teamAlpha = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamBeta = Team::create(['name' => 'Beta', 'slug' => 'beta']);
        $customerA = Customer::create(['name' => 'Alpha Co', 'email' => 'alpha@co.test']);
        $customerB = Customer::create(['name' => 'Beta Co', 'email' => 'beta@co.test']);

        Order::create(['team_id' => $teamAlpha->id, 'customer_id' => $customerA->id, 'order_number' => 'T-A1', 'status' => 'pending', 'internal_secret' => 'SA-1']);
        Order::create(['team_id' => $teamBeta->id, 'customer_id' => $customerB->id, 'order_number' => 'T-B1', 'status' => 'pending', 'internal_secret' => 'SB-1']);

        Route::table('/teams/{team}/orders', TeamScopedApprovalOrdersTable::class)->name('teams.orders');
        Route::table('/parent-approval', ParentScopedApprovalTable::class)->name('parent.approval');
        Route::table('/shared-alpha', AlphaSharedNameApprovalTable::class)->name('shared.alpha');
        Route::table('/shared-beta', BetaSharedNameApprovalTable::class)->name('shared.beta');

        $requester = new GenericUser(['id' => 10, 'role' => 'compliance-officer']);
        $approver = new GenericUser(['id' => 20, 'role' => 'approver']);

        foreach (['cache', 'database'] as $driver) {
            config()->set('tabula.exports.governance.approval_store', $driver);
            config()->set('tabula.exports.governance.tenant_resolver', null);
            Queue::fake();

            // 1. Multi-team route-parameter-scoped isolation (tenant_resolver = null).
            $alphaInit = $this->actingAs($requester)->postJson('/teams/alpha/orders/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertStatus(202)->assertJsonPath('mode', 'pending_approval');

            $alphaExportId = (string) $alphaInit->json('export_id');

            // Approver on Team Beta CANNOT poll, approve, or reject Team Alpha's export.
            $this->actingAs($approver)->getJson("/teams/beta/orders/export/{$alphaExportId}")->assertStatus(404);
            $this->actingAs($approver)->postJson("/teams/beta/orders/export/{$alphaExportId}/approve")->assertStatus(404);
            $this->actingAs($approver)->postJson("/teams/beta/orders/export/{$alphaExportId}/reject", ['reason' => 'Cross-team'])->assertStatus(404);
            Queue::assertNothingPushed();

            // Direct ExportApprovalManager::approve(..., expectedTable: $teamBetaTable) also rejects cross-scope with 404.
            $teamBetaTable = (new TeamScopedApprovalOrdersTable)->withContext(TableContext::empty()->withRouteParams(['team' => $teamBeta]));
            $approverReq = Request::create('/teams/beta/orders/export/'.$alphaExportId.'/approve', 'POST');
            $approverReq->setUserResolver(static fn (): GenericUser => $approver);

            try {
                $this->app->make(ExportApprovalManager::class)->approve($alphaExportId, $approverReq, expectedTable: $teamBetaTable);
                $this->fail('Expected NotFoundHttpException for cross-scope expectedTable.');
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }

            // Approver on Team Alpha CAN poll and approve Team Alpha's export.
            $this->actingAs($approver)->getJson("/teams/alpha/orders/export/{$alphaExportId}")
                ->assertOk()
                ->assertJsonPath('status', 'pending_approval');
            $this->actingAs($approver)->postJson("/teams/alpha/orders/export/{$alphaExportId}/approve")
                ->assertOk()
                ->assertJsonPath('approval.status', 'approved');

            Queue::assertPushed(GenerateTableExportJob::class, 1);

            // Team Beta STILL cannot poll Team Alpha's status after approval.
            $this->actingAs($requester)->getJson("/teams/beta/orders/export/{$alphaExportId}")->assertStatus(404);

            // 2. Scoped sub-table parent IDOR even when bind_row_keys_to_user = true (distinct scopeToken per user).
            config()->set('tabula.security.bind_row_keys_to_user', true);

            try {
                $reqList = $this->actingAs($requester)->getJson('/parent-approval')->assertOk();
                $reqKeyA = (string) $reqList->json('data.0._key');
                $reqDetailA = $this->actingAs($requester)->getJson("/parent-approval/row/{$reqKeyA}/details")->assertOk();
                $reqScopedExportUrlA = (string) $reqDetailA->json('sub_tables.orders.endpoints.export');

                $scopedInit = $this->actingAs($requester)->postJson($reqScopedExportUrlA, [
                    'format' => 'csv',
                    'scope' => 'filtered',
                    'columns' => ['order_number', 'internal_secret'],
                    'keys' => [],
                    'excluded_keys' => [],
                    'query' => [],
                ])->assertStatus(202)->assertJsonPath('mode', 'pending_approval');

                $scopedExportId = (string) $scopedInit->json('export_id');

                $appList = $this->actingAs($approver)->getJson('/parent-approval')->assertOk();
                $appKeyA = (string) $appList->json('data.0._key');
                $appKeyB = (string) $appList->json('data.1._key');
                $appScopedUrlA = (string) $this->actingAs($approver)->getJson("/parent-approval/row/{$appKeyA}/details")->assertOk()->json('sub_tables.orders.endpoints.export');
                $appScopedUrlB = (string) $this->actingAs($approver)->getJson("/parent-approval/row/{$appKeyB}/details")->assertOk()->json('sub_tables.orders.endpoints.export');

                // Confirm user-bound scopeTokens actually differ between requester and approver.
                $this->assertNotSame($reqScopedExportUrlA, $appScopedUrlA);

                // Customer B's scoped endpoints CANNOT poll, approve, or reject Customer A's export.
                $statusUrlB = str_replace('/export', '/export/'.$scopedExportId, $appScopedUrlB);
                $approveUrlB = $statusUrlB.'/approve';
                $rejectUrlB = $statusUrlB.'/reject';

                $this->actingAs($approver)->getJson($statusUrlB)->assertStatus(404);
                $this->actingAs($approver)->postJson($approveUrlB)->assertStatus(404);
                $this->actingAs($approver)->postJson($rejectUrlB)->assertStatus(404);

                // Customer A's scoped endpoints CAN poll and approve despite user-bound scopeToken differences.
                $statusUrlA = str_replace('/export', '/export/'.$scopedExportId, $appScopedUrlA);
                $approveUrlA = $statusUrlA.'/approve';

                $this->actingAs($approver)->getJson($statusUrlA)->assertOk()->assertJsonPath('status', 'pending_approval');
                $this->actingAs($approver)->postJson($approveUrlA)->assertOk()->assertJsonPath('approval.status', 'approved');
            } finally {
                config()->set('tabula.security.bind_row_keys_to_user', false);
            }

            // 3. Colliding table_name across distinct tableClass tables is isolated by table_class.
            $sharedInit = $this->actingAs($requester)->postJson('/shared-alpha/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertStatus(202);

            $sharedExportId = (string) $sharedInit->json('export_id');

            $this->actingAs($approver)->getJson("/shared-beta/export/{$sharedExportId}")->assertStatus(404);
            $this->actingAs($approver)->postJson("/shared-beta/export/{$sharedExportId}/approve")->assertStatus(404);
            $this->actingAs($approver)->postJson("/shared-beta/export/{$sharedExportId}/reject")->assertStatus(404);

            $this->actingAs($approver)->postJson("/shared-alpha/export/{$sharedExportId}/approve")->assertOk();
        }
    }

    public function test_database_status_store_respects_timezone_ahead_of_utc_without_premature_expiration(): void
    {
        Schema::create('tabula_exports', static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('table_name', 128);
            $table->string('owner_id', 128);
            $table->string('status', 32);
            $table->string('format', 16);
            $table->string('disk', 64)->nullable();
            $table->string('path', 255)->nullable();
            $table->string('filename', 255)->nullable();
            $table->integer('processed_rows')->default(0);
            $table->integer('total_rows')->nullable();
            $table->text('download_url')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        $previousAppTimezone = config('app.timezone');
        $previousPhpTimezone = date_default_timezone_get();

        try {
            config()->set('app.timezone', 'Asia/Tokyo');
            date_default_timezone_set('Asia/Tokyo');
            config()->set('tabula.exports.queue.status_store', 'database');
            config()->set('tabula.exports.governance.approval_store', 'database');

            Order::create(['order_number' => 'TZ-1', 'status' => 'pending', 'internal_secret' => 'TZ-SEC']);
            Route::table('/tz-approval', TriggerVariantsApprovalTable::class)->name('tz.approval');

            $requester = new GenericUser(['id' => 15, 'role' => 'analyst']);
            $approver = new GenericUser(['id' => 25, 'role' => 'approver']);

            Queue::fake();

            // TriggerVariantsApprovalTable has ttlMinutes(10); grace is 70 min (< +9h Asia/Tokyo offset).
            $pending = $this->actingAs($requester)->postJson('/tz-approval/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number', 'notes'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertStatus(202)->assertJsonPath('mode', 'pending_approval');

            $exportId = (string) $pending->json('export_id');
            $statusUrl = (string) $pending->json('status_url');

            // Immediately polling and running tabula:prune MUST NOT expire or delete the record!
            $this->actingAs($requester)->getJson($statusUrl)
                ->assertOk()
                ->assertJsonPath('status', 'pending_approval');

            $this->artisan('tabula:prune')->assertSuccessful();

            $this->actingAs($requester)->getJson($statusUrl)
                ->assertOk()
                ->assertJsonPath('status', 'pending_approval');

            // DatabaseExportStatusStore::update() with UTC ISO expires_at also normalizes to app.timezone.
            $statusStore = new DatabaseExportStatusStore;
            $statusStore->update($exportId, [
                'expires_at' => now('UTC')->addMinutes(90)->toIso8601ZuluString(),
            ]);
            $this->assertNotNull($statusStore->get($exportId));

            // Approver can still approve cleanly.
            $this->actingAs($approver)->postJson("/tz-approval/export/{$exportId}/approve")
                ->assertOk()
                ->assertJsonPath('approval.status', 'approved');
        } finally {
            date_default_timezone_set($previousPhpTimezone);
            config()->set('app.timezone', $previousAppTimezone);
        }
    }
}

final class TestNotifiableUser extends GenericUser
{
    use Notifiable;

    public function getKey(): mixed
    {
        return $this->getAuthIdentifier();
    }
}

final class TestExportApprovalNotification extends BaseNotification
{
    public function __construct(
        public readonly ExportApprovalRecord $record,
        public readonly ExportAuditContext $audit,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->line('Approval requested: '.$this->record->exportId);
    }
}

final class ApprovalOrdersTable extends AbstractTable
{
    public static bool $requesterAllowed = true;

    /** @var list<int> */
    public static array $approverIds = [20];

    public function query(): Builder
    {
        return Order::query()->with('customer');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('email', 'Email')
                ->value(static fn (Order $o): ?string => $o->customer?->email)
                ->sensitive('pii')
                ->exportRedaction(RedactionStrategy::PartialMask),
            Column::make('internal_secret', 'Secret')
                ->component(
                    MaskedTextCell::make()
                        ->exportUnmasked(static fn (Request $r): bool => ($r->user()->role ?? null) === 'compliance-officer')
                )
                ->sensitive('pii'),
        ];
    }

    public function export(): ?ExportConfig
    {
        $approvers = self::$approverIds;

        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Queued)
            ->password('xlsx-secret-pass')
            ->authorize(static fn (Request $r): bool => in_array((int) ($r->user()->id ?? 0), [10, 11], true) ? self::$requesterAllowed : true)
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('analyst')
                            ->defaultForSensitive(RedactionStrategy::PartialMask)
                            ->maskMaskedCells(),
                        ExportRedactionProfile::make('compliance')
                            ->defaultForSensitive(RedactionStrategy::Allow)
                            ->allowUnmaskingMaskedCells(),
                    ])
                    ->resolveRedactionProfile(static fn (Request $r): string => ($r->user()->role ?? null) === 'compliance-officer' ? 'compliance' : 'analyst')
                    ->quota(ExportQuotaConfig::make()->perActor(maxRowsPerHour: 100))
                    ->approval(
                        ExportApprovalConfig::make()
                            ->rowThreshold(1)
                            ->whenUnmaskedSensitiveColumns(true)
                            ->authorizeApprover(static fn (Request $r): bool => in_array((int) ($r->user()->id ?? 0), $approvers, true))
                            ->disallowSelfApproval(true)
                            ->requireRejectionReason(true)
                            ->ttlMinutes(30)
                            ->notifyApprovers(
                                resolver: static fn (): array => [new TestNotifiableUser(['id' => 20, 'role' => 'approver', 'email' => 'approver@acme.test'])],
                                notification: TestExportApprovalNotification::class,
                            )
                    )
            );
    }
}

final class PlainNoApprovalTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()->formats(['csv']);
    }
}

final class ParentScopedApprovalTable extends AbstractTable
{
    public function query(): Builder
    {
        return Customer::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name'),
        ];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()
            ->detail(static function (RowDetail $detail): void {
                $detail->subTable('orders', ScopedChildApprovalOrdersTable::class);
            });
    }
}

final class ScopedChildApprovalOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        /** @var Customer|null $customer */
        $customer = $this->context()->parent('customer');

        return Order::query()->when(
            $customer !== null,
            static fn (Builder $query): Builder => $query->where('customer_id', $customer->id),
        );
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('internal_secret')
                ->component(MaskedTextCell::make()->exportUnmasked(true))
                ->sensitive('pii'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued)
            ->governance(
                ExportGovernanceConfig::make()
                    ->approval(
                        ExportApprovalConfig::make()
                            ->whenUnmaskedSensitiveColumns(true)
                            ->authorizeApprover(static fn (Request $r): bool => ($r->user()->role ?? null) === 'approver')
                    )
            );
    }
}

final class TestRequesterDecisionNotification extends BaseNotification
{
    public function __construct(
        public readonly ExportApprovalRecord $record,
        public readonly string $status,
        public readonly ?string $note = null,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->line("Export {$this->record->exportId} {$this->status}");
    }
}

final class TriggerVariantsApprovalTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            TextColumn::make('notes')->sensitive('pii')->exportRedaction(RedactionStrategy::PartialMask),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued)
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('standard')->defaultForSensitive(RedactionStrategy::PartialMask),
                    ])
                    ->resolveRedactionProfile('standard')
                    ->approval(
                        ExportApprovalConfig::make()
                            ->whenSensitiveColumns(true)
                            ->requireWhen(static fn (Request $r, int $count, array $cols): bool => in_array('status', $cols, true))
                            ->authorizeApprover(static fn (Request $r): bool => ($r->user()->role ?? null) === 'approver')
                            ->ttlMinutes(10)
                            ->notifyRequester(TestRequesterDecisionNotification::class)
                    )
            );
    }
}

final class TeamScopedApprovalOrdersTable extends AbstractTable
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
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued)
            ->governance(
                ExportGovernanceConfig::make()
                    ->approval(
                        ExportApprovalConfig::make()
                            ->rowThreshold(0)
                            ->authorizeApprover(static fn (Request $r): bool => ($r->user()->role ?? null) === 'approver')
                    )
            );
    }
}

final class AlphaSharedNameApprovalTable extends AbstractTable
{
    public function name(): string
    {
        return 'shared_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued)
            ->governance(
                ExportGovernanceConfig::make()
                    ->approval(
                        ExportApprovalConfig::make()
                            ->rowThreshold(0)
                            ->authorizeApprover(static fn (Request $r): bool => ($r->user()->role ?? null) === 'approver')
                    )
            );
    }
}

final class BetaSharedNameApprovalTable extends AbstractTable
{
    public function name(): string
    {
        return 'shared_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued)
            ->governance(
                ExportGovernanceConfig::make()
                    ->approval(
                        ExportApprovalConfig::make()
                            ->rowThreshold(0)
                            ->authorizeApprover(static fn (Request $r): bool => ($r->user()->role ?? null) === 'approver')
                    )
            );
    }
}
