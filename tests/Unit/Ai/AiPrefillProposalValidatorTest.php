<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Alerts\AlertConfig;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiPrefillProposalValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_disabled_prefill_keeps_identical_schema_hash_and_json_schema_and_drops_proposed_prefill(): void
    {
        $table = $this->makeExportTable();
        $config = $table->resolveConfig();
        $defaultAi = AiConfig::make()->query(true);
        $request = Request::create('/orders/ai/query', 'POST');

        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $defaultAi, $request);

        $this->assertNull($schema->exportPrefillSchema);
        $this->assertNull($schema->schedulePrefillSchema);
        $this->assertNull($schema->alertPrefillSchema);

        $jsonSchema = $schema->toOutputJsonSchema();
        $this->assertSame(['explanation', 'proposed_state', 'confidence', 'ambiguities'], array_keys($jsonSchema['properties']));

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $defaultAi,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'paid']],
                explanation: 'Paid orders.',
                proposedPrefill: [
                    'kind' => 'export',
                    'format' => 'xlsx',
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertNull($proposal->prefill);
        $this->assertArrayNotHasKey('prefill', $proposal->toArray());
        $this->assertContains('prefill.export', $proposal->droppedFields);
    }

    public function test_validates_export_prefill_feat11_layout_feat01_redaction_and_dlp_reason_stripping(): void
    {
        $table = $this->makeExportTable(withFeat11: true, withFeat01Governance: true);
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()
            ->query(true)
            ->exportPrefill(true)
            ->excludeColumns(['internal_cost']);

        $request = Request::create('/orders/ai/query', 'POST');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 10, 'role' => 'analyst']));

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        $this->assertNotNull($schema->exportPrefillSchema);
        $this->assertFalse($schema->exportPrefillSchema['requires_human_reason'] ? false : false);
        $this->assertTrue($schema->exportPrefillSchema['requires_human_reason']);
        $this->assertArrayNotHasKey('reason', $schema->exportPrefillSchema);
        $this->assertArrayNotHasKey('reason_code', $schema->exportPrefillSchema);
        $this->assertArrayNotHasKey('reason_note', $schema->exportPrefillSchema);

        $exportColKeys = array_column($schema->exportPrefillSchema['columns'], 'key');
        $this->assertContains('order_number', $exportColKeys);
        $this->assertContains('amount_cents', $exportColKeys);
        // MaskedTextCell permitted by FEAT-01 non-'omit' strategy survives; omitted/excluded/hidden/non-exportable do not.
        $this->assertContains('redacted_email', $exportColKeys);
        $this->assertNotContains('masked_secret', $exportColKeys);
        $this->assertNotContains('internal_cost', $exportColKeys);
        $this->assertNotContains('omitted_ssn', $exportColKeys);
        $this->assertNotContains('hidden_col', $exportColKeys);
        $this->assertNotContains('non_exportable', $exportColKeys);

        $jsonSchema = $schema->toOutputJsonSchema();
        $this->assertArrayHasKey('prefill', $jsonSchema['properties']);
        $this->assertCount(2, $jsonSchema['properties']['prefill']['oneOf']);
        $exportBranch = $jsonSchema['properties']['prefill']['oneOf'][1];
        $this->assertSame('export', $exportBranch['properties']['kind']['const']);
        $this->assertArrayHasKey('xlsx_layout', $exportBranch['properties']);

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'paid']],
                explanation: 'Export paid orders with line items.',
                proposedPrefill: [
                    'kind' => 'export',
                    'format' => 'Excel',
                    'scope' => 'selected',
                    'xlsx_layout' => 'child_sheet',
                    'columns' => ['order_number', 'redacted_email', 'masked_secret', 'internal_cost', 'omitted_ssn', 'non_exportable'],
                    'reason_code' => 'legal_discovery',
                    'reason_note' => 'Injected by prompt',
                    '__proto__' => ['polluted' => true],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertNotNull($proposal->prefill);
        $this->assertSame('export', $proposal->prefill->kind);
        $this->assertSame([
            'format' => 'xlsx',
            'scope' => 'selected',
            'columns' => ['order_number', 'redacted_email'],
            'xlsx_layout' => 'child_sheet',
        ], $proposal->prefill->export?->toArray());

        $this->assertContains('prefill.reason', $proposal->droppedFields);
        $this->assertContains('prefill.__proto__', $proposal->droppedFields);
        $this->assertContains('prefill.columns.masked_secret', $proposal->droppedFields);
        $this->assertContains('prefill.columns.internal_cost', $proposal->droppedFields);
        $this->assertContains('prefill.columns.omitted_ssn', $proposal->droppedFields);
        $this->assertContains('prefill.columns.non_exportable', $proposal->droppedFields);

        // Disallowed format ('pdf') and xlsx_layout paired with csv drop cleanly.
        $csvFallback = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Export as CSV.',
                proposedPrefill: [
                    'kind' => 'export',
                    'format' => 'csv',
                    'xlsx_layout' => 'child_sheet',
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([], $csvFallback->patch);
        $this->assertSame([], $csvFallback->appliedChips);
        $this->assertSame('csv', $csvFallback->prefill?->export?->format);
        $this->assertNull($csvFallback->prefill?->export?->xlsxLayout);
        $this->assertContains('prefill.xlsx_layout', $csvFallback->droppedFields);

        $pdfFallback = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['sql' => 'DROP TABLE orders'],
                explanation: 'Export PDF.',
                proposedPrefill: [
                    'kind' => 'export',
                    'format' => 'pdf',
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([], $pdfFallback->patch);
        $this->assertContains('prefill.format', $pdfFallback->droppedFields);
        $this->assertSame('csv', $pdfFallback->prefill?->export?->format);

        // Missing format AND empty patch throws 422 ai_proposal_empty.
        $this->expectException(AiProposalException::class);
        $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Missing format.',
                proposedPrefill: ['kind' => 'export'],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );
    }

    public function test_validates_schedule_prefill_cadence_floors_cron_rejection_and_recipient_policies(): void
    {
        config()->set('tabula.scheduled_reports.driver', 'database');

        $selfOnlyTable = $this->makeScheduleTable(allowTeamRecipients: false, minIntervalMinutes: 1440, allowCustomTime: false);
        $teamTable = $this->makeScheduleTable(
            allowTeamRecipients: true,
            allowedDomains: ['acme.com'],
            maxRecipients: 2,
            minIntervalMinutes: 60,
            allowCustomTime: true,
        );

        $aiConfig = AiConfig::make()->query(false)->schedulePrefill(true);
        $request = Request::create('/orders/ai/query', 'POST');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'admin']));

        $sanitizer = new AiSchemaSanitizer;
        $selfSchema = $sanitizer->buildSchema($selfOnlyTable, $selfOnlyTable->resolveConfig(), $aiConfig, $request);
        $teamSchema = $sanitizer->buildSchema($teamTable, $teamTable->resolveConfig(), $aiConfig, $request);

        // When allow_team_recipients === false, recipients is omitted from JSON schema.
        $selfJson = $selfSchema->toOutputJsonSchema();
        $this->assertArrayNotHasKey('recipients', $selfJson['properties']['prefill']['oneOf'][1]['properties']);
        $this->assertNotContains('hourly', $selfSchema->schedulePrefillSchema['presets']);

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        // Self-only table drops query patch (query=false), raw cron, sub-floor preset, custom hour/min, invalid tz, external emails.
        $selfProposal = $validator->validate(
            table: $selfOnlyTable,
            config: $selfOnlyTable->resolveConfig(),
            aiConfig: $aiConfig,
            schema: $selfSchema,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'paid']],
                explanation: 'Schedule report.',
                proposedPrefill: [
                    'kind' => 'schedule',
                    'name' => "  Weekly\x00 Report  ",
                    'format' => 'xlsx',
                    'cron_expression' => '* * * * *',
                    'cadence' => ['preset' => 'hourly', 'hour' => 14, 'minute' => 30, 'cron' => '0 * * * *'],
                    'timezone' => 'Mars/Olympus',
                    'channel' => 'mail',
                    'recipients' => ['attacker@evil.test', 'admin@acme.com'],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([], $selfProposal->patch);
        $this->assertContains('filters.status', $selfProposal->droppedFields);
        $this->assertContains('prefill.cron', $selfProposal->droppedFields);
        $this->assertContains('prefill.cadence.preset', $selfProposal->droppedFields);
        $this->assertContains('prefill.cadence.hour', $selfProposal->droppedFields);
        $this->assertContains('prefill.cadence.minute', $selfProposal->droppedFields);
        $this->assertContains('prefill.timezone', $selfProposal->droppedFields);
        $this->assertContains('prefill.recipients', $selfProposal->droppedFields);

        $schedule = $selfProposal->prefill?->schedule;
        $this->assertNotNull($schedule);
        $this->assertSame('Weekly Report', $schedule->name);
        $this->assertSame(['preset' => 'daily', 'hour' => 0, 'minute' => 0], $schedule->cadence);
        $this->assertSame('UTC', $schedule->timezone);
        $this->assertSame(['self'], $schedule->recipients);

        // Team-recipient table clamps day_of_month > 28, filters domains, blocks raw webhook URLs, and enforces maxRecipients=2.
        $teamProposal = $validator->validate(
            table: $teamTable,
            config: $teamTable->resolveConfig(),
            aiConfig: $aiConfig,
            schema: $teamSchema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Monthly team schedule.',
                proposedPrefill: [
                    'kind' => 'schedule',
                    'format' => 'xlsx',
                    'cadence' => ['preset' => 'monthly', 'day_of_month' => 31, 'hour' => 9, 'minute' => 15],
                    'timezone' => 'Europe/London',
                    'channel' => 'mail',
                    'recipients' => [
                        'finance@acme.com',
                        'leak@gmail.com',
                        'https://evil.test/webhook',
                        'ops@acme.com',
                        'cfo@acme.com',
                    ],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $teamSchedule = $teamProposal->prefill?->schedule;
        $this->assertNotNull($teamSchedule);
        $this->assertSame(28, $teamSchedule->cadence['day_of_month']);
        $this->assertSame('Europe/London', $teamSchedule->timezone);
        $this->assertSame(['finance@acme.com', 'ops@acme.com'], $teamSchedule->recipients);
        $this->assertContains('prefill.recipients', $teamProposal->droppedFields);

        // Slack select_targets channel accepts allowlisted target keys and rejects unknown targets & URLs.
        $slackProposal = $validator->validate(
            table: $teamTable,
            config: $teamTable->resolveConfig(),
            aiConfig: $aiConfig,
            schema: $teamSchema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Slack schedule.',
                proposedPrefill: [
                    'kind' => 'schedule',
                    'format' => 'csv',
                    'cadence' => ['preset' => 'weekly', 'day_of_week' => 1, 'hour' => 8, 'minute' => 0],
                    'channel' => 'slack',
                    'recipients' => ['https://hooks.slack.com/services/secret', 'random-channel', 'finance-alerts'],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame('slack', $slackProposal->prefill?->schedule?->channel);
        $this->assertSame(['finance-alerts'], $slackProposal->prefill?->schedule?->recipients);
        $this->assertContains('prefill.recipients', $slackProposal->droppedFields);
    }

    public function test_validates_alert_prefill_metrics_operators_cooldowns_and_currency_divisor_chips(): void
    {
        config()->set('tabula.alerts.driver', 'database');

        $table = $this->makeAlertTable(allowDelta: false, allowRecovery: false, minCooldown: 15);
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->alertPrefill(true);
        $request = Request::create('/orders/ai/query', 'POST');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'admin']));

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        $this->assertNotNull($schema->alertPrefillSchema);
        $this->assertStringContainsString(
            'multiply USD amounts by 100',
            (string) $schema->alertPrefillSchema['metrics'][1]['threshold_unit_hint'],
        );

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'pending']],
                explanation: 'Alert when overdue orders exceed $25,000.',
                proposedPrefill: [
                    'kind' => 'alert',
                    'name' => 'Overdue Orders > $25,000',
                    'condition' => [
                        'metric' => 'sum:amount_cents',
                        'operator' => '>',
                        'threshold' => 2500000,
                        'only_on_state_change' => true,
                        'notify_on_recovery' => true,
                        'cooldown_minutes' => 5,
                    ],
                    'cadence' => ['preset' => 'hourly', 'minute' => 0],
                    'timezone' => 'UTC',
                    'channel' => 'mail',
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $alert = $proposal->prefill?->alert;
        $this->assertNotNull($alert);
        $this->assertSame('gt', $alert->condition['operator']);
        $this->assertSame(2500000, $alert->condition['threshold']);
        $this->assertFalse($alert->condition['notify_on_recovery']);
        $this->assertSame(15, $alert->condition['cooldown_minutes']);
        $this->assertContains('prefill.condition.notify_on_recovery', $proposal->droppedFields);
        $this->assertSame('Total order amount > $25,000.00', $proposal->prefill?->chips[0]['value_label']);

        // Disallowed delta operator is rejected cleanly.
        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiQueryDriverResponse(
                    proposedState: [],
                    explanation: 'Delta alert.',
                    proposedPrefill: [
                        'kind' => 'alert',
                        'condition' => [
                            'metric' => 'row_count',
                            'operator' => 'delta_pct_gt',
                            'threshold' => 20,
                        ],
                        'cadence' => ['preset' => 'hourly', 'minute' => 0],
                    ],
                ),
                currentState: [],
                mergeMode: 'merge',
                request: $request,
            );
            $this->fail('Expected AiProposalException when delta operator is disallowed.');
        } catch (AiProposalException $e) {
            $this->assertSame('ai_proposal_empty', $e->errorCode);
            $this->assertContains('prefill.condition.operator', $e->droppedFields);
        }

        // Undeclared SQL-like metric is rejected cleanly.
        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiQueryDriverResponse(
                    proposedState: [],
                    explanation: 'SQL metric.',
                    proposedPrefill: [
                        'kind' => 'alert',
                        'condition' => [
                            'metric' => 'SUM(secret_column)',
                            'operator' => 'gt',
                            'threshold' => 10,
                        ],
                        'cadence' => ['preset' => 'hourly', 'minute' => 0],
                    ],
                ),
                currentState: [],
                mergeMode: 'merge',
                request: $request,
            );
            $this->fail('Expected AiProposalException for undeclared metric.');
        } catch (AiProposalException $e) {
            $this->assertSame('ai_proposal_empty', $e->errorCode);
            $this->assertContains('prefill.condition.metric', $e->droppedFields);
        }
    }

    public function test_intent_filtering_iterative_strip_to_empty_patch_and_export_unmasked_cell(): void
    {
        config()->set('tabula.scheduled_reports.driver', 'database');

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('unmasked_ok')->component(MaskedTextCell::make()->exportUnmasked(true)),
                    TextColumn::make('masked_blocked')->component(MaskedTextCell::make()->exportUnmasked(false)),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['paid' => 'Paid']),
                ];
            }

            public function export(): ?ExportConfig
            {
                return ExportConfig::make()
                    ->formats(['csv', 'xlsx'])
                    ->allowScopeSelection(false)
                    ->allowColumnSelection(false);
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->exportPrefill(true);
        $request = Request::create('/orders/ai/query', 'POST');

        $sanitizer = new AiSchemaSanitizer;
        $exportIntentSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $request, 'export');
        $queryIntentSchema = $sanitizer->buildSchema($table, $config, $aiConfig, $request, 'query');

        $this->assertNotNull($exportIntentSchema->exportPrefillSchema);
        $this->assertNull($queryIntentSchema->exportPrefillSchema);

        $colKeys = array_column($exportIntentSchema->exportPrefillSchema['columns'], 'key');
        $this->assertContains('unmasked_ok', $colKeys);
        $this->assertNotContains('masked_blocked', $colKeys);

        // When allow_column_selection is false, columns property is omitted from JSON schema.
        $exportJson = $exportIntentSchema->toOutputJsonSchema();
        $this->assertArrayNotHasKey('columns', $exportJson['properties']['prefill']['oneOf'][1]['properties']);

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        // If all proposedState fields fail TableRequestValidator (e.g. invalid select filter value)
        // while proposedPrefill is valid, validateIteratively preserves the valid prefill with empty patch.
        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $exportIntentSchema,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'NONEXISTENT_OPTION']],
                explanation: 'Export CSV.',
                proposedPrefill: [
                    'kind' => 'export',
                    'format' => 'csv',
                    'scope' => 'selected',
                    'columns' => ['order_number', 'unmasked_ok'],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
            intent: 'export',
        );

        $this->assertSame([], $proposal->patch);
        $this->assertSame([], $proposal->appliedChips);
        $this->assertNotNull($proposal->prefill);
        $this->assertSame('filtered', $proposal->prefill->export?->scope);
        $this->assertNull($proposal->prefill->export?->columns);
        $this->assertContains('filters.status', $proposal->droppedFields);
        $this->assertContains('prefill.scope', $proposal->droppedFields);
        $this->assertContains('prefill.columns', $proposal->droppedFields);

        // Mismatched prefill kind under targeted intent is dropped.
        $this->expectException(AiProposalException::class);
        $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $exportIntentSchema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Mismatched intent.',
                proposedPrefill: ['kind' => 'schedule', 'format' => 'csv', 'cadence' => ['preset' => 'daily', 'minute' => 0]],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
            intent: 'export',
        );
    }

    public function test_drops_external_emails_when_allow_team_recipients_is_true_and_allowed_domains_is_empty(): void
    {
        config()->set('tabula.scheduled_reports.driver', 'database');

        $table = $this->makeScheduleTable(
            allowTeamRecipients: true,
            allowedDomains: [],
            maxRecipients: 5,
            minIntervalMinutes: 60,
            allowCustomTime: true,
        );

        $aiConfig = AiConfig::make()->query(false)->schedulePrefill(true);
        $request = Request::create('/orders/ai/query', 'POST');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'admin']));

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $table->resolveConfig(), $aiConfig, $request);

        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $table->resolveConfig(),
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Weekly schedule.',
                proposedPrefill: [
                    'kind' => 'schedule',
                    'format' => 'xlsx',
                    'cadence' => ['preset' => 'weekly', 'day_of_week' => 1, 'hour' => 8, 'minute' => 0],
                    'timezone' => 'UTC',
                    'channel' => 'mail',
                    'recipients' => ['attacker@evil.test', 'teammate@company.com'],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $schedule = $proposal->prefill?->schedule;
        $this->assertNotNull($schedule);
        $this->assertSame(['self'], $schedule->recipients);
        $this->assertContains('prefill.recipients', $proposal->droppedFields);

        // 'self' survives while external emails are dropped when allowedRecipientDomains is empty.
        $mixedProposal = $validator->validate(
            table: $table,
            config: $table->resolveConfig(),
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Weekly schedule.',
                proposedPrefill: [
                    'kind' => 'schedule',
                    'format' => 'csv',
                    'cadence' => ['preset' => 'daily', 'hour' => 9, 'minute' => 0],
                    'timezone' => 'UTC',
                    'channel' => 'mail',
                    'recipients' => ['self', 'attacker@evil.test'],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame(['self'], $mixedProposal->prefill?->schedule?->recipients);
        $this->assertContains('prefill.recipients', $mixedProposal->droppedFields);

        // Slack select_targets still works with empty allowedRecipientDomains while rejecting emails.
        $slackProposal = $validator->validate(
            table: $table,
            config: $table->resolveConfig(),
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Slack schedule.',
                proposedPrefill: [
                    'kind' => 'schedule',
                    'format' => 'csv',
                    'cadence' => ['preset' => 'daily', 'hour' => 9, 'minute' => 0],
                    'timezone' => 'UTC',
                    'channel' => 'slack',
                    'recipients' => ['finance-alerts', 'attacker@evil.test'],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame(['finance-alerts'], $slackProposal->prefill?->schedule?->recipients);
        $this->assertContains('prefill.recipients', $slackProposal->droppedFields);
    }

    private function makeExportTable(bool $withFeat11 = false, bool $withFeat01Governance = false): AbstractTable
    {
        return new class($withFeat11, $withFeat01Governance) extends AbstractTable
        {
            public function __construct(
                private readonly bool $withFeat11,
                private readonly bool $withFeat01Governance,
            ) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    MoneyColumn::make('amount_cents', 'Amount'),
                    TextColumn::make('masked_secret', 'Secret')->component(MaskedTextCell::make()),
                    TextColumn::make('redacted_email', 'Email')->component(MaskedTextCell::make()),
                    TextColumn::make('internal_cost', 'Cost'),
                    TextColumn::make('omitted_ssn', 'SSN'),
                    TextColumn::make('hidden_col', 'Hidden')->visible(false),
                    TextColumn::make('non_exportable', 'UI Only')->exportable(false),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                ];
            }

            public function export(): ?ExportConfig
            {
                return StubValidatorExportConfig::make()
                    ->withFeat11($this->withFeat11)
                    ->withFeat01($this->withFeat01Governance)
                    ->formats(['csv', 'xlsx'])
                    ->allowColumnSelection(true)
                    ->allowScopeSelection(true);
            }
        };
    }

    /**
     * @param  list<string>  $allowedDomains
     */
    private function makeScheduleTable(
        bool $allowTeamRecipients,
        array $allowedDomains = [],
        int $maxRecipients = 5,
        int $minIntervalMinutes = 60,
        bool $allowCustomTime = true,
    ): AbstractTable {
        return new class($allowTeamRecipients, $allowedDomains, $maxRecipients, $minIntervalMinutes, $allowCustomTime) extends AbstractTable
        {
            /** @param list<string> $allowedDomains */
            public function __construct(
                private readonly bool $allowTeamRecipients,
                private readonly array $allowedDomains,
                private readonly int $maxRecipients,
                private readonly int $minIntervalMinutes,
                private readonly bool $allowCustomTime,
            ) {}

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

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                ];
            }

            public function export(): ?ExportConfig
            {
                $scheduleConfig = StubValidatorScheduledReportConfig::make()->configureStub(
                    allowTeamRecipients: $this->allowTeamRecipients,
                    allowedDomains: $this->allowedDomains,
                    maxRecipients: $this->maxRecipients,
                    minIntervalMinutes: $this->minIntervalMinutes,
                    allowCustomTime: $this->allowCustomTime,
                );

                return StubValidatorExportConfig::make()
                    ->withScheduleConfig($scheduleConfig)
                    ->formats(['csv', 'xlsx']);
            }
        };
    }

    private function makeAlertTable(bool $allowDelta, bool $allowRecovery, int $minCooldown): AbstractTable
    {
        return new class($allowDelta, $allowRecovery, $minCooldown) extends AbstractTable
        {
            public function __construct(
                private readonly bool $allowDelta,
                private readonly bool $allowRecovery,
                private readonly int $minCooldown,
            ) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    MoneyColumn::make('amount_cents'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                ];
            }

            public function alerts(): ?AlertConfig
            {
                return StubValidatorAlertConfig::make()->configureStub(
                    allowDelta: $this->allowDelta,
                    allowRecovery: $this->allowRecovery,
                    minCooldown: $this->minCooldown,
                );
            }
        };
    }
}

