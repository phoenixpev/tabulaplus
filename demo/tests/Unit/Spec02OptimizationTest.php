<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Actions\ActionExecutor;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Broadcasting\TableBroadcastHelper;
use Tabula\Columns\DateColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\RowKeyEncoder;
use Tabula\Enums\ExecutionMode;
use Tabula\Events\TableActionExecuted;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exceptions\InvalidScopeTokenException;
use Tabula\Filters\SelectFilter;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Routing\SubTableScopeToken;
use Tabula\Security\DeterministicEncryptedRowKeyEncoder;
use Tabula\Security\HmacSivCipher;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowLockManager;
use Tabula\TableConfig;
use Tabula\TableContext;
use Tabula\TabulaManager;
use Tests\TestCase;

final class Spec02OptimizationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_crypto_encoders_emit_byte_for_byte_baseline_vectors_and_rotate_keys_safely(): void
    {
        $key = 'base64:'.base64_encode(str_repeat('K', 32));
        $encoder = new DeterministicEncryptedRowKeyEncoder($key);
        $scopeToken = new SubTableScopeToken($key);

        $this->assertSame('tb1_3C9c2-gdl07rqoQ5TQf5Rf9kSg', $encoder->encode(42, 'orders', 'team=acme', null));
        $this->assertSame('tb1_4iXqCSth3x8aRZx-eXihkD7smg', $encoder->encode(42, 'orders', 'team=acme', 'user:7'));
        $this->assertSame('tb1_vMrUfqbwRijRRC0IgrR7xinkgtw', $encoder->encode('007', 'orders', '', null));
        $this->assertSame('tb1_VSUVKNXXLmo-RzqNOzLcwB4S', $encoder->encode(0, 'orders', '', 'guest'));
        $this->assertSame(
            'tb1_8eckR42HjxgDBQlcACMhulthBoZixvPHoCE10S4wYuH8NGQNyZxThKGYRA',
            $encoder->encode('01ARZ3NDEKTSV4RRFFQ69G5FAV', 'orders', 'team=acme', 'user:1'),
        );

        // Distinguish null actorScope vs empty string '' actorScope cleanly in 1-slot AAD cache.
        $nullActorToken = $encoder->encode(42, 'orders', 'team=acme', null);
        $emptyActorToken = $encoder->encode(42, 'orders', 'team=acme', '');
        $this->assertNotSame($nullActorToken, $emptyActorToken);
        $this->assertSame(42, $encoder->decode($emptyActorToken, 'orders', 'team=acme', ''));

        $this->assertSame(
            'tb_sc_6E9aAcKWHyR_oJT89xl5qbSKUhz-MsMN47MrQ9vqZdFoRsp5oCNeEA5jJ1Q-VWP5wnfmci2aMJvZOgtJwB6wUvwkZCgWv2ma',
            $scopeToken->encode([['type' => 'sub_table', 'key' => 'items', 'row_key' => 'tb1_abc']], 'orders', '{"team":"acme"}', 2),
        );
        $this->assertSame(
            'tb_sc_zaaVz6w2T7gn--WCtrQLLDygz7qWrxpVVOHnEGIA1b8fOUm4U7cUKQlEDgZBmGYDBURdYtkVKTdxOyJYdUTt7AJToffKX29hdffnqjeslCHlNXtPiejhTKemOYXCFq6U5VKUCqo8urc5sQcCMITTZ2_hgcFp2veByBM',
            $scopeToken->encode([
                ['type' => 'sub_table', 'key' => 'items', 'row_key' => 'tb1_abc'],
                ['type' => 'table_modal', 'key' => 'audit', 'row_key' => ''],
            ], 'orders', '', 2),
        );

        // Broadcast helper uses shared HmacSivCipher::decodeKeyMaterial() with identical output.
        config()->set('tabula.security.hmac_key', '');
        config()->set('app.key', $key);
        $this->assertSame('a1O10vEp4mRH_hq5rSaOb4', TableBroadcastHelper::encodeRef('orders', 42));

        // Mid-process key rotation & >32 FIFO cache eviction including numeric-string keys.
        $oldKey = config('app.key');
        $oldPrev = config('app.previous_keys');

        try {
            $liveEncoder = new DeterministicEncryptedRowKeyEncoder;
            $liveScope = new SubTableScopeToken;

            config()->set('app.key', 'base64:'.base64_encode(str_repeat('A', 32)));
            config()->set('app.previous_keys', []);
            $firstToken = $liveEncoder->encode(99, 'orders');
            $firstScope = $liveScope->encode([['type' => 'sub_table', 'key' => 'items', 'row_key' => 'r1']], 'orders');

            // Rotate through >32 numeric raw keys + base64 keys to exercise bounded FIFO eviction.
            for ($i = 1; $i <= 40; $i++) {
                $rotKey = str_pad((string) (100000 + $i), 32, '0', STR_PAD_LEFT);
                config()->set('app.key', $rotKey);
                $tok = $liveEncoder->encode(99, 'orders');
                $this->assertSame(99, $liveEncoder->decode($tok, 'orders'));
                $this->assertSame($rotKey, HmacSivCipher::decodeKeyMaterial($rotKey));
            }

            $finalKey = 'base64:'.base64_encode(str_repeat('Z', 32));
            config()->set('app.key', $finalKey);
            config()->set('app.previous_keys', ['base64:'.base64_encode(str_repeat('A', 32))]);

            $rotatedToken = $liveEncoder->encode(99, 'orders');
            $this->assertNotSame($firstToken, $rotatedToken);
            $this->assertSame(99, $liveEncoder->decode($firstToken, 'orders'));
            $this->assertSame(99, $liveEncoder->decode($rotatedToken, 'orders'));
            $this->assertSame(
                [['type' => 'sub_table', 'key' => 'items', 'row_key' => 'r1']],
                $liveScope->decode($firstScope, 'orders'),
            );

            // Enforce 128-char row key limit and 8192-char scope token limit.
            try {
                $liveEncoder->encode(str_repeat('x', 80), 'orders');
                $this->fail('Expected InvalidRowKeyException::exceedsMaxLength().');
            } catch (InvalidRowKeyException $e) {
                $this->assertSame('Encoded row key token exceeds the 128-character limit.', $e->getMessage());
            }

            try {
                $liveScope->encode([['type' => 'sub_table', 'key' => 'items', 'row_key' => str_repeat('y', 7000)]], 'orders');
                $this->fail('Expected InvalidScopeTokenException::malformed().');
            } catch (InvalidScopeTokenException $e) {
                $this->assertSame(403, $e->httpStatus);
            }
        } finally {
            config()->set('app.key', $oldKey);
            config()->set('app.previous_keys', $oldPrev);
        }
    }

    public function test_serializer_invokes_broadcast_closure_once_per_50_row_page_and_serialize_row_models_batches_locks(): void
    {
        Order::factory()->count(50)->create();

        $broadcastCalls = 0;

        $table = new class($broadcastCalls) extends AbstractTable
        {
            public int $columnsCalls = 0;

            public function __construct(public int &$broadcastCalls) {}

            public function query(): Builder
            {
                return Order::query()->orderBy('id');
            }

            public function columns(): array
            {
                $this->columnsCalls++;

                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('tier')->jsonPath('metadata->tier'),
                    DateColumn::make('ordered_at')->highlightWhenPast('warning', 'Past due'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->perPageOptions([50])
                    ->defaultPerPage(50)
                    ->lockOnEdit()
                    ->listen(function (): string {
                        $this->broadcastCalls++;

                        return 'orders.channel';
                    });
            }
        };

        $config = $table->resolveConfig();
        $state = new TableQueryState(perPage: 50, now: '2026-12-08T12:00:00Z', timezone: 'America/New_York');
        $request = Request::create('/orders');
        $user = User::factory()->create();
        $request->setUserResolver(static fn (): User => $user);

        // Spy cache store to verify locksForRows() runs once (50 gets, or 1 batch) vs 50 separate serializeRow calls.
        $cacheGets = 0;
        $innerStore = new ArrayStore;
        $spyStore = new class($innerStore, $cacheGets) extends ArrayStore
        {
            public function __construct(
                private readonly ArrayStore $inner,
                private int &$cacheGets,
            ) {
                parent::__construct();
            }

            public function get($key): mixed
            {
                $this->cacheGets++;

                return $this->inner->get($key);
            }

            public function put($key, $value, $seconds): bool
            {
                return $this->inner->put($key, $value, $seconds);
            }
        };

        $previousStore = config('cache.default');
        Cache::extend('spec02_spy', static fn (): CacheRepository => new CacheRepository($spyStore));
        config()->set('cache.stores.spec02_spy', ['driver' => 'spec02_spy']);
        config()->set('cache.default', 'spec02_spy');
        Cache::forgetDriver('spec02_spy');

        try {
            $otherUser = User::factory()->create();
            $otherRequest = Request::create('/orders');
            $otherRequest->setUserResolver(static fn (): User => $otherUser);

            $lockManager = $this->app->make(RowLockManager::class);
            $lockedOrder = Order::query()->orderBy('id')->firstOrFail();
            $lockManager->acquire($table->name(), $lockedOrder->id, $otherRequest, 60);

            $engine = $this->app->make(TableQueryEngine::class);
            $serializer = $this->app->make(TablePayloadSerializer::class);

            $execution = $engine->execute($table, $config, $state, $request);
            $payload = $serializer->serialize($table, $config, $state, $execution, $request);

            // Broadcast Closure executed exactly 1 time for the entire 50-row page!
            $this->assertSame(1, $broadcastCalls);
            $this->assertCount(50, $payload['data']);
            $this->assertSame(
                TableBroadcastHelper::encodeRef($table->name(), $lockedOrder->id),
                $payload['data'][0]['_ref'],
            );
            $this->assertSame($otherUser->name, $payload['data'][0]['_locked_by']['name'] ?? null);

            // serializeRowModels() preserves explicit ordering, matches serialize(), reuses WeakMap TableBuilder memoization on the same request (0 calls), and resolves at most once on a fresh request.
            $models = $execution->result->rows->reverse()->values();
            $table->columnsCalls = 0;
            $batchRows = $serializer->serializeRowModels($table, $config, $state, $models, $request);
            $this->assertSame(0, $table->columnsCalls);
            $this->assertCount(50, $batchRows);
            $this->assertSame(array_reverse($payload['data']), $batchRows);

            $freshRequest = Request::create('/orders');
            $freshRequest->setUserResolver(static fn (): User => $user);
            $freshBatchRows = $serializer->serializeRowModels($table, $config, $state, $models, $freshRequest);
            $this->assertSame(1, $table->columnsCalls);
            $this->assertSame($batchRows, $freshBatchRows);

            // Empty iterable returns [] without building context.
            $this->assertSame([], $serializer->serializeRowModels($table, $config, $state, [], $request));
        } finally {
            config()->set('cache.default', $previousStore);
        }
    }

    public function test_abstract_table_name_and_column_optimizations_preserve_semantics_and_late_relation_resolvers(): void
    {
        // AbstractTable::name() caches named classes and skips anonymous classes.
        $namedA = new Spec02SampleOrdersTable;
        $namedB = new Spec02SampleOrdersTable;
        $this->assertSame('spec02_sample_orders', $namedA->name());
        $this->assertSame('spec02_sample_orders', $namedB->name());

        $anon1 = new class extends AbstractTable
        {
            public function columns(): array
            {
                return [];
            }
        };
        $anon2 = new class extends AbstractTable
        {
            public function columns(): array
            {
                return [];
            }
        };
        $this->assertSame('table', $anon1->name());
        $this->assertSame('table', $anon2->name());

        // Column::jsonPath() $dotJsonPath & CarbonImmutable resolveCellMeta() parity.
        $col = DateColumn::make('shipped_at')
            ->jsonPath('meta->dates->shipped_at')
            ->highlightWhenPast('danger', 'Late');

        $row = ['meta' => ['dates' => ['shipped_at' => '2026-12-01T10:00:00Z']]];
        $extracted = $col->extractValue($row);
        $this->assertSame('2026-12-01T10:00:00Z', $extracted);

        $isoMeta = $col->resolveCellMeta($row, $extracted, 'America/New_York', '2026-12-08T12:00:00Z');
        $carbonUtc = CarbonImmutable::parse('2026-12-08T12:00:00Z')->setTimezone('UTC');
        $carbonNy = $carbonUtc->setTimezone('America/New_York');

        $this->assertSame($isoMeta, $col->resolveCellMeta($row, $extracted, 'America/New_York', $carbonUtc));
        $this->assertSame($isoMeta, $col->resolveCellMeta($row, $extracted, 'America/New_York', $carbonNy));
        $this->assertSame(['tone' => 'danger', 'tooltip' => 'Late'], $isoMeta);

        // Column::isSafeRelationMethod() caches reflection while keeping resolveRelationUsing() dynamic.
        $order = new Order;
        $this->assertTrue(TextColumn::isSafeRelationMethod($order, 'customer'));
        $this->assertTrue(TextColumn::isSafeRelationMethod($order, 'items'));
        $this->assertFalse(TextColumn::isSafeRelationMethod($order, 'delete'));
        $this->assertFalse(TextColumn::isSafeRelationMethod($order, 'restore'));
        $this->assertFalse(TextColumn::isSafeRelationMethod($order, 'forceDelete'));
        $this->assertFalse(TextColumn::isSafeRelationMethod($order, 'save'));
        $this->assertFalse(TextColumn::isSafeRelationMethod($order, 'lateDynamicOwner'));

        Order::resolveRelationUsing('lateDynamicOwner', static fn (Order $m) => $m->belongsTo(Customer::class, 'customer_id'));
        $this->assertTrue(TextColumn::isSafeRelationMethod($order, 'lateDynamicOwner'));
    }

    public function test_policy_resolver_isolates_request_instances_and_table_clones_while_caching_reflection(): void
    {
        Spec02TrackingPolicy::$constructions = 0;
        Spec02TrackingPolicy::$beforeCalls = 0;

        $table = new class extends AbstractTable
        {
            public int $queryCalls = 0;

            public function query(): Builder
            {
                $this->queryCalls++;

                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy(Spec02TrackingPolicy::class);
            }
        };

        $config = $table->resolveConfig();
        $userOne = new User(['id' => 1, 'name' => 'Allow']);
        $userTwo = new User(['id' => 2, 'name' => 'Deny']);

        $req1 = Request::create('/orders');
        $req1->setUserResolver(static fn (): User => $userOne);

        $orders = Order::factory()->count(15)->create();

        // Within a single Request, policy instance is constructed once and resolveModelClass() queries once.
        $this->assertTrue(PolicyResolver::authorizeTable($table, $config, $req1));
        foreach ($orders as $order) {
            $this->assertTrue(PolicyResolver::allows($req1, $config, $table, 'update', $order));
        }
        $this->assertSame(1, Spec02TrackingPolicy::$constructions);
        $this->assertSame(1, $table->queryCalls);

        // Different Request constructs a fresh policy instance and evaluates for the new user (Octane safe).
        $req2 = Request::create('/orders');
        $req2->setUserResolver(static fn (): User => $userTwo);

        $this->assertFalse(PolicyResolver::authorizeTable($table, $config, $req2));
        $this->assertSame(2, Spec02TrackingPolicy::$constructions);

        // Table clone via withContext() gets its own WeakMap entry in resolveModelClass().
        $clonedTable = $table->withContext(TableContext::empty()->withRouteParams(['team' => 'acme']));
        $clonedTable->queryCalls = 0;

        $req3 = Request::create('/orders');
        $req3->setUserResolver(static fn (): User => $userOne);
        $this->assertTrue(PolicyResolver::authorizeTable($clonedTable, $config, $req3));
        $this->assertTrue(PolicyResolver::allows($req3, $config, $clonedTable, 'create'));
        $this->assertSame(1, $clonedTable->queryCalls);
    }

    public function test_action_executor_skips_reencoding_on_valid_bulk_actions_and_validator_handles_numeric_zero_filter_keys(): void
    {
        $orders = Order::factory()->count(50)->create(['status' => OrderStatus::Pending]);

        $counts = new class
        {
            public int $encodeCalls = 0;

            public int $decodeCalls = 0;
        };

        $innerEncoder = new DeterministicEncryptedRowKeyEncoder;
        $this->app->make(TabulaManager::class)->extendRowKeyEncoder(
            'counting',
            static fn (): RowKeyEncoder => new class($innerEncoder, $counts) implements RowKeyEncoder
            {
                public function __construct(
                    private readonly RowKeyEncoder $inner,
                    private readonly object $counts,
                ) {}

                public function encode(string|int $rawKey, string $tableName, string $routeScope = '', ?string $actorScope = null): string
                {
                    $this->counts->encodeCalls++;

                    return $this->inner->encode($rawKey, $tableName, $routeScope, $actorScope);
                }

                public function decode(string $token, string $tableName, string $routeScope = '', ?string $actorScope = null): string|int
                {
                    $this->counts->decodeCalls++;

                    return $this->inner->decode($token, $tableName, $routeScope, $actorScope);
                }
            },
        );

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('0')->options(['a' => 'A']),
                    SelectFilter::make('status')->options(['pending' => 'Pending']),
                ];
            }

            public function bulkActions(): array
            {
                return [
                    BulkAction::make('sync_bulk', 'Sync Bulk')
                        ->eligibleWhen(static fn (Order $o): bool => $o->status !== OrderStatus::Cancelled)
                        ->maxRecords(100)
                        ->mode(ExecutionMode::Sync)
                        ->handle(static fn () => ActionResult::success('Done')),
                    BulkAction::make('queued_bulk', 'Queued Bulk')
                        ->maxRecords(100)
                        ->mode(ExecutionMode::Queued)
                        ->handle(static fn () => ActionResult::success('Queued')),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->rowKeyEncoder('counting');
            }
        };

        $config = $table->resolveConfig();
        $tokens = $orders->map(static fn (Order $o): string => $innerEncoder->encode($o->id, $table->name()))->all();

        Event::fake([TableActionExecuted::class]);
        $executor = $this->app->make(ActionExecutor::class);

        // 1. Valid 50-row sync bulk action performs 0 encode() calls and preserves exact affectedKeys.
        $counts->encodeCalls = 0;
        $counts->decodeCalls = 0;

        $syncResponse = $executor->executeRequest($table, $config, Request::create('/orders/action', 'POST', [
            'scope' => 'bulk',
            'action' => 'sync_bulk',
            'keys' => $tokens,
        ]));

        $this->assertSame(200, $syncResponse->getStatusCode());
        $this->assertSame(50, $counts->decodeCalls);
        $this->assertSame(0, $counts->encodeCalls);

        Event::assertDispatched(TableActionExecuted::class, static function (TableActionExecuted $event) use ($tokens): bool {
            return $event->affectedCount === 50 && $event->affectedKeys === $tokens;
        });

        // 2. Valid 50-row queued bulk action performs 0 encode() calls.
        Queue::fake();
        $counts->encodeCalls = 0;
        $counts->decodeCalls = 0;

        $queuedResponse = $executor->executeRequest($table, $config, Request::create('/orders/action', 'POST', [
            'scope' => 'bulk',
            'action' => 'queued_bulk',
            'keys' => $tokens,
        ]));

        $this->assertSame(202, $queuedResponse->getStatusCode());
        $this->assertSame(50, $counts->decodeCalls);
        $this->assertSame(0, $counts->encodeCalls);
        Queue::assertPushed(RunBulkActionJob::class);

        // 3. Ineligible row branch encodes ONLY the offending row.
        $orders[0]->update(['status' => OrderStatus::Cancelled]);
        $counts->encodeCalls = 0;

        try {
            $executor->executeRequest($table, $config, Request::create('/orders/action', 'POST', [
                'scope' => 'bulk',
                'action' => 'sync_bulk',
                'keys' => $tokens,
            ]));
            $this->fail('Expected ValidationException for ineligible row.');
        } catch (ValidationException $e) {
            $this->assertSame(1, $counts->encodeCalls);
            $this->assertStringContainsString($tokens[0], $e->errors()['keys'][0]);
        }

        // 4. TableRequestValidator::findUnknownFilterKeys() handles numeric / '0' string keys via array_flip() + isset().
        $validator = $this->app->make(TableRequestValidator::class);
        $validState = $validator->validate($table, $config, Request::create('/orders', 'GET', [
            'filters' => ['0' => 'a', 'status' => 'pending'],
        ]));
        $this->assertSame('a', $validState->filters['0']);

        try {
            $validator->validate($table, $config, Request::create('/orders', 'GET', [
                'filters' => ['00' => 'bad', '1' => 'bad'],
            ]));
            $this->fail('Expected ValidationException for unknown numeric filter keys.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('filters.00', $e->errors());
            $this->assertArrayHasKey('filters.1', $e->errors());
        }
    }
}

final class Spec02SampleOrdersTable extends AbstractTable
{
    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }
}

final class Spec02TrackingPolicy
{
    public static int $constructions = 0;

    public static int $beforeCalls = 0;

    public function __construct()
    {
        self::$constructions++;
    }

    public function before(?User $user, string $ability): ?bool
    {
        self::$beforeCalls++;

        if ($user?->name === 'Deny') {
            return false;
        }

        return null;
    }

    public function viewAny(?User $user = null): bool
    {
        return $user?->name === 'Allow';
    }

    public function create(?User $user = null): bool
    {
        return $user?->name === 'Allow';
    }

    public function update(?User $user, Order $order): bool
    {
        return $user?->name === 'Allow';
    }
}
