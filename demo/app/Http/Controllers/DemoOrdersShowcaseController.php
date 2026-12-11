<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Tables\OrdersTable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Persists allowlisted live demo showcase toggles (pagination mode, count strategy, transport, search mode, multi-sort) in session.
 *
 * URL history, density, theme and scroll-load controls live on their dedicated demo pages and are not accepted here.
 */
final class DemoOrdersShowcaseController extends Controller
{
    public function store(Request $request, OrdersTable $table): RedirectResponse
    {
        /** @var array{
         *     pagination_mode?: string,
         *     count_strategy?: string,
         *     transport_mode?: string,
         *     search_mode?: string,
         *     multi_default_sort?: bool|int|string,
         * } $validated */
        $validated = $request->validate([
            'pagination_mode' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_PAGINATION_MODES)],
            'count_strategy' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_COUNT_STRATEGIES)],
            'transport_mode' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_TRANSPORT_MODES)],
            'search_mode' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_SEARCH_MODES)],
            'multi_default_sort' => ['sometimes', 'boolean'],
        ]);

        $coreKeys = ['pagination_mode', 'count_strategy', 'transport_mode'];
        $coreUpdates = array_intersect_key($validated, array_flip($coreKeys));

        if ($coreUpdates !== [] && $request->hasSession()) {
            $current = $table->showcaseOptions($request, includeQuery: false);
            $request->session()->put(OrdersTable::SESSION_KEY, array_merge($current, $coreUpdates));
        }

        $displayKeys = ['search_mode', 'multi_default_sort'];
        $displayUpdates = array_intersect_key($validated, array_flip($displayKeys));

        if (array_key_exists('multi_default_sort', $displayUpdates)) {
            $displayUpdates['multi_default_sort'] = (bool) filter_var(
                $displayUpdates['multi_default_sort'],
                FILTER_VALIDATE_BOOLEAN,
            );
        }

        if ($displayUpdates !== [] && $request->hasSession()) {
            $currentDisplay = $table->showcaseDisplayOptions($request, includeQuery: false);
            $request->session()->put(
                OrdersTable::DISPLAY_SESSION_KEY,
                array_merge($currentDisplay, $displayUpdates),
            );
        }

        return redirect()->route('demo.orders.page', status: 303);
    }
}
