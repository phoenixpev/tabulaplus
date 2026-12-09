<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use stdClass;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSavedViewProposalValidator;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiSavedViewDriverResponse;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Drivers\Preferences\DatabasePreferenceStore;
use Tabula\Exceptions\AiProposalException;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\PresetView;
use Tabula\Views\SavedViewData;

final class AiSavedViewProposalValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../../database/migrations/'.$stub;
            $migration->up();
        }

        AiSchemaSanitizer::flushRequestCache();
        DatabasePreferenceStore::flushRequestCache();
    }

    private function makeTable(?callable $configureExtra = null): AbstractTable
    {
        return new class($configureExtra) extends AbstractTable
        {
            /** @var callable|null */
            private $configureExtra;

            public function __construct(?callable $configureExtra = null)
            {
                $this->configureExtra = $configureExtra;
            }

            public function query(): Builder
            {
                return Order::query();
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->preferenceDriver('database')
                    ->allowSavedViews(true, allowShared: true)
                    ->manageLockedViews(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin')
                    ->allowMultiSort(true, maxColumns: 2)
                    ->perPageOptions([10, 25, 50])
                    ->allowColumnVisibility(true)
                    ->allowColumnOrdering(true)
                    ->allowColumnPinning(true)
                    ->allowColumnResizing(true);

                if ($this->configureExtra !== null) {
                    ($this->configureExtra)($config);
                }
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::make()->columns(['order_number'])->maxLength(80);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #')->sortable()->searchable()->toggleable(false),
                    MoneyColumn::make('amount_cents', 'Amount')->sortable(),
                    TextColumn::make('status', 'Status')->sortable(),
                    TextColumn::make('notes', 'Notes')->pinnable(false),
                    TextColumn::make('internal_secret', 'Internal Secret')->component(MaskedTextCell::make())->sortable(),
                    TextColumn::make('margin_notes', 'Margin Notes')->sortable(),
                    TextColumn::make('hidden_col', 'Hidden Col')->visible(false),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'paid' => 'Paid']),
                    SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
                    NumberRangeFilter::make('amount_cents')->min(0)->max(100000),
                    SelectFilter::make('hidden_filter')->options(['x' => 'X'])->visible(false),
                    SelectFilter::make('excluded_filter')->options(['y' => 'Y']),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All'),
                    TableTab::make('paid', 'Paid'),
                    TableTab::make('admin_tab', 'Admin Only')->authorize(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin'),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::make('status', 'Status'),
                ];
            }

            public function presetViews(): array
            {
                return [
                    PresetView::make('high_value', 'High Value')
                        ->group('Finance')
                        ->filters(['status' => 'paid'])
                        ->sort([['column' => 'amount_cents', 'direction' => 'desc']])
                        ->visibleColumns(['order_number', 'amount_cents', 'status']),
                ];
            }
        };
    }

    public function test_validates_create_proposal_with_state_patch_ui_patch_chips_and_wire_objects(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->savedViews(true)->excludeColumns(['margin_notes'])->excludeFilters(['excluded_filter']);
        $request = Request::create('/orders/ai/saved-views', 'POST');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'viewer']));

        $store = new DatabasePreferenceStore;
        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $context = $sanitizer->buildSavedViewContext($table, $config, $aiConfig, $request, $store);

        /** @var AiSavedViewProposalValidator $validator */
        $validator = $this->app->make(AiSavedViewProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiSavedViewDriverResponse(
                operation: 'create',
                name: "  Q4\x00 High-Value Pending  ",
                group: '  Finance  ',
                statePatch: [
                    'filters' => [
                        'status' => 'pending',
                        'amount_cents' => ['min' => 10000],
                    ],
                    'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
                    'per_page' => 25,
                    'group_by' => 'status',
                ],
                uiPatch: [
                    'columns' => [
                        'visible' => ['order_number', 'amount_cents', 'status'],
                        'order' => ['status', 'order_number', 'amount_cents'],
                        'pinned' => ['left' => ['order_number'], 'right' => ['status']],
                        'widths' => ['order_number' => 180],
                    ],
                    'columns_mode' => 'only',
                ],
                explanation: 'Creates Q4 High-Value Pending in Finance.',
                confidence: 0.94,
            ),
            viewContext: $context,
            currentState: ['filters' => ['currency' => 'USD'], 'search' => '', 'per_page' => 10, 'mode' => 'table'],
            currentUiState: ['columns' => ['visible' => ['order_number', 'amount_cents', 'status', 'notes'], 'order' => ['order_number', 'amount_cents', 'status', 'notes']]],
            request: $request,
            store: $store,
        );

        $this->assertSame('create', $proposal->operation);
        $this->assertNull($proposal->targetViewId);
        $this->assertFalse($proposal->convertedFromUpdate);
        $this->assertSame('Q4 High-Value Pending', $proposal->name);
        $this->assertSame('Finance', $proposal->group);
        $this->assertSame(['status' => 'pending', 'currency' => 'USD', 'amount_cents' => ['min' => 10000]], $proposal->proposedState['filters']);
        $this->assertSame(25, $proposal->proposedState['per_page']);
        $this->assertSame('status', $proposal->proposedState['group_by']);
        $this->assertSame(['order_number', 'amount_cents', 'status'], $proposal->proposedState['columns']['visible']);
        $this->assertSame(['status', 'order_number', 'amount_cents', 'notes'], $proposal->proposedState['columns']['order']);
        $this->assertSame(['left' => ['order_number'], 'right' => ['status']], $proposal->proposedState['columns']['pinned']);
        $this->assertSame(['order_number' => 180], $proposal->proposedState['columns']['widths']);

        $appliedChipKeys = array_map(static fn (array $c): string => "{$c['type']}:{$c['key']}", $proposal->appliedChips);
        $this->assertSame(['filter:status', 'filter:amount_cents', 'sort:amount_cents', 'group_by:status', 'per_page:per_page'], $appliedChipKeys);

        $colChipKeys = array_map(static fn (array $c): string => "{$c['type']}:{$c['key']}", $proposal->columnChips);
        $this->assertSame([
            'columns_visible:columns.visible',
            'columns_order:columns.order',
            'columns_pinned:columns.pinned.left',
            'columns_pinned:columns.pinned.right',
            'columns_widths:columns.widths',
        ], $colChipKeys);

        // Empty state_patch / ui_patch serialize as stdClass in toWireArray() so JSON emits {}.
        $emptyUiProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiSavedViewDriverResponse(
                operation: 'create',
                name: 'Only Filters',
                statePatch: ['filters' => ['status' => 'paid']],
                uiPatch: [],
            ),
            viewContext: $context,
            currentState: [],
            currentUiState: [],
            request: $request,
            store: $store,
        );
        $wire = $emptyUiProposal->toWireArray();
        $this->assertInstanceOf(stdClass::class, $wire['ui_patch']);
        $this->assertStringContainsString('"ui_patch":{}', json_encode($wire, JSON_THROW_ON_ERROR));
    }

    public function test_drops_hallucinated_sensitive_disallowed_and_prototype_keys_and_clamps_widths(): void
    {
        $table = $this->makeTable(static function (TableConfig $config): void {
            $config->allowColumnOrdering(false);
        });
        $aiConfig = AiConfig::make()->savedViews(true)->excludeColumns(['margin_notes'])->excludeFilters(['excluded_filter']);
        $request = Request::create('/orders/ai/saved-views', 'POST');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'role' => 'viewer']));

        $store = new DatabasePreferenceStore;
        $sanitizer = new AiSchemaSanitizer;
        $config = $table->resolveConfig();
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $context = $sanitizer->buildSavedViewContext($table, $config, $aiConfig, $request, $store);

        /** @var AiSavedViewProposalValidator $validator */
        $validator = $this->app->make(AiSavedViewProposalValidator::class);

        $proposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiSavedViewDriverResponse(
                operation: 'create',
                name: 'Sanitized Layout',
                statePatch: [
                    'filters' => [
                        'status' => 'paid',
                        'currency' => 'INVALID',
                        'hidden_filter' => 'x',
                        'excluded_filter' => 'y',
                        'fake_filter' => 'z',
                        '__proto__' => 'bad',
                    ],
                    'tab' => 'admin_tab',
                    'date_start' => '2026-01-01',
                    'date_period' => 'month',
                    '__proto__' => ['polluted' => true],
                ],
                uiPatch: [
                    'columns' => [
                        'visible' => ['order_number', 'internal_secret', 'margin_notes', 'hidden_col', 'nonexistent'],
                        'order' => ['status', 'order_number'],
                        'pinned' => [
                            'left' => ['order_number', 'notes', 'internal_secret'],
                            'right' => ['order_number', 'amount_cents'],
                        ],
                        'widths' => [
                            'order_number' => 20,
                            'amount_cents' => 5000,
                            'status' => -50,
                            'notes' => 'wide',
                            'internal_secret' => 200,
                            '__proto__' => 100,
                        ],
                    ],
                ],
            ),
            viewContext: $context,
            currentState: [],
            currentUiState: [],
            request: $request,
            store: $store,
        );

        $this->assertSame(['status' => 'paid'], $proposal->proposedState['filters']);
        $this->assertSame(['order_number'], $proposal->uiPatch['columns']['visible']);
        $this->assertArrayNotHasKey('order', $proposal->uiPatch['columns']);
        // 'order_number' kept in left only; 'notes' dropped (pinnable(false)); 'amount_cents' kept in right.
        $this->assertSame(['left' => ['order_number'], 'right' => ['amount_cents']], $proposal->uiPatch['columns']['pinned']);
        $this->assertSame(['order_number' => 40, 'amount_cents' => 1200], $proposal->uiPatch['columns']['widths']);

        foreach ([
            'filters.currency',
            'filters.hidden_filter',
            'filters.excluded_filter',
            'filters.fake_filter',
            'filters.__proto__',
            'tab',
            'date_start',
            'date_period',
            '__proto__',
            'columns.visible.internal_secret',
            'columns.visible.margin_notes',
            'columns.visible.hidden_col',
            'columns.visible.nonexistent',
            'columns.order',
            'columns.pinned.notes',
            'columns.pinned.internal_secret',
            'columns.widths.status',
            'columns.widths.notes',
            'columns.widths.internal_secret',
            'columns.widths.__proto__',
        ] as $expectedDropped) {
            $this->assertContains($expectedDropped, $proposal->droppedFields);
        }
    }

    public function test_retains_non_toggleable_and_merge_mode_sensitive_columns_and_drops_empty_visible_patch(): void
    {
        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->savedViews(true)->excludeColumns(['margin_notes']);
        $request = Request::create('/orders/ai/saved-views', 'POST');
        $request->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1]));

        $store = new DatabasePreferenceStore;
        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);
        $context = $sanitizer->buildSavedViewContext($table, $config, $aiConfig, $request, $store);

        /** @var AiSavedViewProposalValidator $validator */
        $validator = $this->app->make(AiSavedViewProposalValidator::class);

        // AI omits non-toggleable 'order_number' and cannot see 'internal_secret'; under merge mode both stay visible.
        $mergedProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiSavedViewDriverResponse(
                operation: 'create',
                name: 'Merge Columns',
                uiPatch: [
                    'columns' => ['visible' => ['amount_cents', 'status']],
                    'columns_mode' => 'merge',
                ],
            ),
            viewContext: $context,
            currentState: [],
            currentUiState: ['columns' => ['visible' => ['order_number', 'amount_cents', 'internal_secret', 'margin_notes']]],
            request: $request,
            store: $store,
        );

        $this->assertNotEmpty($mergedProposal->warnings);
        $this->assertSame(['amount_cents', 'status', 'order_number'], $mergedProposal->uiPatch['columns']['visible']);
        $this->assertSame(['amount_cents', 'status', 'order_number', 'internal_secret', 'margin_notes'], $mergedProposal->proposedState['columns']['visible']);

        // Under columns_mode: 'only', sensitive/excluded columns are hidden while non-toggleable 'order_number' remains.
        $onlyProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiSavedViewDriverResponse(
                operation: 'create',
                name: 'Only Columns',
                uiPatch: [
                    'columns' => ['visible' => ['amount_cents']],
                    'columns_mode' => 'only',
                ],
            ),
            viewContext: $context,
            currentState: [],
            currentUiState: ['columns' => ['visible' => ['order_number', 'amount_cents', 'internal_secret']]],
            request: $request,
            store: $store,
        );
        $this->assertSame(['amount_cents', 'order_number'], $onlyProposal->proposedState['columns']['visible']);

        // When zero valid AI columns survive columns.visible, drop columns.visible completely rather than leaving 0-column view.
        $zeroValidProposal = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiSavedViewDriverResponse(
                operation: 'create',
                name: 'Valid Name',
                uiPatch: [
                    'columns' => ['visible' => ['internal_secret', 'nonexistent']],
                ],
            ),
            viewContext: $context,
            currentState: [],
            currentUiState: ['columns' => ['visible' => ['order_number', 'amount_cents']]],
            request: $request,
            store: $store,
        );
        $this->assertContains('columns.visible', $zeroValidProposal->droppedFields);
        $this->assertSame([], $zeroValidProposal->uiPatch);
        $this->assertSame(['order_number', 'amount_cents'], $zeroValidProposal->proposedState['columns']['visible']);
    }

    public function test_enforces_share_lock_downgrades_and_preset_locked_not_owner_duplicate_to_personal(): void
    {
        $table = $this->makeTable(static function (TableConfig $config): void {
            $config->allowSavedViews(true, allowShared: false);
        });
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->savedViews(true);

        $viewer = new GenericUser(['id' => 10, 'role' => 'viewer']);
        $viewerReq = Request::create('/orders/ai/saved-views', 'POST');
        $viewerReq->setUserResolver(static fn (): GenericUser => $viewer);

        $admin = new GenericUser(['id' => 1, 'role' => 'admin']);
        $adminReq = Request::create('/orders/ai/saved-views', 'POST');
        $adminReq->setUserResolver(static fn (): GenericUser => $admin);

        $store = new DatabasePreferenceStore;
        $sanitizer = new AiSchemaSanitizer;
        /** @var AiSavedViewProposalValidator $validator */
        $validator = $this->app->make(AiSavedViewProposalValidator::class);

        // Unauthorized is_shared / is_locked downgraded with warnings.
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $viewerReq);
        $ctx = $sanitizer->buildSavedViewContext($table, $config, $aiConfig, $viewerReq, $store);

        $downgraded = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiSavedViewDriverResponse(
                operation: 'create',
                name: 'Team View Attempt',
                isShared: true,
                isLocked: true,
                statePatch: ['filters' => ['status' => 'paid']],
            ),
            viewContext: $ctx,
            currentState: [],
            currentUiState: [],
            request: $viewerReq,
            store: $store,
        );

        $this->assertFalse($downgraded->isShared);
        $this->assertFalse($downgraded->isLocked);
        $this->assertContains('is_shared', $downgraded->droppedFields);
        $this->assertContains('is_locked', $downgraded->droppedFields);
        $this->assertCount(2, $downgraded->warnings);

        // Preset view update converts to duplicate-to-personal.
        $presetCopy = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiSavedViewDriverResponse(
                operation: 'update',
                targetViewId: 'preset:high_value',
                statePatch: ['filters' => ['currency' => 'EUR']],
            ),
            viewContext: $ctx,
            currentState: [],
            currentUiState: [],
            request: $viewerReq,
            store: $store,
        );
        $this->assertSame('create', $presetCopy->operation);
        $this->assertNull($presetCopy->targetViewId);
        $this->assertTrue($presetCopy->convertedFromUpdate);
        $this->assertSame(['view_id' => 'preset:high_value', 'name' => 'High Value', 'reason' => 'preset'], $presetCopy->blockedTarget);
        $this->assertSame('preset:high_value', $presetCopy->duplicateSourceViewId);
        $this->assertSame('High Value (Copy)', $presetCopy->name);
        $this->assertSame('Finance', $presetCopy->group);
        $this->assertSame(['status' => 'paid', 'currency' => 'EUR'], $presetCopy->proposedState['filters']);

        // Shared locked view and unlocked non-owned view convert for viewer, while admin can update locked view directly.
        $sharedTable = $this->makeTable();
        $sharedConfig = $sharedTable->resolveConfig();

        $lockedView = $store->createView($adminReq, $sharedTable->name(), new SavedViewData(
            id: '',
            name: 'Finance Baseline',
            group: 'Finance',
            isShared: true,
            isLocked: true,
            state: ['filters' => ['status' => 'pending']],
        ));
        $unlockedOther = $store->createView($adminReq, $sharedTable->name(), new SavedViewData(
            id: '',
            name: 'Admin Unlocked',
            isShared: true,
            isLocked: false,
            state: ['filters' => ['status' => 'paid']],
        ));

        $viewerSharedSchema = $sanitizer->buildSchema($sharedTable, $sharedConfig, $aiConfig, $viewerReq);
        DatabasePreferenceStore::flushRequestCache();
        $viewerSharedCtx = $sanitizer->buildSavedViewContext($sharedTable, $sharedConfig, $aiConfig, $viewerReq, $store);

        $lockedCopy = $validator->validate(
            table: $sharedTable,
            config: $sharedConfig,
            aiConfig: $aiConfig,
            schema: $viewerSharedSchema,
            response: new AiSavedViewDriverResponse(
                operation: 'update',
                targetViewId: $lockedView->id,
                isShared: true,
                statePatch: ['filters' => ['currency' => 'EUR']],
            ),
            viewContext: $viewerSharedCtx,
            currentState: [],
            currentUiState: [],
            request: $viewerReq,
            store: $store,
        );
        $this->assertSame('create', $lockedCopy->operation);
        $this->assertTrue($lockedCopy->convertedFromUpdate);
        $this->assertSame('locked', $lockedCopy->blockedTarget['reason']);
        $this->assertFalse($lockedCopy->isShared);
        $this->assertFalse($lockedCopy->isLocked);

        $notOwnerCopy = $validator->validate(
            table: $sharedTable,
            config: $sharedConfig,
            aiConfig: $aiConfig,
            schema: $viewerSharedSchema,
            response: new AiSavedViewDriverResponse(
                operation: 'update',
                targetViewId: $unlockedOther->id,
                statePatch: ['filters' => ['currency' => 'USD']],
            ),
            viewContext: $viewerSharedCtx,
            currentState: [],
            currentUiState: [],
            request: $viewerReq,
            store: $store,
        );
        $this->assertSame('create', $notOwnerCopy->operation);
        $this->assertTrue($notOwnerCopy->convertedFromUpdate);
        $this->assertSame('not_owner', $notOwnerCopy->blockedTarget['reason']);

        $adminSchema = $sanitizer->buildSchema($sharedTable, $sharedConfig, $aiConfig, $adminReq);
        $adminCtx = $sanitizer->buildSavedViewContext($sharedTable, $sharedConfig, $aiConfig, $adminReq, $store);
        $adminDirectUpdate = $validator->validate(
            table: $sharedTable,
            config: $sharedConfig,
            aiConfig: $aiConfig,
            schema: $adminSchema,
            response: new AiSavedViewDriverResponse(
                operation: 'update',
                targetViewId: $lockedView->id,
                statePatch: ['filters' => ['currency' => 'EUR']],
            ),
            viewContext: $adminCtx,
            currentState: [],
            currentUiState: [],
            request: $adminReq,
            store: $store,
        );
        $this->assertSame('update', $adminDirectUpdate->operation);
        $this->assertSame($lockedView->id, $adminDirectUpdate->targetViewId);
        $this->assertFalse($adminDirectUpdate->convertedFromUpdate);
        $this->assertTrue($adminDirectUpdate->isLocked);
    }

    public function test_enforces_quota_and_empty_proposal_guards(): void
    {
        config()->set('tabula.preferences.max_views_per_user_per_table', 1);

        $table = $this->makeTable();
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->savedViews(true);

        $user = new GenericUser(['id' => 22, 'role' => 'viewer']);
        $req = Request::create('/orders/ai/saved-views', 'POST');
        $req->setUserResolver(static fn (): GenericUser => $user);

        $store = new DatabasePreferenceStore;
        $ownedView = $store->createView($req, $table->name(), new SavedViewData(
            id: '',
            name: 'My Only View',
            state: ['filters' => ['status' => 'pending']],
        ));

        $sanitizer = new AiSchemaSanitizer;
        $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $req);
        $ctx = $sanitizer->buildSavedViewContext($table, $config, $aiConfig, $req, $store);

        /** @var AiSavedViewProposalValidator $validator */
        $validator = $this->app->make(AiSavedViewProposalValidator::class);

        // Creating new view at 1/1 limit throws 422 ai_view_quota_exceeded.
        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiSavedViewDriverResponse(
                    operation: 'create',
                    name: 'Overflow View',
                    statePatch: ['filters' => ['status' => 'paid']],
                ),
                viewContext: $ctx,
                currentState: [],
                currentUiState: [],
                request: $req,
                store: $store,
            );
            $this->fail('Expected AiProposalException::viewQuotaExceeded().');
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_view_quota_exceeded', $e->errorCode);
            $this->assertSame(['used' => 1, 'max' => 1], $e->quota);
        }

        // Updating owned view at 1/1 limit succeeds.
        $updated = $validator->validate(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            schema: $schema,
            response: new AiSavedViewDriverResponse(
                operation: 'update',
                targetViewId: $ownedView->id,
                statePatch: ['filters' => ['currency' => 'EUR']],
            ),
            viewContext: $ctx,
            currentState: [],
            currentUiState: [],
            request: $req,
            store: $store,
        );
        $this->assertSame('update', $updated->operation);
        $this->assertSame($ownedView->id, $updated->targetViewId);

        // Empty update (no state/ui/metadata delta) throws 422 ai_proposal_empty.
        try {
            $validator->validate(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                schema: $schema,
                response: new AiSavedViewDriverResponse(
                    operation: 'update',
                    targetViewId: $ownedView->id,
                    statePatch: ['filters' => ['nonexistent' => 'bad']],
                ),
                viewContext: $ctx,
                currentState: [],
                currentUiState: [],
                request: $req,
                store: $store,
            );
            $this->fail('Expected AiProposalException::emptyProposal() on empty update.');
        } catch (AiProposalException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('ai_proposal_empty', $e->errorCode);
            $this->assertContains('filters.nonexistent', $e->droppedFields);
        }
    }
}
