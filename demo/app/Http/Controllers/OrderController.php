<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Http\Requests\OrderIndexRequest;
use App\Queries\OrderTableQuery;
use Inertia\Inertia;
use Inertia\Response;

final class OrderController extends Controller
{
    public function index(OrderIndexRequest $request, OrderTableQuery $orderQuery): Response
    {
        return Inertia::render('Orders/Index', [
            'initialData' => $orderQuery->execute($request->normalizedQuery()),
            'filterOptions' => [
                'statuses' => OrderStatus::options(),
                'categories' => OrderCategory::options(),
                'per_page_options' => OrderTableQuery::ALLOWED_PER_PAGE,
            ],
        ]);
    }
}
