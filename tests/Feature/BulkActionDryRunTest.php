<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Tabula\AbstractTable;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\BulkEditAction;
use Tabula\Actions\BulkEditField;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\DryRun\DryRunConfig;
use Tabula\Actions\DryRun\DryRunContext;
use Tabula\Actions\DryRun\DryRunImpact;
use Tabula\Actions\DryRun\DryRunMessage;
use Tabula\Actions\DryRun\DryRunResult;
use Tabula\Actions\ForceDeleteAction;
use Tabula\Actions\RestoreAction;
use Tabula\Actions\RowAction;
use Tabula\Actions\SelectionConfig;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\RowDetail;
use Tabula\Enums\ExecutionMode;
use Tabula\Events\TableActionExecuted;
use Tabula\Exceptions\TableQueryTimeoutException;
use Tabula\Filters\SelectFilter;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Security\TableGuardrails;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Testing\InteractsWithTables;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class BulkActionDryRunTest extends TestCase
{
    use InteractsWithTables;

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        DryRunResettableState::reset();

        parent::tearDown();
    }

    public function test_opt_in_bc_schema_omission_route_toggles_and_embed_stripping(): void
    {
        $o1 = Order::create(['order_number' => 'ORD-1', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD']);
        $o2 = Order::create(['order_number' => 'ORD-2', 'status' => 'paid', 'amount_cents' => 2000, 'currency' => 'USD']);
        $o3 = Order::create(['order_number' => 'ORD-3', 'status' => 'paid', 'amount_cents' => 3000, 'currency' => 'USD']);
        $o3->delete();

        Route::table('/dr-opt', DryRunOptInOrdersTable::class)->name('dr.opt');

        $payload = $this->getJson('/dr-opt')->assertOk()->json();
        $this->assertSame('/dr-opt/action/preview', $payload['endpoints']['action_preview']);

        $bulkSchemas = collect($payload['schema']['bulk_actions'])->keyBy('key');
        $this->assertArrayNotHasKey('dry_run', $bulkSchemas['legacy']);
        $this->assertArrayHasKey('dry_run', $bulkSchemas['opt_in']);
        $this->assertArrayHasKey('dry_run', $bulkSchemas['bulk_edit']);
        $this->assertArrayHasKey('dry_run', $bulkSchemas['delete']);
        $this->assertArrayHasKey('dry_run', $bulkSchemas['restore']);
        $this->assertArrayHasKey('dry_run', $bulkSchemas['force_delete']);

        $rowSchemas = collect($payload['schema']['row_actions'])->keyBy('key');
        $this->assertArrayNotHasKey('dry_run', $rowSchemas['row_ping']);

        // Calling preview on non-dry-run action returns 422 dry_run_not_enabled.
        $this->table(DryRunOptInOrdersTable::class)
            ->previewBulkAction('legacy', rows: [$o1])
            ->assertStatus(422)
            ->assertJsonPath('code', 'dry_run_not_enabled')
            ->assertJsonValidationErrors(['action']);

        // Normal commit on legacy action still works with zero extra dry-run checks.
        $this->table(DryRunOptInOrdersTable::class)
            ->bulkAction('legacy', rows: [$o1])
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertSame('archived', $o1->fresh()->status);

        // RestoreAction preset with dryRun previews only soft-deleted rows properly.
        $this->table(DryRunOptInOrdersTable::class)
            ->previewBulkAction('restore', rows: [$o2, $o3])
            ->assertOk()
            ->assertJsonPath('eligible_count', 1)
            ->assertJsonPath('skipped_count', 1)
            ->assertJsonPath('skipped_reasons.0.code', 'unauthorized');

        // Public embed stripping zeroes out action_preview endpoint.
        $table = $this->app->make(DryRunOptInOrdersTable::class);
        $stripped = $this->app->make(TablePayloadSerializer::class)->stripPayloadForEmbed(
            $payload,
            $table,
            $table->resolveConfig(),
            Request::create('/dr-opt'),
            '/dr-opt/embed',
        );
        $this->assertNull($stripped['endpoints']['action_preview']);

        // Route toggles: withoutActions() disables action.preview & scoped.action.preview.
        Route::table('/dr-no-actions', DryRunOptInOrdersTable::class)
            ->name('dr.no_actions')
            ->withoutActions()
            ->register();
        $this->assertFalse(Route::has('dr.no_actions.action.preview'));
        $this->assertFalse(Route::has('dr.no_actions.scoped.action.preview'));

        // except(['action.preview']) disables only preview while keeping action.
        Route::table('/dr-no-preview', DryRunOptInOrdersTable::class)
            ->name('dr.no_preview')
            ->except(['action.preview'])
            ->register();
        $this->assertFalse(Route::has('dr.no_preview.action.preview'));
        $this->assertTrue(Route::has('dr.no_preview.action'));
    }

    public function test_explicit_keys_classification_buckets_and_skip_ineligible_commit(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));

        $unauth = Order::create(['order_number' => 'ORD-UNAUTH', 'status' => 'locked', 'amount_cents' => 1000, 'currency' => 'USD']);
        $unsel = Order::create(['order_number' => 'ORD-UNSEL', 'status' => 'cancelled', 'amount_cents' => 1000, 'currency' => 'USD']);
        $ineligA = Order::create(['order_number' => 'ORD-INELIG-A', 'status' => 'refunded', 'amount_cents' => 1000, 'currency' => 'USD']);
        $ineligB = Order::create(['order_number' => 'ORD-INELIG-B', 'status' => 'draft', 'amount_cents' => 1000, 'currency' => 'USD']);
        $elig1 = Order::create(['order_number' => 'ORD-ELIG-1', 'status' => 'paid', 'amount_cents' => 2500, 'currency' => 'USD']);
        $elig2 = Order::create(['order_number' => 'ORD-ELIG-2', 'status' => 'paid', 'amount_cents' => 3500, 'currency' => 'USD']);
        $cohortMiss = Order::create(['order_number' => 'ORD-COHORT', 'status' => 'paid', 'amount_cents' => 4000, 'currency' => 'EUR']);
        $customSkip = Order::create(['order_number' => 'ORD-RISK', 'status' => 'paid', 'amount_cents' => 5000, 'currency' => 'USD', 'is_priority' => true]);

        $all = [$unauth, $unsel, $ineligA, $ineligB, $elig1, $elig2, $cohortMiss, $customSkip];
        Route::table('/dr-explicit', DryRunExplicitClassificationTable::class)->name('dr.explicit');

        // 1. Default skipIneligible(false): returns blocker and blocks commit.
        $blockedPreview = $this->table(DryRunExplicitClassificationTable::class)
            ->previewBulkAction('refund_strict', rows: $all)
            ->assertOk();

        $blockedPreview->assertJsonPath('eligible_count', 2)
            ->assertJsonPath('skipped_count', 6)
            ->assertJsonPath('total_matched_count', 8)
            ->assertJsonPath('evaluation_mode', 'row_scan_exact')
            ->assertJsonPath('can_execute', false)
            ->assertJsonPath('impacts.0.value', 6000);

        $reasons = collect($blockedPreview->json('skipped_reasons'))->keyBy('code');
        $this->assertSame(1, $reasons['unauthorized']['count'] ?? null);
        $this->assertSame(1, $reasons['cohort_mismatch']['count'] ?? null);
        $this->assertSame(1, $reasons['custom:high_risk']['count'] ?? null);

        $labels = collect($blockedPreview->json('skipped_reasons'))->pluck('count', 'label')->all();
        $this->assertSame(1, $labels['Cancelled orders are unselectable'] ?? null);
        $this->assertSame(1, $labels['Already refunded'] ?? null);
        $this->assertSame(1, $labels['Draft orders not paid'] ?? null);

        $blockers = collect($blockedPreview->json('blockers'))->pluck('code')->all();
        $this->assertContains('ineligible_rows_selected', $blockers);

        $this->table(DryRunExplicitClassificationTable::class)
            ->bulkAction('refund_strict', rows: $all, impactToken: (string) $blockedPreview->json('impact_token'))
            ->assertStatus(422)
            ->assertJsonPath('code', 'preview_blocked');

        // 2. Opt-in skipIneligible(true): allows execution and executes ONLY on eligible rows.
        $skippablePreview = $this->table(DryRunExplicitClassificationTable::class)
            ->previewBulkAction('refund_skippable', rows: $all)
            ->assertOk()
            ->assertJsonPath('eligible_count', 2)
            ->assertJsonPath('skipped_count', 6)
            ->assertJsonPath('can_execute', true);

        $this->table(DryRunExplicitClassificationTable::class)
            ->bulkAction('refund_skippable', rows: $all, impactToken: (string) $skippablePreview->json('impact_token'))
            ->assertOk();

        $this->assertSame('refunded', $elig1->fresh()->status);
        $this->assertSame('refunded', $elig2->fresh()->status);
        $this->assertSame('paid', $cohortMiss->fresh()->status);
        $this->assertSame('paid', $customSkip->fresh()->status);
        $this->assertSame('locked', $unauth->fresh()->status);

        // 3. skipIneligible(true) with 0 eligible rows (non-unauthorized) -> 422 no_eligible_rows on commit.
        $this->table(DryRunExplicitClassificationTable::class)
            ->bulkAction('refund_skippable', rows: [$unsel, $ineligA])
            ->assertStatus(422)
            ->assertJsonPath('code', 'no_eligible_rows');

        // 4. skipIneligible(true) when ALL rows are unauthorized -> 403.
        $this->table(DryRunExplicitClassificationTable::class)
            ->bulkAction('refund_skippable', rows: [$unauth])
            ->assertStatus(403);
    }

    public function test_select_all_matching_sql_fast_path_query_count_and_multi_currency_impacts(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            Order::create([
                'order_number' => "USD-{$i}",
                'status' => 'paid',
                'amount_cents' => 1000,
                'currency' => 'USD',
            ]);
        }

        for ($i = 1; $i <= 20; $i++) {
            Order::create([
                'order_number' => "EUR-{$i}",
                'status' => 'paid',
                'amount_cents' => 2500,
                'currency' => 'EUR',
            ]);
        }

        for ($i = 1; $i <= 5; $i++) {
            Order::create([
                'order_number' => "PEND-{$i}",
                'status' => 'pending',
                'amount_cents' => 9999,
                'currency' => 'USD',
            ]);
        }

        Route::table('/dr-fast', DryRunSqlFastPathTable::class)->name('dr.fast');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $preview = $this->table(DryRunSqlFastPathTable::class)
            ->filter('status', 'paid')
            ->previewBulkAction('sql_refund', selectAllMatching: true, input: ['percent' => 50])
            ->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(5, count($queries), 'Expected sql_exact fast path to run in <= 5 SQL queries.');

        $preview->assertJsonPath('evaluation_mode', 'sql_exact')
            ->assertJsonPath('is_sampled', false)
            ->assertJsonPath('eligible_count', 50)
            ->assertJsonPath('skipped_count', 0)
            ->assertJsonPath('total_matched_count', 50)
            ->assertJsonPath('evaluated_count', 50)
            ->assertJsonPath('can_execute', true);

        $impacts = collect($preview->json('impacts'))->keyBy('key');
        $this->assertSame(['EUR' => 50000, 'USD' => 30000], $impacts['amount_cents.sum']['value']);
        $this->assertSame(1600, (int) $impacts['amount_cents.avg']['value']);
        $this->assertSame(1000, $impacts['amount_cents.min']['value']);
        $this->assertSame(2500, $impacts['amount_cents.max']['value']);
        $this->assertSame(50, $impacts['id.count']['value']);
        $this->assertCount(5, $preview->json('sample_rows'));

        // Closure impact using DryRunContext SQL helpers (including aliased column key -> attribute resolution).
        $ctxPreview = $this->table(DryRunSqlFastPathTable::class)
            ->filter('status', 'paid')
            ->previewBulkAction('ctx_discount', selectAllMatching: true, input: ['percent' => 10])
            ->assertOk();

        $ctxImpacts = collect($ctxPreview->json('impacts'))->keyBy('key');
        $this->assertSame(['EUR' => 5000, 'USD' => 3000], $ctxImpacts['discount']['value']);
        $this->assertSame(80000, $ctxImpacts['gross_sum']['value']);
        $this->assertSame(1600, (int) $ctxImpacts['gross_avg']['value']);
        $this->assertSame(1000, $ctxImpacts['gross_min']['value']);
        $this->assertSame(2500, $ctxImpacts['gross_max']['value']);
        $this->assertSame(80000, $ctxImpacts['aliased_sum']['value']);

        // Empty row-scan selection short-circuits with 0 eligible, no_eligible_rows blocker, and can_execute=false.
        $emptyScanPreview = $this->table(DryRunSqlFastPathTable::class)
            ->filter('status', 'refunded')
            ->previewBulkAction('empty_scan', selectAllMatching: true)
            ->assertOk()
            ->assertJsonPath('eligible_count', 0)
            ->assertJsonPath('total_matched_count', 0)
            ->assertJsonPath('evaluation_mode', 'row_scan_exact')
            ->assertJsonPath('can_execute', false);
        $this->assertContains('no_eligible_rows', collect($emptyScanPreview->json('blockers'))->pluck('code')->all());
    }

    public function test_select_all_matching_row_scan_exact_capped_queue_and_max_records_and_chunked_ids(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));
        Queue::fake();
        $now = CarbonImmutable::now();
        $rows = [];

        for ($i = 1; $i <= 150; $i++) {
            $rows[] = [
                'order_number' => "CAP-{$i}",
                'status' => $i <= 120 ? 'paid' : 'cancelled',
                'amount_cents' => 100,
                'currency' => 'USD',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        Order::insert($rows);
        Route::table('/dr-scan', DryRunRowScanTable::class)->name('dr.scan');

        // 1. Capped sync scan: maxEvaluatedRows(50) over 150 matching rows commits across all 120 eligible rows.
        $capped = $this->table(DryRunRowScanTable::class)
            ->previewBulkAction('capped_action', selectAllMatching: true)
            ->assertOk();

        $capped->assertJsonPath('evaluation_mode', 'row_scan_capped')
            ->assertJsonPath('is_sampled', true)
            ->assertJsonPath('evaluated_count', 50)
            ->assertJsonPath('total_matched_count', 150)
            ->assertJsonPath('eligible_count', 50)
            ->assertJsonPath('will_queue', false)
            ->assertJsonPath('can_execute', true);

        $warningCodes = collect($capped->json('warnings'))->pluck('code')->all();
        $this->assertContains('preview_sampled', $warningCodes);
        $this->assertContains('large_batch', $warningCodes);

        // Preview never dispatches jobs!
        Queue::assertNothingPushed();

        // Committing with the sampled impact_token executes across ALL 120 uncapped eligible rows!
        $token = (string) $capped->json('impact_token');
        $this->table(DryRunRowScanTable::class)
            ->bulkAction('capped_action', selectAllMatching: true, impactToken: $token)
            ->assertOk();

        $this->assertSame(120, Order::where('status', 'processed')->count());
        $this->assertSame(30, Order::where('status', 'cancelled')->count());

        // 2. maxRecords overflow returns 200 with max_records_exceeded blocker.
        Order::where('status', 'processed')->update(['status' => 'paid']);
        $maxExceeded = $this->table(DryRunRowScanTable::class)
            ->previewBulkAction('tiny_cap', selectAllMatching: true)
            ->assertOk()
            ->assertJsonPath('can_execute', false);

        $this->assertContains('max_records_exceeded', collect($maxExceeded->json('blockers'))->pluck('code')->all());

        // 3. Capped auto-queued execution returns queued_execution + preview_sampled on preview (0 jobs) and 202 on commit.
        $queueAutoPreview = $this->table(DryRunRowScanTable::class)
            ->previewBulkAction('queued_capped', selectAllMatching: true)
            ->assertOk()
            ->assertJsonPath('evaluation_mode', 'row_scan_capped')
            ->assertJsonPath('will_queue', true);
        $autoWarningCodes = collect($queueAutoPreview->json('warnings'))->pluck('code')->all();
        $this->assertContains('queued_execution', $autoWarningCodes);
        $this->assertContains('preview_sampled', $autoWarningCodes);
        Queue::assertNothingPushed();

        $this->table(DryRunRowScanTable::class)
            ->bulkAction('queued_capped', selectAllMatching: true, impactToken: (string) $queueAutoPreview->json('impact_token'))
            ->assertStatus(202);
        Queue::assertPushedTimes(RunBulkActionJob::class, 1);

        // 3b. Queued-only execution dispatches RunBulkActionJob on commit (0 new jobs on preview).
        $queuePreview = $this->table(DryRunRowScanTable::class)
            ->previewBulkAction('queued_only', selectAllMatching: true)
            ->assertOk()
            ->assertJsonPath('will_queue', true);
        $this->assertContains('queued_execution', collect($queuePreview->json('warnings'))->pluck('code')->all());
        Queue::assertPushedTimes(RunBulkActionJob::class, 1);

        $this->table(DryRunRowScanTable::class)
            ->bulkAction('queued_only', selectAllMatching: true, impactToken: (string) $queuePreview->json('impact_token'))
            ->assertStatus(202);
        Queue::assertPushedTimes(RunBulkActionJob::class, 2);

        // 4. Custom evaluator closure + > 500 IDs SQLite bind chunking test.
        $extraRows = [];

        for ($i = 151; $i <= 560; $i++) {
            $extraRows[] = [
                'order_number' => "CHUNK-{$i}",
                'status' => 'paid',
                'amount_cents' => 100,
                'currency' => 'USD',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        Order::insert($extraRows);

        $chunkedPreview = $this->table(DryRunRowScanTable::class)
            ->previewBulkAction('chunked_custom', selectAllMatching: true, input: ['note' => 'ok'])
            ->assertOk();

        $chunkedPreview->assertJsonPath('evaluation_mode', 'row_scan_exact')
            ->assertJsonPath('eligible_count', 530)
            ->assertJsonPath('impacts.0.value', 53000)
            ->assertJsonPath('impacts.1.value', 100);
        $this->assertContains('custom_info', collect($chunkedPreview->json('warnings'))->pluck('code')->all());
    }

    public function test_zero_side_effects_idempotency_bypass_read_only_guard_and_timeout(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));
        Event::fake([TableActionExecuted::class]);
        Queue::fake();

        $order = Order::create(['order_number' => 'ORD-Z1', 'status' => 'paid', 'amount_cents' => 2000, 'currency' => 'USD']);
        Route::table('/dr-zero', DryRunZeroSideEffectsTable::class)->name('dr.zero');

        // Send Idempotency-Key on preview — must NOT run handler, dispatch events/jobs, mutate DB, or block commit reuse!
        $preview = $this->table(DryRunZeroSideEffectsTable::class)
            ->withHeaders(['Idempotency-Key' => 'shared-idem-key-1'])
            ->previewBulkAction('safe_action', rows: [$order])
            ->assertOk()
            ->assertJsonPath('eligible_count', 1);

        $this->assertSame(0, DryRunResettableState::$handlerCalls);
        $this->assertSame('paid', $order->fresh()->status);
        Queue::assertNothingPushed();
        Event::assertNotDispatched(TableActionExecuted::class);

        // Reusing the exact same Idempotency-Key on commit must succeed (not replay or conflict!).
        $this->table(DryRunZeroSideEffectsTable::class)
            ->withHeaders(['Idempotency-Key' => 'shared-idem-key-1'])
            ->bulkAction('safe_action', rows: [$order], impactToken: (string) $preview->json('impact_token'))
            ->assertOk();

        $this->assertSame(1, DryRunResettableState::$handlerCalls);
        $this->assertSame('done', $order->fresh()->status);
        Event::assertDispatched(TableActionExecuted::class);

        // Guardrails read-only pgsql transaction + 57014 timeout mapping.
        $recordedStatements = [];
        $pgConn = new class($recordedStatements) extends Connection
        {
            /** @param list<string> $recorded */
            public function __construct(public array &$recorded) {}

            public function getDriverName(): string
            {
                return 'pgsql';
            }

            public function transactionLevel(): int
            {
                return 1;
            }

            public function transaction(\Closure $callback, $attempts = 1): mixed
            {
                return $callback();
            }

            public function statement($query, $bindings = []): bool
            {
                $this->recorded[] = (string) $query;

                return true;
            }
        };

        $guardrails = TableGuardrails::make()->maxExecutionMs(1500);
        $guardrails->runWithTimeout($pgConn, static fn (): bool => true, DryRunZeroSideEffectsTable::class);
        $this->assertSame([
            'SET TRANSACTION READ ONLY',
            'SET LOCAL statement_timeout = 1500',
        ], $recordedStatements);

        try {
            $guardrails->runWithTimeout($pgConn, static function (): never {
                throw new QueryException('pgsql', 'SELECT * FROM orders', [], new PDOException('canceling statement due to statement timeout'));
            }, DryRunZeroSideEffectsTable::class);
            $this->fail('Expected TableQueryTimeoutException.');
        } catch (TableQueryTimeoutException $e) {
            $resp = $e->render(Request::create('/dr-zero/action/preview'));
            $this->assertSame(504, $resp->getStatusCode());
            $this->assertStringContainsString('"code":"query_timeout"', (string) $resp->getContent());
        }
    }

    public function test_security_tenancy_zero_leakage_sample_redaction_and_token_scoping(): void
    {
        Gate::policy(Order::class, DryRunSecurityOrderPolicy::class);

        $teamA = Team::create(['name' => 'Acme', 'slug' => 'acme']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $allowed = Order::create([
            'team_id' => $teamA->id,
            'order_number' => 'SEC-OK',
            'status' => 'paid',
            'amount_cents' => 2500,
            'currency' => 'USD',
            'internal_secret' => 'SECRET-123456',
            'notes' => 'Hidden note',
        ]);
        $deniedRow = Order::create([
            'team_id' => $teamA->id,
            'order_number' => 'SEC-DENIED',
            'status' => 'secret_locked',
            'amount_cents' => 9000,
            'currency' => 'USD',
            'internal_secret' => 'TOP-SECRET-9999',
        ]);
        $otherTeamOrder = Order::create([
            'team_id' => $teamB->id,
            'order_number' => 'BETA-ONLY',
            'status' => 'paid',
            'amount_cents' => 5000,
            'currency' => 'USD',
        ]);

        Route::model('team', Team::class);
        Route::table('/teams/{team}/sec-orders', DryRunSecurityOrdersTable::class)->name('dr.sec');
        Route::table('/other-sec-orders', DryRunOtherSecurityOrdersTable::class)->name('dr.other_sec');

        // 1. Table-level denial runs BEFORE any DB query on orders.
        $this->actingAs(new GenericUser(['id' => 1]));
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->postJson('/teams/acme/sec-orders/action/preview', [
            'scope' => 'bulk',
            'action' => 'refund',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'input' => [],
        ], ['X-Deny-Table' => '1'])->assertStatus(403);

        $tableDeniedQueries = collect(DB::getQueryLog())
            ->filter(static fn (array $q): bool => str_contains(strtolower((string) $q['query']), 'from "orders"'))
            ->all();
        DB::disableQueryLog();
        $this->assertSame([], $tableDeniedQueries);

        // 2. Action-level denial runs BEFORE any DB query on orders.
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->postJson('/teams/acme/sec-orders/action/preview', [
            'scope' => 'bulk',
            'action' => 'admin_only',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'input' => [],
        ])->assertStatus(403);

        $actionDeniedQueries = collect(DB::getQueryLog())
            ->filter(static fn (array $q): bool => str_contains(strtolower((string) $q['query']), 'from "orders"'))
            ->all();
        DB::disableQueryLog();
        $this->assertSame([], $actionDeniedQueries);

        // 3. Tampered row key -> 403; cross-tenant explicit key -> 404.
        $this->postJson('/teams/acme/sec-orders/action/preview', [
            'scope' => 'bulk',
            'action' => 'refund',
            'select_all_matching' => false,
            'keys' => ['tb1_tampered_invalid'],
            'excluded_keys' => [],
            'input' => [],
        ])->assertStatus(403);

        $betaPayload = $this->table(DryRunSecurityOrdersTable::class)
            ->withRouteParams(['team' => $teamB])
            ->get()
            ->assertOk()
            ->json();
        $betaKey = $betaPayload['data'][0]['_key'];

        // Cross-tenant key fails decoding (403 because routeScope bound) or 404 if non-existent ID.
        $this->postJson('/teams/acme/sec-orders/action/preview', [
            'scope' => 'bulk',
            'action' => 'refund',
            'select_all_matching' => false,
            'keys' => [$betaKey],
            'excluded_keys' => [],
            'input' => [],
        ])->assertStatus(403);

        // Non-existent ID with valid key for teamA -> 404.
        $acmePayload = $this->table(DryRunSecurityOrdersTable::class)
            ->withRouteParams(['team' => $teamA])
            ->get()
            ->assertOk()
            ->json();
        $acmeKey = $acmePayload['data'][0]['_key'];
        $allowed->delete(); // deleted so whereKey returns fewer rows

        $this->postJson('/teams/acme/sec-orders/action/preview', [
            'scope' => 'bulk',
            'action' => 'refund',
            'select_all_matching' => false,
            'keys' => [$acmeKey],
            'excluded_keys' => [],
            'input' => [],
        ])->assertStatus(404);

        $allowed->restore();

        // 4. Zero leakage: unauthorized row never enters eligibleWhen, sample_rows masks MaskedTextCell & omits hidden cols.
        DryRunResettableState::reset();
        $preview = $this->table(DryRunSecurityOrdersTable::class)
            ->withRouteParams(['team' => $teamA])
            ->previewBulkAction('refund', selectAllMatching: true)
            ->assertOk();

        $preview->assertJsonPath('eligible_count', 1)
            ->assertJsonPath('skipped_count', 1)
            ->assertJsonPath('skipped_reasons.0.code', 'unauthorized')
            ->assertJsonPath('impacts.0.value', 2500);

        $this->assertNotContains($deniedRow->id, DryRunResettableState::$seenByEligibleWhen);
        $this->assertCount(1, $preview->json('sample_rows'));
        $sampleRow = $preview->json('sample_rows.0');
        $this->assertStringStartsWith('tb1_', $sampleRow['_key']);
        $this->assertArrayHasKey('order_number', $sampleRow['cells']);
        $this->assertArrayHasKey('internal_secret', $sampleRow['cells']);
        $this->assertArrayNotHasKey('notes', $sampleRow['cells']); // visible(false) hidden even if requested in sampleColumns
        $this->assertNotSame('SECRET-123456', $sampleRow['cells']['internal_secret']);
        $this->assertStringEndsWith('3456', $sampleRow['cells']['internal_secret']);

        // 5. Cross-user, cross-tenant, cross-table, cross-route-param, cross-action token replays -> 403 invalid_impact_token.
        $token = (string) $preview->json('impact_token');

        // Cross-user
        $this->actingAs(new GenericUser(['id' => 2]));
        $this->postJson('/teams/acme/sec-orders/action', [
            'scope' => 'bulk',
            'action' => 'refund',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'impact_token' => $token,
            'input' => [],
        ])->assertStatus(403)->assertJsonPath('code', 'invalid_impact_token');

        // Cross-tenant scope
        $this->actingAs(new GenericUser(['id' => 1]));
        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (): string => 'tenant-B');
        $this->postJson('/teams/acme/sec-orders/action', [
            'scope' => 'bulk',
            'action' => 'refund',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'impact_token' => $token,
            'input' => [],
        ])->assertStatus(403)->assertJsonPath('code', 'invalid_impact_token');
        config()->set('tabula.preferences.drivers.database.scope_resolver', null);

        // Cross-route-param (/teams/beta)
        $this->postJson('/teams/beta/sec-orders/action', [
            'scope' => 'bulk',
            'action' => 'refund',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'impact_token' => $token,
            'input' => [],
        ])->assertStatus(403)->assertJsonPath('code', 'invalid_impact_token');

        // Cross-table
        $this->postJson('/other-sec-orders/action', [
            'scope' => 'bulk',
            'action' => 'refund',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'impact_token' => $token,
            'input' => [],
        ])->assertStatus(403)->assertJsonPath('code', 'invalid_impact_token');

        // Cross-action
        $this->postJson('/teams/acme/sec-orders/action', [
            'scope' => 'bulk',
            'action' => 'archive',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'impact_token' => $token,
            'input' => [],
        ])->assertStatus(403)->assertJsonPath('code', 'invalid_impact_token');

        // Non-allowlisted cohort column -> 422.
        $this->postJson('/teams/acme/sec-orders/action/preview', [
            'scope' => 'bulk',
            'action' => 'refund',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'cohort' => ['notes' => 'injected'],
            'input' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['cohort.notes']);
    }

    public function test_toctou_drift_continuity_expired_stale_blocked_and_require_preview(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));
        CarbonImmutable::setTestNow('2026-12-08 14:00:00');

        $o1 = Order::create(['order_number' => 'TOCTOU-1', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD']);
        $o2 = Order::create(['order_number' => 'TOCTOU-2', 'status' => 'paid', 'amount_cents' => 2000, 'currency' => 'USD']);

        Route::table('/dr-drift', DryRunDriftOrdersTable::class)->name('dr.drift');

        // 1. requirePreview(true) rejects commit without impact_token -> 422 preview_required.
        $this->table(DryRunDriftOrdersTable::class)
            ->filter('status', 'paid')
            ->bulkAction('sql_refund', selectAllMatching: true, input: ['percent' => 10])
            ->assertStatus(422)
            ->assertJsonPath('code', 'preview_required')
            ->assertJsonValidationErrors(['impact_token']);

        $preview = $this->table(DryRunDriftOrdersTable::class)
            ->filter('status', 'paid')
            ->previewBulkAction('sql_refund', selectAllMatching: true, input: ['percent' => 10])
            ->assertOk();
        $token = (string) $preview->json('impact_token');

        // 2. Altered input -> 409 preview_stale (input_changed).
        $this->table(DryRunDriftOrdersTable::class)
            ->filter('status', 'paid')
            ->bulkAction('sql_refund', selectAllMatching: true, input: ['percent' => 25], impactToken: $token)
            ->assertStatus(409)
            ->assertJsonPath('code', 'preview_stale')
            ->assertJsonPath('drift_reason', 'input_changed')
            ->assertJsonPath('preview_required', true);

        // 3. Altered selection filter -> 409 selection_drift (selection_changed).
        $this->table(DryRunDriftOrdersTable::class)
            ->filter('status', 'pending')
            ->bulkAction('sql_refund', selectAllMatching: true, input: ['percent' => 10], impactToken: $token)
            ->assertStatus(409)
            ->assertJsonPath('code', 'selection_drift')
            ->assertJsonPath('drift_reason', 'selection_changed')
            ->assertJsonPath('preview_required', true);

        // 4. Same-second financial amount mutation with equal count (sql_exact) -> 409 state_changed!
        Order::whereKey($o1->id)->update(['amount_cents' => 9999]);
        $this->table(DryRunDriftOrdersTable::class)
            ->filter('status', 'paid')
            ->bulkAction('sql_refund', selectAllMatching: true, input: ['percent' => 10], impactToken: $token)
            ->assertStatus(409)
            ->assertJsonPath('code', 'selection_drift')
            ->assertJsonPath('expected_count', 2)
            ->assertJsonPath('actual_count', 2)
            ->assertJsonPath('drift_reason', 'state_changed')
            ->assertJsonPath('preview_required', true);

        // Same-second state mutation on row_scan_exact -> 409 state_changed!
        $scanPreview = $this->table(DryRunDriftOrdersTable::class)
            ->previewBulkAction('scan_refund', rows: [$o1, $o2], input: ['percent' => 10])
            ->assertOk();
        Order::whereKey($o2->id)->update(['notes' => 'mutated in same second']);
        $this->table(DryRunDriftOrdersTable::class)
            ->bulkAction('scan_refund', rows: [$o1, $o2], input: ['percent' => 10], impactToken: (string) $scanPreview->json('impact_token'))
            ->assertStatus(409)
            ->assertJsonPath('code', 'selection_drift')
            ->assertJsonPath('drift_reason', 'state_changed')
            ->assertJsonPath('preview_required', true);

        // 5. Count change -> 409 count_changed!
        $freshPreview = $this->table(DryRunDriftOrdersTable::class)
            ->filter('status', 'paid')
            ->previewBulkAction('sql_refund', selectAllMatching: true, input: ['percent' => 10])
            ->assertOk();
        $o2->update(['status' => 'cancelled']);
        $this->table(DryRunDriftOrdersTable::class)
            ->filter('status', 'paid')
            ->bulkAction('sql_refund', selectAllMatching: true, input: ['percent' => 10], impactToken: (string) $freshPreview->json('impact_token'))
            ->assertStatus(409)
            ->assertJsonPath('code', 'selection_drift')
            ->assertJsonPath('expected_count', 2)
            ->assertJsonPath('actual_count', 1)
            ->assertJsonPath('drift_reason', 'count_changed')
            ->assertJsonPath('preview_required', true);

        // 6. Expired token -> 409 preview_expired!
        $o2->update(['status' => 'paid']);
        $expPreview = $this->table(DryRunDriftOrdersTable::class)
            ->filter('status', 'paid')
            ->previewBulkAction('sql_refund', selectAllMatching: true, input: ['percent' => 10])
            ->assertOk();
        CarbonImmutable::setTestNow('2026-12-08 14:06:00');
        $this->table(DryRunDriftOrdersTable::class)
            ->filter('status', 'paid')
            ->bulkAction('sql_refund', selectAllMatching: true, input: ['percent' => 10], impactToken: (string) $expPreview->json('impact_token'))
            ->assertStatus(409)
            ->assertJsonPath('code', 'preview_expired')
            ->assertJsonPath('drift_reason', 'preview_expired')
            ->assertJsonPath('preview_required', true);

        // 7. Refreshing after expiry succeeds cleanly!
        $finalPreview = $this->table(DryRunDriftOrdersTable::class)
            ->filter('status', 'paid')
            ->previewBulkAction('sql_refund', selectAllMatching: true, input: ['percent' => 10])
            ->assertOk();
        $this->table(DryRunDriftOrdersTable::class)
            ->filter('status', 'paid')
            ->bulkAction('sql_refund', selectAllMatching: true, input: ['percent' => 10], impactToken: (string) $finalPreview->json('impact_token'))
            ->assertOk();
        $this->assertSame(2, Order::where('status', 'refunded')->count());
    }

    public function test_scoped_sub_tables_and_precognition_on_preview(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));
        $orderA = Order::create(['order_number' => 'PARENT-A', 'status' => 'paid', 'amount_cents' => 1000]);
        $orderB = Order::create(['order_number' => 'PARENT-B', 'status' => 'paid', 'amount_cents' => 2000]);
        $itemA = OrderItem::create(['order_id' => $orderA->id, 'sku' => 'SKU-A1', 'qty' => 4]);
        $itemB = OrderItem::create(['order_id' => $orderB->id, 'sku' => 'SKU-B1', 'qty' => 9]);

        Route::table('/dr-parent', DryRunParentOrdersTable::class)->name('dr.parent');

        $parentPayload = $this->getJson('/dr-parent')->assertOk()->json();
        $keyA = $parentPayload['data'][0]['_key'];
        $keyB = $parentPayload['data'][1]['_key'];

        $detailsA = $this->getJson("/dr-parent/row/{$keyA}/details")->assertOk()->json();
        $detailsB = $this->getJson("/dr-parent/row/{$keyB}/details")->assertOk()->json();

        $subPreviewUrlA = $detailsA['sub_tables']['items']['endpoints']['action_preview'];
        $subActionUrlA = $detailsA['sub_tables']['items']['endpoints']['action'];
        $subActionUrlB = $detailsB['sub_tables']['items']['endpoints']['action'];

        $this->assertNotNull($subPreviewUrlA);
        $this->assertStringContainsString('/scoped/', $subPreviewUrlA);

        // Precognition validation on scoped preview runs zero selection queries on order_items.
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->postJson($subPreviewUrlA, [
            'scope' => 'bulk',
            'action' => 'adjust_qty',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'input' => ['qty' => 0],
        ], [
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'input.qty',
        ])->assertStatus(422)->assertJsonValidationErrors(['input.qty']);

        $this->postJson($subPreviewUrlA, [
            'scope' => 'bulk',
            'action' => 'adjust_qty',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'input' => ['qty' => 10],
        ], [
            'Precognition' => 'true',
            'Precognition-Validate-Only' => 'input.qty',
        ])->assertStatus(204)->assertHeader('Precognition-Success', 'true');

        $precognitionQueries = collect(DB::getQueryLog())
            ->filter(static fn (array $q): bool => str_contains(strtolower((string) $q['query']), 'from "order_items"'))
            ->all();
        DB::disableQueryLog();
        $this->assertSame([], $precognitionQueries);

        // Scoped dry-run preview & commit.
        $subPreview = $this->postJson($subPreviewUrlA, [
            'scope' => 'bulk',
            'action' => 'adjust_qty',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'input' => ['qty' => 10],
        ])->assertOk();

        $subPreview->assertJsonPath('eligible_count', 1)
            ->assertJsonPath('impacts.0.value', 4);
        $subToken = (string) $subPreview->json('impact_token');

        // Replaying scoped token on sibling parent order B's scope fails with 403 invalid_impact_token.
        $this->postJson($subActionUrlB, [
            'scope' => 'bulk',
            'action' => 'adjust_qty',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'impact_token' => $subToken,
            'input' => ['qty' => 10],
        ])->assertStatus(403)->assertJsonPath('code', 'invalid_impact_token');

        // Committing on scope A updates ONLY itemA!
        $this->postJson($subActionUrlA, [
            'scope' => 'bulk',
            'action' => 'adjust_qty',
            'select_all_matching' => true,
            'keys' => [],
            'excluded_keys' => [],
            'impact_token' => $subToken,
            'input' => ['qty' => 10],
        ])->assertOk();

        $this->assertSame(10, $itemA->fresh()->qty);
        $this->assertSame(9, $itemB->fresh()->qty);

        // BulkEditAction Precognition + preview + commit with impact_token.
        $this->table(DryRunOptInOrdersTable::class)
            ->withHeaders([
                'Precognition' => 'true',
                'Precognition-Validate-Only' => 'input.fields.status',
            ])
            ->previewBulkAction('bulk_edit', rows: [$orderA], input: ['fields' => ['status' => 'completed']])
            ->assertStatus(204)
            ->assertHeader('Precognition-Success', 'true');

        $bulkEditPreview = $this->table(DryRunOptInOrdersTable::class)
            ->previewBulkAction('bulk_edit', rows: [$orderA], input: ['fields' => ['status' => 'completed']])
            ->assertOk()
            ->assertJsonPath('eligible_count', 1)
            ->assertJsonPath('can_execute', true);

        $this->table(DryRunOptInOrdersTable::class)
            ->bulkAction('bulk_edit', rows: [$orderA], input: ['fields' => ['status' => 'completed']], impactToken: (string) $bulkEditPreview->json('impact_token'))
            ->assertOk();

        $this->assertSame('completed', $orderA->fresh()->status);

        // DeleteAction + ForceDeleteAction preview flows.
        $deletePreview = $this->table(DryRunOptInOrdersTable::class)
            ->previewBulkAction('delete', rows: [$orderB])
            ->assertOk()
            ->assertJsonPath('eligible_count', 1);

        $this->table(DryRunOptInOrdersTable::class)
            ->bulkAction('delete', rows: [$orderB], impactToken: (string) $deletePreview->json('impact_token'))
            ->assertOk();

        $this->assertTrue($orderB->fresh()->trashed());

        $this->table(DryRunOptInOrdersTable::class)
            ->previewBulkAction('force_delete', rows: [$orderB])
            ->assertOk()
            ->assertJsonPath('eligible_count', 1);
    }

    public function test_multi_cohort_explicit_keys_with_skip_ineligible_on_unordered_query_and_over_500_keys_matches_preview(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));
        $now = CarbonImmutable::now();
        $rows = [];

        for ($i = 1; $i <= 520; $i++) {
            $rows[] = [
                'order_number' => "COHORT-{$i}",
                'status' => 'paid',
                'amount_cents' => 1000,
                'currency' => $i <= 20 ? 'USD' : 'EUR',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        Order::insert($rows);
        Route::table('/dr-unordered-cohort', DryRunUnorderedCohortOrdersTable::class)->name('dr.unordered_cohort');

        // Pass >500 keys in descending order so chunk 1 has EUR rows (520..21) and chunk 2 has USD rows (20..1).
        $reverseOrders = Order::query()->orderByDesc('id')->get()->all();

        $preview = $this->table(DryRunUnorderedCohortOrdersTable::class)
            ->previewBulkAction('cohort_refund', rows: $reverseOrders)
            ->assertOk();

        $preview->assertJsonPath('eligible_count', 20)
            ->assertJsonPath('skipped_count', 500)
            ->assertJsonPath('can_execute', true)
            ->assertJsonPath('skipped_reasons.0.code', 'cohort_mismatch')
            ->assertJsonPath('skipped_reasons.0.count', 500);

        $token = (string) $preview->json('impact_token');

        // Commit WITH impact_token must reuse verified primary-connection models (single 2-chunk SELECT pass) and mutate ONLY USD rows.
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->table(DryRunUnorderedCohortOrdersTable::class)
            ->bulkAction('cohort_refund', rows: $reverseOrders, impactToken: $token)
            ->assertOk();

        $orderSelects = collect(DB::getQueryLog())
            ->filter(static fn (array $q): bool => str_starts_with(strtolower(ltrim((string) $q['query'])), 'select')
                && str_contains(strtolower((string) $q['query']), 'from "orders"'))
            ->values()
            ->all();
        DB::disableQueryLog();

        // 520 keys = 2 chunks (500 + 20) in a single load pass (not 4 from a duplicate loadExplicitExecutionModels pass).
        $this->assertCount(2, $orderSelects);
        $this->assertSame(20, Order::where('status', 'refunded')->count());
        $this->assertSame(20, Order::where('status', 'refunded')->where('currency', 'USD')->count());
        $this->assertSame(500, Order::where('status', 'paid')->where('currency', 'EUR')->count());

        // Reset and commit WITHOUT impact_token: loadExplicitExecutionModels() must sort deterministically across >500 chunks and pick the exact same USD cohort.
        Order::where('status', 'refunded')->update(['status' => 'paid']);

        $this->table(DryRunUnorderedCohortOrdersTable::class)
            ->bulkAction('cohort_refund', rows: $reverseOrders)
            ->assertOk();

        $this->assertSame(20, Order::where('status', 'refunded')->count());
        $this->assertSame(20, Order::where('status', 'refunded')->where('currency', 'USD')->count());
        $this->assertSame(500, Order::where('status', 'paid')->where('currency', 'EUR')->count());
    }

    public function test_append_only_model_without_updated_at_and_custom_updated_at_column(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));

        Schema::create('dry_run_append_only_logs', static function (Blueprint $table): void {
            $table->id();
            $table->string('label');
            $table->integer('amount')->default(0);
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('dry_run_custom_ts_logs', static function (Blueprint $table): void {
            $table->id();
            $table->string('label');
            $table->integer('amount')->default(0);
            $table->timestamp('modified_at')->nullable();
        });

        try {
            $a1 = DryRunAppendOnlyLog::create(['label' => 'A1', 'amount' => 100]);
            $a2 = DryRunAppendOnlyLog::create(['label' => 'A2', 'amount' => 250]);

            $c1 = DryRunCustomUpdatedAtLog::create(['label' => 'C1', 'amount' => 500, 'modified_at' => '2026-12-08 10:00:00']);
            $c2 = DryRunCustomUpdatedAtLog::create(['label' => 'C2', 'amount' => 700, 'modified_at' => '2026-12-08 10:00:00']);

            Route::table('/dr-append-only', DryRunAppendOnlyLogsTable::class)->name('dr.append_only');
            Route::table('/dr-custom-ts', DryRunCustomTsLogsTable::class)->name('dr.custom_ts');

            // UPDATED_AT = null (usesTimestamps() === true via created_at): sql_exact + explicit keys both succeed without querying updated_at.
            $sqlPreview = $this->table(DryRunAppendOnlyLogsTable::class)
                ->previewBulkAction('tag', selectAllMatching: true)
                ->assertOk()
                ->assertJsonPath('evaluation_mode', 'sql_exact')
                ->assertJsonPath('eligible_count', 2)
                ->assertJsonPath('impacts.0.value', 350);

            $this->table(DryRunAppendOnlyLogsTable::class)
                ->previewBulkAction('tag', rows: [$a1, $a2])
                ->assertOk()
                ->assertJsonPath('eligible_count', 2);

            $this->table(DryRunAppendOnlyLogsTable::class)
                ->bulkAction('tag', selectAllMatching: true, impactToken: (string) $sqlPreview->json('impact_token'))
                ->assertOk();
            $this->assertSame('tagged', $a1->fresh()->label);
            $this->assertSame('tagged', $a2->fresh()->label);

            // Custom UPDATED_AT = 'modified_at': SQL probe monitors modified_at and catches modified_at drift with 409 state_changed.
            $customPreview = $this->table(DryRunCustomTsLogsTable::class)
                ->previewBulkAction('touch', selectAllMatching: true)
                ->assertOk()
                ->assertJsonPath('evaluation_mode', 'sql_exact')
                ->assertJsonPath('eligible_count', 2);

            DB::table('dry_run_custom_ts_logs')
                ->where('id', $c2->id)
                ->update(['modified_at' => '2026-12-08 12:34:56']);

            $this->table(DryRunCustomTsLogsTable::class)
                ->bulkAction('touch', selectAllMatching: true, impactToken: (string) $customPreview->json('impact_token'))
                ->assertStatus(409)
                ->assertJsonPath('code', 'selection_drift')
                ->assertJsonPath('drift_reason', 'state_changed');
        } finally {
            Schema::dropIfExists('dry_run_append_only_logs');
            Schema::dropIfExists('dry_run_custom_ts_logs');
        }
    }

    public function test_commit_verification_uses_primary_write_connection_even_with_lagging_read_replica(): void
    {
        $this->actingAs(new GenericUser(['id' => 1]));

        $replicaFile = sys_get_temp_dir().'/tabula_dr_replica_'.uniqid('', true).'.sqlite';
        touch($replicaFile);

        config()->set('database.connections.dry_run_read_replica', [
            'driver' => 'sqlite',
            'database' => $replicaFile,
            'prefix' => '',
        ]);

        try {
            DB::connection('dry_run_read_replica')->statement(
                'CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, team_id INTEGER NULL, customer_id INTEGER NULL, order_number TEXT, status TEXT, amount_cents INTEGER DEFAULT 0, currency TEXT DEFAULT "USD", is_priority INTEGER DEFAULT 0, ordered_at TEXT NULL, shipped_at TEXT NULL, due_at TEXT NULL, notes TEXT NULL, internal_secret TEXT NULL, metadata TEXT NULL, deleted_at TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL)'
            );

            $o1 = Order::create(['order_number' => 'REP-1', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD']);
            $o2 = Order::create(['order_number' => 'REP-2', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'USD']);

            foreach ([$o1, $o2] as $order) {
                DB::connection('dry_run_read_replica')->table('orders')->insert([
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'status' => 'paid',
                    'amount_cents' => 1000,
                    'currency' => 'USD',
                ]);
            }

            Route::table('/dr-replicated', DryRunReplicatedOrdersTable::class)->name('dr.replicated');

            // 1. Preview hits lagging read_replica; then primary mutates while replica still lags.
            $sqlPreview = $this->table(DryRunReplicatedOrdersTable::class)
                ->previewBulkAction('sql_refund', selectAllMatching: true)
                ->assertOk()
                ->assertJsonPath('impacts.0.value', 2000);

            $explicitPreview = $this->table(DryRunReplicatedOrdersTable::class)
                ->previewBulkAction('scan_refund', rows: [$o1, $o2])
                ->assertOk()
                ->assertJsonPath('impacts.0.value', 2000);

            Order::whereKey($o1->id)->update(['amount_cents' => 9999]);

            // Commit verification MUST read primary write DB (not lagging replica) -> 409 state_changed!
            $this->table(DryRunReplicatedOrdersTable::class)
                ->bulkAction('sql_refund', selectAllMatching: true, impactToken: (string) $sqlPreview->json('impact_token'))
                ->assertStatus(409)
                ->assertJsonPath('code', 'selection_drift')
                ->assertJsonPath('drift_reason', 'state_changed');

            $this->table(DryRunReplicatedOrdersTable::class)
                ->bulkAction('scan_refund', rows: [$o1, $o2], impactToken: (string) $explicitPreview->json('impact_token'))
                ->assertStatus(409)
                ->assertJsonPath('code', 'selection_drift')
                ->assertJsonPath('drift_reason', 'state_changed');

            $this->assertSame('paid', $o1->fresh()->status);

            // 2. Fresh preview reads primary (9999 + 1000 = 10999) while replica lags (1000 + 1000).
            // Commit WITHOUT X-Tabula-Fresh must verify against primary (succeeding) and NOT query orders twice on explicit keys.
            $freshSqlPreview = $this->table(DryRunReplicatedOrdersTable::class)
                ->withHeaders(['X-Tabula-Fresh' => '1'])
                ->previewBulkAction('sql_refund', selectAllMatching: true)
                ->assertOk()
                ->assertJsonPath('impacts.0.value', 10999);

            $this->table(DryRunReplicatedOrdersTable::class)
                ->bulkAction('sql_refund', selectAllMatching: true, impactToken: (string) $freshSqlPreview->json('impact_token'))
                ->assertOk();
            $this->assertSame('refunded', $o1->fresh()->status);
            $this->assertSame('refunded', $o2->fresh()->status);

            Order::whereIn('id', [$o1->id, $o2->id])->update(['status' => 'paid']);
            $this->app['session.store']->flush();

            $freshExplicitPreview = $this->table(DryRunReplicatedOrdersTable::class)
                ->withHeaders(['X-Tabula-Fresh' => '1'])
                ->previewBulkAction('scan_refund', rows: [$o1, $o2])
                ->assertOk()
                ->assertJsonPath('impacts.0.value', 10999);

            $this->app['session.store']->flush();

            DB::flushQueryLog();
            DB::enableQueryLog();

            $this->table(DryRunReplicatedOrdersTable::class)
                ->bulkAction('scan_refund', rows: [$o1, $o2], impactToken: (string) $freshExplicitPreview->json('impact_token'))
                ->assertOk();

            $explicitOrderRowLoads = collect(DB::getQueryLog())
                ->filter(static fn (array $q): bool => str_starts_with(strtolower(ltrim((string) $q['query'])), 'select * from "orders"')
                    || str_starts_with(strtolower(ltrim((string) $q['query'])), 'select "orders".* from "orders"'))
                ->values()
                ->all();
            DB::disableQueryLog();

            $this->assertCount(1, $explicitOrderRowLoads);
            $this->assertSame('refunded', $o1->fresh()->status);
            $this->assertSame('refunded', $o2->fresh()->status);

            // 3. Capped row_scan_capped commit collects all eligible IDs from primary write DB, not lagging replica.
            Order::whereIn('id', [$o1->id, $o2->id])->update(['status' => 'paid']);
            Order::create(['order_number' => 'REP-3', 'status' => 'paid', 'amount_cents' => 500, 'currency' => 'USD']);
            Order::create(['order_number' => 'REP-4', 'status' => 'paid', 'amount_cents' => 500, 'currency' => 'USD']);
            Order::create(['order_number' => 'REP-5', 'status' => 'paid', 'amount_cents' => 500, 'currency' => 'USD']);
            Order::create(['order_number' => 'REP-6', 'status' => 'paid', 'amount_cents' => 500, 'currency' => 'USD']);

            $cappedFreshPreview = $this->table(DryRunReplicatedOrdersTable::class)
                ->withHeaders(['X-Tabula-Fresh' => '1'])
                ->previewBulkAction('capped_refund', selectAllMatching: true)
                ->assertOk()
                ->assertJsonPath('is_sampled', true)
                ->assertJsonPath('evaluated_count', 3)
                ->assertJsonPath('total_matched_count', 6);

            $this->app['session.store']->flush();

            $this->table(DryRunReplicatedOrdersTable::class)
                ->bulkAction('capped_refund', selectAllMatching: true, impactToken: (string) $cappedFreshPreview->json('impact_token'))
                ->assertOk();

            $this->assertSame(6, Order::where('status', 'refunded')->count());
        } finally {
            DB::purge('dry_run_read_replica');

            if (file_exists($replicaFile)) {
                @unlink($replicaFile);
            }
        }
    }
}

final class DryRunResettableState
{
    public static int $handlerCalls = 0;

    /** @var list<int> */
    public static array $seenByEligibleWhen = [];

    public static function reset(): void
    {
        self::$handlerCalls = 0;
        self::$seenByEligibleWhen = [];
    }
}

final class DryRunOptInOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('legacy', 'Legacy')
                ->handle(static function (Collection $rows): ActionResult {
                    $rows->each(static fn (Order $o) => $o->update(['status' => 'archived']));

                    return ActionResult::success('Legacy archived');
                }),
            BulkAction::make('opt_in', 'Opt In')
                ->dryRun()
                ->handle(static fn (Collection $rows): ActionResult => ActionResult::success()),
            BulkEditAction::make()
                ->dryRun()
                ->fields([
                    BulkEditField::select('status', 'Status', ['pending' => 'Pending', 'completed' => 'Completed']),
                ]),
            DeleteAction::make()->dryRun(),
            RestoreAction::make()->dryRun(),
            ForceDeleteAction::make()->dryRun(),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('row_ping', 'Ping')->handle(static fn (): ActionResult => ActionResult::success()),
        ];
    }
}

final class DryRunExplicitClassificationTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->selection(static function (SelectionConfig $selection): void {
            $selection
                ->selectableWhen(
                    static fn (Order $o): bool => $o->status !== 'cancelled',
                    'Cancelled orders are unselectable',
                )
                ->matchSelectedBy(['currency'], 'Rows must share the same currency.');
        });
    }

    public function bulkActions(): array
    {
        $config = fn (BulkAction $action): BulkAction => $action
            ->authorize(static fn (Request $req, ?Order $o = null): bool => $o === null || $o->status !== 'locked')
            ->eligibleWhen(
                static fn (Order $o): bool => $o->status === 'paid',
                static fn (Order $o): string => $o->status === 'refunded' ? 'Already refunded' : 'Draft orders not paid',
            )
            ->previewImpact([
                'amount_cents' => Sum::make('Total Refund'),
            ])
            ->dryRun(
                DryRunConfig::make()->skipWhen(
                    static fn (Order $o): bool => (bool) $o->is_priority,
                    'Priority orders excluded',
                    code: 'high_risk',
                ),
            )
            ->handle(static function (Collection $rows): ActionResult {
                $rows->each(static fn (Order $o) => $o->update(['status' => 'refunded']));

                return ActionResult::success('Refunded');
            });

        return [
            $config(BulkAction::make('refund_strict', 'Refund Strict')),
            $config(BulkAction::make('refund_skippable', 'Refund Skippable')->skipIneligible()),
        ];
    }
}

