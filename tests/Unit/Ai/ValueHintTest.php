<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Ai\AiValueHintResolver;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\AvatarCell;
use Tabula\Components\Cells\CodeCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\LinkCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\StackCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Query\TableQueryContext;
use Tabula\TableBuilder;
use Tabula\TableContext;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

enum ValueHintTestStatus: string
{
    case AwaitingPayment = 'awaiting_payment';
    case Paid = 'paid';
    case Void = 'void';
}

final class ValueHintTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
        Cache::flush();
    }

    public function test_enum_and_select_declared_options_emit_hints_with_zero_queries(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'paid', 'amount_cents' => 100]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    EnumColumn::make('status')->enum(ValueHintTestStatus::class),
                    Column::make('currency')->component(
                        SelectCell::make()->options(['USD' => 'US Dollar', 'EUR' => 'Euro'])
                    ),
                ];
            }
        };

        DB::enableQueryLog();
        DB::flushQueryLog();

        $schema = (new AiSchemaSanitizer)->buildSchema(
            $table,
            $table->resolveConfig(),
            AiConfig::make()->valueHints(true),
            Request::create('/orders'),
        );

        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        $byKey = array_column($schema->columns, null, 'key');
        $this->assertSame(['awaiting_payment', 'paid', 'void'], $byKey['status']['value_hints']);
        $this->assertSame(['USD', 'EUR'], $byKey['currency']['value_hints']);
    }

    public function test_opt_in_text_column_emits_ordered_values_meeting_min_occurrences(): void
    {
        foreach (['epsilon', 'alpha', 'delta', 'beta', 'gamma'] as $idx => $val) {
            Order::create(['order_number' => "ORD-A-{$idx}", 'status' => $val, 'amount_cents' => 100]);
            Order::create(['order_number' => "ORD-B-{$idx}", 'status' => $val, 'amount_cents' => 200]);
        }

        // Singleton must be excluded when minOccurrences = 2
        Order::create(['order_number' => 'ORD-SINGLE', 'status' => 'singleton_only', 'amount_cents' => 300]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status')->allowAiValueHints(true),
                ];
            }
        };

        $schema = (new AiSchemaSanitizer)->buildSchema(
            $table,
            $table->resolveConfig(),
            AiConfig::make()->valueHints(true, maxValues: 12, minOccurrences: 2),
            Request::create('/orders'),
        );

        $byKey = array_column($schema->columns, null, 'key');
        $this->assertSame(['alpha', 'beta', 'delta', 'epsilon', 'gamma'], $byKey['status']['value_hints']);
    }

    public function test_cardinality_exceeding_max_values_emits_zero_hints_instead_of_truncating(): void
    {
        for ($i = 1; $i <= 13; $i++) {
            Order::create(['order_number' => "ORD-1-{$i}", 'status' => sprintf('val_%02d', $i), 'amount_cents' => 100]);
            Order::create(['order_number' => "ORD-2-{$i}", 'status' => sprintf('val_%02d', $i), 'amount_cents' => 100]);
        }

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status')->allowAiValueHints(true),
                ];
            }
        };

        $schema = (new AiSchemaSanitizer)->buildSchema(
            $table,
            $table->resolveConfig(),
            AiConfig::make()->valueHints(true, maxValues: 12, minOccurrences: 2),
            Request::create('/orders'),
        );

        $byKey = array_column($schema->columns, null, 'key');
        $this->assertArrayNotHasKey('value_hints', $byKey['status']);
    }

    public function test_privacy_matrix_excludes_masked_hidden_excluded_sensitive_and_non_simple_columns(): void
    {
        for ($i = 0; $i < 3; $i++) {
            Order::create([
                'order_number' => "ORD-P-{$i}",
                'status' => 'paid',
                'currency' => 'USD',
                'notes' => 'secret_note',
                'internal_secret' => 'top_secret',
                'amount_cents' => 500,
                'metadata' => ['region' => 'us'],
            ]);
        }

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query()->with('customer');
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make())->allowAiValueHints(true),
                    TextColumn::make('hidden_col')->attribute('status')->visible(false)->allowAiValueHints(true),
                    TextColumn::make('status')->allowAiValueHints(true),
                    TextColumn::make('sensitive_notes')->attribute('notes')->sensitive()->allowAiValueHints(true),
                    TextColumn::make('meta_region')->jsonPath('metadata.region')->allowAiValueHints(true),
                    TextColumn::make('customer.country')->allowAiValueHints(true),
                    TextColumn::make('resolved_col')->attribute('currency')->value(static fn ($row): string => (string) $row->currency)->allowAiValueHints(true),
                    ComputedColumn::make('computed_col')->value(static fn (): string => 'x')->allowAiValueHints(true),
                    Column::make('multi_select')->attribute('currency')->component(
                        SelectCell::make()->multiple()->options(['USD' => 'USD', 'EUR' => 'EUR'])
                    )->allowAiValueHints(true),
                    MoneyColumn::make('amount_cents')->allowAiValueHints(true),
                    NumberColumn::make('qty_num')->attribute('amount_cents')->allowAiValueHints(true),
                    DateColumn::make('ordered_at')->allowAiValueHints(true),
                    BooleanColumn::make('is_priority')->allowAiValueHints(true),
                    TextColumn::make('code_col')->attribute('status')->component(CodeCell::make())->allowAiValueHints(true),
                    TextColumn::make('link_col')->attribute('status')->component(LinkCell::make())->allowAiValueHints(true),
                    TextColumn::make('stack_col')->attribute('status')->component(StackCell::make())->allowAiValueHints(true),
                    TextColumn::make('avatar_col')->attribute('status')->component(AvatarCell::make())->allowAiValueHints(true),
                    TextColumn::make('editable_col')->attribute('status')->component(EditableTextCell::make())->allowAiValueHints(true),
                    TextColumn::make('aliased_excluded_attr')->attribute('status')->allowAiValueHints(true),
                    TextColumn::make('aliased_sensitive_attr')->attribute('internal_secret')->allowAiValueHints(true),
                    TextColumn::make('order_number'), // no allowAiValueHints(true)
                ];
            }
        };

        $aiConfig = AiConfig::make()
            ->valueHints(true, minOccurrences: 2)
            ->excludeColumns(['status']);

        DB::enableQueryLog();
        DB::flushQueryLog();

        $schema = (new AiSchemaSanitizer)->buildSchema(
            $table,
            $table->resolveConfig(),
            $aiConfig,
            Request::create('/orders'),
        );

        // Every column was excluded from DB probes -> zero SQL queries!
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();

        foreach ($schema->columns as $col) {
            $this->assertArrayNotHasKey('value_hints', $col, "Column [{$col['key']}] must not emit value_hints.");
        }
    }

    public function test_disabled_emits_zero_queries_even_with_allow_ai_value_hints(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'paid', 'amount_cents' => 100]);
        Order::create(['order_number' => 'ORD-2', 'status' => 'paid', 'amount_cents' => 100]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status')->allowAiValueHints(true),
                ];
            }
        };

        DB::enableQueryLog();
        DB::flushQueryLog();

        $schema = (new AiSchemaSanitizer)->buildSchema(
            $table,
            $table->resolveConfig(),
            AiConfig::make()->valueHints(false),
            Request::create('/orders'),
        );

        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertArrayNotHasKey('value_hints', $schema->columns[0]);
    }

    public function test_cache_hits_same_actor_misses_different_actor_and_ttl_zero_disables_caching(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'paid', 'amount_cents' => 100]);
        Order::create(['order_number' => 'ORD-2', 'status' => 'paid', 'amount_cents' => 100]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status')->allowAiValueHints(true),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->valueHints(true, ttlSeconds: 900, minOccurrences: 2);
        $sanitizer = new AiSchemaSanitizer;

        $actor1ReqA = Request::create('/orders');
        $actor1ReqA->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 101]));
        $actor1ReqB = Request::create('/orders');
        $actor1ReqB->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 101]));
        $actor2Req = Request::create('/orders');
        $actor2Req->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 202]));

        DB::enableQueryLog();
        DB::flushQueryLog();
        $first = $sanitizer->buildSchema($table, $config, $aiConfig, $actor1ReqA);
        $this->assertCount(1, DB::getQueryLog());
        $this->assertSame(['paid'], $first->columns[0]['value_hints']);

        // Second request for same actor hits shared cache -> 0 queries
        DB::flushQueryLog();
        $second = $sanitizer->buildSchema($table, $config, $aiConfig, $actor1ReqB);
        $this->assertCount(0, DB::getQueryLog());
        $this->assertSame(['paid'], $second->columns[0]['value_hints']);

        // Different actor misses -> 1 query
        DB::flushQueryLog();
        $third = $sanitizer->buildSchema($table, $config, $aiConfig, $actor2Req);
        $this->assertCount(1, DB::getQueryLog());
        $this->assertSame(['paid'], $third->columns[0]['value_hints']);

        // TTL 0 disables caching across requests
        $noCacheConfig = AiConfig::make()->valueHints(true, ttlSeconds: 0, minOccurrences: 2);
        DB::flushQueryLog();
        $sanitizer->buildSchema($table, $config, $noCacheConfig, Request::create('/orders'));
        $this->assertCount(1, DB::getQueryLog());

        DB::flushQueryLog();
        $sanitizer->buildSchema($table, $config, $noCacheConfig, Request::create('/orders'));
        $this->assertCount(1, DB::getQueryLog());

        DB::disableQueryLog();
    }

    public function test_actor_isolation_via_before_query_scope(): void
    {
        Order::create(['order_number' => 'ORD-A1', 'status' => 'north_only', 'currency' => 'USD', 'amount_cents' => 100]);
        Order::create(['order_number' => 'ORD-A2', 'status' => 'north_only', 'currency' => 'USD', 'amount_cents' => 100]);
        Order::create(['order_number' => 'ORD-B1', 'status' => 'south_only', 'currency' => 'EUR', 'amount_cents' => 100]);
        Order::create(['order_number' => 'ORD-B2', 'status' => 'south_only', 'currency' => 'EUR', 'amount_cents' => 100]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function beforeQuery(Builder $query, TableQueryContext $context): void
            {
                $region = $context->request->user()?->region ?? null;
                if (is_string($region)) {
                    $query->where('currency', $region);
                }
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status')->allowAiValueHints(true),
                ];
            }
        };

        $northReq = Request::create('/orders');
        $northReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1, 'region' => 'USD']));

        $southReq = Request::create('/orders');
        $southReq->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2, 'region' => 'EUR']));

        $sanitizer = new AiSchemaSanitizer;
        $aiConfig = AiConfig::make()->valueHints(true, minOccurrences: 2);

        $northSchema = $sanitizer->buildSchema($table, $table->resolveConfig(), $aiConfig, $northReq);
        $southSchema = $sanitizer->buildSchema($table, $table->resolveConfig(), $aiConfig, $southReq);

        $this->assertSame(['north_only'], $northSchema->columns[0]['value_hints']);
        $this->assertSame(['south_only'], $southSchema->columns[0]['value_hints']);
    }

    public function test_values_are_sanitized_over_80_chars_skipped_and_empty_duplicates_collapsed(): void
    {
        // Control bytes & bidi -> cleaned to 'clean' (collapsing duplicate with plain 'clean')
        Order::create(['order_number' => 'O1', 'status' => "clean\x00\u{202E}", 'amount_cents' => 10]);
        Order::create(['order_number' => 'O2', 'status' => 'clean', 'amount_cents' => 10]);

        // Only whitespace/control bytes -> empty -> skipped
        Order::create(['order_number' => 'O3', 'status' => "   \x00\u{202A}  ", 'amount_cents' => 10]);
        Order::create(['order_number' => 'O4', 'status' => "   \x00\u{202A}  ", 'amount_cents' => 10]);

        // > 80 chars -> skipped
        $longValue = str_repeat('x', 85);
        Order::create(['order_number' => 'O5', 'status' => $longValue, 'amount_cents' => 10]);
        Order::create(['order_number' => 'O6', 'status' => $longValue, 'amount_cents' => 10]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status')->allowAiValueHints(true),
                ];
            }
        };

        $schema = (new AiSchemaSanitizer)->buildSchema(
            $table,
            $table->resolveConfig(),
            AiConfig::make()->valueHints(true, minOccurrences: 1),
            Request::create('/orders'),
        );

        $this->assertSame(['clean'], $schema->columns[0]['value_hints']);
    }

    public function test_truncated_text_cell_is_eligible_for_value_hints(): void
    {
        Order::create(['order_number' => 'O1', 'status' => 'paid', 'amount_cents' => 10]);
        Order::create(['order_number' => 'O2', 'status' => 'paid', 'amount_cents' => 10]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status')->component(TruncatedTextCell::make())->allowAiValueHints(true),
                ];
            }
        };

        $schema = (new AiSchemaSanitizer)->buildSchema(
            $table,
            $table->resolveConfig(),
            AiConfig::make()->valueHints(true, minOccurrences: 2),
            Request::create('/orders'),
        );

        $this->assertSame(['paid'], $schema->columns[0]['value_hints']);
    }

    public function test_cache_isolation_across_tenant_scopes_route_parameters_and_guard_classes(): void
    {
        Order::create(['order_number' => 'ORD-T1-A', 'status' => 'tenant_alpha', 'currency' => 'USD', 'amount_cents' => 100]);
        Order::create(['order_number' => 'ORD-T1-B', 'status' => 'tenant_alpha', 'currency' => 'USD', 'amount_cents' => 100]);
        Order::create(['order_number' => 'ORD-T2-A', 'status' => 'tenant_beta', 'currency' => 'EUR', 'amount_cents' => 100]);
        Order::create(['order_number' => 'ORD-T2-B', 'status' => 'tenant_beta', 'currency' => 'EUR', 'amount_cents' => 100]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function beforeQuery(Builder $query, TableQueryContext $context): void
            {
                $tenant = $context->request->headers->get('X-Tenant');
                if ($tenant === 't1') {
                    $query->where('currency', 'USD');
                } elseif ($tenant === 't2') {
                    $query->where('currency', 'EUR');
                }

                $routeOrg = $context->table->context()->route('org');
                if ($routeOrg === 'org-a') {
                    $query->where('currency', 'USD');
                } elseif ($routeOrg === 'org-b') {
                    $query->where('currency', 'EUR');
                }
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status')->allowAiValueHints(true),
                ];
            }
        };

        config()->set('tabula.preferences.drivers.database.scope_resolver', static fn (Request $req): ?string => $req->headers->get('X-Tenant'));

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->valueHints(true, ttlSeconds: 900, minOccurrences: 2);
        $sanitizer = new AiSchemaSanitizer;

        // 1. Same actor ID (101) across different tenant scopes
        $reqT1 = Request::create('/orders', 'GET', [], [], [], ['HTTP_X_TENANT' => 't1']);
        $reqT1->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 101]));
        $reqT2 = Request::create('/orders', 'GET', [], [], [], ['HTTP_X_TENANT' => 't2']);
        $reqT2->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 101]));

        $schemaT1 = $sanitizer->buildSchema($table, $config, $aiConfig, $reqT1);
        $schemaT2 = $sanitizer->buildSchema($table, $config, $aiConfig, $reqT2);

        $this->assertSame(['tenant_alpha'], $schemaT1->columns[0]['value_hints']);
        $this->assertSame(['tenant_beta'], $schemaT2->columns[0]['value_hints']);

        // 2. Same actor ID (101) and no tenant header across different route parameters
        $tableOrgA = $table->withContext(new TableContext(routeParameters: ['org' => 'org-a']));
        $tableOrgB = $table->withContext(new TableContext(routeParameters: ['org' => 'org-b']));

        $reqOrgA = Request::create('/org-a/orders');
        $reqOrgA->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 101]));
        $reqOrgB = Request::create('/org-b/orders');
        $reqOrgB->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 101]));

        $schemaOrgA = $sanitizer->buildSchema($tableOrgA, $config, $aiConfig, $reqOrgA);
        $schemaOrgB = $sanitizer->buildSchema($tableOrgB, $config, $aiConfig, $reqOrgB);

        $this->assertSame(['tenant_alpha'], $schemaOrgA->columns[0]['value_hints']);
        $this->assertSame(['tenant_beta'], $schemaOrgB->columns[0]['value_hints']);

        // 3. Different user classes (multi-guard) with identical auth ID (101) must not share cache
        $guardTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function beforeQuery(Builder $query, TableQueryContext $context): void
            {
                $user = $context->request->user();
                if ($user !== null && $user::class !== GenericUser::class) {
                    $query->where('currency', 'EUR');
                } else {
                    $query->where('currency', 'USD');
                }
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status')->allowAiValueHints(true),
                ];
            }
        };

        $guardReq1 = Request::create('/orders');
        $guardReq1->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 101]));
        $guardReq2 = Request::create('/orders');
        $guardReq2->setUserResolver(static fn (): GenericUser => new class(['id' => 101]) extends GenericUser {});

        $guardSchema1 = $sanitizer->buildSchema($guardTable, $guardTable->resolveConfig(), $aiConfig, $guardReq1);
        $guardSchema2 = $sanitizer->buildSchema($guardTable, $guardTable->resolveConfig(), $aiConfig, $guardReq2);

        $this->assertSame(['tenant_alpha'], $guardSchema1->columns[0]['value_hints']);
        $this->assertSame(['tenant_beta'], $guardSchema2->columns[0]['value_hints']);
    }

    public function test_octane_flush_request_cache_clears_hint_memos_without_shared_store(): void
    {
        Order::create(['order_number' => 'O1', 'status' => 'alpha', 'amount_cents' => 10]);
        Order::create(['order_number' => 'O2', 'status' => 'alpha', 'amount_cents' => 10]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status')->allowAiValueHints(true),
                ];
            }
        };

        $sanitizer = new AiSchemaSanitizer;
        $resolver = $this->app->make(AiValueHintResolver::class);
        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->valueHints(true, ttlSeconds: 900, minOccurrences: 2);

        $originalCache = $this->app->make('cache');
        $this->app->offsetUnset('cache');

        try {
            $req1 = Request::create('/orders');
            $builder = TableBuilder::resolve($table, $config, $req1);
            $candidates = $builder->columns();

            DB::enableQueryLog();
            DB::flushQueryLog();
            $h1 = $resolver->resolve($table, $config, $aiConfig, $candidates, $builder, $req1);
            $this->assertSame(['status' => ['alpha']], $h1);
            $this->assertCount(1, DB::getQueryLog());

            Order::create(['order_number' => 'O3', 'status' => 'beta', 'amount_cents' => 10]);
            Order::create(['order_number' => 'O4', 'status' => 'beta', 'amount_cents' => 10]);

            // Same Request hits AiValueHintResolver::$requestCache with 0 queries
            DB::flushQueryLog();
            $h1Memo = $resolver->resolve($table, $config, $aiConfig, $candidates, $builder, $req1);
            $this->assertSame(['status' => ['alpha']], $h1Memo);
            $this->assertCount(0, DB::getQueryLog());

            // Sequential Request does not share stale request memo
            $req2 = Request::create('/orders');
            $s2 = $sanitizer->buildSchema($table, $config, $aiConfig, $req2);
            $this->assertSame(['alpha', 'beta'], $s2->columns[0]['value_hints']);

            // Flushing req1 clears both AiSchemaSanitizer & AiValueHintResolver request caches
            AiSchemaSanitizer::flushRequestCache($req1);
            $s1Refreshed = $sanitizer->buildSchema($table, $config, $aiConfig, $req1);
            $this->assertSame(['alpha', 'beta'], $s1Refreshed->columns[0]['value_hints']);
        } finally {
            DB::disableQueryLog();
            $this->app->instance('cache', $originalCache);
        }
    }
}