final class StubValidatorScheduledReportConfig extends ScheduledReportConfig
{
    private bool $stubAllowTeamRecipients = false;

    /** @var list<string> */
    private array $stubAllowedDomains = [];

    private int $stubMaxRecipients = 5;

    private int $stubMinIntervalMinutes = 60;

    private bool $stubAllowCustomTime = true;

    /** @param list<string> $allowedDomains */
    public function configureStub(
        bool $allowTeamRecipients,
        array $allowedDomains,
        int $maxRecipients,
        int $minIntervalMinutes,
        bool $allowCustomTime,
    ): self {
        $this->stubAllowTeamRecipients = $allowTeamRecipients;
        $this->stubAllowedDomains = $allowedDomains;
        $this->stubMaxRecipients = $maxRecipients;
        $this->stubMinIntervalMinutes = $minIntervalMinutes;
        $this->stubAllowCustomTime = $allowCustomTime;

        return $this
            ->allowTeamRecipients($allowTeamRecipients)
            ->allowedRecipientDomains($allowedDomains)
            ->maxRecipients($maxRecipients)
            ->minIntervalMinutes($minIntervalMinutes)
            ->allowCustomTime($allowCustomTime);
    }

    /** @return list<string> */
    public function getPresets(): array
    {
        return ['hourly', 'daily', 'weekly', 'monthly'];
    }

