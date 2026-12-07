import { onScopeDispose, shallowRef, watch, type ComputedRef, type Ref } from 'vue'
import type { TabulaEchoChannel, TabulaEchoClient } from '../types/components'
import type { TableSchema } from '../types/schema'
import type { TransportConnection } from '../types/transport'
import type { TableRow } from '../types/wire'

export interface UseEchoBroadcastOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    schema: ComputedRef<TableSchema>
    rows: ComputedRef<readonly TableRow<TCells>[]>
    isPollingPaused: ComputedRef<boolean>
    hasUnsavedChanges: ComputedRef<boolean>
    connection: TransportConnection<TableRow<TCells>>
    optionEcho?: TabulaEchoClient | undefined
    pluginEcho?: TabulaEchoClient | undefined
    onFlashRows?: ((updatedKeys: readonly string[], addedKeys: readonly string[]) => void) | undefined
}

export interface UseEchoBroadcastReturn {
    pendingUpdatesCount: Readonly<Ref<number>>
    applyRealtimeUpdates: () => Promise<void>
    dismissRealtimeUpdates: () => void
}

interface WindowWithEcho {
    Echo?: TabulaEchoClient | undefined
}

function resolveEchoClient(
    optionEcho?: TabulaEchoClient,
    pluginEcho?: TabulaEchoClient,
): TabulaEchoClient | undefined {
    if (optionEcho) {
        return optionEcho
    }
    if (pluginEcho) {
        return pluginEcho
    }
    if (typeof window !== 'undefined') {
        const winEcho = (window as Window & WindowWithEcho).Echo
        if (winEcho && typeof winEcho === 'object') {
            return winEcho
        }
    }
    return undefined
}

function isTableRowLike<TCells extends Record<string, unknown>>(
    candidate: unknown,
): candidate is TableRow<TCells> {
    return (
        candidate !== null &&
        typeof candidate === 'object' &&
        '_key' in candidate &&
        typeof (candidate as { _key: unknown })._key === 'string' &&
        'cells' in candidate
    )
}

