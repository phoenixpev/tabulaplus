<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Tables\PaginatedPagesOrdersTable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Persists allowlisted Paginated Pages showcase mode toggles (url_history_mode, transport) in session.
 */
final class DemoPaginatedPagesController extends Controller
{
    public function store(Request $request, PaginatedPagesOrdersTable $table): RedirectResponse
    {
        /** @var array{url_history_mode?: string, transport?: string} $validated */
        $validated = $request->validate([
            'url_history_mode' => ['sometimes', 'string', Rule::in(PaginatedPagesOrdersTable::ALLOWED_URL_HISTORY_MODES)],
            'transport' => ['sometimes', 'string', Rule::in(PaginatedPagesOrdersTable::ALLOWED_TRANSPORTS)],
        ]);

        $current = $table->showcaseMode($request, includeQuery: false);

        $request->session()->put(PaginatedPagesOrdersTable::SESSION_KEY, array_merge($current, $validated));

        return redirect()->route('demo.paginated-pages.page', status: 303);
    }
}
