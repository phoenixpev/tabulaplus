<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Tabula\AbstractTable;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSourceResult;
use Tabula\Contracts\RowKeyEncoder;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\PinPosition;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Query\TableExecutionResult;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\TableConfig;
use Tabula\TabulaManager;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TablePayloadSerializerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_emits_frozen_v1_wire_envelope_if_none_match_schema_and_debug_telemetry(): void
    {
        $order = Order::create([
            'order_number' => 'ORD-001',
            'amount_cents' => 24500,
            'currency' => 'EUR',
            'is_priority' => true,
        ]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable()->defaultPin(PinPosition::Left),
                    MoneyColumn::make('amount_cents')->currencyColumn('currency')->sortable(),
                    TextColumn::make('notes')->hiddenByDefault(),
                ];
            }

            public function rowTone(mixed $row): ?string
            {
                return $row->is_priority ? 'warning' : null;
            }

            public function rowUrl(mixed $row, Request $request): ?string
            {
                return '/orders/'.$row->id;
            }

            public function afterPaginate(Collection $pageModels, TableQueryContext $context): array
            {
                return ['batch_tag' => 'preloaded-ok'];
            }

            public function transformRow(array $serializedRow, mixed $row, TableQueryContext $context): array
            {
                $serializedRow['meta']['batch_tag'] = $context->pageData('batch_tag');

                return $serializedRow;
            }

            public function configure(TableConfig $config): void
            {
                $config->debug(true)->allowRowSelection(true);
            }
        };

        $config = $table->resolveConfig();
        $state = new TableQueryState(now: '2026-12-05T00:00:00Z', timezone: 'UTC');
        $request = Request::create('/orders');

        $engine = $this->app->make(TableQueryEngine::class);
        $serializer = $this->app->make(TablePayloadSerializer::class);

        $execution = $engine->execute($table, $config, $state, $request);
        $payload = $serializer->serialize($table, $config, $state, $execution, $request);

        $this->assertSame(1, $payload['contract_version']);
        $this->assertNotEmpty($payload['schema_hash']);
        $this->assertIsArray($payload['schema']);
        $this->assertSame('table', $payload['schema']['name']);
        $this->assertSame(['order_number', 'amount_cents'], $payload['dynamic']['preferences']['columns']['visible']);
        $this->assertSame(['order_number', 'amount_cents', 'notes'], $payload['dynamic']['preferences']['columns']['order']);
        $this->assertSame(['left' => ['order_number'], 'right' => []], $payload['dynamic']['preferences']['columns']['pinned']);

        $this->assertCount(1, $payload['data']);
        $row = $payload['data'][0];

        $this->assertStringStartsWith('tb1_', $row['_key']);
        $this->assertSame('warning', $row['_tone']);
        $this->assertSame('/orders/'.$order->id, $row['_url']);
        $this->assertTrue($row['_selectable']);
        $this->assertSame(['amount_cents' => ['currency' => 'EUR']], $row['_component_props']);
        $this->assertSame('ORD-001', $row['cells']['order_number']);
        $this->assertSame(24500, $row['cells']['amount_cents']);
        $this->assertSame(['batch_tag' => 'preloaded-ok'], $row['meta']);

        $this->assertIsArray($payload['debug']);
        $this->assertGreaterThan(0, $payload['debug']['query_count']);
        $this->assertArrayHasKey('rows_ms', $payload['debug']['aggregate_timings']);

        // If-None-Match-Schema returns schema: null while preserving dynamic and data.
        $cachedSchemaRequest = Request::create('/orders', 'GET', server: [
            'HTTP_IF_NONE_MATCH_SCHEMA' => $payload['schema_hash'],
        ]);
        $secondPayload = $serializer->serialize($table, $config, $state, $execution, $cachedSchemaRequest);

        $this->assertSame($payload['schema_hash'], $secondPayload['schema_hash']);
        $this->assertNull($secondPayload['schema']);
        $this->assertNotEmpty($secondPayload['dynamic']);
        $this->assertCount(1, $secondPayload['data']);
    }

    public function test_rejects_missing_empty_and_non_scalar_row_keys_while_preserving_zero_keys(): void
    {
        Order::create(['order_number' => 'ORD-MISSING-KEY']);

        $this->app->make(TabulaManager::class)->extendRowKeyEncoder(
            'permissive',
            static fn (): RowKeyEncoder => new class implements RowKeyEncoder
            {
                public function encode(
                    string|int $rawKey,
                    string $tableName,
                    string $routeScope = '',
                    ?string $actorScope = null,
                ): string {
                    return (is_int($rawKey) ? 'i:' : 's:').(string) $rawKey;
                }

                public function decode(
                    string $token,
                    string $tableName,
                    string $routeScope = '',
                    ?string $actorScope = null,
                ): string|int {
                    return substr($token, 2);
                }
            },
        );

        $selectiveTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query()->select(['order_number']);
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function configure(TableConfig $config): void
            {
                $config->rowKeyEncoder('permissive');
            }
        };

        $state = new TableQueryState(now: '2026-12-05T00:00:00Z', timezone: 'UTC');
        $request = Request::create('/orders');
        $engine = $this->app->make(TableQueryEngine::class);
        $serializer = $this->app->make(TablePayloadSerializer::class);

        $selectiveConfig = $selectiveTable->resolveConfig();
        $selectiveExecution = $engine->execute($selectiveTable, $selectiveConfig, $state, $request);

        try {
            $serializer->serialize($selectiveTable, $selectiveConfig, $state, $selectiveExecution, $request);
            $this->fail('Expected InvalidRowKeyException when Eloquent query omits the configured rowKey.');
        } catch (InvalidRowKeyException $e) {
            $this->assertSame('The provided row key token is malformed.', $e->getMessage());
        }

        $zeroKeyContext = new TableQueryContext(
            table: $selectiveTable,
            config: $selectiveConfig,
            state: $state,
            request: $request,
            visibleColumns: $selectiveTable->columns(),
            visibleFilters: [],
            endpoint: 'get',
        );

        $zeroPayload = $serializer->serialize(
            $selectiveTable,
            $selectiveConfig,
            $state,
            new TableExecutionResult(
                result: new DataSourceResult(
                    rows: new Collection([
                        ['id' => 0, 'order_number' => 'ORD-INT-ZERO'],
                        ['id' => '0', 'order_number' => 'ORD-STR-ZERO'],
                    ]),
                    mode: PaginationMode::Offset,
                    currentPage: 1,
                    perPage: 10,
                    total: 2,
                    lastPage: 1,
                    from: 1,
                    to: 2,
                ),
                context: $zeroKeyContext,
            ),
            $request,
        );

        $this->assertSame('i:0', $zeroPayload['data'][0]['_key']);
        $this->assertSame('s:0', $zeroPayload['data'][1]['_key']);

        foreach ([null, '', true, 1.5, ['nested']] as $invalidKey) {
            $invalidExecution = new TableExecutionResult(
                result: new DataSourceResult(
                    rows: new Collection([
                        ['id' => $invalidKey, 'order_number' => 'ORD-BAD'],
                    ]),
                    mode: PaginationMode::Offset,
                    currentPage: 1,
                    perPage: 10,
                    total: 1,
                    lastPage: 1,
                    from: 1,
                    to: 1,
                ),
                context: $zeroKeyContext,
            );

            try {
                $serializer->serialize($selectiveTable, $selectiveConfig, $state, $invalidExecution, $request);
                $this->fail('Expected InvalidRowKeyException for invalid row key value.');
            } catch (InvalidRowKeyException $e) {
                $this->assertSame('The provided row key token is malformed.', $e->getMessage());
            }
        }
    }
}