final class DryRunSqlFastPathTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
            TextColumn::make('aliased_total')->attribute('amount_cents'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending', 'refunded' => 'Refunded']),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('sql_refund', 'SQL Refund')
                ->fields([
                    ActionField::number('percent')->default(100),
                ])
                ->previewImpact([
                    'amount_cents' => [
                        Sum::make('Total')->groupByCurrency(),
                        Average::make('Avg'),
                        Min::make('Min'),
                        Max::make('Max'),
                    ],
                    'id' => Count::make('Count'),
                ])
                ->dryRun()
                ->handle(static fn (): ActionResult => ActionResult::success()),

            BulkAction::make('ctx_discount', 'Context Discount')
                ->fields([
                    ActionField::number('percent')->default(10),
                ])
                ->previewImpact(static function (DryRunContext $ctx): array {
                    $pct = (float) ($ctx->input('percent') ?? 0) / 100;
                    $gross = $ctx->sumByCurrency('amount_cents', 'currency');
                    $disc = array_map(static fn (int|float $v): int => (int) round($v * $pct), $gross);

                    return [
                        DryRunImpact::money('discount', 'Discount', $disc, inCents: true)->tone('warning'),
                        DryRunImpact::number('gross_sum', 'Gross Sum', $ctx->sum('amount_cents')),
                        DryRunImpact::number('gross_avg', 'Gross Avg', $ctx->avg('amount_cents')),
                        DryRunImpact::number('gross_min', 'Gross Min', $ctx->min('amount_cents')),
                        DryRunImpact::number('gross_max', 'Gross Max', $ctx->max('amount_cents')),
                        DryRunImpact::number('aliased_sum', 'Aliased Sum', $ctx->sum('aliased_total')),
                    ];
                })
                ->handle(static fn (): ActionResult => ActionResult::success()),

            BulkAction::make('empty_scan', 'Empty Scan')
                ->eligibleWhen(static fn (Order $o): bool => $o->status === 'paid')
                ->dryRun()
                ->handle(static fn (): ActionResult => ActionResult::success()),
        ];
    }
}

