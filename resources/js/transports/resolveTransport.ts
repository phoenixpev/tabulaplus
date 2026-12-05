import { createTanStackQueryTransport, hasTanStackQuery } from 'virtual:tabula-env'
import type { TableSchema, TransportMode } from '../types/schema'
import type {
    TableHttpClient,
    TableTransport,
} from '../types/transport'
import type { TableRow } from '../types/wire'
import { createFetchTransport } from './fetchTransport'
import { createInertiaTransport } from './inertiaTransport'

export interface ResolveTransportInput<TRow extends TableRow = TableRow> {
    optionTransport?: TableTransport<TRow> | TransportMode | undefined
    pluginTransport?: TableTransport | TransportMode | undefined
    schema: TableSchema
    httpClient?: TableHttpClient | undefined
    staleTime?: number | undefined
    hasPageEndpoint?: boolean | undefined
}

function isInertiaActiveOnPage(): boolean {
    if (typeof window === 'undefined') {
        return false
    }

    const state = window.history?.state as unknown
    if (state !== null && typeof state === 'object' && 'page' in state) {
        return true
    }

    if (typeof document !== 'undefined' && document.querySelector('[data-page]') !== null) {
        return true
    }

    return false
}

function isTransportObject<TRow extends TableRow>(
    value: TableTransport<TRow> | TableTransport | TransportMode | undefined,
): value is TableTransport<TRow> | TableTransport {
    return value !== undefined && typeof value !== 'string'
}

export function resolveTransport<TRow extends TableRow = TableRow>(
    input: ResolveTransportInput<TRow>,
): TableTransport<TRow> | TableTransport {
    if (isTransportObject(input.optionTransport)) {
        return input.optionTransport
    }

    if (typeof input.optionTransport === 'string') {
        return instantiateTransportMode(input.optionTransport, input)
    }

    if (isTransportObject(input.pluginTransport)) {
        return input.pluginTransport
    }

    if (typeof input.pluginTransport === 'string') {
        return instantiateTransportMode(input.pluginTransport, input)
    }

    return instantiateTransportMode(input.schema.transport, input)
}

function instantiateTransportMode<TRow extends TableRow>(
    mode: TransportMode,
    input: ResolveTransportInput<TRow>,
): TableTransport {
    const httpClientOpt = input.httpClient !== undefined ? { httpClient: input.httpClient } : {}

    if (mode === 'fetch') {
        return createFetchTransport(httpClientOpt)
    }

    if (mode === 'inertia') {
        return createInertiaTransport(httpClientOpt)
    }

    if (hasTanStackQuery && createTanStackQueryTransport) {
        return createTanStackQueryTransport({
            ...httpClientOpt,
            ...(input.staleTime !== undefined ? { staleTime: input.staleTime } : {}),
        })
    }

    if (typeof console !== 'undefined' && typeof console.warn === 'function') {
        console.warn(
            '[tabula] TanStackQueryTransport requested, but "@tanstack/vue-query" is not installed. Falling back cleanly.',
        )
    }

    if (input.hasPageEndpoint !== false && isInertiaActiveOnPage()) {
        return createInertiaTransport(httpClientOpt)
    }

    return createFetchTransport(httpClientOpt)
}