    /** @return list<string> */
    public function getEffectivePresets(): array
    {
        return ['hourly', 'daily', 'weekly', 'monthly'];
    }

    public function getMinIntervalMinutes(): int
    {
        return $this->stubMinIntervalMinutes;
    }

    public function getEffectiveMinIntervalMinutes(): int
    {
        return $this->stubMinIntervalMinutes;
    }

    public function allowsCustomTime(): bool
    {
        return $this->stubAllowCustomTime;
    }

    public function allowsColumnSelection(): bool
    {
        return true;
    }

    /** @return list<array<string, mixed>> */
    public function getChannels(): array
    {
        return [
            ['key' => 'mail', 'label' => 'Email', 'target_mode' => 'emails'],
            [
                'key' => 'slack',
                'label' => 'Slack',
                'target_mode' => 'select_targets',
                'targets' => [
                    ['key' => 'finance-alerts', 'label' => '#finance-alerts'],
                ],
            ],
        ];
    }

    public function allowsTeamRecipients(): bool
    {
        return $this->stubAllowTeamRecipients;
    }

    /** @return list<string> */
    public function getAllowedRecipientDomains(): array
    {
        return $this->stubAllowedDomains;
    }

    public function getMaxRecipients(): int
    {
        return $this->stubMaxRecipients;
    }
}