final class DryRunRowScanTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('capped_action', 'Capped Action')
                ->mode(ExecutionMode::Sync)
                ->eligibleWhen(static fn (Order $o): bool => $o->status === 'paid', 'Must be paid')
                ->previewImpact(['amount_cents' => Sum::make('Total')])
                ->dryRun(
                    DryRunConfig::make()
                        ->maxEvaluatedRows(50)
                        ->warnWhen(
                            static fn (DryRunContext $ctx): bool => $ctx->eligibleCount() >= 50,
                            'Large batch detected',
                            code: 'large_batch',
                        ),
                )
                ->handle(static function (Collection $rows): ActionResult {
                    $rows->each(static fn (Order $o) => $o->update(['status' => 'processed']));

                    return ActionResult::success('Processed');
                }),

            BulkAction::make('queued_capped', 'Queued Capped')
                ->mode(ExecutionMode::Auto)
                ->queueThreshold(25)
                ->eligibleWhen(static fn (Order $o): bool => $o->status === 'paid', 'Must be paid')
                ->dryRun(DryRunConfig::make()->maxEvaluatedRows(50))
                ->handle(static fn (): ActionResult => ActionResult::success()),

            BulkAction::make('tiny_cap', 'Tiny Cap')
                ->maxRecords(10)
                ->dryRun()
                ->handle(static fn (): ActionResult => ActionResult::success()),

            BulkAction::make('queued_only', 'Queued Only')
                ->mode(ExecutionMode::Queued)
                ->dryRun()
                ->handle(static fn (): ActionResult => ActionResult::success()),

            BulkAction::make('chunked_custom', 'Chunked Custom')
                ->fields([ActionField::text('note')->default('ok')])
                ->eligibleWhen(static fn (Order $o): bool => $o->status === 'paid')
                ->dryRun(static function (DryRunContext $ctx): DryRunResult {
                    return DryRunResult::fromContext(
                        $ctx,
                        impacts: [
                            DryRunImpact::number('sum_total', 'Sum Total', $ctx->sum('amount_cents')),
                            DryRunImpact::number('avg_total', 'Avg Total', $ctx->avg('amount_cents')),
                        ],
                        warnings: [
                            DryRunMessage::info('custom_info', 'Custom evaluator ran'),
                        ],
                    );
                })
                ->handle(static fn (): ActionResult => ActionResult::success()),
        ];
    }
}

final class DryRunZeroSideEffectsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('safe_action', 'Safe Action')
                ->dryRun()
                ->handle(static function (Collection $rows): ActionResult {
                    DryRunResettableState::$handlerCalls++;
                    $rows->each(static fn (Order $o) => $o->update(['status' => 'done']));

                    return ActionResult::success('Done');
                }),
        ];
    }
}

final class DryRunSecurityOrderPolicy
{
    public function viewAny(mixed $user): bool
    {
        return $user !== null;
    }

    public function delete(mixed $user, Order $order): bool
    {
        return $order->status !== 'secret_locked';
    }
}

final class DryRunSecurityOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->header('X-Deny-Table') !== '1';
    }

    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : null;

        return Order::query()->where('team_id', $teamId)->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
            TextColumn::make('notes')->visible(false),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->usePolicy(DryRunSecurityOrderPolicy::class);
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('refund', 'Refund')
                ->policyAbility('delete')
                ->matchSelectedBy(['currency'])
                ->eligibleWhen(static function (Order $o): bool {
                    DryRunResettableState::$seenByEligibleWhen[] = $o->id;

                    return $o->status === 'paid';
                })
                ->previewImpact(['amount_cents' => Sum::make('Total')])
                ->dryRun(DryRunConfig::make()->sampleColumns(['order_number', 'internal_secret', 'notes']))
                ->handle(static fn (): ActionResult => ActionResult::success()),

            BulkAction::make('archive', 'Archive')
                ->dryRun()
                ->handle(static fn (): ActionResult => ActionResult::success()),

            BulkAction::make('admin_only', 'Admin Only')
                ->authorize(static fn (Request $req): bool => false)
                ->dryRun()
                ->handle(static fn (): ActionResult => ActionResult::success()),
        ];
    }
}

