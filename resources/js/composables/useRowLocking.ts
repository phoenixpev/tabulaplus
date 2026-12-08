import { computed, onScopeDispose, shallowRef, watch, type ComputedRef, type Ref } from 'vue'
import type { TableSchema } from '../types/schema'
import type { TableTransport } from '../types/transport'
import type { RowLockInfo, RowLockResponse, TableEndpoints, TableRow } from '../types/wire'
import { isSameOriginSafeUrl, sanitizeSafeUrl } from '../utils/url'

export interface UseRowLockingOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    schema: ComputedRef<TableSchema>
    endpoints: ComputedRef<TableEndpoints>
    rows: ComputedRef<readonly TableRow<TCells>[]>
    transport: TableTransport<TableRow<TCells>>
}

export interface UseRowLockingReturn<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    activeLockKeys: Readonly<Ref<ReadonlySet<string>>>
    acquireRowLock: (rowKey: string) => Promise<boolean>
    releaseRowLock: (rowKey: string, useBeacon?: boolean) => Promise<void>
    getRowLock: (rowKey: string) => RowLockInfo | null
    isRowLockedByOther: (row: TableRow<TCells>) => boolean
}

function readCsrfToken(): string | null {
    if (typeof document === 'undefined') {
        return null
    }
    const meta = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
    if (meta && meta.trim() !== '') {
        return meta.trim()
    }
    if (typeof document.cookie === 'string') {
        for (const cookie of document.cookie.split(';')) {
            const sep = cookie.indexOf('=')
            if (sep === -1) {
                continue
            }
            if (cookie.slice(0, sep).trim() === 'XSRF-TOKEN') {
                const raw = cookie.slice(sep + 1).trim()
                if (raw !== '') {
                    try {
                        return decodeURIComponent(raw)
                    } catch {
                        return raw
                    }
                }
            }
        }
    }
    return null
}

