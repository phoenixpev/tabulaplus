<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\OrderIndexRequest;
use App\Queries\OrderTableQuery;
use Illuminate\Http\JsonResponse;

final class OrderDataController extends Controller
{
    public function __invoke(OrderIndexRequest $request, OrderTableQuery $orderQuery): JsonResponse
    {
        return response()->json($orderQuery->execute($request->normalizedQuery()));
    }
}
