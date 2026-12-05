<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

final class OrderTableQuery
{
    /** @var list<string> */
    public const ALLOWED_SORT_COLUMNS = [
        'order_number',
        'customer_name',
        'category',
        'status',
        'items_count',
        'amount_cents',
        'ordered_at',
    ];

    /** @var list<string> */
    public const ALLOWED_DIRECTIONS = ['asc', 'desc'];

    /** @var list<int> */
    public const ALLOWED_PER_PAGE = [10, 25, 50];

    /**
     * Execute a paginated, sorted, and filtered orders query returning the frozen contract payload.
     *
     * @param  array{
     *     page?: int,
     *     per_page?: int,
     *     sort?: string,
     *     direction?: string,
     *     search?: string,
     *     status?: string,
     *     category?: string,
     * }  $query
     * @return array{
     *     data: list<array{
     *         id: int,
     *         order_number: string,
     *         customer_name: string,
     *         customer_email: string,
     *         category: string,
     *         status: string,
     *         items_count: int,
     *         amount_cents: int,
     *         ordered_at: string,
     *     }>,
     *     meta: array{
     *         current_page: int,
     *         per_page: int,
     *         total: int,
     *         last_page: int,
     *         from: int|null,
     *         to: int|null,
     *     },
     *     query: array{
     *         page: int,
     *         per_page: int,
     *         sort: string,
     *         direction: string,
     *         search: string,
     *         status: string,
     *         category: string,
     *     },
     * }
     */
    public function execute(array $query = []): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = (int) ($query['per_page'] ?? 10);

        if (! in_array($perPage, self::ALLOWED_PER_PAGE, true)) {
            throw new InvalidArgumentException("Invalid per_page value: {$perPage}");
        }

        $sortColumn = match ($query['sort'] ?? 'ordered_at') {
            'order_number' => 'order_number',
            'customer_name' => 'customer_name',
            'category' => 'category',
            'status' => 'status',
            'items_count' => 'items_count',
            'amount_cents' => 'amount_cents',
            'ordered_at' => 'ordered_at',
            default => throw new InvalidArgumentException('Invalid sort column.'),
        };

        $direction = match ($query['direction'] ?? 'desc') {
            'asc' => 'asc',
            'desc' => 'desc',
            default => throw new InvalidArgumentException('Invalid sort direction.'),
        };

        $search = trim((string) ($query['search'] ?? ''));
        $status = (string) ($query['status'] ?? '');
        $category = (string) ($query['category'] ?? '');

        $builder = Order::query()->select([
            'id',
            'order_number',
            'customer_name',
            'customer_email',
            'category',
            'status',
            'items_count',
            'amount_cents',
            'ordered_at',
        ]);

        if ($status !== '') {
            $builder->where('status', $status);
        }

        if ($category !== '') {
            $builder->where('category', $category);
        }

        if ($search !== '') {
            $pattern = $this->escapeLikePattern($search);

            $builder->where(function (Builder $nested) use ($pattern): void {
                $nested->whereRaw("LOWER(order_number) LIKE ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("LOWER(customer_name) LIKE ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("LOWER(customer_email) LIKE ? ESCAPE '\\'", [$pattern]);
            });
        }

        $paginator = $builder
            ->orderBy($sortColumn, $direction)
            ->orderBy('id', $direction)
            ->paginate($perPage, ['*'], 'page', $page);

        return [
            'data' => $paginator->getCollection()
                ->map(static fn (Order $order): array => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'customer_name' => $order->customer_name,
                    'customer_email' => $order->customer_email,
                    'category' => $order->category->value,
                    'status' => $order->status->value,
                    'items_count' => $order->items_count,
                    'amount_cents' => $order->amount_cents,
                    'ordered_at' => $order->ordered_at->utc()->toIso8601String(),
                ])
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'query' => [
                'page' => $page,
                'per_page' => $perPage,
                'sort' => $sortColumn,
                'direction' => $direction,
                'search' => $search,
                'status' => $status,
                'category' => $category,
            ],
        ];
    }

    private function escapeLikePattern(string $search): string
    {
        $escaped = str_replace(
            ['\\', '%', '_'],
            ['\\\\', '\\%', '\\_'],
            mb_strtolower($search, 'UTF-8'),
        );

        return "%{$escaped}%";
    }
}
