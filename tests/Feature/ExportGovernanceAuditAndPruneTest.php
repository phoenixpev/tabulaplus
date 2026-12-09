<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\ExportApprovalStore;
use Tabula\Contracts\ExportAuditStore;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ExportApprovalStatus;
use Tabula\Enums\RedactionStrategy;
use Tabula\Events\TableExportDownloaded;
use Tabula\Events\TableExportRequested;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\Governance\ExportApprovalConfig;
use Tabula\Exports\Governance\ExportApprovalManager;
use Tabula\Exports\Governance\ExportApprovalRecord;
use Tabula\Exports\Governance\ExportAuditContext;
use Tabula\Exports\Governance\ExportAuditLogger;
use Tabula\Exports\Governance\ExportGovernanceConfig;
use Tabula\Exports\Governance\ExportQuotaConfig;
use Tabula\Exports\Governance\ExportRedactionProfile;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Tabula;
use Tabula\TabulaServiceProvider;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ExportGovernanceAuditAndPruneTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);

        foreach ([
            'create_tabula_export_audits_table.php.stub',
            'create_tabula_export_approvals_table.php.stub',
            'create_tabula_export_quota_events_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }
    }

    protected function tearDown(): void
    {
        config()->set('tabula.exports.governance.enabled', false);
        config()->set('tabula.exports.governance.tenant_resolver', null);
        config()->set('tabula.exports.governance.audit_retention_days', null);

        parent::tearDown();
    }

    public function test_zero_overhead_bc_identical_schema_hash_and_separate_publish_group(): void
    {
        Order::create(['order_number' => 'BC-1', 'status' => 'pending', 'amount_cents' => 100]);
        Route::table('/bc-orders', BcBaselineExportTable::class)->name('bc.orders');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = $this->getJson('/bc-orders')->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $exportsSchema = $res->json('schema.exports');
        $this->assertSame(['formats', 'allow_column_selection', 'allow_scope_selection'], array_keys($exportsSchema));
        $this->assertArrayNotHasKey('export_quota', $res->json('dynamic'));

        // Verify schema_hash is byte-for-byte identical to hashing schema without governance.
        $expectedHash = hash('sha256', json_encode($res->json('schema'), JSON_THROW_ON_ERROR));
        $this->assertSame($expectedHash, $res->json('schema_hash'));

        // Zero queries against governance tables.
        foreach ($queries as $q) {
            $sql = (string) $q['query'];
            $this->assertStringNotContainsString('tabula_export_audits', $sql);
            $this->assertStringNotContainsString('tabula_export_approvals', $sql);
            $this->assertStringNotContainsString('tabula_export_quota_events', $sql);
        }

        // Approval routes return 404 when governance approvals are disabled.
        $this->postJson('/bc-orders/export/01J00000000000000000000001/approve')->assertStatus(404);
        $this->postJson('/bc-orders/export/01J00000000000000000000001/reject')->assertStatus(404);

        // Publish group tabula-governance-migrations is separate from tabula-migrations.
        $standardMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-migrations');
        $govMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-governance-migrations');

        $this->assertCount(4, $standardMigrations);
        $this->assertCount(3, $govMigrations);
    }

    public function test_fingerprints_sensitive_filter_redaction_download_tracking_and_octane_isolation(): void
    {
        Event::fake([TableExportRequested::class, TableExportDownloaded::class]);

        Order::create([
            'order_number' => 'AUD-1',
            'status' => 'pending',
            'amount_cents' => 1500,
            'internal_secret' => 'SSN-999-11',
        ]);

        Route::table('/audit-orders', AuditedExportTable::class)->name('audit.orders');

        $tenant = 'tenant-1';
        config()->set('tabula.exports.governance.tenant_resolver', static function () use (&$tenant): string {
            return $tenant;
        });

        $privileged = new GenericUser(['id' => 1, 'role' => 'compliance-officer', 'email' => 'ciso@acme.test']);
        $restricted = new GenericUser(['id' => 2, 'role' => 'standard', 'email' => 'intern@acme.test']);

        // 1. Same query, columns, tenant, and profile -> deterministic identical fingerprint!
        $res1 = $this->actingAs($restricted)
            ->withHeaders(['User-Agent' => 'SecretBrowser/9.0'])
            ->postJson('/audit-orders/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number', 'internal_secret'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [
                    'filters' => [
                        'internal_secret' => 'SSN-999-11',
                        'status' => 'pending',
                        'advanced' => [
                            'combinator' => 'and',
                            'rules' => [
                                ['field' => 'internal_secret', 'operator' => 'equals', 'value' => 'SSN-QB-SECRET'],
                                ['field' => 'status', 'operator' => 'equals', 'value' => 'pending'],
                            ],
                        ],
                    ],
                ],
            ])->assertStatus(202);

        $res2 = $this->actingAs($restricted)
            ->withHeaders(['User-Agent' => 'SecretBrowser/9.0'])
            ->postJson('/audit-orders/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number', 'internal_secret'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [
                    'filters' => [
                        'internal_secret' => 'SSN-999-11',
                        'status' => 'pending',
                        'advanced' => [
                            'combinator' => 'and',
                            'rules' => [
                                ['field' => 'internal_secret', 'operator' => 'equals', 'value' => 'SSN-QB-SECRET'],
                                ['field' => 'status', 'operator' => 'equals', 'value' => 'pending'],
                            ],
                        ],
                    ],
                ],
            ])->assertStatus(202);

        $fp1 = (string) $res1->json('fingerprint');
        $fp2 = (string) $res2->json('fingerprint');
        $this->assertSame(64, strlen($fp1));
        $this->assertSame($fp1, $fp2);

        // Changing sensitive filter value changes fingerprint while audit snapshot still redacts sensitive filter!
        $res3 = $this->actingAs($restricted)->postJson('/audit-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'internal_secret'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['filters' => ['internal_secret' => 'SSN-OTHER', 'status' => 'pending']],
        ])->assertStatus(202);
        $this->assertNotSame($fp1, $res3->json('fingerprint'));

        // Changing tenant changes fingerprint!
        $tenant = 'tenant-2';
        $res4 = $this->actingAs($restricted)->postJson('/audit-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'internal_secret'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['filters' => ['internal_secret' => 'SSN-999-11', 'status' => 'pending']],
        ])->assertStatus(202);
        $this->assertNotSame($fp1, $res4->json('fingerprint'));
        $tenant = 'tenant-1';

        // Audit DB row redacts sensitive filter value & hashes user agent.
        $exportId1 = (string) $res1->json('export_id');
        $auditRow = DB::table('tabula_export_audits')->where('id', $exportId1)->first();
        $this->assertNotNull($auditRow);
        $this->assertSame(hash('sha256', 'SecretBrowser/9.0'), $auditRow->user_agent_hash);
        $this->assertStringNotContainsString('SecretBrowser', (string) $auditRow->user_agent_hash);

        $snapshot = json_decode((string) $auditRow->filter_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('[REDACTED]', $snapshot['internal_secret']);
        $this->assertSame('pending', $snapshot['status']);
        $this->assertSame('[REDACTED]', $snapshot['advanced']['rules'][0]['value']);
        $this->assertSame('pending', $snapshot['advanced']['rules'][1]['value']);
        $this->assertStringNotContainsString('SSN-QB-SECRET', (string) $auditRow->filter_snapshot);

        // Poll & download increments download_count and sets last_downloaded_at.
        $statusRes = $this->actingAs($restricted)->getJson((string) $res1->json('status_url'))->assertOk();
        $this->actingAs($restricted)->get((string) $statusRes->json('download_url'))->assertOk();

        $afterDownload = DB::table('tabula_export_audits')->where('id', $exportId1)->first();
        $this->assertSame(1, (int) $afterDownload->download_count);
        $this->assertNotNull($afterDownload->last_downloaded_at);

        Event::assertDispatched(TableExportDownloaded::class, static function (TableExportDownloaded $e) use ($exportId1, $fp1): bool {
            return $e->exportId === $exportId1 && $e->audit?->fingerprint === $fp1;
        });

        // Octane sequential-request isolation: privileged user followed by restricted user on same container!
        $privSchema = $this->actingAs($privileged)->getJson('/audit-orders')->assertOk();
        $restSchema = $this->actingAs($restricted)->getJson('/audit-orders')->assertOk();

        $this->assertSame('compliance_full', $privSchema->json('schema.exports.governance.redaction_profile'));
        $this->assertSame('standard', $restSchema->json('schema.exports.governance.redaction_profile'));
        $this->assertSame('mask', $restSchema->json('schema.exports.governance.column_redactions.internal_secret'));
        $this->assertArrayNotHasKey('internal_secret', $privSchema->json('schema.exports.governance.column_redactions'));
    }

    public function test_prune_command_expires_overdue_approvals_within_grace_cleans_past_grace_and_respects_audit_retention(): void
    {
        Order::create(['order_number' => 'PRN-1', 'status' => 'pending', 'internal_secret' => 'S-1']);

        Route::table('/prune-gov', PruneGovernanceOrdersTable::class)->name('prune.gov');

        $user = new GenericUser(['id' => 50]);

        foreach (['cache', 'database'] as $storeDriver) {
            config()->set('tabula.exports.governance.approval_store', $storeDriver);
            config()->set('tabula.exports.governance.quota_store', $storeDriver);

            Queue::fake();

            $init = $this->actingAs($user)->postJson('/prune-gov/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertStatus(202);

            $exportId = (string) $init->json('export_id');
            $statusUrl = (string) $init->json('status_url');

            // Quota is currently reserved (1/1 job). Second export fails with 429.
            $this->actingAs($user)->postJson('/prune-gov/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertStatus(429);

            // Travel past 5-minute approval TTL (inside 60-minute grace window).
            $this->travel(10)->minutes();
            $this->artisan('tabula:prune')->assertSuccessful();

            // Status is now 'expired' (still visible in grace window), approve fails with 409, and quota was released!
            $this->actingAs($user)->getJson($statusUrl)
                ->assertOk()
                ->assertJsonPath('status', 'expired')
                ->assertJsonPath('approval.status', 'expired');

            $approver = new GenericUser(['id' => 60, 'role' => 'approver']);
            $this->actingAs($approver)->postJson("/prune-gov/export/{$exportId}/approve")
                ->assertStatus(409)
                ->assertJsonPath('code', 'export_approval_already_resolved');

            // Because expired approval released quota, user can export again!
            $this->actingAs($user)->postJson('/prune-gov/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertStatus(202);

            // Travel past 60-minute grace window -> approval envelopes and expired quota rows are pruned!
            $this->travel(120)->minutes();
            $this->artisan('tabula:prune')->assertSuccessful();

            $this->actingAs($user)->getJson($statusUrl)->assertStatus(404);
        }

        // Audit retention: null keeps rows untouched; integer days prunes old rows.
        DB::table('tabula_export_audits')->whereNotNull('created_at')->update([
            'created_at' => CarbonImmutable::now('UTC')->subDays(400)->toDateTimeString(),
        ]);

        $countBefore = DB::table('tabula_export_audits')->count();
        $this->assertGreaterThan(0, $countBefore);

        config()->set('tabula.exports.governance.audit_retention_days', null);
        $this->artisan('tabula:prune')->assertSuccessful();
        $this->assertSame($countBefore, DB::table('tabula_export_audits')->count());

        config()->set('tabula.exports.governance.audit_retention_days', 365);
        $this->artisan('tabula:prune')->assertSuccessful();
        $this->assertSame(0, DB::table('tabula_export_audits')->count());
    }

    public function test_global_governance_opt_in_without_governance_opt_out_and_custom_store_extensions(): void
    {
        Order::create(['order_number' => 'GLB-1', 'status' => 'pending']);

        config()->set('tabula.exports.governance.enabled', true);
        config()->set('tabula.exports.governance.defaults', [
            'reason' => ['required' => true, 'min_length' => 5],
        ]);

        Route::table('/glb-default', BcBaselineExportTable::class)->name('glb.default');
        Route::table('/glb-optout', WithoutGovernanceExportTable::class)->name('glb.optout');

        // Global governance applies to tables without explicit ->governance().
        $this->getJson('/glb-default')
            ->assertOk()
            ->assertJsonPath('schema.exports.governance.reason.required', true);

        $this->postJson('/glb-default/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['reason_note']);

        // ->withoutGovernance() opts out cleanly.
        $optoutSchema = $this->getJson('/glb-optout')->assertOk()->json('schema.exports');
        $this->assertSame(['formats', 'allow_column_selection', 'allow_scope_selection'], array_keys($optoutSchema));

        // Custom approval and audit store extensions via Tabula facade.
        $approvalCalled = false;
        $auditCalled = false;

        Tabula::extendExportApprovalStore('mem_appr', static function () use (&$approvalCalled): ExportApprovalStore {
            return new class($approvalCalled) implements ExportApprovalStore
            {
                public function __construct(private bool &$flag) {}

                public function put(ExportApprovalRecord $record): void
                {
                    $this->flag = true;
                }

                public function get(string $exportId): ?ExportApprovalRecord
                {
                    return null;
                }

                public function transition(string $exportId, ExportApprovalStatus $toStatus, string $decidedByActorId, ?string $decisionNote = null): ?ExportApprovalRecord
                {
                    return null;
                }

                public function pruneExpired(): int
                {
                    return 0;
                }
            };
        });

        Tabula::extendExportAuditStore('mem_audit', static function () use (&$auditCalled): ExportAuditStore {
            return new class($auditCalled) implements ExportAuditStore
            {
                public function __construct(private bool &$flag) {}

                public function record(ExportAuditContext $audit): void
                {
                    $this->flag = true;
                }

                public function updateStatus(string $exportId, array $attributes): void {}

                public function recordDownload(string $exportId, string $actorId, ?string $ip): void {}

                public function pruneOlderThan(int $retentionDays): int
                {
                    return 0;
                }
            };
        });

        $this->app->make(ExportApprovalManager::class)->store('mem_appr')->put(
            new ExportApprovalRecord('01J00000000000000000000099', BcBaselineExportTable::class, 't', null, 'u:1', ExportApprovalStatus::Pending, 1, 'csv', null, null, CarbonImmutable::now()->addMinute(), []),
        );
        $this->app->make(ExportAuditLogger::class)->store('mem_audit')->record(
            ExportAuditContext::fromArray(['export_id' => '01J00000000000000000000099']),
        );

        $this->assertTrue($approvalCalled);
        $this->assertTrue($auditCalled);
    }
}

final class BcBaselineExportTable extends AbstractTable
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
        return ExportConfig::make()->formats(['csv'])->mode(ExecutionMode::Sync);
    }
}

final class WithoutGovernanceExportTable extends AbstractTable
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
        return ExportConfig::make()->formats(['csv'])->mode(ExecutionMode::Sync)->withoutGovernance();
    }
}

