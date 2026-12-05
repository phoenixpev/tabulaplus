<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Queries\OrderTableQuery;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class OrderTableQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_executes_default_query_with_exact_contract_shape_and_no_timestamp_leakage(): void
    {
        $older = Order::factory()->create([
            'order_number' => 'ORD-1001',
            'customer_name' => 'Older Customer',
            'customer_email' => 'older@example.com',
            'category' => OrderCategory::Electronics,
            'status' => OrderStatus::Pending,
            'items_count' => 2,
            'amount_cents' => 15000,
            'ordered_at' => CarbonImmutable::parse('2026-11-01T10:00:00+00:00'),
        ]);

        $newer = Order::factory()->create([
            'order_number' => 'ORD-1002',
            'customer_name' => 'Newer Customer',
            'customer_email' => 'newer@example.com',
            'category' => OrderCategory::Software,
            'status' => OrderStatus::Completed,
            'items_count' => 4,
            'amount_cents' => 29900,
            'ordered_at' => CarbonImmutable::parse('2026-11-15T14:30:00+00:00'),
        ]);

        $result = (new OrderTableQuery)->execute();

        $this->assertSame(['data', 'meta', 'query'], array_keys($result));
        $this->assertCount(2, $result['data']);
        $this->assertSame($newer->id, $result['data'][0]['id']);
        $this->assertSame($older->id, $result['data'][1]['id']);

        $this->assertSame([
            'id',
            'order_number',
            'customer_name',
            'customer_email',
            'category',
            'status',
            'items_count',
            'amount_cents',
            'ordered_at',
        ], array_keys($result['data'][0]));

        $this->assertSame([
            'id' => $newer->id,
            'order_number' => 'ORD-1002',
            'customer_name' => 'Newer Customer',
            'customer_email' => 'newer@example.com',
            'category' => 'software',
            'status' => 'completed',
            'items_count' => 4,
            'amount_cents' => 29900,
            'ordered_at' => '2026-11-15T14:30:00+00:00',
        ], $result['data'][0]);

        $this->assertSame([
            'current_page' => 1,
            'per_page' => 10,
            'total' => 2,
            'last_page' => 1,
            'from' => 1,
            'to' => 2,
        ], $result['meta']);

        $this->assertSame([
            'page' => 1,
            'per_page' => 10,
            'sort' => 'ordered_at',
            'direction' => 'desc',
            'search' => '',
            'status' => '',
            'category' => '',
        ], $result['query']);
    }

    public function test_applies_deterministic_id_tie_breaker_when_sort_column_matches(): void
    {
        $timestamp = CarbonImmutable::parse('2026-11-20T12:00:00+00:00');

        $first = Order::factory()->create(['ordered_at' => $timestamp, 'amount_cents' => 5000]);
        $second = Order::factory()->create(['ordered_at' => $timestamp, 'amount_cents' => 5000]);
        $third = Order::factory()->create(['ordered_at' => $timestamp, 'amount_cents' => 5000]);

        $desc = (new OrderTableQuery)->execute([
            'sort' => 'amount_cents',
            'direction' => 'desc',
        ]);

        $this->assertSame(
            [$third->id, $second->id, $first->id],
            array_column($desc['data'], 'id'),
        );

        $asc = (new OrderTableQuery)->execute([
            'sort' => 'amount_cents',
            'direction' => 'asc',
        ]);

        $this->assertSame(
            [$first->id, $second->id, $third->id],
            array_column($asc['data'], 'id'),
        );
    }

    public function test_escapes_like_wildcards_and_matches_case_insensitively_across_three_columns(): void
    {
        $percentOrder = Order::factory()->create([
            'order_number' => 'ORD-50%OFF',
            'customer_name' => 'Alpha Corp',
            'customer_email' => 'billing@alpha.test',
        ]);

        $underscoreOrder = Order::factory()->create([
            'order_number' => 'ORD-2002',
            'customer_name' => 'Jane_Doe Studio',
            'customer_email' => 'jane@studio.test',
        ]);

        $backslashOrder = Order::factory()->create([
            'order_number' => 'ORD-2003',
            'customer_name' => 'Regular Name',
            'customer_email' => 'ops\\team@example.com',
        ]);

        Order::factory()->create([
            'order_number' => 'ORD-5000',
            'customer_name' => 'JaneXDoe Studio',
            'customer_email' => 'opsteam@example.com',
        ]);

        $query = new OrderTableQuery;

        $percentResult = $query->execute(['search' => '50%off']);
        $this->assertSame([$percentOrder->id], array_column($percentResult['data'], 'id'));

        $underscoreResult = $query->execute(['search' => 'JANE_DOE']);
        $this->assertSame([$underscoreOrder->id], array_column($underscoreResult['data'], 'id'));

        $backslashResult = $query->execute(['search' => 'ops\\team']);
        $this->assertSame([$backslashOrder->id], array_column($backslashResult['data'], 'id'));
    }

    public function test_combines_status_category_and_search_filters_without_or_precedence_bug(): void
    {
        $match = Order::factory()->create([
            'customer_name' => 'Acme Holdings',
            'status' => OrderStatus::Completed,
            'category' => OrderCategory::Software,
        ]);

        // Same search text, wrong status
        Order::factory()->create([
            'customer_name' => 'Acme Holdings',
            'status' => OrderStatus::Cancelled,
            'category' => OrderCategory::Software,
        ]);

        // Same search text via email, wrong category
        Order::factory()->create([
            'customer_email' => 'acme@other.test',
            'status' => OrderStatus::Completed,
            'category' => OrderCategory::Furniture,
        ]);

        $result = (new OrderTableQuery)->execute([
            'search' => 'acme',
            'status' => 'completed',
            'category' => 'software',
        ]);

        $this->assertSame(1, $result['meta']['total']);
        $this->assertSame([$match->id], array_column($result['data'], 'id'));
    }

    public function test_returns_null_from_and_to_when_result_set_is_empty(): void
    {
        $result = (new OrderTableQuery)->execute(['search' => 'nonexistent']);

        $this->assertSame([], $result['data']);
        $this->assertSame([
            'current_page' => 1,
            'per_page' => 10,
            'total' => 0,
            'last_page' => 1,
            'from' => null,
            'to' => null,
        ], $result['meta']);
    }

    public function test_rejects_unallowlisted_sort_column_or_direction(): void
    {
        $query = new OrderTableQuery;

        $this->expectException(InvalidArgumentException::class);
        $query->execute(['sort' => 'created_at']);
    }
}