final class DryRunOtherSecurityOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('refund', 'Refund')
                ->dryRun()
                ->handle(static fn (): ActionResult => ActionResult::success()),
        ];
    }
}

final class DryRunDriftOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('sql_refund', 'SQL Refund')
                ->fields([ActionField::number('percent')->default(10)])
                ->previewImpact(['amount_cents' => Sum::make('Total')])
                ->dryRun(DryRunConfig::make()->requirePreview())
                ->handle(static function (Collection $rows): ActionResult {
                    $rows->each(static fn (Order $o) => $o->update(['status' => 'refunded']));

                    return ActionResult::success('Refunded');
                }),

            BulkAction::make('scan_refund', 'Scan Refund')
                ->fields([ActionField::number('percent')->default(10)])
                ->eligibleWhen(static fn (Order $o): bool => $o->status === 'paid')
                ->dryRun(DryRunConfig::make()->requirePreview())
                ->handle(static fn (): ActionResult => ActionResult::success()),
        ];
    }
}

final class DryRunParentOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(
            static fn (RowDetail $detail): RowDetail => $detail->subTable('items', DryRunChildOrderItemsTable::class),
        );
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('noop', 'Noop')->dryRun()->handle(static fn (): ActionResult => ActionResult::success()),
        ];
    }
}

