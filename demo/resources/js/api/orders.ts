import type { OrdersQueryResponse, OrdersQueryState } from '@/types/orders'

/**
 * Canonical TanStack Query key for a normalized orders directory query.
 */
export function ordersQueryKey(query: OrdersQueryState) {
    return [
        'orders',
        {
            page: query.page,
            per_page: query.per_page,
            sort: query.sort,
            direction: query.direction,
            search: query.search,
            status: query.status,
            category: query.category,
        },
    ] as const
}

/**
 * Serialize query state into URLSearchParams for `/api/orders`, omitting empty filters.
 */
export function buildOrdersSearchParams(query: OrdersQueryState): URLSearchParams {
    const params = new URLSearchParams()

    params.set('page', String(query.page))
    params.set('per_page', String(query.per_page))
    params.set('sort', query.sort)
    params.set('direction', query.direction)

    const trimmedSearch = query.search.trim()
    if (trimmedSearch !== '') {
        params.set('search', trimmedSearch)
    }

    if (query.status !== '') {
        params.set('status', query.status)
    }

    if (query.category !== '') {
        params.set('category', query.category)
    }

    return params
}

/**
 * Serialize only non-default query parameters for clean browser URL synchronization.
 */
export function buildBrowserOrdersSearchParams(query: OrdersQueryState): URLSearchParams {
    const params = new URLSearchParams()

    if (query.page > 1) {
        params.set('page', String(query.page))
    }

    if (query.per_page !== 10) {
        params.set('per_page', String(query.per_page))
    }

    if (query.sort !== 'ordered_at') {
        params.set('sort', query.sort)
    }

    if (query.direction !== 'desc') {
        params.set('direction', query.direction)
    }

    const trimmedSearch = query.search.trim()
    if (trimmedSearch !== '') {
        params.set('search', trimmedSearch)
    }

    if (query.status !== '') {
        params.set('status', query.status)
    }

    if (query.category !== '') {
        params.set('category', query.category)
    }

    return params
}

/**
 * Fetch paginated, sorted, and filtered orders from `/api/orders`.
 */
export async function fetchOrders(
    query: OrdersQueryState,
    signal?: AbortSignal,
): Promise<OrdersQueryResponse> {
    const searchParams = buildOrdersSearchParams(query)
    const response = await fetch(`/api/orders?${searchParams.toString()}`, {
        method: 'GET',
        headers: {
            Accept: 'application/json',
        },
        signal,
    })

    if (!response.ok) {
        let message = `Unable to load orders (${response.status}).`

        try {
            const payload = (await response.json()) as { message?: unknown }
            if (typeof payload.message === 'string' && payload.message.trim() !== '') {
                message = payload.message
            }
        } catch {
            // Fall back to status-based message when body is not JSON.
        }

        throw new Error(message)
    }

    return (await response.json()) as OrdersQueryResponse
}
