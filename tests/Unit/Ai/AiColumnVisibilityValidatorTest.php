<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryProposal;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Columns\ColumnSet;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiColumnVisibilityValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_dtos_omit_new_fields_when_empty_and_preserve_ui_patch_across_caching(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->columnVisibility(true);
        $request = Request::create('/orders/ai/query', 'POST');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        $reqWithoutUi = new AiQueryRequest('orders', 'paid', $schema, [], 'merge', 512);
        $this->assertArrayNotHasKey('current_ui_state', $reqWithoutUi->toArray());

        $reqWithUi = new AiQueryRequest('orders', 'hide notes', $schema, [], 'merge', 512, ['column_visibility' => ['notes' => true]]);
        $this->assertSame(['column_visibility' => ['notes' => true]], $reqWithUi->toArray()['current_ui_state']);

        $respWithoutUi = new AiQueryDriverResponse([], 'ok');
        $this->assertArrayNotHasKey('ui_patch', $respWithoutUi->toArray());

        $respWithUi = new AiQueryDriverResponse([], 'ok', uiPatch: ['hide_columns' => ['notes']]);
        $this->assertSame(['hide_columns' => ['notes']], $respWithUi->toArray()['ui_patch']);

        $state = new TableQueryState(now: '2026-12-09T00:00:00Z', timezone: 'UTC');
        $proposalNoUi = new AiQueryProposal('id-1', $state, ['search' => 'abc'], [], 'ok', 0.9, [], [], false, $schema->schemaHash);
        $this->assertArrayNotHasKey('ui_patch', $proposalNoUi->toArray());

        $proposalWithUi = new AiQueryProposal('id-2', $state, [], [], 'ok', 0.9, [], [], false, $schema->schemaHash, uiPatch: ['hide_columns' => ['notes']]);
        $this->assertSame(['hide_columns' => ['notes']], $proposalWithUi->toArray()['ui_patch']);
        $cachedCopy = $proposalWithUi->withCached(true);
        $this->assertTrue($cachedCopy->cached);
        $this->assertSame(['hide_columns' => ['notes']], $cachedCopy->uiPatch);
        $this->assertSame(['hide_columns' => ['notes']], $cachedCopy->toArray()['ui_patch']);
    }

    public function test_strips_driver_ui_patch_when_disabled_at_either_gate(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $defaultAi = AiConfig::make()->query(true); // columnVisibility = false
        $request = Request::create('/orders/ai/query', 'POST');

        $schemaDisabled = (new AiSchemaSanitizer)->buildSchema($table, $config, $defaultAi, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        // Pure UI patch when disabled -> stripped to dropped_fields and throws emptyProposal.
        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $defaultAi,
                schema: $schemaDisabled,
                response: new AiQueryDriverResponse(
                    proposedState: [],
                    explanation: 'Hide notes',
                    uiPatch: ['hide_columns' => ['notes']],
                ),
                currentState: [],
                mergeMode: 'merge',
                request: $request,
            );
            $this->fail('Expected AiProposalException::emptyProposal when ui_patch is stripped while disabled.');
        } catch (AiProposalException $e) {
            $this->assertSame('ai_proposal_empty', $e->errorCode);
            $this->assertContains('ui_patch', $e->droppedFields);
        }

        // Combined query + ui_patch when TableConfig disables columnVisibility -> query survives, ui_patch stripped.
        $tableDisabled = $config->allowColumnVisibility(false);
        $aiEnabled = AiConfig::make()->query(true)->columnVisibility(true);
        $schemaTableDisabled = (new AiSchemaSanitizer)->buildSchema($table, $tableDisabled, $aiEnabled, $request);

        $proposal = $validator->validate(
            table: $table,
            config: $tableDisabled,
            aiConfig: $aiEnabled,
            schema: $schemaTableDisabled,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'paid']],
                explanation: 'Paid orders and hide notes',
                uiPatch: ['hide_columns' => ['notes']],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([], $proposal->uiPatch);
        $this->assertArrayNotHasKey('ui_patch', $proposal->toArray());
        $this->assertContains('ui_patch', $proposal->droppedFields);
        $this->assertSame('paid', $proposal->validatedState->filters['status']);
    }

    public function test_validates_ui_patch_rejects_non_toggleable_hidden_sensitive_and_prototype_pollution_and_builds_chips(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->columnVisibility(true)->excludeColumns(['excluded_col']);
        $request = Request::create('/orders/ai/query', 'POST');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Show currency and hide notes.',
                uiPatch: [
                    '__proto__' => ['polluted' => true],
                    'unknown_key' => 'ignored',
                    'show_columns' => ['currency', 'currency', 'order_number', 'internal_secret', 'hidden_col', 'excluded_col', '__proto__'],
                    'hide_columns' => ['notes', 'order_number', 'internal_secret', 'unknown_col', 'constructor'],
                ],
            ),
            currentState: ['filters' => ['status' => 'paid']],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([], $proposal->patch);
        $this->assertSame([
            'show_columns' => ['currency'],
            'hide_columns' => ['notes'],
        ], $proposal->uiPatch);
        $this->assertSame('paid', $proposal->validatedState->filters['status']);

        foreach ([
            'ui_patch.__proto__',
            'ui_patch.unknown_key',
            'ui_patch.show_columns.order_number',
            'ui_patch.show_columns.internal_secret',
            'ui_patch.show_columns.hidden_col',
            'ui_patch.show_columns.excluded_col',
            'ui_patch.show_columns.__proto__',
            'ui_patch.hide_columns.order_number',
            'ui_patch.hide_columns.internal_secret',
            'ui_patch.hide_columns.unknown_col',
            'ui_patch.hide_columns.constructor',
        ] as $expectedDropped) {
            $this->assertContains($expectedDropped, $proposal->droppedFields);
        }

        $this->assertSame([
            ['type' => 'show_column', 'key' => 'currency', 'label' => 'Show', 'value_label' => 'Currency'],
            ['type' => 'hide_column', 'key' => 'notes', 'label' => 'Hide', 'value_label' => 'Notes'],
        ], $proposal->appliedChips);
    }

    public function test_resolves_conflicts_and_formats_column_set_and_visible_columns_chips(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->columnVisibility(true)->excludeColumns(['excluded_col']);
        $request = Request::create('/orders/ai/query', 'POST');

        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        // 1. column_set beats visible_columns; show_columns beats hide_columns; column_set composes with show_columns/hide_columns.
        $setProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Switch to Finance and tweak columns.',
                uiPatch: [
                    'visible_columns' => ['order_number', 'status'],
                    'column_set' => 'finance',
                    'show_columns' => ['notes'],
                    'hide_columns' => ['notes', 'currency'],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([
            'column_set' => 'finance',
            'show_columns' => ['notes'],
            'hide_columns' => ['currency'],
        ], $setProposal->uiPatch);
        $this->assertContains('ui_patch.visible_columns', $setProposal->droppedFields);
        $this->assertContains('ui_patch.hide_columns.notes', $setProposal->droppedFields);
        $this->assertSame([
            ['type' => 'column_set', 'key' => 'finance', 'label' => 'Column Set', 'value_label' => 'Finance'],
            ['type' => 'show_column', 'key' => 'notes', 'label' => 'Show', 'value_label' => 'Notes'],
            ['type' => 'hide_column', 'key' => 'currency', 'label' => 'Hide', 'value_label' => 'Currency'],
        ], $setProposal->appliedChips);

        // 1b. When hide_columns only contains the key in show_columns, hide_columns is completely omitted and visible_columns: null is ignored silently.
        $conflictOnlyProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['filters' => ['status' => 'paid']],
                explanation: 'Filter paid and show notes.',
                uiPatch: [
                    'column_set' => 'finance',
                    'visible_columns' => null,
                    'show_columns' => ['notes'],
                    'hide_columns' => ['notes'],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame(['column_set' => 'finance', 'show_columns' => ['notes']], $conflictOnlyProposal->uiPatch);
        $this->assertSame(['ui_patch.hide_columns.notes'], $conflictOnlyProposal->droppedFields);
        $this->assertSame(['filter:status', 'column_set:finance', 'show_column:notes'], array_map(
            static fn (array $chip): string => "{$chip['type']}:{$chip['key']}",
            $conflictOnlyProposal->appliedChips,
        ));

        // 2. visible_columns with > 4 columns truncates chip value_label with +N and strips unauthorized/hidden keys.
        $visibleProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: [],
                explanation: 'Show specific 5 columns.',
                uiPatch: [
                    'column_set' => null,
                    'visible_columns' => ['order_number', 'status', 'currency', 'notes', 'amount_cents', 'internal_secret'],
                ],
            ),
            currentState: [],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([
            'visible_columns' => ['order_number', 'status', 'currency', 'notes', 'amount_cents'],
        ], $visibleProposal->uiPatch);
        $this->assertContains('ui_patch.visible_columns.internal_secret', $visibleProposal->droppedFields);
        $this->assertSame([
            [
                'type' => 'visible_columns',
                'key' => 'visible_columns',
                'label' => 'Visible Columns',
                'value_label' => 'Order #, Status, Currency, Notes +1',
            ],
        ], $visibleProposal->appliedChips);
    }

    public function test_enforces_minimum_one_visible_column_guard_and_survives_combined_query_drop(): void
    {
        // Table where ALL columns are toggleable (no toggleable(false) anchor).
        $allToggleableTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config->guardrails(static fn ($g) => $g->maxSearchTerms(2));
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::make()->columns(['status']);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status', 'Status'),
                    TextColumn::make('notes', 'Notes'),
                    TextColumn::make('currency', 'Currency')->hiddenByDefault(true),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['paid' => 'Paid']),
                ];
            }
        };

        $config = $allToggleableTable->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->columnVisibility(true);
        $request = Request::create('/orders/ai/query', 'POST');
        $schema = (new AiSchemaSanitizer)->buildSchema($allToggleableTable, $config, $aiConfig, $request);
        /** @var AiQueryProposalValidator $validator */
        $validator = $this->app->make(AiQueryProposalValidator::class);

        // Hiding remaining visible columns (given currentUiState already hid 'notes') -> drops hide_columns & throws emptyProposal.
        try {
            $validator->validate(
                table: $allToggleableTable,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiQueryDriverResponse(
                    proposedState: [],
                    explanation: 'Hide status',
                    uiPatch: ['hide_columns' => ['status']],
                ),
                currentState: [],
                mergeMode: 'merge',
                request: $request,
                currentUiState: ['column_visibility' => ['status' => true, 'notes' => false, 'currency' => false]],
            );
            $this->fail('Expected AiProposalException when all visible columns would be hidden.');
        } catch (AiProposalException $e) {
            $this->assertSame('ai_proposal_empty', $e->errorCode);
            $this->assertContains('ui_patch.hide_columns', $e->droppedFields);
            $this->assertContains('At least one column must remain visible.', $e->ambiguities);
        }

        // Combined proposal where all query fields fail strict validation ('search' > 2 terms) MUST still return valid ui_patch!
        $combined = $validator->validate(
            table: $allToggleableTable,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiQueryDriverResponse(
                proposedState: ['search' => 'one two three four'],
                explanation: 'Search too long and hide notes',
                uiPatch: ['hide_columns' => ['notes']],
            ),
            currentState: ['filters' => ['status' => 'paid']],
            mergeMode: 'merge',
            request: $request,
        );

        $this->assertSame([], $combined->patch);
        $this->assertSame(['hide_columns' => ['notes']], $combined->uiPatch);
        $this->assertContains('search', $combined->droppedFields);
        $this->assertSame('paid', $combined->validatedState->filters['status']);
        $this->assertSame('Hide', $combined->appliedChips[0]['label']);
        $this->assertSame('Notes', $combined->appliedChips[0]['value_label']);
    }

    private function makeTable(): AbstractTable
    {
        return new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->toggleable(false),
                    TextColumn::make('status', 'Status'),
                    TextColumn::make('currency', 'Currency')->hiddenByDefault(true),
                    TextColumn::make('notes', 'Notes'),
                    MoneyColumn::make('amount_cents', 'Amount'),
                    TextColumn::make('internal_secret', 'Secret')->component(MaskedTextCell::make()),
                    TextColumn::make('hidden_col', 'Hidden')->visible(false),
                    TextColumn::make('excluded_col', 'Excluded'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
                ];
            }

            public function columnSets(): array
            {
                return [
                    ColumnSet::make('finance', 'Finance', ['order_number', 'currency', 'amount_cents']),
                    ColumnSet::make('hidden_set', 'Hidden', ['order_number', 'notes'])->visible(false),
                ];
            }
        };
    }
}
