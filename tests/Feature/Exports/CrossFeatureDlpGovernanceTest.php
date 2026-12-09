<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Exports;

use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;
use Tabula\AbstractTable;
use Tabula\Automations\Mail\ScheduledExportReadyMail;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\Column;
use Tabula\Columns\FormulaColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\ExportAuditStore;
use Tabula\Contracts\ExportQuotaStore;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\FormattingMergeStrategy;
use Tabula\Enums\FormattingPrecedence;
use Tabula\Enums\RedactionStrategy;
use Tabula\Events\TableExportCompleted;
use Tabula\Events\TableExportFailed;
use Tabula\Events\TableExportQuotaExceeded;
use Tabula\Events\TableExportRequested;
use Tabula\Exceptions\ExportGovernanceException;
use Tabula\Exceptions\ExportQuotaExceededException;
use Tabula\Exports\Drivers\CsvExportDriver;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\Governance\ExportApprovalConfig;
use Tabula\Exports\Governance\ExportAuditContext;
use Tabula\Exports\Governance\ExportGovernanceConfig;
use Tabula\Exports\Governance\ExportGovernanceEvaluator;
use Tabula\Exports\Governance\ExportQuotaConfig;
use Tabula\Exports\Governance\ExportQuotaManager;
use Tabula\Exports\Governance\ExportRedactionProfile;
use Tabula\Exports\Governance\QuotaDecision;
use Tabula\Exports\Governance\QuotaSnapshot;
use Tabula\Exports\Governance\ScheduledExportGovernance;
use Tabula\Exports\ScheduledExport;
use Tabula\Exports\ScheduledExportManager;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\Formatting\ConditionalFormattingRule;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteRegistry;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\PresetView;
use ZipArchive;

final class CrossFeatureDlpGovernanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Schema::create('dlp_sched_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('role')->default('standard');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_scheduled_exports_table.php.stub',
            'create_tabula_export_audits_table.php.stub',
            'create_tabula_export_approvals_table.php.stub',
            'create_tabula_export_quota_events_table.php.stub',
            'create_tabula_formula_columns_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        Storage::fake('local');
        Storage::fake('exports_disk');
        Tabula::clearScheduledExports();
        config()->set('tabula.routing.export_throttle', null);
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);
        config()->set('tabula.scheduled_reports.driver', 'database');
        config()->set('tabula.exports.governance.audit_store', 'database');
        config()->set('tabula.exports.governance.quota_store', 'database');
        config()->set('tabula.exports.governance.quota_fail_closed', true);
        config()->set('tabula.exports.governance.hash_salt', 'cross-feature-test-salt');
        config()->set('tabula.automations.test_throttle_per_minute', 0);
    }

    protected function tearDown(): void
    {
        Tabula::clearScheduledExports();
        CarbonImmutable::setTestNow();
        DlpCfEloquentTable::reset();
        DlpCfDataSourceTable::reset();
        DlpFormulaGovTable::reset();
        DlpScheduledOrdersTable::reset();

        parent::tearDown();
    }

    public function test_feat01_feat06_sync_and_queued_eloquent_xlsx_suppresses_oracle_rules_cell_meta_and_styles_on_redacted_and_sensitive_formula_columns(): void
    {
        Order::create([
            'order_number' => 'DLP-CF-1',
            'status' => 'pending',
            'amount_cents' => 15000,
            'notes' => 'CONFIDENTIAL-VIP',
            'internal_secret' => '4111-2222-3333',
        ]);
        Order::create([
            'order_number' => 'DLP-CF-2',
            'status' => 'completed',
            'amount_cents' => 200,
            'notes' => 'plain note',
            'internal_secret' => '9999-8888-7777',
        ]);

        Route::table('/dlp-cf-eloquent', DlpCfEloquentTable::class)->name('dlp.cf.eloquent');
        $user = new GenericUser(['id' => 1, 'role' => 'analyst']);

        // Unit check on resolveSafeFormattingColumns with redactionPlan & exportColumns.
        $table = new DlpCfEloquentTable;
        $config = $table->resolveConfig();
        $req = Request::create('/dlp-cf-eloquent/export');
        $req->setUserResolver(static fn (): GenericUser => $user);
        $builder = TableBuilder::resolve($table, $config, $req);
        $visible = array_values(array_filter($builder->columns(), static fn (Column $c): bool => $c->isVisible($req)));
        $evaluator = $this->app->make(ExportGovernanceEvaluator::class);
        $gov = $evaluator->resolveConfig($table->export(), $table);
        $plan = $evaluator->resolveRedactionPlan($visible, ['order_number', 'status', 'amount_cents', 'notes', 'internal_secret', 'safe_double_id', 'secret_double'], $gov, $req, $builder->columns());
        $exportCols = ExportRunner::resolveColumns($builder, $config, $req, ['order_number', 'status', 'amount_cents', 'notes', 'internal_secret', 'safe_double_id', 'secret_double'], $table->export(), strict: true, redactionPlan: $plan);

        $safeKeys = array_map(
            static fn (Column $c): string => $c->getKey(),
            ExportRunner::resolveSafeFormattingColumns($builder, $req, $plan, $exportCols),
        );

        $formattingCtx = ExportRunner::buildFormattingContext($table, $config, $builder, new TableQueryState(view: 'dlp_cf_probe'), $req, null, $plan, $exportCols);
        $this->assertNotNull($formattingCtx);
        $driverOptions = ExportRunner::buildXlsxDriverOptions(
            table: $table,
            exportConfig: $table->export(),
            exportColumns: $exportCols,
            request: $req,
            redactionPlan: $plan,
            formattingContext: $formattingCtx,
            builder: $builder,
        );
        $this->assertContains('amount_cents', $driverOptions['masked_column_keys'] ?? []);
        $this->assertContains('notes', $driverOptions['masked_column_keys'] ?? []);
        $this->assertContains('internal_secret', $driverOptions['masked_column_keys'] ?? []);
        $this->assertContains('secret_double', $driverOptions['masked_column_keys'] ?? []);
        $this->assertNotContains('order_number', $driverOptions['masked_column_keys'] ?? []);
        $this->assertNotContains('status', $driverOptions['masked_column_keys'] ?? []);
        $this->assertNotContains('safe_double_id', $driverOptions['masked_column_keys'] ?? []);

        $this->assertSame(['order_number', 'status', 'safe_double_id'], $safeKeys);
        $this->assertNotContains('amount_cents', $safeKeys);
        $this->assertNotContains('notes', $safeKeys);
        $this->assertNotContains('internal_secret', $safeKeys);
        $this->assertNotContains('quantity_proxy', $safeKeys);
        $this->assertNotContains('secret_double', $safeKeys);
        $this->assertNotContains('broken_formula', $safeKeys);

        foreach ([ExecutionMode::Sync, ExecutionMode::Queued] as $mode) {
            DlpCfEloquentTable::reset();
            DlpCfEloquentTable::$mode = $mode;

            if ($mode === ExecutionMode::Sync) {
                $res = $this->actingAs($user)->postJson('/dlp-cf-eloquent/export', [
                    'format' => 'xlsx',
                    'scope' => 'filtered',
                    'columns' => ['order_number', 'status', 'amount_cents', 'notes', 'internal_secret', 'safe_double_id', 'secret_double'],
                    'keys' => [],
                    'excluded_keys' => [],
                    'query' => ['view' => 'preset:dlp_cf_probe'],
                ])->assertOk();
                $binary = $res->streamedContent();
            } else {
                $init = $this->actingAs($user)->postJson('/dlp-cf-eloquent/export', [
                    'format' => 'xlsx',
                    'scope' => 'filtered',
                    'columns' => ['order_number', 'status', 'amount_cents', 'notes', 'internal_secret', 'safe_double_id', 'secret_double'],
                    'keys' => [],
                    'excluded_keys' => [],
                    'query' => ['view' => 'preset:dlp_cf_probe'],
                ])->assertStatus(202);
                $exportId = (string) $init->json('export_id');
                $status = $this->actingAs($user)->getJson("/dlp-cf-eloquent/export/{$exportId}")
                    ->assertOk()
                    ->assertJsonPath('status', 'completed');
                $binary = $this->actingAs($user)->get((string) $status->json('download_url'))
                    ->assertOk()
                    ->streamedContent();
            }

            // cellTone MUST NEVER be invoked on redacted/sensitive columns!
            $this->assertSame([], DlpCfEloquentTable::$redactedCellToneCalls);

            $stylesXml = $this->extractXlsxXml($binary, 'xl/styles.xml');
            $sheetXml = $this->extractXlsxXml($binary, 'xl/worksheets/sheet1.xml');

            // Safe rules (danger row FFF1F2 + safe formula bold <b/>) are applied.
            $this->assertStringContainsString('rgb="FFF1F2"', $stylesXml);
            $this->assertStringContainsString('<b/>', $stylesXml);

            // Oracle rules referencing amount_cents, notes, internal_secret, unselected quantity_proxy, or secret_double MUST NOT emit fills!
            $this->assertStringNotContainsString('D1FAE5', $stylesXml);
            $this->assertStringNotContainsString('FEF3C7', $stylesXml);
            $this->assertStringNotContainsString('E0F2FE', $stylesXml);
            $this->assertStringNotContainsString('E0E7FF', $stylesXml);
            $this->assertStringNotContainsString('EDE9FE', $stylesXml);

            // Row 2 (DLP-CF-1, pending): A2 (order_number), B2 (status), F2 (safe_double_id) are styled;
            // C2 (amount_cents=Hash), D2 (notes=PartialMask), E2 (internal_secret=MaskedTextCell), G2 (secret_double->amount_cents) stay s="0"!
            $this->assertMatchesRegularExpression('/<c r="A2"[^>]*s="[1-9]\d*"/', $sheetXml);
            $this->assertMatchesRegularExpression('/<c r="B2"[^>]*s="[1-9]\d*"/', $sheetXml);
            $this->assertMatchesRegularExpression('/<c r="C2"[^>]*s="0"/', $sheetXml);
            $this->assertMatchesRegularExpression('/<c r="D2"[^>]*s="0"/', $sheetXml);
            $this->assertMatchesRegularExpression('/<c r="E2"[^>]*s="0"/', $sheetXml);
            $this->assertMatchesRegularExpression('/<c r="F2"[^>]*s="[1-9]\d*"/', $sheetXml);
            $this->assertMatchesRegularExpression('/<c r="G2"[^>]*s="0"/', $sheetXml);

            // Verify exported values in XLSX are redacted, never raw PII!
            $rows = $this->readXlsxRows($binary);
            $this->assertStringNotContainsString('15000', (string) ($rows[1][2] ?? ''));
            $this->assertStringNotContainsString('CONFIDENTIAL-VIP', (string) ($rows[1][3] ?? ''));
            $this->assertStringNotContainsString('4111-2222-3333', (string) ($rows[1][4] ?? ''));
        }
    }

    public function test_feat01_feat06_collection_datasource_xlsx_suppresses_oracle_rules_cell_meta_and_styles(): void
    {
        Route::table('/dlp-cf-ds', DlpCfDataSourceTable::class)->name('dlp.cf.ds');
        $user = new GenericUser(['id' => 2, 'role' => 'analyst']);

        foreach ([ExecutionMode::Sync, ExecutionMode::Queued] as $mode) {
            DlpCfDataSourceTable::reset();
            DlpCfDataSourceTable::$mode = $mode;

            if ($mode === ExecutionMode::Sync) {
                $binary = $this->actingAs($user)->postJson('/dlp-cf-ds/export', [
                    'format' => 'xlsx',
                    'scope' => 'filtered',
                    'columns' => ['code', 'status', 'salary', 'secret_note', 'salary_formula'],
                    'keys' => [],
                    'excluded_keys' => [],
                    'query' => ['view' => 'preset:ds_probe'],
                ])->assertOk()->streamedContent();
            } else {
                $init = $this->actingAs($user)->postJson('/dlp-cf-ds/export', [
                    'format' => 'xlsx',
                    'scope' => 'filtered',
                    'columns' => ['code', 'status', 'salary', 'secret_note', 'salary_formula'],
                    'keys' => [],
                    'excluded_keys' => [],
                    'query' => ['view' => 'preset:ds_probe'],
                ])->assertStatus(202);
                $exportId = (string) $init->json('export_id');
                $status = $this->actingAs($user)->getJson("/dlp-cf-ds/export/{$exportId}")
                    ->assertOk()
                    ->assertJsonPath('status', 'completed');
                $binary = $this->actingAs($user)->get((string) $status->json('download_url'))
                    ->assertOk()
                    ->streamedContent();
            }

            $this->assertSame([], DlpCfDataSourceTable::$redactedCellToneCalls);

            $stylesXml = $this->extractXlsxXml($binary, 'xl/styles.xml');
            $sheetXml = $this->extractXlsxXml($binary, 'xl/worksheets/sheet1.xml');

            // Safe rule on status='flagged' applies FFF1F2, while oracle rules on salary/secret_note/salary_formula are suppressed.
            $this->assertStringContainsString('rgb="FFF1F2"', $stylesXml);
            $this->assertStringNotContainsString('D1FAE5', $stylesXml);
            $this->assertStringNotContainsString('FEF3C7', $stylesXml);
            $this->assertStringNotContainsString('EDE9FE', $stylesXml);

            // Safe cols A, B styled; redacted cols C (salary=Mask), D (secret_note=Static), E (salary_formula=Hash) remain s="0".
            $this->assertMatchesRegularExpression('/<c r="A2"[^>]*s="[1-9]\d*"/', $sheetXml);
            $this->assertMatchesRegularExpression('/<c r="B2"[^>]*s="[1-9]\d*"/', $sheetXml);
            $this->assertMatchesRegularExpression('/<c r="C2"[^>]*s="0"/', $sheetXml);
            $this->assertMatchesRegularExpression('/<c r="D2"[^>]*s="0"/', $sheetXml);
            $this->assertMatchesRegularExpression('/<c r="E2"[^>]*s="0"/', $sheetXml);

            $rows = $this->readXlsxRows($binary);
            $this->assertStringNotContainsString('95000', (string) ($rows[1][2] ?? ''));
            $this->assertSame('[REDACTED]', (string) ($rows[1][3] ?? ''));
        }
    }

    public function test_feat01_feat08_formula_columns_enforce_fail_closed_redaction_and_propagate_approval_triggers(): void
    {
        Order::create([
            'order_number' => 'FML-1',
            'status' => 'paid',
            'amount_cents' => 5000,
            'team_id' => 10,
            'internal_secret' => 'SECRET-777',
        ]);

        Route::table('/dlp-formula-gov', DlpFormulaGovTable::class)->name('dlp.formula.gov');

        $restricted = new GenericUser(['id' => 10, 'role' => 'restricted']);
        $sensitiveAllowed = new GenericUser(['id' => 11, 'role' => 'sensitive_allowed']);
        $maskedFormulaUser = new GenericUser(['id' => 12, 'role' => 'masked_formula']);

        // 1. Restricted profile: formulas referencing sensitive, non-'allow', hidden, non-exportable, masked, nested, or unparsable AST all resolve to 'omit';
        //    custom Closure override serializes as 'static'.
        DlpFormulaGovTable::$approvalMode = 'none';
        $schema = $this->actingAs($restricted)->getJson('/dlp-formula-gov')->assertOk();
        $schema->assertJsonPath('schema.exports.governance.column_redactions.f_from_sensitive', 'omit')
            ->assertJsonPath('schema.exports.governance.column_redactions.f_from_non_allow', 'omit')
            ->assertJsonPath('schema.exports.governance.column_redactions.f_from_hidden', 'omit')
            ->assertJsonPath('schema.exports.governance.column_redactions.f_from_non_exportable', 'omit')
            ->assertJsonPath('schema.exports.governance.column_redactions.f_from_masked', 'omit')
            ->assertJsonPath('schema.exports.governance.column_redactions.f_nested', 'omit')
            ->assertJsonPath('schema.exports.governance.column_redactions.f_broken', 'omit')
            ->assertJsonPath('schema.exports.governance.column_redactions.f_col_allow_no_profile', 'omit')
            ->assertJsonPath('schema.exports.governance.column_redactions.f_custom_override', 'static');

        foreach (['f_from_sensitive', 'f_from_non_allow', 'f_from_hidden', 'f_from_non_exportable', 'f_from_masked', 'f_nested', 'f_broken', 'f_col_allow_no_profile'] as $blockedFormula) {
            $this->actingAs($restricted)->postJson('/dlp-formula-gov/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number', $blockedFormula],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertStatus(422)->assertJsonValidationErrors(['columns']);
        }

        // Custom Closure override on f_custom_override (hard-blocked dependency non_exportable_col) executes safely without leaking raw data.
        $customCsv = $this->actingAs($restricted)->postJson('/dlp-formula-gov/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'f_custom_override'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();
        $this->assertStringContainsString('CUSTOM_FORMULA:FML-1', $customCsv);
        $this->assertStringNotContainsString('5000', $customCsv);

        // 2. Profile explicitly allowing f_from_sensitive / f_from_non_allow still forces f_from_masked to 'omit' (hard-blocked dependency).
        $allowedSchema = $this->actingAs($sensitiveAllowed)->getJson('/dlp-formula-gov')->assertOk();
        $allowedSchema->assertJsonPath('schema.exports.governance.column_redactions.f_from_masked', 'omit');

        // 3. Approval triggers: whenSensitiveColumns(true) & whenUnmaskedSensitiveColumns(true).
        Queue::fake();
        DlpFormulaGovTable::$approvalMode = 'unmasked_sensitive';

        // Unmasked formula referencing sensitive column -> 202 pending_approval.
        $this->actingAs($sensitiveAllowed)->postJson('/dlp-formula-gov/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'f_from_sensitive'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202)->assertJsonPath('mode', 'pending_approval');

        // Unmasked formula referencing non-'allow' (Hash) column -> 202 pending_approval.
        $this->actingAs($sensitiveAllowed)->postJson('/dlp-formula-gov/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'f_from_non_allow'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202)->assertJsonPath('mode', 'pending_approval');

        // Masked formula (profile sets Mask) under whenUnmaskedSensitiveColumns(true) -> NOT pending approval (exports 200 masked).
        $maskedCsv = $this->actingAs($maskedFormulaUser)->postJson('/dlp-formula-gov/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'f_from_sensitive'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();
        $this->assertStringNotContainsString('10000', $maskedCsv);

        // Same masked formula under whenSensitiveColumns(true) -> DOES trigger 202 pending_approval!
        DlpFormulaGovTable::$approvalMode = 'any_sensitive';
        $this->actingAs($maskedFormulaUser)->postJson('/dlp-formula-gov/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'f_from_sensitive'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202)->assertJsonPath('mode', 'pending_approval');
        Queue::assertNothingPushed();
    }

    public function test_feat01_feat04_self_service_schedule_crud_and_run_now_enforce_governance(): void
    {
        Mail::fake();
        Order::create([
            'order_number' => 'SCH-GOV-1',
            'status' => 'paid',
            'amount_cents' => 2500,
            'notes' => 'PII-NOTE-123',
            'internal_secret' => 'RAW-SECRET-XYZ',
        ]);

        Route::table('/dlp-sched', DlpScheduledOrdersTable::class)->name('dlp.sched');
        $user = DlpSchedUser::create([
            'name' => 'Sched User',
            'email' => 'sched@acme.test',
            'role' => 'standard',
            'is_active' => true,
        ]);

        // 1. Profile failure during create_schedule -> 403 export_governance_forbidden.
        DlpScheduledOrdersTable::$profileMode = 'fail';
        $this->actingAs($user)->postJson('/dlp-sched/set', [
            'operation' => 'create_schedule',
            'name' => 'Bad Profile',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(403)->assertJsonPath('code', 'export_governance_forbidden');

        DlpScheduledOrdersTable::$profileMode = 'standard';

        // 2. Explicit governance-omitted column ('internal_secret') and fail-closed FormulaColumn ('f_leaky') -> HTTP 422.
        foreach (['internal_secret', 'f_leaky'] as $badCol) {
            $this->actingAs($user)->postJson('/dlp-sched/set', [
                'operation' => 'create_schedule',
                'name' => 'Blocked Col Schedule',
                'state' => [],
                'format' => 'csv',
                'columns' => ['order_number', $badCol],
                'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
                'timezone' => 'UTC',
                'channel' => 'mail',
            ])->assertStatus(422)->assertJsonValidationErrors(['columns']);
        }

        // 3. Omitting columns auto-filters out governance-omitted columns & fail-closed FormulaColumns!
        $created = $this->actingAs($user)->postJson('/dlp-sched/set', [
            'operation' => 'create_schedule',
            'name' => 'Auto Filtered Schedule',
            'state' => [],
            'format' => 'csv',
            'cadence' => ['preset' => 'daily', 'hour' => 8, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201);

        $scheduleId = (string) $created->json('schedule.id');
        $storedCols = $created->json('schedule.columns');
        $this->assertSame(['order_number', 'status', 'notes'], $storedCols);
        $this->assertNotContains('internal_secret', $storedCols);
        $this->assertNotContains('f_leaky', $storedCols);

        // 4. update_schedule rejects governance-omitted column.
        $this->actingAs($user)->postJson('/dlp-sched/set', [
            'operation' => 'update_schedule',
            'schedule_id' => $scheduleId,
            'columns' => ['order_number', 'f_leaky'],
        ])->assertStatus(422)->assertJsonValidationErrors(['columns']);

        // 5. toggle_schedule (re-enable) rejects when previously permitted column ('notes') becomes omitted!
        $this->actingAs($user)->postJson('/dlp-sched/set', [
            'operation' => 'toggle_schedule',
            'schedule_id' => $scheduleId,
            'is_enabled' => false,
        ])->assertOk();

        DlpScheduledOrdersTable::$profileMode = 'strict_no_notes';
        $this->actingAs($user)->postJson('/dlp-sched/set', [
            'operation' => 'toggle_schedule',
            'schedule_id' => $scheduleId,
            'is_enabled' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['columns']);
        $this->assertFalse((bool) DB::table('tabula_scheduled_exports')->where('id', $scheduleId)->value('is_enabled'));

        // Re-enable under standard profile cleanly.
        DlpScheduledOrdersTable::$profileMode = 'standard';
        $this->actingAs($user)->postJson('/dlp-sched/set', [
            'operation' => 'toggle_schedule',
            'schedule_id' => $scheduleId,
            'is_enabled' => true,
        ])->assertOk();

        // 6. run_schedule_now: profile failure -> 403 export_governance_forbidden (no job pushed).
        Queue::fakeFor(function () use ($user, $scheduleId): void {
            DlpScheduledOrdersTable::$profileMode = 'fail';
            $this->actingAs($user)->postJson('/dlp-sched/set', [
                'operation' => 'run_schedule_now',
                'schedule_id' => $scheduleId,
            ])->assertStatus(403)->assertJsonPath('code', 'export_governance_forbidden');
            Queue::assertNothingPushed();
        });
        DlpScheduledOrdersTable::$profileMode = 'standard';

        // 7. run_schedule_now: interactive approval required -> 403 export_approval_required (fails closed, no job pushed).
        Queue::fakeFor(function () use ($user, $scheduleId): void {
            DlpScheduledOrdersTable::$requireApproval = true;
            $this->actingAs($user)->postJson('/dlp-sched/set', [
                'operation' => 'run_schedule_now',
                'schedule_id' => $scheduleId,
            ])->assertStatus(403)->assertJsonPath('code', 'export_approval_required');
            Queue::assertNothingPushed();
        });
        DlpScheduledOrdersTable::$requireApproval = false;

        // 8. run_schedule_now: quota exceeded -> 429 Retry-After + TableExportQuotaExceeded (no job pushed).
        Event::fake([TableExportQuotaExceeded::class]);
        Queue::fakeFor(function () use ($user, $scheduleId): void {
            DlpScheduledOrdersTable::$quotaMaxRows = 0;
            $this->actingAs($user)->postJson('/dlp-sched/set', [
                'operation' => 'run_schedule_now',
                'schedule_id' => $scheduleId,
            ])->assertStatus(429)
                ->assertHeader('Retry-After')
                ->assertJsonPath('code', 'export_quota_exceeded');
            Queue::assertNothingPushed();
        });
        Event::assertDispatched(TableExportQuotaExceeded::class);
        DlpScheduledOrdersTable::$quotaMaxRows = 10;

        // 9. run_schedule_now: quota store unavailable with quota_fail_closed=true -> 503 export_quota_unavailable.
        $originalQuotaManager = $this->app->make(ExportQuotaManager::class);
        Tabula::extendExportQuotaStore('broken_quota', static fn (): ExportQuotaStore => new class implements ExportQuotaStore
        {
            public function reserve(string $exportId, string $tableName, string $actorId, ?string $tenantScope, int $rowCount, array $rules): QuotaDecision
            {
                throw new \RuntimeException('Quota store unreachable');
            }

            public function commit(string $exportId, ?int $actualRowCount = null): void {}

            public function release(string $exportId): void {}

            public function snapshot(string $actorId, ?string $tenantScope, array $rules): QuotaSnapshot
            {
                throw new \RuntimeException('Quota store unreachable');
            }

            public function pruneExpired(): int
            {
                return 0;
            }
        });
        config()->set('tabula.exports.governance.quota_store', 'broken_quota');
        Queue::fakeFor(function () use ($user, $scheduleId): void {
            $this->actingAs($user)->postJson('/dlp-sched/set', [
                'operation' => 'run_schedule_now',
                'schedule_id' => $scheduleId,
            ])->assertStatus(503)->assertJsonPath('code', 'export_quota_unavailable');
            Queue::assertNothingPushed();
        });
        config()->set('tabula.exports.governance.quota_store', 'database');
        $this->assertNotNull($originalQuotaManager);

        // 10. run_schedule_now success: executes redacted export, commits single quota row, records single audit row!
        Event::fake([TableExportRequested::class, TableExportCompleted::class]);
        $runNowRes = $this->actingAs($user)->postJson('/dlp-sched/set', [
            'operation' => 'run_schedule_now',
            'schedule_id' => $scheduleId,
        ])->assertStatus(202)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('queued', true);

        $exportId = (string) $runNowRes->json('export_id');

        Event::assertDispatched(TableExportRequested::class, static function (TableExportRequested $e) use ($exportId): bool {
            return $e->exportId === $exportId
                && $e->mode === 'scheduled'
                && $e->audit !== null
                && $e->audit->reasonCode === 'scheduled_export';
        });
        Event::assertDispatched(TableExportCompleted::class, static fn (TableExportCompleted $e): bool => $e->exportId === $exportId && $e->audit !== null);

        $auditRows = DB::table('tabula_export_audits')->where('id', $exportId)->get();
        $this->assertCount(1, $auditRows);
        $this->assertSame('scheduled', $auditRows[0]->mode);
        $this->assertSame('scheduled_export', $auditRows[0]->reason_code);
        $this->assertSame('not_required', $auditRows[0]->approval_status);
        $this->assertSame('completed', $auditRows[0]->status);

        $quotaRows = DB::table('tabula_export_quota_events')->where('id', $exportId)->get();
        $this->assertCount(1, $quotaRows);
        $this->assertSame('committed', $quotaRows[0]->status);

        $files = Storage::disk('exports_disk')->allFiles('dlp-sched');
        $this->assertCount(1, $files);
        $csv = Storage::disk('exports_disk')->get($files[0]);
        $this->assertStringContainsString('SCH-GOV-1', $csv);
        $this->assertStringContainsString('[REDACTED]', $csv);
        $this->assertStringNotContainsString('PII-NOTE-123', $csv);
        $this->assertStringNotContainsString('RAW-SECRET-XYZ', $csv);
    }

    public function test_feat01_feat04_cli_command_and_direct_job_enforce_governance_for_code_and_db_schedules(): void
    {
        Mail::fake();
        Order::create([
            'order_number' => 'CLI-GOV-1',
            'status' => 'paid',
            'amount_cents' => 3000,
            'notes' => 'CLI-PII-SECRET',
            'internal_secret' => 'CLI-RAW-SECRET',
        ]);

        Route::table('/dlp-sched', DlpScheduledOrdersTable::class)->name('dlp.sched');
        $user = DlpSchedUser::create([
            'name' => 'CLI User',
            'email' => 'cli@acme.test',
            'role' => 'standard',
            'is_active' => true,
        ]);

        // 1. Code-defined ScheduledExport: skipped on approval requirement & quota exceeded, executes redacted with audit when allowed.
        $codeSchedule = ScheduledExport::make('code_dlp_sched', DlpScheduledOrdersTable::class)
            ->dailyAt('06:00')
            ->timezone('UTC')
            ->format('csv')
            ->columns(['order_number', 'notes', 'internal_secret', 'f_leaky'])
            ->disk('exports_disk')
            ->path('code-dlp');
        Tabula::scheduleExport($codeSchedule);

        // Approval required -> skipped, zero jobs pushed.
        DlpScheduledOrdersTable::$requireApproval = true;
        Queue::fakeFor(function (): void {
            $exit = Artisan::call('tabula:run-scheduled-exports', [
                '--source' => 'code',
                '--now' => '2026-12-01T06:00:00Z',
            ]);
            $this->assertSame(0, $exit);
            $this->assertStringContainsString('interactive approval', Artisan::output());
            Queue::assertNothingPushed();
        });
        DlpScheduledOrdersTable::$requireApproval = false;

        // Quota exceeded -> skipped, TableExportQuotaExceeded dispatched, zero jobs pushed.
        Event::fake([TableExportQuotaExceeded::class]);
        DlpScheduledOrdersTable::$quotaMaxRows = 0;
        Queue::fakeFor(function (): void {
            $exit = Artisan::call('tabula:run-scheduled-exports', [
                '--source' => 'code',
                '--now' => '2026-12-01T06:00:00Z',
            ]);
            $this->assertSame(0, $exit);
            Queue::assertNothingPushed();
        });
        Event::assertDispatched(TableExportQuotaExceeded::class);
        DlpScheduledOrdersTable::$quotaMaxRows = 10;

        // Valid sync code schedule -> redacted CSV, omits internal_secret & f_leaky, records audit & quota!
        Event::fake([TableExportRequested::class, TableExportCompleted::class]);
        Artisan::call('tabula:run-scheduled-exports', [
            '--source' => 'code',
            '--now' => '2026-12-01T06:00:00Z',
            '--sync' => true,
        ]);
        Event::assertDispatched(TableExportRequested::class, static fn (TableExportRequested $e): bool => $e->mode === 'scheduled' && $e->audit !== null);
        Event::assertDispatched(TableExportCompleted::class, static fn (TableExportCompleted $e): bool => $e->audit !== null);
        $codeFiles = Storage::disk('exports_disk')->allFiles('code-dlp');
        $this->assertCount(1, $codeFiles);
        $codeCsv = Storage::disk('exports_disk')->get($codeFiles[0]);
        $this->assertStringContainsString('CLI-GOV-1', $codeCsv);
        $this->assertStringContainsString('[REDACTED]', $codeCsv);
        $this->assertStringNotContainsString('CLI-PII-SECRET', $codeCsv);
        $this->assertStringNotContainsString('CLI-RAW-SECRET', $codeCsv);
        $this->assertSame(1, DB::table('tabula_export_audits')->where('status', 'completed')->count());

        // 2. Database ScheduledExportRecord: failing governance skips without crashing batch for second valid record.
        $sched1 = $this->actingAs($user)->postJson('/dlp-sched/set', [
            'operation' => 'create_schedule',
            'name' => 'DB Sched Failing Quota',
            'state' => [],
            'format' => 'csv',
            'columns' => ['order_number', 'notes'],
            'cadence' => ['preset' => 'daily', 'hour' => 7, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');

        // Make sched1 fail because columns become empty when profile switches, or test approval failure first:
        DB::table('tabula_scheduled_exports')->where('id', $sched1)->update([
            'next_run_at' => '2026-12-01 07:00:00',
        ]);

        DlpScheduledOrdersTable::$requireApproval = true;
        Queue::fakeFor(function (): void {
            $exit = Artisan::call('tabula:run-scheduled-exports', [
                '--source' => 'database',
                '--now' => '2026-12-01T07:00:00Z',
            ]);
            $this->assertSame(0, $exit);
            Queue::assertNothingPushed();
        });
        Mail::assertNothingSent();
        $failedRow = DB::table('tabula_scheduled_exports')->where('id', $sched1)->first();
        $this->assertSame('failed', $failedRow->last_status);
        $this->assertSame(1, (int) $failedRow->consecutive_failures);
        DlpScheduledOrdersTable::$requireApproval = false;

        // Valid DB schedule run at next minute bucket -> delivers redacted mail + records audit & committed quota!
        DB::table('tabula_scheduled_exports')->where('id', $sched1)->update([
            'next_run_at' => '2026-12-01 07:01:00',
        ]);
        Artisan::call('tabula:run-scheduled-exports', [
            '--source' => 'database',
            '--now' => '2026-12-01T07:01:00Z',
            '--sync' => true,
        ]);
        Mail::assertSent(ScheduledExportReadyMail::class, static fn (ScheduledExportReadyMail $m): bool => $m->hasTo('cli@acme.test'));
        $dbFiles = Storage::disk('exports_disk')->allFiles('dlp-sched');
        $this->assertCount(1, $dbFiles);
        $dbCsv = Storage::disk('exports_disk')->get($dbFiles[0]);
        $this->assertStringContainsString('[REDACTED]', $dbCsv);
        $this->assertStringNotContainsString('CLI-PII-SECRET', $dbCsv);
        $this->assertSame(2, DB::table('tabula_export_audits')->where('status', 'completed')->count());
        $this->assertSame(2, DB::table('tabula_export_quota_events')->where('status', 'committed')->count());

        // Batch continuation: sched1 fails governance (empty columns under strict_no_notes) while sched2 succeeds in the SAME cron batch!
        $sched2 = $this->actingAs($user)->postJson('/dlp-sched/set', [
            'operation' => 'create_schedule',
            'name' => 'DB Sched Batch Good',
            'state' => [],
            'format' => 'csv',
            'columns' => ['order_number'],
            'cadence' => ['preset' => 'daily', 'hour' => 7, 'minute' => 2],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');

        DB::table('tabula_scheduled_exports')->where('id', $sched1)->update([
            'columns' => json_encode(['notes'], JSON_THROW_ON_ERROR),
            'next_run_at' => '2026-12-01 07:02:00',
        ]);
        DB::table('tabula_scheduled_exports')->where('id', $sched2)->update([
            'next_run_at' => '2026-12-01 07:02:00',
        ]);

        Mail::fake();
        DlpScheduledOrdersTable::$profileMode = 'strict_no_notes';
        Artisan::call('tabula:run-scheduled-exports', [
            '--source' => 'database',
            '--now' => '2026-12-01T07:02:00Z',
            '--sync' => true,
        ]);
        $this->assertSame('failed', DB::table('tabula_scheduled_exports')->where('id', $sched1)->value('last_status'));
        $this->assertSame('completed', DB::table('tabula_scheduled_exports')->where('id', $sched2)->value('last_status'));
        Mail::assertSent(ScheduledExportReadyMail::class, 1);
        DlpScheduledOrdersTable::$profileMode = 'standard';

        // 3. Direct GenerateTableExportJob::handle() with redactionPlan: null enforces redaction, approval fail-closed, quota, and audit!
        DB::table('tabula_scheduled_exports')->where('id', $sched1)->update([
            'columns' => json_encode(['order_number', 'notes'], JSON_THROW_ON_ERROR),
        ]);
        $schedRecord = $this->app->make(ScheduledExportManager::class)->driver()->findById($sched1);
        $this->assertNotNull($schedRecord);
        $statusManager = $this->app->make(ExportStatusManager::class);
        $exportManager = $this->app->make(ExportManager::class);
        $engine = $this->app->make(TableQueryEngine::class);
        $routeRegistry = $this->app->make(TableRouteRegistry::class);

        // 3a. Direct job with approval required -> throws ExportGovernanceException(403, export_approval_required), sends zero mail.
        Mail::fake();
        Event::fake([TableExportFailed::class]);
        DlpScheduledOrdersTable::$requireApproval = true;
        $statusManager->put('direct-job-approval', [
            'export_id' => 'direct-job-approval',
            'table_name' => 'dlp_sched_orders',
            'owner_id' => (string) $user->id,
            'status' => 'pending',
            'format' => 'csv',
        ]);
        $approvalJob = new GenerateTableExportJob(
            exportId: 'direct-job-approval',
            executionContext: $schedRecord->toExecutionContext(CarbonImmutable::parse('2026-12-01T08:00:00Z')),
            format: 'csv',
            scope: 'filtered',
            columnKeys: ['order_number', 'notes'],
            disk: 'exports_disk',
            path: 'direct-dlp',
            isScheduled: true,
            enforceScheduleAuthorization: true,
            scheduleKey: $schedRecord->id,
            deliveryTarget: 'mail',
            deliveryRecipients: ['self'],
            redactionPlan: null,
            auditContext: null,
            scheduleRecordId: $schedRecord->id,
            deliveryChannel: 'mail',
        );

        try {
            $approvalJob->handle($exportManager, $statusManager, $engine, $routeRegistry);
            $this->fail('Expected ExportGovernanceException for approval requirement.');
        } catch (ExportGovernanceException $e) {
            $this->assertSame('export_approval_required', $e->errorCode);
            $this->assertSame(403, $e->getStatusCode());
        }
        Mail::assertNothingSent();
        Event::assertDispatched(TableExportFailed::class);
        $this->assertSame('failed', $statusManager->get('direct-job-approval')['status']);
        DlpScheduledOrdersTable::$requireApproval = false;

        // 3b. Direct job with quota exceeded -> throws ExportQuotaExceededException.
        DlpScheduledOrdersTable::$quotaMaxRows = 0;
        $statusManager->put('direct-job-quota', [
            'export_id' => 'direct-job-quota',
            'table_name' => 'dlp_sched_orders',
            'owner_id' => (string) $user->id,
            'status' => 'pending',
            'format' => 'csv',
        ]);
        $quotaJob = new GenerateTableExportJob(
            exportId: 'direct-job-quota',
            executionContext: $schedRecord->toExecutionContext(CarbonImmutable::parse('2026-12-01T08:01:00Z')),
            format: 'csv',
            scope: 'filtered',
            columnKeys: ['order_number', 'notes'],
            disk: 'exports_disk',
            path: 'direct-dlp',
            isScheduled: true,
            enforceScheduleAuthorization: true,
            scheduleKey: $schedRecord->id,
            deliveryTarget: 'mail',
            deliveryRecipients: ['self'],
            redactionPlan: null,
            auditContext: null,
            scheduleRecordId: $schedRecord->id,
            deliveryChannel: 'mail',
        );

        try {
            $quotaJob->handle($exportManager, $statusManager, $engine, $routeRegistry);
            $this->fail('Expected ExportQuotaExceededException.');
        } catch (ExportQuotaExceededException $e) {
            $this->assertSame(429, $e->getStatusCode());
        }
        DlpScheduledOrdersTable::$quotaMaxRows = 10;

        // 3c. Direct job success with redactionPlan: null -> resolves plan, writes redacted CSV, commits quota, records & completes audit!
        Event::fake([TableExportRequested::class, TableExportCompleted::class]);
        $statusManager->put('direct-job-ok', [
            'export_id' => 'direct-job-ok',
            'table_name' => 'dlp_sched_orders',
            'owner_id' => (string) $user->id,
            'status' => 'pending',
            'format' => 'csv',
        ]);
        $okJob = new GenerateTableExportJob(
            exportId: 'direct-job-ok',
            executionContext: $schedRecord->toExecutionContext(CarbonImmutable::parse('2026-12-01T08:02:00Z')),
            format: 'csv',
            scope: 'filtered',
            columnKeys: ['order_number', 'notes', 'internal_secret'],
            disk: 'exports_disk',
            path: 'direct-dlp',
            isScheduled: true,
            enforceScheduleAuthorization: true,
            scheduleKey: $schedRecord->id,
            deliveryTarget: 'mail',
            deliveryRecipients: ['self'],
            redactionPlan: null,
            auditContext: null,
            scheduleRecordId: $schedRecord->id,
            deliveryChannel: 'mail',
        );
        $okJob->handle($exportManager, $statusManager, $engine, $routeRegistry);

        Event::assertDispatched(TableExportRequested::class, static fn (TableExportRequested $e): bool => $e->exportId === 'direct-job-ok' && $e->audit !== null);
        Event::assertDispatched(TableExportCompleted::class, static fn (TableExportCompleted $e): bool => $e->exportId === 'direct-job-ok' && $e->audit !== null);
        $directAudit = DB::table('tabula_export_audits')->where('id', 'direct-job-ok')->first();
        $this->assertNotNull($directAudit);
        $this->assertSame('completed', $directAudit->status);
        $this->assertSame('scheduled', $directAudit->mode);
        $this->assertSame('committed', DB::table('tabula_export_quota_events')->where('id', 'direct-job-ok')->value('status'));

        $directFiles = Storage::disk('exports_disk')->allFiles('direct-dlp');
        $this->assertCount(1, $directFiles);
        $directCsv = Storage::disk('exports_disk')->get($directFiles[0]);
        $this->assertStringContainsString('[REDACTED]', $directCsv);
        $this->assertStringNotContainsString('CLI-PII-SECRET', $directCsv);
        $this->assertStringNotContainsString('CLI-RAW-SECRET', $directCsv);
    }

    public function test_remediation_scheduled_governance_releases_quota_on_post_reserve_failure_and_preserves_empty_column_modes(): void
    {
        Mail::fake();
        Order::create([
            'order_number' => 'REM-1',
            'status' => 'paid',
            'amount_cents' => 4200,
            'notes' => 'REM-PII',
            'internal_secret' => 'REM-SECRET',
        ]);

        // Verify resolveSafeFormattingColumns blocks unsafe FormulaColumns even when explicitly allowed in profile.
        $formulaTable = new DlpFormulaGovTable;
        $formulaConfig = $formulaTable->resolveConfig();
        $allowedUser = new GenericUser(['id' => 11, 'role' => 'sensitive_allowed']);
        $formulaReq = Request::create('/dlp-formula-gov/export');
        $formulaReq->setUserResolver(static fn (): GenericUser => $allowedUser);
        $formulaBuilder = TableBuilder::resolve($formulaTable, $formulaConfig, $formulaReq);
        $formulaVisible = array_values(array_filter($formulaBuilder->columns(), static fn (Column $c): bool => $c->isVisible($formulaReq)));
        $evaluator = $this->app->make(ExportGovernanceEvaluator::class);
        $formulaGov = $evaluator->resolveConfig($formulaTable->export(), $formulaTable);
        $formulaPlan = $evaluator->resolveRedactionPlan(
            $formulaVisible,
            ['order_number', 'amount_cents', 'plain_num', 'f_from_sensitive', 'f_from_non_allow', 'f_from_masked', 'f_nested', 'f_broken'],
            $formulaGov,
            $formulaReq,
            $formulaBuilder->columns(),
        );
        $formulaSafeKeys = array_map(
            static fn (Column $c): string => $c->getKey(),
            ExportRunner::resolveSafeFormattingColumns($formulaBuilder, $formulaReq, $formulaPlan),
        );
        $this->assertSame(['order_number', 'amount_cents', 'f_from_sensitive'], $formulaSafeKeys);
        $this->assertNotContains('f_from_non_allow', $formulaSafeKeys);
        $this->assertNotContains('f_from_hidden', $formulaSafeKeys);
        $this->assertNotContains('f_from_non_exportable', $formulaSafeKeys);
        $this->assertNotContains('f_from_masked', $formulaSafeKeys);
        $this->assertNotContains('f_nested', $formulaSafeKeys);
        $this->assertNotContains('f_broken', $formulaSafeKeys);

        Route::table('/dlp-sched', DlpScheduledOrdersTable::class)->name('dlp.sched');
        $user = DlpSchedUser::create([
            'name' => 'Rem User',
            'email' => 'rem@acme.test',
            'role' => 'standard',
            'is_active' => true,
        ]);

        Tabula::extendExportAuditStore('failing_audit', static fn (): ExportAuditStore => new class implements ExportAuditStore
        {
            public function record(ExportAuditContext $audit): void
            {
                throw new \RuntimeException('Simulated audit store failure');
            }

            public function updateStatus(string $exportId, array $attributes): void {}

            public function recordDownload(string $exportId, string $actorId, ?string $ip): void {}

            public function pruneOlderThan(int $retentionDays): int
            {
                return 0;
            }
        });

        $schedId = (string) $this->actingAs($user)->postJson('/dlp-sched/set', [
            'operation' => 'create_schedule',
            'name' => 'Quota Release Probe',
            'state' => [],
            'format' => 'csv',
            'columns' => ['order_number', 'notes'],
            'cadence' => ['preset' => 'daily', 'hour' => 9, 'minute' => 0],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');

        // 1a. HTTP run_schedule_now: failing audit logger releases quota & pushes zero jobs.
        DlpScheduledOrdersTable::$auditStore = 'failing_audit';
        Queue::fakeFor(function () use ($user, $schedId): void {
            $beforeCount = DB::table('tabula_export_quota_events')->count();
            $this->actingAs($user)->postJson('/dlp-sched/set', [
                'operation' => 'run_schedule_now',
                'schedule_id' => $schedId,
            ])->assertStatus(500);
            Queue::assertNothingPushed();

            $rows = DB::table('tabula_export_quota_events')->orderBy('created_at')->orderBy('id')->get();
            $this->assertCount($beforeCount + 1, $rows);
            $this->assertSame('released', $rows->last()->status);
        });

        // 1b. HTTP run_schedule_now: failing dispatch() releases quota.
        DlpScheduledOrdersTable::$auditStore = 'database';
        $originalQueueDefault = config('queue.default');
        config()->set('queue.default', 'missing_broken_connection');
        $beforeDispatchCount = DB::table('tabula_export_quota_events')->count();
        $this->actingAs($user)->postJson('/dlp-sched/set', [
            'operation' => 'run_schedule_now',
            'schedule_id' => $schedId,
        ])->assertStatus(500);
        config()->set('queue.default', $originalQueueDefault);
        $afterDispatchRows = DB::table('tabula_export_quota_events')->orderBy('created_at')->orderBy('id')->get();
        $this->assertCount($beforeDispatchCount + 1, $afterDispatchRows);
        $this->assertSame('released', $afterDispatchRows->last()->status);

        // 1c. HTTP run_schedule_now: empty columns still throws 422 ValidationException on columns.
        $notesOnlySchedId = (string) $this->actingAs($user)->postJson('/dlp-sched/set', [
            'operation' => 'create_schedule',
            'name' => 'Notes Only Http',
            'state' => [],
            'format' => 'csv',
            'columns' => ['notes'],
            'cadence' => ['preset' => 'daily', 'hour' => 9, 'minute' => 10],
            'timezone' => 'UTC',
            'channel' => 'mail',
        ])->assertStatus(201)->json('schedule.id');

        DlpScheduledOrdersTable::$profileMode = 'strict_no_notes';
        $this->actingAs($user)->postJson('/dlp-sched/set', [
            'operation' => 'run_schedule_now',
            'schedule_id' => $notesOnlySchedId,
        ])->assertStatus(422)->assertJsonValidationErrors(['columns']);
        DlpScheduledOrdersTable::$profileMode = 'standard';

        // 2. Direct ScheduledExportGovernance::evaluateAndReserve() releases quota if $afterReserve throws.
        $schedTable = new DlpScheduledOrdersTable;
        $schedConfig = $schedTable->resolveConfig();
        $directGovReq = Request::create('/dlp-sched/set', 'POST');
        $directGovReq->setUserResolver(static fn (): DlpSchedUser => $user);
        $schedBuilder = TableBuilder::resolve($schedTable, $schedConfig, $directGovReq);
        try {
            ScheduledExportGovernance::evaluateAndReserve(
                table: $schedTable,
                config: $schedConfig,
                exportConfig: $schedTable->export(),
                builder: $schedBuilder,
                state: new TableQueryState,
                request: $directGovReq,
                exportId: 'gov-after-reserve-fail',
                format: 'csv',
                scope: 'filtered',
                requestedColumns: ['order_number', 'notes'],
                reasonNote: 'After reserve fail test',
                emptyColumnsMode: ScheduledExportGovernance::EMPTY_COLUMNS_VALIDATION,
                afterReserve: static function (): void {
                    throw new \RuntimeException('Simulated post-reserve failure');
                },
            );
            $this->fail('Expected RuntimeException from $afterReserve.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated post-reserve failure', $e->getMessage());
        }
        $this->assertSame('released', DB::table('tabula_export_quota_events')->where('id', 'gov-after-reserve-fail')->value('status'));

        // 3a. CLI code schedule: failing audit store releases quota & pushes zero jobs.
        $codeSchedule = ScheduledExport::make('rem_code_sched', DlpScheduledOrdersTable::class)
            ->dailyAt('10:00')
            ->timezone('UTC')
            ->format('csv')
            ->columns(['order_number', 'notes'])
            ->disk('exports_disk')
            ->path('rem-code');
        Tabula::scheduleExport($codeSchedule);

        DlpScheduledOrdersTable::$auditStore = 'failing_audit';
        Queue::fakeFor(function (): void {
            $before = DB::table('tabula_export_quota_events')->count();

            try {
                Artisan::call('tabula:run-scheduled-exports', [
                    '--source' => 'code',
                    '--schedule' => 'rem_code_sched',
                    '--now' => '2026-12-01T10:00:00Z',
                ]);
                $this->fail('Expected RuntimeException from failing audit store in code schedule.');
            } catch (\RuntimeException $e) {
                $this->assertSame('Simulated audit store failure', $e->getMessage());
            }

            Queue::assertNothingPushed();
            $rows = DB::table('tabula_export_quota_events')->orderBy('created_at')->orderBy('id')->get();
            $this->assertCount($before + 1, $rows);
            $this->assertSame('released', $rows->last()->status);
        });

        // 3b. CLI code schedule: failing Bus::dispatch() releases quota.
        DlpScheduledOrdersTable::$auditStore = 'database';
        config()->set('queue.default', 'missing_broken_connection');
        $beforeCodeDispatch = DB::table('tabula_export_quota_events')->count();

        try {
            Artisan::call('tabula:run-scheduled-exports', [
                '--source' => 'code',
                '--schedule' => 'rem_code_sched',
                '--now' => '2026-12-01T10:00:00Z',
            ]);
            $this->fail('Expected Throwable from broken queue connection on Bus::dispatch.');
        } catch (\Throwable) {
            // Expected queue connection exception
        }

        config()->set('queue.default', $originalQueueDefault);
        $codeDispatchRows = DB::table('tabula_export_quota_events')->orderBy('created_at')->orderBy('id')->get();
        $this->assertCount($beforeCodeDispatch + 1, $codeDispatchRows);
        $this->assertSame('released', $codeDispatchRows->last()->status);

        // 3c. CLI code schedule: failing Bus::dispatchSync() (--sync) releases quota.
        Tabula::extendExportDriver('csv', static function (): never {
            throw new \RuntimeException('Simulated CSV driver sync failure');
        });
        $beforeCodeSync = DB::table('tabula_export_quota_events')->count();

        try {
            Artisan::call('tabula:run-scheduled-exports', [
                '--source' => 'code',
                '--schedule' => 'rem_code_sched',
                '--now' => '2026-12-01T10:00:00Z',
                '--sync' => true,
            ]);
            $this->fail('Expected RuntimeException from Bus::dispatchSync.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated CSV driver sync failure', $e->getMessage());
        }

        $codeSyncRows = DB::table('tabula_export_quota_events')->orderBy('created_at')->orderBy('id')->get();
        $this->assertCount($beforeCodeSync + 1, $codeSyncRows);
        $this->assertSame('released', $codeSyncRows->last()->status);
        Tabula::extendExportDriver('csv', static fn (): CsvExportDriver => new CsvExportDriver);

        // 3d. CLI code schedule: empty remaining columns skips cleanly without crashing.
        Tabula::clearScheduledExports();
        Tabula::scheduleExport(
            ScheduledExport::make('rem_code_empty', DlpScheduledOrdersTable::class)
                ->dailyAt('10:05')
                ->timezone('UTC')
                ->format('csv')
                ->columns(['notes'])
                ->disk('exports_disk')
                ->path('rem-code'),
        );
        DlpScheduledOrdersTable::$profileMode = 'strict_no_notes';
        Queue::fakeFor(function (): void {
            $exit = Artisan::call('tabula:run-scheduled-exports', [
                '--source' => 'code',
                '--schedule' => 'rem_code_empty',
                '--now' => '2026-12-01T10:05:00Z',
            ]);
            $this->assertSame(0, $exit);
            $this->assertStringContainsString('skipped', Artisan::output());
            Queue::assertNothingPushed();
        });
        DlpScheduledOrdersTable::$profileMode = 'standard';

        // 4. CLI database schedule: failing audit store (async Queue::fake) & failing Bus::dispatch() release quota.
        DlpScheduledOrdersTable::$auditStore = 'failing_audit';
        DB::table('tabula_scheduled_exports')->where('id', $schedId)->update([
            'next_run_at' => '2026-12-01 11:00:00',
        ]);
        Queue::fakeFor(function () use ($schedId): void {
            $beforeDbAudit = DB::table('tabula_export_quota_events')->count();

            try {
                Artisan::call('tabula:run-scheduled-exports', [
                    '--source' => 'database',
                    '--schedule' => $schedId,
                    '--now' => '2026-12-01T11:00:00Z',
                ]);
                $this->fail('Expected RuntimeException from failing audit store in database schedule.');
            } catch (\RuntimeException $e) {
                $this->assertSame('Simulated audit store failure', $e->getMessage());
            }

            Queue::assertNothingPushed();
            $rows = DB::table('tabula_export_quota_events')->orderBy('created_at')->orderBy('id')->get();
            $this->assertCount($beforeDbAudit + 1, $rows);
            $this->assertSame('released', $rows->last()->status);
        });

        DlpScheduledOrdersTable::$auditStore = 'database';
        DB::table('tabula_scheduled_exports')->where('id', $schedId)->update([
            'next_run_at' => '2026-12-01 11:01:00',
        ]);
        config()->set('queue.default', 'missing_broken_connection');
        $beforeDbDispatch = DB::table('tabula_export_quota_events')->count();

        try {
            Artisan::call('tabula:run-scheduled-exports', [
                '--source' => 'database',
                '--schedule' => $schedId,
                '--now' => '2026-12-01T11:01:00Z',
            ]);
            $this->fail('Expected Throwable from broken queue connection on DB schedule Bus::dispatch.');
        } catch (\Throwable) {
            // Expected queue connection exception
        }

        config()->set('queue.default', $originalQueueDefault);
        $dbDispatchRows = DB::table('tabula_export_quota_events')->orderBy('created_at')->orderBy('id')->get();
        $this->assertCount($beforeDbDispatch + 1, $dbDispatchRows);
        $this->assertSame('released', $dbDispatchRows->last()->status);

        // 4c. CLI database schedule: failing Bus::dispatchSync() (--sync) releases quota.
        DB::table('tabula_scheduled_exports')->where('id', $schedId)->update([
            'next_run_at' => '2026-12-01 11:02:00',
        ]);
        Tabula::extendExportDriver('csv', static function (): never {
            throw new \RuntimeException('Simulated DB CSV sync failure');
        });
        $beforeDbSync = DB::table('tabula_export_quota_events')->count();

        try {
            Artisan::call('tabula:run-scheduled-exports', [
                '--source' => 'database',
                '--schedule' => $schedId,
                '--now' => '2026-12-01T11:02:00Z',
                '--sync' => true,
            ]);
            $this->fail('Expected RuntimeException from DB schedule Bus::dispatchSync.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated DB CSV sync failure', $e->getMessage());
        }

        $dbSyncRows = DB::table('tabula_export_quota_events')->orderBy('created_at')->orderBy('id')->get();
        $this->assertCount($beforeDbSync + 1, $dbSyncRows);
        $this->assertSame('released', $dbSyncRows->last()->status);
        Tabula::extendExportDriver('csv', static fn (): CsvExportDriver => new CsvExportDriver);

        // 5a. Direct GenerateTableExportJob::handle() with redactionPlan: null releases quota if audit logger throws after reserve().
        $schedRecord = $this->app->make(ScheduledExportManager::class)->driver()->findById($schedId);
        $this->assertNotNull($schedRecord);
        $statusManager = $this->app->make(ExportStatusManager::class);
        $exportManager = $this->app->make(ExportManager::class);
        $engine = $this->app->make(TableQueryEngine::class);
        $routeRegistry = $this->app->make(TableRouteRegistry::class);

        DlpScheduledOrdersTable::$auditStore = 'failing_audit';
        $statusManager->put('direct-job-audit-fail', [
            'export_id' => 'direct-job-audit-fail',
            'table_name' => 'dlp_sched_orders',
            'owner_id' => (string) $user->id,
            'status' => 'pending',
            'format' => 'csv',
        ]);
        $auditFailJob = new GenerateTableExportJob(
            exportId: 'direct-job-audit-fail',
            executionContext: $schedRecord->toExecutionContext(CarbonImmutable::parse('2026-12-01T12:00:00Z')),
            format: 'csv',
            scope: 'filtered',
            columnKeys: ['order_number', 'notes'],
            disk: 'exports_disk',
            path: 'direct-dlp',
            isScheduled: true,
            enforceScheduleAuthorization: true,
            scheduleKey: $schedRecord->id,
            deliveryTarget: 'mail',
            deliveryRecipients: ['self'],
            redactionPlan: null,
            auditContext: null,
            scheduleRecordId: $schedRecord->id,
            deliveryChannel: 'mail',
        );

        try {
            $auditFailJob->handle($exportManager, $statusManager, $engine, $routeRegistry);
            $this->fail('Expected RuntimeException from failing audit store in direct job.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated audit store failure', $e->getMessage());
        }

        $this->assertSame('failed', $statusManager->get('direct-job-audit-fail')['status']);
        $this->assertSame('released', DB::table('tabula_export_quota_events')->where('id', 'direct-job-audit-fail')->value('status'));
        DlpScheduledOrdersTable::$auditStore = 'database';

        // 5b. Direct GenerateTableExportJob::handle() throws RuntimeException when scheduled export has zero remaining columns.
        DlpScheduledOrdersTable::$profileMode = 'strict_no_notes';
        $statusManager->put('direct-job-empty-cols', [
            'export_id' => 'direct-job-empty-cols',
            'table_name' => 'dlp_sched_orders',
            'owner_id' => (string) $user->id,
            'status' => 'pending',
            'format' => 'csv',
        ]);
        $emptyColsJob = new GenerateTableExportJob(
            exportId: 'direct-job-empty-cols',
            executionContext: $schedRecord->toExecutionContext(CarbonImmutable::parse('2026-12-01T12:01:00Z')),
            format: 'csv',
            scope: 'filtered',
            columnKeys: ['notes'],
            disk: 'exports_disk',
            path: 'direct-dlp',
            isScheduled: true,
            enforceScheduleAuthorization: true,
            scheduleKey: $schedRecord->id,
            deliveryTarget: 'mail',
            deliveryRecipients: ['self'],
            redactionPlan: null,
            auditContext: null,
            scheduleRecordId: $schedRecord->id,
            deliveryChannel: 'mail',
        );

        try {
            $emptyColsJob->handle($exportManager, $statusManager, $engine, $routeRegistry);
            $this->fail('Expected RuntimeException for empty remaining columns in scheduled job.');
        } catch (\RuntimeException $e) {
            $this->assertSame('No exportable columns remain for scheduled export.', $e->getMessage());
        }

        $this->assertSame('failed', $statusManager->get('direct-job-empty-cols')['status']);
        DlpScheduledOrdersTable::$profileMode = 'standard';
    }

    private function extractXlsxXml(string $binary, string $entryName): string
    {
        $temp = tempnam(sys_get_temp_dir(), 'dlp_xlsx_');
        $this->assertNotFalse($temp);
        file_put_contents($temp, $binary);

        $zip = new ZipArchive;
        $opened = $zip->open($temp);
        $this->assertTrue($opened === true, 'Failed to open generated XLSX archive.');

        $xml = $zip->getFromName($entryName);
        $zip->close();
        @unlink($temp);

        $this->assertIsString($xml);

        return $xml;
    }

    /**
     * @return list<list<mixed>>
     */
    private function readXlsxRows(string $binary): array
    {
        $temp = tempnam(sys_get_temp_dir(), 'dlp_read_');
        $this->assertNotFalse($temp);
        $xlsxPath = $temp.'.xlsx';
        @unlink($temp);
        file_put_contents($xlsxPath, $binary);

        $reader = new Reader;
        $reader->open($xlsxPath);
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }

            break;
        }

        $reader->close();
        @unlink($xlsxPath);

        return $rows;
    }
}

final class DlpSchedUser extends Authenticatable
{
    use Notifiable;

    protected $table = 'dlp_sched_users';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}

final class DlpCfEloquentTable extends AbstractTable
{
    public static ExecutionMode $mode = ExecutionMode::Sync;

    /** @var list<string> */
    public static array $redactedCellToneCalls = [];

    public static function reset(): void
    {
        self::$mode = ExecutionMode::Sync;
        self::$redactedCellToneCalls = [];
    }

    public function name(): string
    {
        return 'dlp_cf_eloquent';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            BadgeColumn::make('status'),
            NumberColumn::make('amount_cents')
                ->sensitive('financial')
                ->cellTone(static function (): string {
                    self::$redactedCellToneCalls[] = 'amount_cents';

                    return 'danger';
                }),
            TextColumn::make('notes')
                ->cellTone(static function (): string {
                    self::$redactedCellToneCalls[] = 'notes';

                    return 'warning';
                }),
            Column::make('internal_secret')
                ->component(MaskedTextCell::make()->exportUnmasked(true)),
            NumberColumn::make('quantity_proxy')->attribute('id'),
            FormulaColumn::make('safe_double_id', 'Safe Double ID')
                ->expression('quantity_proxy * 2')
                ->formatNumber(decimals: 0),
            FormulaColumn::make('secret_double', 'Secret Double')
                ->expression('amount_cents * 2')
                ->formatNumber(decimals: 0)
                ->cellTone(static function (): string {
                    self::$redactedCellToneCalls[] = 'secret_double';

                    return 'danger';
                }),
            FormulaColumn::make('broken_formula', 'Broken Formula')
                ->expression('amount_cents + (')
                ->formatNumber(decimals: 0),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('dlp_cf_probe', 'DLP CF Probe')
                ->formattingRules([
                    ConditionalFormattingRule::row('r_safe_status', 'Pending Status')
                        ->when('status', '=', 'pending')
                        ->tone('danger')
                        ->priority(0),
                    ConditionalFormattingRule::cell('c_safe_formula', 'Safe Formula Bold', 'safe_double_id')
                        ->when('safe_double_id', '>=', 2)
                        ->fontWeight('bold')
                        ->priority(1),
                    ConditionalFormattingRule::row('r_oracle_amount', 'Oracle Amount')
                        ->when('amount_cents', '>=', 1000)
                        ->palette('emerald')
                        ->emphasis('tinted')
                        ->priority(2),
                    ConditionalFormattingRule::row('r_oracle_notes', 'Oracle Notes')
                        ->when('notes', 'contains', 'CONFIDENTIAL')
                        ->palette('amber')
                        ->emphasis('tinted')
                        ->priority(3),
                    ConditionalFormattingRule::row('r_oracle_masked', 'Oracle Masked')
                        ->when('internal_secret', 'starts_with', '4111')
                        ->palette('sky')
                        ->emphasis('tinted')
                        ->priority(4),
                    ConditionalFormattingRule::row('r_oracle_unselected', 'Oracle Unselected')
                        ->when('quantity_proxy', '>=', 1)
                        ->palette('indigo')
                        ->emphasis('tinted')
                        ->priority(5),
                    ConditionalFormattingRule::row('r_oracle_formula_secret', 'Oracle Formula Secret')
                        ->when('secret_double', '>=', 2000)
                        ->palette('violet')
                        ->emphasis('tinted')
                        ->priority(6),
                ]),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['xlsx'])
            ->mode(self::$mode)
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('analyst')
                            ->authorize(true)
                            ->maskMaskedCells(true)
                            ->column('amount_cents', RedactionStrategy::Hash)
                            ->column('notes', RedactionStrategy::PartialMask)
                            ->column('internal_secret', RedactionStrategy::PartialMask)
                            ->column('secret_double', RedactionStrategy::Allow),
                    ])
                    ->resolveRedactionProfile(static fn (): string => 'analyst'),
            );
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowSavedViews(true)
            ->allowConditionalFormatting(
                enabled: true,
                precedence: FormattingPrecedence::UserWins,
                mergeStrategy: FormattingMergeStrategy::Merge,
                allowExportStyling: true,
            );
    }
}

final class DlpCfDataSourceTable extends AbstractTable
{
    public static ExecutionMode $mode = ExecutionMode::Sync;

    /** @var list<string> */
    public static array $redactedCellToneCalls = [];

    public static function reset(): void
    {
        self::$mode = ExecutionMode::Sync;
        self::$redactedCellToneCalls = [];
    }

    public function name(): string
    {
        return 'dlp_cf_ds';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make([
            ['id' => 1, 'code' => 'DS-100', 'status' => 'flagged', 'salary' => 95000, 'secret_note' => 'VIP-DATA'],
            ['id' => 2, 'code' => 'DS-200', 'status' => 'ok', 'salary' => 12000, 'secret_note' => 'NORMAL'],
        ], 'id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('code'),
            BadgeColumn::make('status'),
            NumberColumn::make('salary')
                ->sensitive('compensation')
                ->cellTone(static function (): string {
                    self::$redactedCellToneCalls[] = 'salary';

                    return 'danger';
                }),
            TextColumn::make('secret_note')
                ->exportRedaction(RedactionStrategy::StaticPlaceholder)
                ->cellTone(static function (): string {
                    self::$redactedCellToneCalls[] = 'secret_note';

                    return 'warning';
                }),
            FormulaColumn::make('salary_formula', 'Salary Formula')
                ->expression('salary * 2')
                ->formatNumber(decimals: 0),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('ds_probe', 'DS Probe')
                ->formattingRules([
                    ConditionalFormattingRule::row('r_ds_status', 'Flagged')
                        ->when('status', '=', 'flagged')
                        ->tone('danger')
                        ->priority(0),
                    ConditionalFormattingRule::row('r_ds_salary', 'Salary Oracle')
                        ->when('salary', '>=', 50000)
                        ->palette('emerald')
                        ->emphasis('tinted')
                        ->priority(1),
                    ConditionalFormattingRule::row('r_ds_secret_note', 'Secret Note Oracle')
                        ->when('secret_note', 'contains', 'VIP')
                        ->palette('amber')
                        ->emphasis('tinted')
                        ->priority(2),
                    ConditionalFormattingRule::row('r_ds_formula', 'Formula Oracle')
                        ->when('salary_formula', '>=', 100000)
                        ->palette('violet')
                        ->emphasis('tinted')
                        ->priority(3),
                ]),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['xlsx'])
            ->mode(self::$mode)
            ->governance(
                ExportGovernanceConfig::make()
                    ->redactionProfiles([
                        ExportRedactionProfile::make('analyst')
                            ->authorize(true)
                            ->column('salary', RedactionStrategy::Mask)
                            ->column('salary_formula', RedactionStrategy::Hash),
                    ])
                    ->resolveRedactionProfile(static fn (): string => 'analyst'),
            );
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->allowSavedViews(true)
            ->allowConditionalFormatting(
                enabled: true,
                precedence: FormattingPrecedence::UserWins,
                mergeStrategy: FormattingMergeStrategy::Merge,
                allowExportStyling: true,
            );
    }
}

final class DlpFormulaGovTable extends AbstractTable
{
    public static string $approvalMode = 'none';

    public static function reset(): void
    {
        self::$approvalMode = 'none';
    }

    public function name(): string
    {
        return 'dlp_formula_gov';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            NumberColumn::make('amount_cents')->sensitive('financial'),
            NumberColumn::make('plain_num')->attribute('team_id'),
            NumberColumn::make('hidden_col')->attribute('amount_cents')->visible(false),
            NumberColumn::make('non_exportable_col')->attribute('amount_cents')->exportable(false),
            TextColumn::make('masked_col')->attribute('internal_secret')->component(MaskedTextCell::make()),
            FormulaColumn::make('f_from_sensitive', 'From Sensitive')->expression('amount_cents * 2'),
            FormulaColumn::make('f_from_non_allow', 'From Non-Allow')->expression('plain_num * 2'),
            FormulaColumn::make('f_from_hidden', 'From Hidden')->expression('hidden_col * 2'),
            FormulaColumn::make('f_from_non_exportable', 'From Non-Exportable')->expression('non_exportable_col * 2'),
            FormulaColumn::make('f_from_masked', 'From Masked')->expression("CONCAT(masked_col, '')")->formatText(),
            FormulaColumn::make('f_nested', 'Nested')->expression('f_from_sensitive + 1'),
            FormulaColumn::make('f_broken', 'Broken')->expression('amount_cents + ('),
            FormulaColumn::make('f_col_allow_no_profile', 'Col Allow Only')
                ->expression('amount_cents * 3')
                ->exportRedaction(RedactionStrategy::Allow),
            FormulaColumn::make('f_custom_override', 'Custom Override')
                ->expression('non_exportable_col * 2')
                ->formatNumber(decimals: 0),
        ];
    }

    public function export(): ?ExportConfig
    {
        $gov = ExportGovernanceConfig::make()
            ->redactionProfiles([
                ExportRedactionProfile::make('restricted')
                    ->authorize(true)
                    ->column('amount_cents', RedactionStrategy::Hash)
                    ->column('plain_num', RedactionStrategy::Hash)
                    ->column('f_custom_override', static fn (mixed $raw, mixed $row): string => 'CUSTOM_FORMULA:'.$row->order_number),
                ExportRedactionProfile::make('sensitive_allowed')
                    ->authorize(true)
                    ->column('amount_cents', RedactionStrategy::Allow)
                    ->column('plain_num', RedactionStrategy::Hash)
                    ->column('f_from_sensitive', RedactionStrategy::Allow)
                    ->column('f_from_non_allow', RedactionStrategy::Allow)
                    ->column('f_from_masked', RedactionStrategy::Allow),
                ExportRedactionProfile::make('masked_formula')
                    ->authorize(true)
                    ->column('amount_cents', RedactionStrategy::Mask)
                    ->column('f_from_sensitive', RedactionStrategy::Mask),
            ])
            ->resolveRedactionProfile(static fn (Request $req): string => (string) ($req->user()?->role ?? 'restricted'));

        if (self::$approvalMode === 'unmasked_sensitive') {
            $gov->approval(ExportApprovalConfig::make()->whenUnmaskedSensitiveColumns(true)->authorizeApprover(true));
        } elseif (self::$approvalMode === 'any_sensitive') {
            $gov->approval(ExportApprovalConfig::make()->whenSensitiveColumns(true)->authorizeApprover(true));
        }

        return ExportConfig::make()
            ->formats(['csv'])
            ->governance($gov);
    }
}

final class DlpScheduledOrdersTable extends AbstractTable
{
    public static string $profileMode = 'standard';

    public static bool $requireApproval = false;

    public static int $quotaMaxRows = 10;

    public static string $auditStore = 'database';

    public static function reset(): void
    {
        self::$profileMode = 'standard';
        self::$requireApproval = false;
        self::$quotaMaxRows = 10;
        self::$auditStore = 'database';
    }

    public function name(): string
    {
        return 'dlp_sched_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            BadgeColumn::make('status'),
            TextColumn::make('notes')->sensitive('pii'),
            TextColumn::make('internal_secret')->component(MaskedTextCell::make()),
            FormulaColumn::make('f_leaky', 'Leaky Formula')->expression("CONCAT(notes, '')")->formatText(),
        ];
    }

    public function export(): ?ExportConfig
    {
        $gov = ExportGovernanceConfig::make()
            ->redactionProfiles([
                ExportRedactionProfile::make('standard')
                    ->authorize(true)
                    ->column('notes', RedactionStrategy::StaticPlaceholder),
                ExportRedactionProfile::make('strict_no_notes')
                    ->authorize(true)
                    ->column('notes', RedactionStrategy::Omit),
            ])
            ->resolveRedactionProfile(static function (): string {
                if (self::$profileMode === 'fail') {
                    throw new \RuntimeException('Profile resolver failed.');
                }

                return self::$profileMode;
            })
            ->quota(ExportQuotaConfig::make()->perActor(maxRowsPerHour: self::$quotaMaxRows))
            ->audit(enabled: true, store: self::$auditStore);

        if (self::$requireApproval) {
            $gov->approval(ExportApprovalConfig::make()->whenSensitiveColumns(true)->authorizeApprover(true));
        }

        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->governance($gov)
            ->selfServiceSchedules(
                ScheduledReportConfig::make()
                    ->authorize(true)
                    ->channels(['mail'])
                    ->disk('exports_disk')
                    ->path('dlp-sched')
                    ->allowRunNow(true),
            );
    }
}