final class AuditedExportTable extends AbstractTable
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
            Column::make('internal_secret')
                ->component(
                    MaskedTextCell::make()
                        ->exportUnmasked(static fn (Request $r): bool => ($r->user()->role ?? null) === 'compliance-officer')
                )
                ->sensitive('pii'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
            CallbackFilter::make('internal_secret')
                ->query(static fn (Builder $query, mixed $value): Builder => $query->where('internal_secret', $value)),
            QueryBuilderFilter::make('advanced')
                ->fields([
                    RuleField::text('internal_secret'),
                    RuleField::text('status'),
                ]),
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
                        ExportRedactionProfile::make('standard')
                            ->defaultForSensitive(RedactionStrategy::Mask)
                            ->maskMaskedCells(),
                        ExportRedactionProfile::make('compliance_full')
                            ->defaultForSensitive(RedactionStrategy::Allow)
                            ->allowUnmaskingMaskedCells(),
                    ])
                    ->resolveRedactionProfile(static fn (Request $r): string => ($r->user()->role ?? null) === 'compliance-officer' ? 'compliance_full' : 'standard')
                    ->audit(enabled: true, store: 'database', includeFilterSnapshot: true)
            );
    }
}

final class PruneGovernanceOrdersTable extends AbstractTable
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
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued)
            ->governance(
                ExportGovernanceConfig::make()
                    ->quota(ExportQuotaConfig::make()->perActor(maxJobsPerDay: 1))
                    ->approval(
                        ExportApprovalConfig::make()
                            ->rowThreshold(0)
                            ->ttlMinutes(5)
                            ->authorizeApprover(static fn (Request $r): bool => ($r->user()->role ?? null) === 'approver')
                    )
                    ->audit(enabled: true, store: 'database')
            );
    }
}
