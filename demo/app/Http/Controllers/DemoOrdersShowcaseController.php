<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Tables\OrdersTable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Persists allowlisted live demo showcase toggles (pagination mode, count strategy, transport, and display controls) in session.
 */
final class DemoOrdersShowcaseController extends Controller
{
    public function store(Request $request, OrdersTable $table): RedirectResponse
    {
        /** @var array{
         *     pagination_mode?: string,
         *     count_strategy?: string,
         *     transport_mode?: string,
         *     url_history_mode?: string,
         *     search_mode?: string,
         *     density?: string,
         *     theme?: string,
         *     auto_load_on_scroll?: bool|int|string,
         *     multi_default_sort?: bool|int|string,
         * } $validated */
        $validated = $request->validate([
            'pagination_mode' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_PAGINATION_MODES)],
            'count_strategy' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_COUNT_STRATEGIES)],
            'transport_mode' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_TRANSPORT_MODES)],
            'url_history_mode' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_URL_HISTORY_MODES)],
            'search_mode' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_SEARCH_MODES)],
            'density' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_DENSITIES)],
            'theme' => ['sometimes', 'string', Rule::in(OrdersTable::ALLOWED_THEMES)],
            'auto_load_on_scroll' => ['sometimes', 'boolean'],
            'multi_default_sort' => ['sometimes', 'boolean'],
        ]);

        $coreKeys = ['pagination_mode', 'count_strategy', 'transport_mode', 'url_history_mode'];
        $coreUpdates = array_intersect_key($validated, array_flip($coreKeys));

        if ($coreUpdates !== [] && $request->hasSession()) {
            $current = $table->showcaseOptions($request, includeQuery: false);
            $request->session()->put(OrdersTable::SESSION_KEY, array_merge($current, $coreUpdates));
        }

        $displayKeys = ['search_mode', 'density', 'theme', 'auto_load_on_scroll', 'multi_default_sort'];
        $displayUpdates = array_intersect_key($validated, array_flip($displayKeys));

        foreach (['auto_load_on_scroll', 'multi_default_sort'] as $boolKey) {
            if (array_key_exists($boolKey, $displayUpdates)) {
                $displayUpdates[$boolKey] = (bool) filter_var(
                    $displayUpdates[$boolKey],
                    FILTER_VALIDATE_BOOLEAN,
                );
            }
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
