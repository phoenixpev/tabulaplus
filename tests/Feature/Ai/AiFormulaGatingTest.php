<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiManager;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiImportAssistDriverResponse;
use Tabula\Ai\DTO\AiImportAssistRequest;
use Tabula\Ai\DTO\AiQueryDriverResponse;
use Tabula\Ai\DTO\AiQueryRequest;
use Tabula\Ai\DTO\AiSummaryDriverResponse;
use Tabula\Ai\DTO\AiSummaryRequest;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Ai\Formulas\FormulaBridgeConfig;
use Tabula\Ai\TableAiService;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Contracts\ProvidesFormulaBridgeConfig;
use Tabula\Contracts\TableAiDriver;
use Tabula\Contracts\TablePlugin;
use Tabula\Details\RowDetail;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiFormulaGatingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_dormant_by_default_and_requires_both_formula_config_and_ai_opt_in(): void
    {
        $this->assertSame(5, config('tabula.ai.formula_preview_rows'));
        $this->assertSame(1, AiConfig::make()->maxFormulaPreviewRows(0)->getMaxFormulaPreviewRows());
        $this->assertSame(10, AiConfig::make()->maxFormulaPreviewRows(50)->getMaxFormulaPreviewRows());

        Order::create(['order_number' => 'ORD-1', 'amount_cents' => 1000, 'status' => 'paid']);

        Route::table('/orders-none', FormulaBareOrdersTable::class)->name('orders.none');
        Route::table('/orders-ai-only', FormulaAiOnlyOrdersTable::class)->name('orders.ai_only');
        Route::table('/orders-bridge-only', FormulaBridgeOnlyOrdersTable::class)->name('orders.bridge_only');

        // 1. Neither FEAT-08/bridge nor AI configured -> unchanged dormant schema, 404, AI services unresolved.
        $noneSchema = $this->getJson('/orders-none')->assertOk();
        $noneSchema->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_formula_columns', false)
            ->assertJsonMissingPath('schema.capabilities.formula_columns_manage')
            ->assertJsonPath('endpoints.ai_formula', null);

        $this->assertFalse($this->app->resolved(AiManager::class));
        $this->assertFalse($this->app->resolved(TableAiService::class));

        $this->postJson('/orders-none/ai/formula', ['prompt' => 'double amount'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // 2. AI formulaColumns(true) WITHOUT formula bridge/FEAT-08 config -> dormant + 404.
        Tabula::fakeAi();
        $aiOnlySchema = $this->getJson('/orders-ai-only')->assertOk();
        $aiOnlySchema->assertJsonPath('schema.capabilities.ai_formula_columns', false)
            ->assertJsonPath('endpoints.ai_formula', null)
            ->assertJsonMissingPath('schema.ai.formula_columns');

        $this->postJson('/orders-ai-only/ai/formula', ['prompt' => 'double amount'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');

        // 3. Formula bridge configured WITHOUT $ai->formulaColumns(true) -> manual manage stays true, AI formula stays false + 404.
        $bridgeOnlySchema = $this->getJson('/orders-bridge-only')->assertOk();
        $bridgeOnlySchema->assertJsonPath('schema.capabilities.formula_columns_manage', true)
            ->assertJsonPath('schema.capabilities.ai_formula_columns', false)
            ->assertJsonPath('endpoints.ai_formula', null);

        $this->postJson('/orders-bridge-only/ai/formula', ['prompt' => 'double amount'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');
    }

    public function test_dual_authorization_matrix_policy_abilities_and_embed_lockdown(): void
    {
        Order::create(['order_number' => 'ORD-2', 'amount_cents' => 2500, 'status' => 'paid']);

        Route::table('/orders-dual-auth', FormulaDualAuthOrdersTable::class)->name('orders.dual_auth');

        $fake = Tabula::fakeAi();
        $fake->respondWithFormula([
            'label' => 'Amount Doubled',
            'expression' => 'amount_cents * 2',
            'format' => 'number',
            'decimals' => 0,
            'sql_sortable' => true,
            'explanation' => 'Doubles amount_cents.',
        ]);

        // Manage=false, AI=true -> 403
        $noManage = new GenericUser(['id' => 1, 'can_manage' => false, 'can_ai' => true]);
        $this->actingAs($noManage)->getJson('/orders-dual-auth')->assertOk()
            ->assertJsonPath('schema.capabilities.formula_columns_manage', false)
            ->assertJsonPath('schema.capabilities.ai_formula_columns', false)
            ->assertJsonPath('endpoints.ai_formula', null);

        $this->actingAs($noManage)->postJson('/orders-dual-auth/ai/formula', ['prompt' => 'double amount'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // Manage=true, AI=false -> 403 while formula_columns_manage remains true
        $noAi = new GenericUser(['id' => 2, 'can_manage' => true, 'can_ai' => false]);
        $this->actingAs($noAi)->getJson('/orders-dual-auth')->assertOk()
            ->assertJsonPath('schema.capabilities.formula_columns_manage', true)
            ->assertJsonPath('schema.capabilities.ai_formula_columns', false)
            ->assertJsonPath('endpoints.ai_formula', null);

        $this->actingAs($noAi)->postJson('/orders-dual-auth/ai/formula', ['prompt' => 'double amount'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        // Manage=true, AI=true -> active and 200
        $authorized = new GenericUser(['id' => 3, 'can_manage' => true, 'can_ai' => true]);
        $this->actingAs($authorized)->getJson('/orders-dual-auth')->assertOk()
            ->assertJsonPath('schema.capabilities.formula_columns_manage', true)
            ->assertJsonPath('schema.capabilities.ai_formula_columns', true)
            ->assertJsonPath('schema.ai.formula_columns', true)
            ->assertJsonPath('schema.ai.formula_example_prompts', ['Double the amount'])
            ->assertJsonPath('endpoints.ai_formula', '/orders-dual-auth/ai/formula');

        $this->actingAs($authorized)->postJson('/orders-dual-auth/ai/formula', ['prompt' => 'double amount'])
            ->assertOk()
            ->assertJsonPath('label', 'Amount Doubled')
            ->assertJsonPath('expression', 'amount_cents * 2');

        // Public embed MUST strip ai_formula_columns, formula_columns_manage, endpoints.ai_formula, and schema.ai.
        $signedUrl = FormulaDualAuthOrdersTable::signedEmbedUrl();
        $this->actingAs($authorized)->getJson($signedUrl)->assertOk()
            ->assertJsonPath('schema.ai', null)
            ->assertJsonPath('schema.capabilities.ai_formula_columns', false)
            ->assertJsonPath('schema.capabilities.formula_columns_manage', false)
            ->assertJsonPath('endpoints.ai_formula', null);

        // Policy ability 'aiFormulaColumns' via usePolicy()
        Route::table('/orders-policy-formula', FormulaPolicyOrdersTable::class)->name('orders.policy_formula');
        $deniedByPolicy = new GenericUser(['id' => 10, 'role' => 'viewer']);
        $allowedByPolicy = new GenericUser(['id' => 11, 'role' => 'analyst']);

        $this->actingAs($deniedByPolicy)->postJson('/orders-policy-formula/ai/formula', ['prompt' => 'double'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'unauthorized');

        $this->actingAs($allowedByPolicy)->postJson('/orders-policy-formula/ai/formula', ['prompt' => 'double'])
            ->assertOk()
            ->assertJsonPath('label', 'Amount Doubled');
    }

    public function test_route_exclusions_contract_mismatch_validation_and_bc_driver_handling(): void
    {
        $order = Order::create(['order_number' => 'ORD-3', 'amount_cents' => 3000, 'status' => 'paid']);

        Route::table('/orders-without-ai', FormulaDualAuthOrdersTable::class)->name('orders.without_ai')->withoutAi();
        Route::table('/orders-only-formula', FormulaDualAuthOrdersTable::class)->name('orders.only_formula')->only(['get', 'ai.formula']);
        Route::table('/orders-except-formula', FormulaDualAuthOrdersTable::class)->name('orders.except_formula')->except(['ai.formula']);
        Route::table('/orders-active-formula', FormulaDualAuthOrdersTable::class)->name('orders.active_formula');

        $this->assertFalse(Route::has('orders.without_ai.ai.formula'));
        $this->assertFalse(Route::has('orders.without_ai.scoped.ai.formula'));
        $this->assertTrue(Route::has('orders.only_formula.ai.formula'));
        $this->assertFalse(Route::has('orders.only_formula.ai.query'));
        $this->assertFalse(Route::has('orders.except_formula.ai.formula'));
        $this->assertTrue(Route::has('orders.active_formula.scoped.ai.formula'));

        $authorized = new GenericUser(['id' => 3, 'can_manage' => true, 'can_ai' => true]);

        // Contract mismatch -> 409
        $this->actingAs($authorized)
            ->postJson('/orders-active-formula/ai/formula', ['prompt' => 'double'], ['X-Tabula-Contract' => '999'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        // NullAiDriver (default 'null') -> 503
        $this->actingAs($authorized)
            ->postJson('/orders-active-formula/ai/formula', ['prompt' => 'double'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('reason', 'unconfigured_driver');

        // Legacy custom driver implementing ONLY TableAiDriver (3 methods) stays 100% BC for query & returns 503 for /ai/formula.
        $legacyDriver = new class implements TableAiDriver
        {
            public function translateQuery(AiQueryRequest $request): AiQueryDriverResponse
            {
                return new AiQueryDriverResponse(['search' => 'ORD-3'], 'Legacy query ok');
            }

            public function summarizeAggregates(AiSummaryRequest $request): AiSummaryDriverResponse
            {
                return new AiSummaryDriverResponse('Legacy summary', []);
            }

            public function suggestImportMapping(AiImportAssistRequest $request): AiImportAssistDriverResponse
            {
                return new AiImportAssistDriverResponse([]);
            }
        };

        Tabula::extendAiDriver('legacy_v1', static fn (): TableAiDriver => $legacyDriver);
        config()->set('tabula.ai.driver', 'legacy_v1');

        $this->actingAs($authorized)
            ->postJson('/orders-active-formula/ai/query', ['prompt' => 'search ORD-3'])
            ->assertOk();

        $this->actingAs($authorized)
            ->postJson('/orders-active-formula/ai/formula', ['prompt' => 'double'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'ai_driver_unavailable')
            ->assertJsonPath('reason', 'unsupported_capability');

        // Request validation checks -> 422 validation_failed
        Tabula::fakeAi();
        $this->actingAs($authorized)
            ->postJson('/orders-active-formula/ai/formula', [
                'prompt' => 'refine',
                'existing_formula' => [
                    'format' => 'invalid_fmt',
                    'currency_code' => 'bad',
                    'decimals' => 99,
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors([
                'existing_formula.format',
                'existing_formula.currency_code',
                'existing_formula.decimals',
            ]);

        // Scoped sub-table route works cleanly
        Route::table('/orders-parent', FormulaParentTable::class)->name('orders.parent');
        $show = $this->actingAs($authorized)->getJson('/orders-parent')->assertOk();
        $rowKey = (string) $show->json('data.0._key');
        $detail = $this->actingAs($authorized)->getJson("/orders-parent/row/{$rowKey}/details")->assertOk();
        $scopedFormulaUrl = (string) $detail->json('sub_tables.sub_orders.endpoints.ai_formula');
        $this->assertNotSame('', $scopedFormulaUrl);
        $this->assertStringContainsString('/scoped/', $scopedFormulaUrl);
        $this->assertStringEndsWith('/ai/formula', $scopedFormulaUrl);

        Tabula::fakeAi()->respondWithFormula([
            'label' => 'Scoped Metric',
            'expression' => 'amount_cents * 2',
            'format' => 'number',
            'decimals' => 0,
            'sql_sortable' => true,
        ]);

        $this->actingAs($authorized)
            ->postJson($scopedFormulaUrl, ['prompt' => 'double amount'])
            ->assertOk()
            ->assertJsonPath('label', 'Scoped Metric');

        // Verify TableConfig::getFormulaColumnsConfig() native adaptation when present.
        $nativeConfigTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [NumberColumn::make('amount_cents', 'Amount')];
            }

            public function configure(TableConfig $config): void
            {
                $config->ai(static fn (AiConfig $ai): AiConfig => $ai->formulaColumns(true));
            }

            public function resolveConfig(): TableConfig
            {
                $nativeConfigObj = new class
                {
                    public function isAuthorizedToManage(Request $r): bool
                    {
                        return true;
                    }

                    public function allowsSqlCompilation(): bool
                    {
                        return true;
                    }

                    /** @return list<string> */
                    public function getExcludedColumns(): array
                    {
                        return [];
                    }

                    public function getMaxColumns(): int
                    {
                        return 10;
                    }
                };

                $base = new class($nativeConfigObj) extends TableConfig
                {
                    public function __construct(private readonly object $nativeFc)
                    {
                        parent::__construct();
                    }

                    public function getFormulaColumnsConfig(): object
                    {
                        return $this->nativeFc;
                    }
                };

                $this->configure($base);

                return $base;
            }
        };

        $bridge = new AiFormulaBridge;
        $adapted = $bridge->resolveConfig($nativeConfigTable, $nativeConfigTable->resolveConfig(), Request::create('/orders'));
        $this->assertNotNull($adapted);
        $this->assertTrue($adapted->authorizedToManage);
        $this->assertTrue($adapted->allowSqlCompilation);
        $this->assertNotNull($adapted->nativeConfig);
    }
}

final class FormulaBridgePluginStub implements ProvidesFormulaBridgeConfig, TablePlugin
{
    public function __construct(
        private readonly bool|\Closure $authorizeManage = true,
        private readonly bool $allowSqlCompilation = true,
        private readonly array $excludedColumns = [],
    ) {}

    public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void {}

    public function resolveFormulaBridgeConfig(Request $request): ?FormulaBridgeConfig
    {
        $authorized = $this->authorizeManage instanceof \Closure
            ? (bool) ($this->authorizeManage)($request)
            : $this->authorizeManage;

        return new FormulaBridgeConfig(
            authorizedToManage: $authorized,
            allowSqlCompilation: $this->allowSqlCompilation,
            excludedColumns: $this->excludedColumns,
        );
    }
}

final class FormulaBareOrdersTable extends AbstractTable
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
}

final class FormulaAiOnlyOrdersTable extends AbstractTable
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

    public function configure(TableConfig $config): void
    {
        $config->ai(static fn (AiConfig $ai): AiConfig => $ai->query(true)->formulaColumns(true));
    }
}

final class FormulaBridgeOnlyOrdersTable extends AbstractTable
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

    public function configure(TableConfig $config): void
    {
        $config->use(new FormulaBridgePluginStub(authorizeManage: true));
    }
}

final class FormulaDualAuthOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            NumberColumn::make('amount_cents', 'Amount'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->publicEmbed(true)
            ->use(new FormulaBridgePluginStub(
                authorizeManage: static fn (Request $r): bool => (bool) ($r->user()?->can_manage ?? false),
                allowSqlCompilation: true,
            ))
            ->ai(static fn (AiConfig $ai): AiConfig => $ai
                ->query(true)
                ->formulaColumns(true)
                ->formulaExamplePrompts(["Double\x00the amount"])
                ->authorizeFormulaColumns(static fn (Request $r): bool => (bool) ($r->user()?->can_ai ?? false))
            );
    }
}

final class FormulaPolicyOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            NumberColumn::make('amount_cents', 'Amount'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->usePolicy(FormulaOrderPolicy::class)
            ->use(new FormulaBridgePluginStub(authorizeManage: true))
            ->ai(static fn (AiConfig $ai): AiConfig => $ai->query(true)->formulaColumns(true));
    }
}

final class FormulaOrderPolicy
{
    public function viewAny(?object $user): bool
    {
        return $user !== null;
    }

    public function aiFormulaColumns(?object $user): bool
    {
        return ($user?->role ?? null) === 'analyst';
    }
}

final class FormulaParentTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number', 'Order #')];
    }

    public function rowComponent(): ?RowComponent
    {
        return ExpandableRow::make()->detail(
            static function (RowDetail $detail): void {
                $detail->subTable('sub_orders', FormulaDualAuthOrdersTable::class);
            },
        );
    }
}