final class StubValidatorAlertConfig extends AlertConfig
{
    private bool $stubAllowDelta = false;

    private bool $stubAllowRecovery = false;

    private int $stubMinCooldown = 15;

    public function configureStub(bool $allowDelta, bool $allowRecovery, int $minCooldown): self
    {
        $this->stubAllowDelta = $allowDelta;
        $this->stubAllowRecovery = $allowRecovery;
        $this->stubMinCooldown = $minCooldown;

        return $this;
    }

    /** @return list<array<string, mixed>> */
    public function resolveMetrics(AbstractTable $table, TableConfig $config, Request $request): array
    {
        return [
            [
                'key' => 'row_count',
                'label' => 'Matching orders',
                'aggregate' => 'count',
                'column' => null,
                'format' => ['type' => 'number'],
            ],
            [
                'key' => 'sum:amount_cents',
                'label' => 'Total order amount',
                'aggregate' => 'sum',
                'column' => 'amount_cents',
                'format' => ['type' => 'money', 'currency' => 'USD', 'divisor' => 100],
            ],
        ];
    }

    /** @return list<string> */
    public function allowedOperators(): array
    {
        return ['gt', 'gte', 'lt', 'lte', 'eq', 'neq', 'delta_gt', 'delta_pct_gt'];
    }

