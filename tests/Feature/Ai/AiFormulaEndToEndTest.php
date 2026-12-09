<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\Formulas\FormulaBridgeConfig;
use Tabula\Columns\DateColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\ProvidesFormulaBridgeConfig;
use Tabula\Contracts\TablePlugin;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Filters\SelectFilter;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AiFormulaEndToEndTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    public function test_end_to_end_live_preview_divide_by_zero_days_between_filters_and_read_only_behavior(): void
    {
        Order::create([
            'order_number' => 'ORD-101',
            'status' => 'paid',
            'amount_cents' => 24950,
            'notes' => '5',
            'ordered_at' => '2026-01-01 00:00:00',
            'shipped_at' => '2026-01-04 00:00:00',
        ]);
        Order::create([
            'order_number' => 'ORD-102',
            'status' => 'paid',
            'amount_cents' => 10000,
            'notes' => '0',
            'ordered_at' => '2026-01-02 00:00:00',
            'shipped_at' => '2026-01-07 00:00:00',
        ]);
        Order::create([
            'order_number' => 'ORD-103',
            'status' => 'pending',
            'amount_cents' => 9000,
            'notes' => '3',
            'ordered_at' => '2026-01-03 00:00:00',
            'shipped_at' => '2026-01-04 00:00:00',
        ]);

        Route::table('/orders-e2e-formula', EndToEndFormulaOrdersTable::class)->name('orders.e2e_formula');

        $fake = Tabula::fakeAi();
        $fake->respondWithFormula([
            'label' => 'Average Price per Item',
            'expression' => 'ROUND(IF(quantity > 0, total_price / quantity, NULL), 2)',
            'format' => 'money',
            'decimals' => 2,
            'currency_code' => 'USD',
            'sql_sortable' => true,
            'explanation' => 'Divides total_price by quantity when positive.',
            'confidence' => 0.96,
            'usage' => new AiTokenUsage(120, 40, 160),
        ]);

        // Filter to status=paid -> 2 preview rows, capped cleanly, with quantity=0 returning null without DivisionByZeroError.
        $res = $this->postJson('/orders-e2e-formula/ai/formula', [
            'prompt' => 'Average price per item formatted as USD currency',
            'state' => [
                'filters' => ['status' => 'paid'],
                'sort' => [['column' => 'order_number', 'direction' => 'asc']],
            ],
        ])->assertOk();

        $res->assertJsonPath('label', 'Average Price per Item')
            ->assertJsonPath('format', 'money')
            ->assertJsonPath('currency_code', 'USD')
            ->assertJsonPath('sql_sortable', false)
            ->assertJsonPath('sql_compilable', false)
            ->assertJsonPath('referenced_columns', ['quantity', 'total_price'])
            ->assertJsonPath('cached', false)
            ->assertJsonCount(2, 'preview_rows');

        $this->assertNotEmpty($res->json('warnings'));
        $this->assertNotNull($res->json('sql_non_compilable_reason'));

        $this->assertSame(['quantity' => 5, 'total_price' => 249.5], $res->json('preview_rows.0.inputs'));
        $this->assertSame(49.9, $res->json('preview_rows.0.value'));
        $this->assertSame('$49.90', $res->json('preview_rows.0.formatted'));

        $this->assertSame(['quantity' => 0, 'total_price' => 100], $res->json('preview_rows.1.inputs'));
        $this->assertNull($res->json('preview_rows.1.value'));
        $this->assertNull($res->json('preview_rows.1.formatted'));

        // DAYS_BETWEEN + refine mode with existing_formula.
        $fake->respondWithFormula([
            'label' => 'Days to Ship',
            'expression' => 'DAYS_BETWEEN(ordered_at, shipped_at)',
            'format' => 'number',
            'decimals' => 0,
            'suffix' => ' days',
            'sql_sortable' => true,
            'explanation' => 'Computes shipping duration in days.',
        ]);

        $daysRes = $this->postJson('/orders-e2e-formula/ai/formula', [
            'prompt' => 'Add days suffix',
            'existing_formula' => [
                'label' => 'Days to Ship',
                'expression' => 'DAYS_BETWEEN(ordered_at, shipped_at)',
                'format' => 'number',
                'decimals' => 0,
            ],
        ])->assertOk();

        $daysRes->assertJsonPath('sql_compilable', true)
            ->assertJsonPath('sql_sortable', true)
            ->assertJsonPath('preview_rows.0.value', 3)
            ->assertJsonPath('preview_rows.0.formatted', '3 days')
            ->assertJsonPath('preview_rows.1.value', 5)
            ->assertJsonPath('preview_rows.1.formatted', '5 days')
            ->assertJsonCount(2, 'preview_rows'); // maxFormulaPreviewRows = 2 on table!

        $lastReq = $fake->lastFormulaRequest();
        $this->assertSame('DAYS_BETWEEN(ordered_at, shipped_at)', $lastReq?->existingFormula['expression'] ?? null);

        // Empty filtered page -> 200 with empty preview_rows.
        $emptyRes = $this->postJson('/orders-e2e-formula/ai/formula', [
            'prompt' => 'Days to ship on empty page',
            'state' => ['filters' => ['status' => 'refunded']],
        ])->assertOk();
        $this->assertSame([], $emptyRes->json('preview_rows'));

        // POST /ai/formula never mutates Order rows.
        $this->assertSame(3, Order::count());
    }

    public function test_cache_excludes_preview_rows_revalidates_permissions_isolates_tenants_and_enforces_quota(): void
    {
        Event::fake([TableAiQueryExecuted::class]);

        $o1 = Order::create(['order_number' => 'ORD-C1', 'status' => 'paid', 'amount_cents' => 10000, 'notes' => '2']);
        Order::create(['order_number' => 'ORD-C2', 'status' => 'pending', 'amount_cents' => 30000, 'notes' => '3']);

        Route::table('/orders-cache-formula', CachedTenantFormulaOrdersTable::class)->name('orders.cache_formula');

        $fake = Tabula::fakeAi();
        $fake->respondWithFormula([
            'label' => 'Unit Price',
            'expression' => 'total_price / quantity',
            'format' => 'money',
            'decimals' => 2,
            'currency_code' => 'USD',
            'sql_sortable' => true,
            'explanation' => 'Unit price.',
            'usage' => new AiTokenUsage(80, 20, 100),
        ]);

        $tenantAUser = new GenericUser(['id' => 101, 'tenant' => 'tenant_a', 'can_view_qty' => true]);
        $tenantBUser = new GenericUser(['id' => 202, 'tenant' => 'tenant_b', 'can_view_qty' => true]);

        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (Request $r): ?string => $r->user()?->tenant ?? null);

        // First call as Tenant A: cache miss -> calls driver (1), consumes 1 quota token.
        $first = $this->actingAs($tenantAUser)->postJson('/orders-cache-formula/ai/formula', [
            'prompt' => 'Unit price',
            'state' => ['filters' => ['status' => 'paid']],
        ])->assertOk();

        $first->assertJsonPath('cached', false)
            ->assertJsonPath('preview_rows.0.value', 50);
        $fake->assertFormulaRequested(1);

        // Mutate underlying row data and call again as Tenant A -> cache hit (`cached: true`), driver NOT called again, fresh preview computed!
        $o1->update(['amount_cents' => 20000]);

        $second = $this->actingAs($tenantAUser)->postJson('/orders-cache-formula/ai/formula', [
            'prompt' => 'Unit price',
            'state' => ['filters' => ['status' => 'paid']],
        ])->assertOk();

        $second->assertJsonPath('cached', true)
            ->assertJsonPath('preview_rows.0.value', 100);
        $fake->assertFormulaRequested(1);

        // Different filter state still hits proposal cache and computes fresh preview rows for pending orders!
        $third = $this->actingAs($tenantAUser)->postJson('/orders-cache-formula/ai/formula', [
            'prompt' => 'Unit price',
            'state' => ['filters' => ['status' => 'pending']],
        ])->assertOk();

        $third->assertJsonPath('cached', true)
            ->assertJsonPath('preview_rows.0.value', 100);
        $fake->assertFormulaRequested(1);

        // Tenant B must NEVER get Tenant A's cached proposal -> driver called a 2nd time!
        $tenantB = $this->actingAs($tenantBUser)->postJson('/orders-cache-formula/ai/formula', [
            'prompt' => 'Unit price',
            'state' => ['filters' => ['status' => 'paid']],
        ])->assertOk();

        $tenantB->assertJsonPath('cached', false);
        $fake->assertFormulaRequested(2);

        // Daily quota (dailyLimit = 2): Tenant A already consumed 1 token on first miss;
        // 2nd distinct prompt consumes 2nd token; 3rd distinct prompt returns 429 ai_rate_limited.
        $this->actingAs($tenantAUser)->postJson('/orders-cache-formula/ai/formula', [
            'prompt' => 'Second distinct prompt',
        ])->assertOk();

        $this->actingAs($tenantAUser)->postJson('/orders-cache-formula/ai/formula', [
            'prompt' => 'Third distinct prompt exceeding daily limit',
        ])->assertStatus(429)
            ->assertJsonPath('code', 'ai_rate_limited')
            ->assertJsonStructure(['retry_after']);

        // Octane simulation & permission downgrade: Tenant A loses visibility to `quantity` ->
        // fails closed with 422 ai_formula_invalid (no cross-request leakage in AiSchemaSanitizer).
        AiSchemaSanitizer::flushRequestCache();
        $downgradedTenantA = new GenericUser(['id' => 109, 'tenant' => 'tenant_a', 'can_view_qty' => false]);
        $this->actingAs($downgradedTenantA)->postJson('/orders-cache-formula/ai/formula', [
            'prompt' => 'Unit price',
        ])->assertStatus(422)->assertJsonPath('code', 'ai_formula_invalid');

        Event::assertDispatched(TableAiQueryExecuted::class, static function (TableAiQueryExecuted $event): bool {
            return $event->capability === 'formula_columns'
                && $event->promptHash === hash('sha256', 'Unit price')
                && $event->status === 'ok';
        });

        // Verify AiSchemaSanitizer WeakMap isolates query vs formula schemas on the exact same Request instance.
        $sharedRequest = Request::create('/orders-cache-formula');
        $sharedRequest->setUserResolver(static fn (): GenericUser => $tenantAUser);
        $table = new CachedTenantFormulaOrdersTable;
        $tableConfig = $table->resolveConfig();
        $aiConfig = $tableConfig->getAiConfig();
        $this->assertNotNull($aiConfig);

        $sanitizer = $this->app->make(AiSchemaSanitizer::class);
        $querySchema = $sanitizer->buildSchema($table, $tableConfig, $aiConfig, $sharedRequest);
        $formulaSchema = $sanitizer->buildFormulaSchema($table, $tableConfig, $aiConfig, $sharedRequest);

        $this->assertNull($querySchema->formulaSchema);
        $this->assertNotNull($formulaSchema->formulaSchema);
        $this->assertNotSame($querySchema->schemaHash, $formulaSchema->schemaHash);
    }
}