export function useEchoBroadcast<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    options: UseEchoBroadcastOptions<TCells>,
): UseEchoBroadcastReturn {
    const pendingUpdatesCount = shallowRef(0)

    let activeEcho: TabulaEchoClient | undefined
    let activeChannelName: string | null = null
    let activeEchoChannel: TabulaEchoChannel | null = null
    let activeEvents: readonly string[] = []
    let activeListener: ((payload: Record<string, unknown>) => void) | null = null
    let autoRefreshTimer: ReturnType<typeof setTimeout> | undefined
    let deferredAutoRefresh = false

    function clearAutoRefreshTimer(): void {
        if (autoRefreshTimer !== undefined) {
            clearTimeout(autoRefreshTimer)
            autoRefreshTimer = undefined
        }
    }

    function unsubscribe(): void {
        clearAutoRefreshTimer()
        if (activeEchoChannel && activeListener) {
            for (const eventName of activeEvents) {
                activeEchoChannel.stopListening?.(eventName, activeListener)
            }
        }
        if (activeEcho && activeChannelName !== null) {
            activeEcho.leave?.(activeChannelName)
        }
        activeEcho = undefined
        activeChannelName = null
        activeEchoChannel = null
        activeEvents = []
        activeListener = null
    }

    async function runAutoRefresh(): Promise<void> {
        if (options.isPollingPaused.value || options.hasUnsavedChanges.value) {
            deferredAutoRefresh = true
            return
        }
        deferredAutoRefresh = false
        await options.connection.refresh({
            include: options.schema.value.poll_include ?? [],
        })
    }

    function scheduleAutoRefresh(): void {
        clearAutoRefreshTimer()
        autoRefreshTimer = setTimeout(() => {
            autoRefreshTimer = undefined
            void runAutoRefresh()
        }, 1500)
    }

    function handleIncomingEvent(payload: Record<string, unknown>): void {
        const broadcast = options.schema.value.broadcast
        if (!broadcast) {
            return
        }

        if (broadcast.mode === 'auto_refresh') {
            scheduleAutoRefresh()
            return
        }

        if (broadcast.mode === 'patch_row') {
            const payloadRef = typeof payload['_ref'] === 'string' ? payload['_ref'] : null
            const payloadKey =
                typeof payload['row_key'] === 'string'
                    ? payload['row_key']
                    : typeof payload['_key'] === 'string'
                      ? payload['_key']
                      : null

            const matched = options.rows.value.find(
                (row) =>
                    (payloadRef !== null && row._ref === payloadRef) ||
                    (payloadKey !== null && row._key === payloadKey),
            )

            const eventType = payload['event_type']
            const rowPayload = payload['row']

            if (eventType !== 'deleted' && isTableRowLike<TCells>(rowPayload)) {
                const targetKey = matched?._key ?? rowPayload._key
                const patchedRow: TableRow<TCells> = {
                    ...rowPayload,
                    _key: targetKey,
                }
                if (matched) {
                    options.connection.patchRow(targetKey, patchedRow)
                    options.onFlashRows?.([targetKey], [])
                } else if (eventType === 'created' && options.connection.insertRow) {
                    options.connection.insertRow(patchedRow, 'top')
                    options.onFlashRows?.([], [targetKey])
                }
                return
            }

            if (matched || eventType === 'created' || eventType === 'deleted') {
                if (options.isPollingPaused.value || options.hasUnsavedChanges.value) {
                    deferredAutoRefresh = true
                    return
                }
                void options.connection.refresh().then(() => {
                    if (matched && eventType !== 'deleted') {
                        options.onFlashRows?.([matched._key], [])
                    }
                })
            }
            return
        }

        pendingUpdatesCount.value += 1
    }

    watch(
        () =>
            [
                options.schema.value.broadcast?.channel ?? null,
                options.schema.value.broadcast?.mode ?? null,
                (options.schema.value.broadcast?.events ?? []).join(','),
            ] as const,
        ([channel, _mode, eventsStr]) => {
            unsubscribe()
            const broadcast = options.schema.value.broadcast
            const echoClient = resolveEchoClient(options.optionEcho, options.pluginEcho)
            if (!broadcast || !channel || !echoClient) {
                return
            }

            const isPrivate = channel.startsWith('private:')
            const normalizedChannel = isPrivate ? channel.slice('private:'.length) : channel
            const echoChannel =
                isPrivate && typeof echoClient.private === 'function'
                    ? echoClient.private(normalizedChannel)
                    : echoClient.channel?.(normalizedChannel)

            if (!echoChannel) {
                return
            }

            const events = eventsStr !== '' ? eventsStr.split(',') : []
            const listener = (payload: Record<string, unknown>) => {
                handleIncomingEvent(payload ?? {})
            }

            for (const eventName of events) {
                echoChannel.listen(eventName, listener)
            }

            activeEcho = echoClient
            activeChannelName = normalizedChannel
            activeEchoChannel = echoChannel
            activeEvents = events
            activeListener = listener
        },
        { immediate: true, flush: 'sync' },
    )

    watch(
        () => [options.isPollingPaused.value, options.hasUnsavedChanges.value] as const,
        ([paused, unsaved]) => {
            if (!paused && !unsaved && deferredAutoRefresh) {
                void runAutoRefresh()
            }
        },
    )

    onScopeDispose(unsubscribe)

    async function applyRealtimeUpdates(): Promise<void> {
        pendingUpdatesCount.value = 0
        await options.connection.refresh({
            include: options.schema.value.poll_include ?? [],
        })
    }

    function dismissRealtimeUpdates(): void {
        pendingUpdatesCount.value = 0
    }

    return {
        pendingUpdatesCount: pendingUpdatesCount as Readonly<Ref<number>>,
        applyRealtimeUpdates,
        dismissRealtimeUpdates,
    }
}