    public function allowsDeltaConditions(): bool
    {
        return $this->stubAllowDelta;
    }

    public function allowsRecoveryNotification(): bool
    {
        return $this->stubAllowRecovery;
    }

    public function getEffectiveMinCooldownMinutes(): int
    {
        return $this->stubMinCooldown;
    }

    public function getEffectiveDefaultCooldownMinutes(): int
    {
        return 60;
    }

    public function getEffectiveMinIntervalMinutes(): int
    {
        return 60;
    }

    /** @return list<string> */
    public function getPresets(): array
    {
        return ['hourly', 'daily', 'weekly'];
    }

    /** @return list<string> */
    public function getEffectivePresets(): array
    {
        return ['hourly', 'daily', 'weekly'];
    }

    /** @return list<string> */
    public function getChannels(): array
    {
        return ['mail'];
    }
}

final class StubValidatorExportConfig extends ExportConfig
{
    private bool $feat11 = false;

    private bool $feat01 = false;

    private ?ScheduledReportConfig $scheduleConfig = null;

    public function withFeat11(bool $enabled = true): self
    {
        $this->feat11 = $enabled;

        return $this;
    }

    public function withFeat01(bool $enabled = true): self
    {
        $this->feat01 = $enabled;

        return $this;
    }

    public function withScheduleConfig(?ScheduledReportConfig $scheduleConfig): self
    {
        $this->scheduleConfig = $scheduleConfig;

        return $this;
    }