final class EndToEndFormulaOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            NumberColumn::make('total_price', 'Total Price')->value(static fn (Order $o): float => $o->amount_cents / 100),
            NumberColumn::make('quantity', 'Quantity')->value(static fn (Order $o): int => (int) ($o->notes ?? 0)),
            DateColumn::make('ordered_at', 'Ordered At'),
            DateColumn::make('shipped_at', 'Shipped At'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options([
                'paid' => 'Paid',
                'pending' => 'Pending',
                'refunded' => 'Refunded',
            ]),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->use(new class implements ProvidesFormulaBridgeConfig, TablePlugin
            {
                public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void {}

                public function resolveFormulaBridgeConfig(Request $request): ?FormulaBridgeConfig
                {
                    return new FormulaBridgeConfig(authorizedToManage: true, allowSqlCompilation: true);
                }
            })
            ->ai(static fn (AiConfig $ai): AiConfig => $ai
                ->query(true)
                ->formulaColumns(true)
                ->maxFormulaPreviewRows(2)
            );
    }
}

final class CachedTenantFormulaOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            NumberColumn::make('total_price', 'Total Price')->value(static fn (Order $o): float => $o->amount_cents / 100),
            NumberColumn::make('quantity', 'Quantity')
                ->value(static fn (Order $o): int => (int) ($o->notes ?? 0))
                ->visible(static fn (Request $r): bool => (bool) ($r->user()?->can_view_qty ?? true)),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options([
                'paid' => 'Paid',
                'pending' => 'Pending',
            ]),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->use(new class implements ProvidesFormulaBridgeConfig, TablePlugin
            {
                public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void {}

                public function resolveFormulaBridgeConfig(Request $request): ?FormulaBridgeConfig
                {
                    return new FormulaBridgeConfig(authorizedToManage: true, allowSqlCompilation: true);
                }
            })
            ->ai(static fn (AiConfig $ai): AiConfig => $ai
                ->query(true)
                ->formulaColumns(true)
                ->cacheTtlSeconds(300)
                ->dailyLimit(2)
            );
    }
}