final class DryRunChildOrderItemsTable extends AbstractTable
{
    public function query(): Builder
    {
        $parent = $this->context()->parent('order');
        $parentId = $parent instanceof Order ? $parent->id : 0;

        return OrderItem::query()->where('order_id', $parentId)->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            TextColumn::make('qty'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('adjust_qty', 'Adjust Qty')
                ->fields([
                    ActionField::number('qty', 'New Qty')->required()->min(1),
                ])
                ->previewImpact(['qty' => Sum::make('Current Qty')])
                ->dryRun(DryRunConfig::make()->requirePreview())
                ->handle(static function (Collection $rows, array $input): ActionResult {
                    $qty = (int) ($input['qty'] ?? 1);
                    $rows->each(static fn (OrderItem $item) => $item->update(['qty' => $qty]));

                    return ActionResult::success('Adjusted');
                }),
        ];
    }
}

final class DryRunUnorderedCohortOrdersTable extends AbstractTable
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
            TextColumn::make('currency'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->selection(static function (SelectionConfig $selection): void {
            $selection->matchSelectedBy(['currency'], 'Rows must share the same currency.');
        });
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('cohort_refund', 'Cohort Refund')
                ->skipIneligible()
                ->dryRun()
                ->handle(static function (Collection $rows): ActionResult {
                    $rows->each(static fn (Order $order) => $order->update(['status' => 'refunded']));

                    return ActionResult::success('Refunded');
                }),
        ];
    }
}