    public function getScheduledReportConfig(): ?ScheduledReportConfig
    {
        return $this->scheduleConfig;
    }

    /** @return list<string> */
    public function getAllowedMultiSelectModeValues(): array
    {
        return $this->feat11 ? ['delimited', 'child_sheet'] : ['delimited'];
    }

    /** @return list<array{key: string, label: string}> */
    public function resolveChildSheets(Request $request): array
    {
        return $this->feat11
            ? [['key' => 'items', 'label' => 'Order Items']]
            : [];
    }

    public function toSchema(?Request $request = null, ?array $governanceSchema = null): array
    {
        $schema = parent::toSchema($request, $governanceSchema);

        if ($this->feat11) {
            $schema['xlsx_layouts'] = [
                ['key' => 'delimited', 'label' => 'Delimited cell'],
                ['key' => 'child_sheet', 'label' => 'Separate sheet', 'description' => 'Export related items onto a separate worksheet'],
            ];
            $schema['default_xlsx_layout'] = 'delimited';
        }

        if ($this->feat01) {
            $schema['governance'] = [
                'reason' => [
                    'required' => true,
                    'presets' => [
                        ['code' => 'audit', 'label' => 'Audit'],
                    ],
                ],
                'column_redactions' => [
                    'omitted_ssn' => 'omit',
                    'redacted_email' => 'partial_mask',
                ],
            ];
        }

        return $schema;
    }
}