export function useRowLocking<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    options: UseRowLockingOptions<TCells>,
): UseRowLockingReturn<TCells> {
    const activeLockKeys = shallowRef<ReadonlySet<string>>(new Set())
    const localLockOverrides = shallowRef<Record<string, RowLockInfo | null>>({})
    const releaseUrls = new Map<string, string>()

    let heartbeatTimer: ReturnType<typeof setInterval> | undefined
    let unloadAttached = false

    function clearHeartbeat(): void {
        if (heartbeatTimer !== undefined) {
            clearInterval(heartbeatTimer)
            heartbeatTimer = undefined
        }
    }

    function handleBeforeUnload(): void {
        for (const key of activeLockKeys.value) {
            void releaseRowLock(key, true)
        }
    }

    function syncUnloadListener(hasLocks: boolean): void {
        if (typeof window === 'undefined') {
            return
        }
        if (hasLocks && !unloadAttached) {
            window.addEventListener('beforeunload', handleBeforeUnload)
            unloadAttached = true
        } else if (!hasLocks && unloadAttached) {
            window.removeEventListener('beforeunload', handleBeforeUnload)
            unloadAttached = false
        }
    }

    watch(
        () => [activeLockKeys.value.size, options.schema.value.lock_config?.heartbeat_seconds] as const,
        ([count, heartbeatSeconds]) => {
            clearHeartbeat()
            syncUnloadListener(count > 0)
            if (count === 0 || !options.schema.value.lock_config) {
                return
            }
            const intervalMs = Math.max(5, heartbeatSeconds ?? 20) * 1000
            heartbeatTimer = setInterval(() => {
                const setEndpoint = options.endpoints.value.set
                if (!setEndpoint || activeLockKeys.value.size === 0) {
                    return
                }
                for (const key of activeLockKeys.value) {
                    void options.transport
                        .mutateSet(setEndpoint, {
                            operation: 'heartbeat_lock',
                            row_key: key,
                        })
                        .catch(() => {
                            // Ignore transient heartbeat errors; TTL handles expiry.
                        })
                }
            }, intervalMs)
        },
        { immediate: true },
    )

    onScopeDispose(() => {
        clearHeartbeat()
        syncUnloadListener(false)
        for (const key of Array.from(activeLockKeys.value)) {
            void releaseRowLock(key, false)
        }
    })

    const rowLockMap = computed<Map<string, RowLockInfo>>(() => {
        const map = new Map<string, RowLockInfo>()
        for (const row of options.rows.value) {
            if (row._locked_by) {
                map.set(row._key, row._locked_by)
            }
        }
        return map
    })

    function getRowLock(rowKey: string): RowLockInfo | null {
        if (rowKey in localLockOverrides.value) {
            return localLockOverrides.value[rowKey] ?? null
        }
        return rowLockMap.value.get(rowKey) ?? null
    }

    function isRowLockedByOther(row: TableRow<TCells>): boolean {
        if (options.schema.value.lock_config?.block_other_editors !== true) {
            return false
        }
        if (activeLockKeys.value.has(row._key)) {
            return false
        }
        const lock =
            row._key in localLockOverrides.value
                ? (localLockOverrides.value[row._key] ?? null)
                : (row._locked_by ?? null)
        return lock !== null
    }

    async function acquireRowLock(rowKey: string): Promise<boolean> {
        if (!options.schema.value.lock_config) {
            return true
        }
        if (activeLockKeys.value.has(rowKey)) {
            return true
        }
        const setEndpoint = options.endpoints.value.set
        if (!setEndpoint) {
            return true
        }

        try {
            const response = await options.transport.mutateSet<RowLockResponse>(setEndpoint, {
                operation: 'acquire_lock',
                row_key: rowKey,
            })

            if (response && response.ok === false) {
                if (response.locked_by) {
                    localLockOverrides.value = {
                        ...localLockOverrides.value,
                        [rowKey]: response.locked_by,
                    }
                }
                return false
            }

            const next = new Set(activeLockKeys.value)
            next.add(rowKey)
            activeLockKeys.value = next

            if (rowKey in localLockOverrides.value) {
                const nextLocks = { ...localLockOverrides.value }
                delete nextLocks[rowKey]
                localLockOverrides.value = nextLocks
            }

            const safeReleaseUrl = sanitizeSafeUrl(response?.release_url)
            if (safeReleaseUrl !== '' && isSameOriginSafeUrl(safeReleaseUrl)) {
                releaseUrls.set(rowKey, safeReleaseUrl)
            }

            return true
        } catch {
            return false
        }
    }

    async function releaseRowLock(rowKey: string, useBeacon = false): Promise<void> {
        const hadLock = activeLockKeys.value.has(rowKey)
        if (hadLock) {
            const next = new Set(activeLockKeys.value)
            next.delete(rowKey)
            activeLockKeys.value = next
        }

        const signedReleaseUrl = releaseUrls.get(rowKey)
        releaseUrls.delete(rowKey)

        if (!hadLock && !signedReleaseUrl) {
            return
        }

        const setEndpoint = options.endpoints.value.set

        if (
            useBeacon &&
            typeof navigator !== 'undefined' &&
            typeof navigator.sendBeacon === 'function'
        ) {
            if (signedReleaseUrl && isSameOriginSafeUrl(signedReleaseUrl)) {
                navigator.sendBeacon(signedReleaseUrl)
                return
            }
            if (setEndpoint && isSameOriginSafeUrl(setEndpoint) && typeof FormData !== 'undefined') {
                const formData = new FormData()
                const token = readCsrfToken()
                if (token !== null) {
                    formData.append('_token', token)
                }
                formData.append('operation', 'release_lock')
                formData.append('row_key', rowKey)
                navigator.sendBeacon(setEndpoint, formData)
            }
            return
        }

        if (!setEndpoint) {
            return
        }

        try {
            await options.transport.mutateSet(setEndpoint, {
                operation: 'release_lock',
                row_key: rowKey,
            })
        } catch {
            // Best-effort lock release; server TTL cleans up if offline.
        }
    }

    return {
        activeLockKeys: activeLockKeys as Readonly<Ref<ReadonlySet<string>>>,
        acquireRowLock,
        releaseRowLock,
        getRowLock,
        isRowLockedByOther,
    }
}