final class DryRunAppendOnlyLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'dry_run_append_only_logs';

    protected $guarded = [];
}

final class DryRunCustomUpdatedAtLog extends Model
{
    public const CREATED_AT = null;

    public const UPDATED_AT = 'modified_at';

    protected $table = 'dry_run_custom_ts_logs';

    protected $guarded = [];
}

final class DryRunAppendOnlyLogsTable extends AbstractTable
{
    public function query(): Builder
    {
        return DryRunAppendOnlyLog::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('label'),
            TextColumn::make('amount'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('tag', 'Tag Logs')
                ->previewImpact(['amount' => Sum::make('Total Amount')])
                ->dryRun(DryRunConfig::make()->requirePreview())
                ->handle(static function (Collection $rows): ActionResult {
                    $rows->each(static fn (DryRunAppendOnlyLog $log) => $log->update(['label' => 'tagged']));

                    return ActionResult::success('Tagged');
                }),
        ];
    }
}

final class DryRunCustomTsLogsTable extends AbstractTable
{
    public function query(): Builder
    {
        return DryRunCustomUpdatedAtLog::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('label'),
            TextColumn::make('amount'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('touch', 'Touch Logs')
                ->previewImpact(['amount' => Sum::make('Total Amount')])
                ->dryRun(DryRunConfig::make()->requirePreview())
                ->handle(static function (Collection $rows): ActionResult {
                    $rows->each(static fn (DryRunCustomUpdatedAtLog $log) => $log->update(['label' => 'touched']));

                    return ActionResult::success('Touched');
                }),
        ];
    }
}

final class DryRunReplicatedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function configure(TableConfig $config): void
    {
        $config->connection('dry_run_read_replica', forceWriteAfterMutation: true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            MoneyColumn::make('amount_cents')->currencyColumn('currency'),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('sql_refund', 'SQL Refund')
                ->previewImpact(['amount_cents' => Sum::make('Total')])
                ->dryRun(DryRunConfig::make()->requirePreview())
                ->handle(static function (Collection $rows): ActionResult {
                    $rows->each(static fn (Order $order) => $order->update(['status' => 'refunded']));

                    return ActionResult::success('Refunded');
                }),

            BulkAction::make('scan_refund', 'Scan Refund')
                ->eligibleWhen(static fn (Order $order): bool => $order->status === 'paid')
                ->previewImpact(['amount_cents' => Sum::make('Total')])
                ->dryRun(DryRunConfig::make()->requirePreview())
                ->handle(static function (Collection $rows): ActionResult {
                    $rows->each(static fn (Order $order) => $order->update(['status' => 'refunded']));

                    return ActionResult::success('Refunded');
                }),

            BulkAction::make('capped_refund', 'Capped Refund')
                ->eligibleWhen(static fn (Order $order): bool => $order->status === 'paid')
                ->dryRun(DryRunConfig::make()->requirePreview()->maxEvaluatedRows(3))
                ->handle(static function (Collection $rows): ActionResult {
                    $rows->each(static fn (Order $order) => $order->update(['status' => 'refunded']));

                    return ActionResult::success('Refunded');
                }),
        ];
    }
}
