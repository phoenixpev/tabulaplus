<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Tables\OrdersTable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Persists allowlisted live demo showcase toggles (pagination mode, count strategy, transport) in session.
 */
final class DemoOrdersShowcaseController extends Controller
{
    public function store(Request $request, OrdersTable $table): RedirectResponse
    {
        /** @var array{pagination_mode?: string, count_strategy?: string, transport_mode?: string, url_history_mode?: string} $validated */
        $validated = $request->validate([
            'pagination_mode' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_PAGINATION_MODES)],
            'count_strategy' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_COUNT_STRATEGIES)],
            'transport_mode' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_TRANSPORT_MODES)],
            'url_history_mode' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_URL_HISTORY_MODES)],
        ]);

        $current = $table->showcaseOptions($request, includeQuery: false);

        $request->session()->put(OrdersTable::SESSION_KEY, array_merge($current, $validated));

        return redirect()->route('demo.orders.page', status: 303);
    }
}
