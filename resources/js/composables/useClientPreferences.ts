import {
    getCurrentInstance,
    getCurrentScope,
    onMounted,
    onScopeDispose,
    shallowRef,
    watch,
    type ComputedRef,
    type Ref,
} from 'vue'
import type {
    ColumnOrderState,
    ColumnPinningState,
    ColumnSizingState,
    ColumnVisibilityState,
} from '@tanstack/vue-table'
import { generateIdempotencyKey } from '../transports/types'
import type { TableDensity, TableSchema, WrapMode } from '../types/schema'
import type { TableTransport } from '../types/transport'
import type {
    ColumnPreferencesState,
    SavePreferencesResponse,
    SavedViewSchema,
    TableDynamicPayload,
    TableEndpoints,
} from '../types/wire'
import { resolveModePerPageConfig } from '../utils/gridPagination'

export interface UseClientPreferencesOptions {
    schema: ComputedRef<TableSchema>
    dynamic: ComputedRef<TableDynamicPayload>
    endpoints: ComputedRef<TableEndpoints>
    transport: TableTransport
    storagePrefix?: string | undefined
    cookieMirrorPreferences?: boolean | undefined
    mode?: ComputedRef<string> | undefined
    columnVisibility: Ref<ColumnVisibilityState>
    columnOrder: Ref<ColumnOrderState>
    columnPinning: Ref<ColumnPinningState>
    columnSizing: Ref<ColumnSizingState>
    density: Ref<TableDensity>
    wrapMode: Ref<WrapMode>
    perPage: ComputedRef<number>
    onPerPageChange: (size: number) => void
}

export interface UseClientPreferencesReturn {
    clientViews: Readonly<Ref<readonly SavedViewSchema[]>>
    isHydrated: Readonly<Ref<boolean>>
    isSavingPreferences: Readonly<Ref<boolean>>
    getStorageKey: () => string
    getViewsStorageKey: () => string
    hydrateFromStorage: () => void
    savePreferences: () => Promise<void>
    resetPreferences: () => Promise<void>
    saveClientViews: (views: readonly SavedViewSchema[]) => void
}

interface StoredPreferencesEnvelope {
    density?: TableDensity | undefined
    per_page?: number | undefined
    wrap_mode?: WrapMode | undefined
    columns?: {
        visible?: string[] | undefined
        order?: string[] | undefined
        pinned?: {
            left?: string[] | undefined
            right?: string[] | undefined
        } | undefined
        widths?: Record<string, number> | undefined
    } | undefined
}

const VALID_DENSITIES = new Set<string>(['compact', 'comfortable', 'spacious'])
const VALID_WRAP_MODES = new Set<string>(['truncate', 'wrap', 'nowrap'])
const PERSIST_DEBOUNCE_MS = 200

type ClientPrefsTuple = readonly [
    ColumnVisibilityState,
    ColumnOrderState,
    ColumnPinningState,
    ColumnSizingState,
    TableDensity,
    WrapMode,
    number,
]

function tuplesEqual(a: ClientPrefsTuple, b: ClientPrefsTuple): boolean {
    for (let i = 0; i < a.length; i++) {
        if (a[i] !== b[i]) {
            return false
        }
    }
    return true
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return value !== null && typeof value === 'object' && !Array.isArray(value)
}

function parseNumericSize(value: string | null | undefined): number | undefined {
    if (!value) {
        return undefined
    }
    const match = /^(\d+(?:\.\d+)?)(?:px)?$/.exec(value.trim())
    if (!match?.[1]) {
        return undefined
    }
    const parsed = Number(match[1])
    return Number.isFinite(parsed) && parsed > 0 ? parsed : undefined
}

function toStringArray(value: unknown): string[] {
    if (!Array.isArray(value)) {
        return []
    }
    const result: string[] = []
    for (const entry of value) {
        if (typeof entry === 'string' && entry !== '' && !result.includes(entry)) {
            result.push(entry)
        }
    }
    return result
}

function parseStoredPreferences(raw: string): StoredPreferencesEnvelope | null {
    try {
        const parsed: unknown = JSON.parse(raw)
        if (!isRecord(parsed)) {
            return null
        }

        const columnsRaw = isRecord(parsed['columns']) ? parsed['columns'] : parsed
        const pinnedRaw = isRecord(columnsRaw['pinned']) ? columnsRaw['pinned'] : undefined
        const widthsRaw = isRecord(columnsRaw['widths']) ? columnsRaw['widths'] : undefined

        const widths: Record<string, number> = {}
        if (widthsRaw) {
            for (const [k, v] of Object.entries(widthsRaw)) {
                if (typeof v === 'number' && Number.isFinite(v) && v > 0) {
                    widths[k] = v
                }
            }
        }

        const rawDensity = parsed['density']
        const rawWrap = parsed['wrap_mode'] ?? columnsRaw['wrap_mode']
        const rawPerPage = parsed['per_page']

        return {
            ...(typeof rawDensity === 'string' && VALID_DENSITIES.has(rawDensity)
                ? { density: rawDensity as TableDensity }
                : {}),
            ...(typeof rawWrap === 'string' && VALID_WRAP_MODES.has(rawWrap)
                ? { wrap_mode: rawWrap as WrapMode }
                : {}),
            ...(typeof rawPerPage === 'number' && Number.isInteger(rawPerPage) && rawPerPage > 0
                ? { per_page: rawPerPage }
                : {}),
            columns: {
                visible: toStringArray(columnsRaw['visible']),
                order: toStringArray(columnsRaw['order']),
                pinned: {
                    left: pinnedRaw ? toStringArray(pinnedRaw['left']) : [],
                    right: pinnedRaw ? toStringArray(pinnedRaw['right']) : [],
                },
                widths,
            },
        }
    } catch {
        return null
    }
}

function getSafeLocalStorage(): Storage | null {
    if (typeof window === 'undefined') {
        return null
    }
    try {
        return window.localStorage
    } catch {
        return null
    }
}

export function resolveDefaultWrapMode(schema: TableSchema): WrapMode {
    for (const col of schema.columns) {
        if (col.wrap && VALID_WRAP_MODES.has(col.wrap)) {
            return col.wrap
        }
    }
    return 'truncate'
}

export function buildSchemaDefaultColumnState(schema: TableSchema): {
    visibility: ColumnVisibilityState
    order: ColumnOrderState
    pinning: ColumnPinningState
    sizing: ColumnSizingState
    density: TableDensity
    wrapMode: WrapMode
    perPage: number
} {
    const visibility: ColumnVisibilityState = {}
    const order: ColumnOrderState = []
    const start: string[] = []
    const end: string[] = []

    for (const col of schema.columns) {
        order.push(col.key)
        visibility[col.key] = !col.hidden_by_default
        if (col.pinnable) {
            if (col.default_pin === 'left') {
                start.push(col.key)
            } else if (col.default_pin === 'right') {
                end.push(col.key)
            }
        }
    }

    return {
        visibility,
        order,
        pinning: { start, end },
        sizing: {},
        density: schema.default_density,
        wrapMode: resolveDefaultWrapMode(schema),
        perPage: schema.default_per_page,
    }
}

export function reconcileColumnPreferences(
    stored: StoredPreferencesEnvelope,
    schema: TableSchema,
): {
    visibility: ColumnVisibilityState
    order: ColumnOrderState
    pinning: ColumnPinningState
    sizing: ColumnSizingState
    density: TableDensity
    wrapMode: WrapMode
    perPage: number | null
} {
    const colMap = new Map(schema.columns.map((col) => [col.key, col]))
    const allowedKeys = schema.columns.map((col) => col.key)
    const allowedSet = new Set(allowedKeys)

    const storedVisible = stored.columns?.visible ?? []
    const storedOrder = stored.columns?.order ?? []
    const hasStoredOrder = storedOrder.length > 0
    const knownStored = new Set([...storedOrder, ...storedVisible])

    const order: string[] = storedOrder.filter((key) => allowedSet.has(key))
    const visibleSet = new Set(storedVisible.filter((key) => allowedSet.has(key)))

    for (const key of allowedKeys) {
        const col = colMap.get(key)
        if (!col) {
            continue
        }
        if (!order.includes(key)) {
            order.push(key)
        }
        const isNewlyAdded = !hasStoredOrder || !knownStored.has(key)
        if (isNewlyAdded && !col.hidden_by_default) {
            visibleSet.add(key)
        } else if (!col.toggleable && !col.hidden_by_default) {
            visibleSet.add(key)
        }
    }

    const visibility: ColumnVisibilityState = {}
    for (const key of allowedKeys) {
        visibility[key] = visibleSet.has(key)
    }

    const start: string[] = []
    const end: string[] = []
    for (const key of stored.columns?.pinned?.left ?? []) {
        const col = colMap.get(key)
        if (col?.pinnable && !start.includes(key)) {
            start.push(key)
        }
    }
    for (const key of stored.columns?.pinned?.right ?? []) {
        const col = colMap.get(key)
        if (col?.pinnable && !start.includes(key) && !end.includes(key)) {
            end.push(key)
        }
    }

    const sizing: ColumnSizingState = {}
    for (const [key, width] of Object.entries(stored.columns?.widths ?? {})) {
        const col = colMap.get(key)
        if (!col || !Number.isFinite(width) || width <= 0) {
            continue
        }
        const minPx = parseNumericSize(col.min_width) ?? 40
        const maxPx = parseNumericSize(col.max_width) ?? 2000
        sizing[key] = Math.min(Math.max(width, minPx), Math.max(minPx, maxPx))
    }

    const perPage =
        stored.per_page !== undefined &&
        (schema.per_page_options.length === 0 ||
            schema.per_page_options.includes(stored.per_page))
            ? stored.per_page
            : null

    return {
        visibility,
        order,
        pinning: { start, end },
        sizing,
        density: stored.density ?? schema.default_density,
        wrapMode: stored.wrap_mode ?? resolveDefaultWrapMode(schema),
        perPage,
    }
}

export function useClientPreferences(
    options: UseClientPreferencesOptions,
): UseClientPreferencesReturn {
    const prefix = options.storagePrefix ?? 'tabula'
    const isHydrated = shallowRef(false)
    const isSavingPreferences = shallowRef(false)
    const clientViews = shallowRef<readonly SavedViewSchema[]>([])
    let isApplyingHydration = false
    let persistTimer: ReturnType<typeof setTimeout> | undefined
    let hasPendingPersist = false
    let unloadListenerAttached = false
    let suppressedClientTuple: ClientPrefsTuple | null = null
    let suppressedWrapMode: WrapMode | null = null

    function readClientPrefsTuple(): ClientPrefsTuple {
        return [
            options.columnVisibility.value,
            options.columnOrder.value,
            options.columnPinning.value,
            options.columnSizing.value,
            options.density.value,
            options.wrapMode.value,
            options.perPage.value,
        ]
    }

    function syncUnloadListener(attached: boolean): void {
        if (typeof window === 'undefined') {
            return
        }
        if (attached && !unloadListenerAttached) {
            window.addEventListener('beforeunload', flushPendingPersist)
            unloadListenerAttached = true
        } else if (!attached && unloadListenerAttached) {
            window.removeEventListener('beforeunload', flushPendingPersist)
            unloadListenerAttached = false
        }
    }

    function cancelPendingPersist(): void {
        if (persistTimer !== undefined) {
            clearTimeout(persistTimer)
            persistTimer = undefined
        }
        hasPendingPersist = false
        syncUnloadListener(false)
    }

    function flushPendingPersist(): void {
        if (!hasPendingPersist) {
            return
        }
        cancelPendingPersist()
        if (options.schema.value.preference_driver === 'client') {
            persistToLocalStorage()
        }
    }

    function scheduleClientPersist(): void {
        hasPendingPersist = true
        syncUnloadListener(true)
        if (persistTimer !== undefined) {
            clearTimeout(persistTimer)
        }
        persistTimer = setTimeout(() => {
            persistTimer = undefined
            if (!hasPendingPersist) {
                return
            }
            hasPendingPersist = false
            syncUnloadListener(false)
            if (options.schema.value.preference_driver === 'client') {
                persistToLocalStorage()
            }
        }, PERSIST_DEBOUNCE_MS)
    }

    function getStorageKey(): string {
        const scope = options.dynamic.value.client_storage_scope || options.schema.value.name
        return `${prefix}:${scope}:${options.schema.value.name}:v${options.schema.value.schema_version}`
    }

    function getViewsStorageKey(): string {
        const scope = options.dynamic.value.client_storage_scope || options.schema.value.name
        return `${prefix}:${scope}:${options.schema.value.name}:views:v${options.schema.value.schema_version}`
    }

    function buildColumnPreferencesState(includeWrapMode: boolean): ColumnPreferencesState {
        const currentSchema = options.schema.value
        const visible: string[] = []
        for (const key of options.columnOrder.value) {
            if (options.columnVisibility.value[key] === true) {
                visible.push(key)
            }
        }
        for (const col of currentSchema.columns) {
            if (options.columnVisibility.value[col.key] === true && !visible.includes(col.key)) {
                visible.push(col.key)
            }
        }

        const widths: Record<string, number> = {}
        for (const [k, v] of Object.entries(options.columnSizing.value)) {
            if (typeof v === 'number' && Number.isFinite(v) && v > 0) {
                widths[k] = v
            }
        }

        return {
            visible,
            order: [...options.columnOrder.value],
            pinned: {
                left: [...options.columnPinning.value.start],
                right: [...options.columnPinning.value.end],
            },
            ...(Object.keys(widths).length > 0 ? { widths } : {}),
            ...(includeWrapMode ? { wrap_mode: options.wrapMode.value } : {}),
        }
    }

    function isGridPaginationMode(): boolean {
        return resolveModePerPageConfig(
            options.schema.value,
            options.mode?.value ?? '',
        ).isGrid
    }

    function applyServerPreferencesPayload(payload: {
        columns: ColumnPreferencesState
        density: TableDensity
        per_page: number
    }): void {
        const reconciled = reconcileColumnPreferences(
            {
                density: payload.density,
                per_page: payload.per_page,
                wrap_mode: options.wrapMode.value,
                columns: payload.columns,
            },
            options.schema.value,
        )

        isApplyingHydration = true
        try {
            options.columnVisibility.value = reconciled.visibility
            options.columnOrder.value = reconciled.order
            options.columnPinning.value = reconciled.pinning
            options.columnSizing.value = reconciled.sizing
            options.density.value = reconciled.density
            if (
                options.schema.value.pagination_mode !== 'none' &&
                !isGridPaginationMode() &&
                reconciled.perPage !== null &&
                reconciled.perPage !== options.perPage.value
            ) {
                options.onPerPageChange(reconciled.perPage)
            }
            suppressedClientTuple = readClientPrefsTuple()
            suppressedWrapMode = options.wrapMode.value
        } finally {
            isApplyingHydration = false
        }
    }

    function writeCookieMirror(envelope: StoredPreferencesEnvelope): void {
        if (!options.cookieMirrorPreferences || typeof document === 'undefined') {
            return
        }
        try {
            const encoded = encodeURIComponent(JSON.stringify(envelope))
            document.cookie = `${prefix}_prefs_${options.schema.value.name}=${encoded}; path=/; SameSite=Lax`
        } catch {
            // Ignore cookie write failures.
        }
    }

    function persistToLocalStorage(): void {
        const storage = getSafeLocalStorage()
        if (!storage) {
            return
        }

        const colState = buildColumnPreferencesState(true)
        const tablePerPageOptions = options.schema.value.per_page_options
        const isValidTablePerPage =
            !isGridPaginationMode() &&
            (tablePerPageOptions.length === 0 ||
                tablePerPageOptions.includes(options.perPage.value))
        let persistedPerPage: number | undefined
        if (isValidTablePerPage) {
            persistedPerPage = options.perPage.value
        } else {
            try {
                const existingRaw = storage.getItem(getStorageKey())
                const existing = existingRaw ? parseStoredPreferences(existingRaw) : null
                if (
                    existing?.per_page !== undefined &&
                    (tablePerPageOptions.length === 0 ||
                        tablePerPageOptions.includes(existing.per_page))
                ) {
                    persistedPerPage = existing.per_page
                }
            } catch {
                // Ignore storage read errors.
            }
        }

        const envelope: StoredPreferencesEnvelope = {
            density: options.density.value,
            ...(persistedPerPage !== undefined ? { per_page: persistedPerPage } : {}),
            wrap_mode: options.wrapMode.value,
            columns: {
                visible: colState.visible,
                order: colState.order,
                pinned: colState.pinned,
                ...(colState.widths !== undefined ? { widths: colState.widths } : {}),
            },
        }

        try {
            storage.setItem(getStorageKey(), JSON.stringify(envelope))
            writeCookieMirror(envelope)
        } catch {
            // Ignore quota or storage restriction errors.
        }
    }

    function loadClientViewsFromStorage(): void {
        if (options.schema.value.preference_driver !== 'client') {
            clientViews.value = []
            return
        }
        const storage = getSafeLocalStorage()
        if (!storage) {
            return
        }
        try {
            const raw = storage.getItem(getViewsStorageKey())
            if (!raw) {
                clientViews.value = []
                return
            }
            const parsed: unknown = JSON.parse(raw)
            if (!Array.isArray(parsed)) {
                clientViews.value = []
                return
            }
            const valid: SavedViewSchema[] = []
            for (const entry of parsed) {
                if (
                    isRecord(entry) &&
                    typeof entry['id'] === 'string' &&
                    typeof entry['name'] === 'string' &&
                    isRecord(entry['state'])
                ) {
                    valid.push({
                        id: entry['id'],
                        name: entry['name'],
                        group: typeof entry['group'] === 'string' ? entry['group'] : null,
                        is_preset: false,
                        is_shared: false,
                        is_locked: false,
                        is_pinned: Boolean(entry['is_pinned']),
                        is_default: Boolean(entry['is_default']),
                        can_edit: true,
                        state: entry['state'] as SavedViewSchema['state'],
                    })
                }
            }
            clientViews.value = valid
        } catch {
            clientViews.value = []
        }
    }

    function saveClientViews(views: readonly SavedViewSchema[]): void {
        clientViews.value = [...views]
        if (options.schema.value.preference_driver !== 'client') {
            return
        }
        const storage = getSafeLocalStorage()
        if (!storage) {
            return
        }
        try {
            storage.setItem(getViewsStorageKey(), JSON.stringify(views))
        } catch {
            // Ignore storage write errors.
        }
    }

    function hydrateFromStorage(): void {
        const storage = getSafeLocalStorage()
        const driver = options.schema.value.preference_driver

        if (storage) {
            const raw = storage.getItem(getStorageKey())
            if (raw) {
                const parsed = parseStoredPreferences(raw)
                if (parsed) {
                    isApplyingHydration = true
                    try {
                        if (driver === 'client') {
                            const reconciled = reconcileColumnPreferences(
                                parsed,
                                options.schema.value,
                            )
                            options.columnVisibility.value = reconciled.visibility
                            options.columnOrder.value = reconciled.order
                            options.columnPinning.value = reconciled.pinning
                            options.columnSizing.value = reconciled.sizing
                            options.density.value = reconciled.density
                            options.wrapMode.value = reconciled.wrapMode
                            if (
                                options.schema.value.pagination_mode !== 'none' &&
                                !isGridPaginationMode() &&
                                reconciled.perPage !== null &&
                                reconciled.perPage !== options.perPage.value &&
                                options.dynamic.value.prefill?.rows_prefilled !== true
                            ) {
                                options.onPerPageChange(reconciled.perPage)
                            }
                        } else if (parsed.wrap_mode !== undefined) {
                            options.wrapMode.value = parsed.wrap_mode
                        }
                    } finally {
                        isApplyingHydration = false
                    }
                }
            }
        }

        suppressedClientTuple = readClientPrefsTuple()
        suppressedWrapMode = options.wrapMode.value
        loadClientViewsFromStorage()
        isHydrated.value = true
    }

    if (getCurrentInstance() !== null) {
        onMounted(() => {
            hydrateFromStorage()
        })
    }

    if (getCurrentScope() !== null) {
        onScopeDispose(() => {
            flushPendingPersist()
        })
    }

    watch(
        () =>
            [
                options.columnVisibility.value,
                options.columnOrder.value,
                options.columnPinning.value,
                options.columnSizing.value,
                options.density.value,
                options.wrapMode.value,
                options.perPage.value,
            ] as const,
        (nextTuple) => {
            if (!isHydrated.value || isApplyingHydration) {
                return
            }
            if (suppressedClientTuple !== null) {
                const isSuppressed = tuplesEqual(nextTuple, suppressedClientTuple)
                suppressedClientTuple = null
                if (isSuppressed) {
                    return
                }
            }
            if (options.schema.value.preference_driver === 'client') {
                scheduleClientPersist()
            }
        },
    )

    watch(
        () => options.wrapMode.value,
        (nextWrapMode) => {
            if (!isHydrated.value || isApplyingHydration) {
                return
            }
            const driver = options.schema.value.preference_driver
            if (driver === 'client' || driver === 'null') {
                suppressedWrapMode = null
                return
            }
            if (suppressedWrapMode !== null) {
                const isSuppressed = nextWrapMode === suppressedWrapMode
                suppressedWrapMode = null
                if (isSuppressed) {
                    return
                }
            }
            // Keep wrap_mode locally without hitting server for wrap toggles alone.
            const storage = getSafeLocalStorage()
            if (storage) {
                try {
                    const existingRaw = storage.getItem(getStorageKey())
                    const existing = existingRaw ? parseStoredPreferences(existingRaw) : null
                    storage.setItem(
                        getStorageKey(),
                        JSON.stringify({
                            ...(existing ?? {}),
                            wrap_mode: nextWrapMode,
                        }),
                    )
                } catch {
                    // Ignore storage errors.
                }
            }
        },
    )

    async function savePreferences(): Promise<void> {
        const driver = options.schema.value.preference_driver
        if (driver === 'client') {
            cancelPendingPersist()
            persistToLocalStorage()
            return
        }

        if (driver === 'null') {
            return
        }

        const setEndpoint = options.endpoints.value.set
        if (!setEndpoint) {
            return
        }

        isSavingPreferences.value = true
        try {
            const colState = buildColumnPreferencesState(false)
            const allowedPerPage = options.schema.value.per_page_options
            const candidatePerPage = isGridPaginationMode()
                ? options.dynamic.value.preferences.per_page
                : options.perPage.value
            const validPerPage =
                allowedPerPage.length === 0 || allowedPerPage.includes(candidatePerPage)
                    ? candidatePerPage
                    : options.schema.value.default_per_page

            const response = await options.transport.mutateSet<SavePreferencesResponse>(
                setEndpoint,
                {
                    operation: 'save_preferences',
                    columns: {
                        visible: colState.visible,
                        order: colState.order,
                        pinned: colState.pinned,
                        ...(colState.widths !== undefined ? { widths: colState.widths } : {}),
                    },
                    density: options.density.value,
                    per_page: validPerPage,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )

            applyServerPreferencesPayload(response)
        } finally {
            isSavingPreferences.value = false
        }
    }

    async function resetPreferences(): Promise<void> {
        cancelPendingPersist()
        const driver = options.schema.value.preference_driver
        const defaults = buildSchemaDefaultColumnState(options.schema.value)
        const modeConfig = resolveModePerPageConfig(
            options.schema.value,
            options.mode?.value ?? '',
        )
        const resetPerPageTarget = modeConfig.isGrid
            ? modeConfig.defaultPerPage
            : defaults.perPage

        const applyDefaults = (): void => {
            isApplyingHydration = true
            try {
                options.columnVisibility.value = defaults.visibility
                options.columnOrder.value = defaults.order
                options.columnPinning.value = defaults.pinning
                options.columnSizing.value = defaults.sizing
                options.density.value = defaults.density
                options.wrapMode.value = defaults.wrapMode
                if (
                    options.schema.value.pagination_mode !== 'none' &&
                    resetPerPageTarget !== options.perPage.value
                ) {
                    options.onPerPageChange(resetPerPageTarget)
                }
                suppressedClientTuple = readClientPrefsTuple()
                suppressedWrapMode = options.wrapMode.value
            } finally {
                isApplyingHydration = false
            }
        }

        const storage = getSafeLocalStorage()
        if (storage) {
            try {
                storage.removeItem(getStorageKey())
            } catch {
                // Ignore storage remove errors.
            }
        }

        if (driver === 'client' || driver === 'null') {
            applyDefaults()
            return
        }

        const setEndpoint = options.endpoints.value.set
        if (!setEndpoint) {
            applyDefaults()
            return
        }

        isSavingPreferences.value = true
        try {
            const response = await options.transport.mutateSet<SavePreferencesResponse>(
                setEndpoint,
                { operation: 'reset_preferences' },
                { idempotencyKey: generateIdempotencyKey() },
            )
            isApplyingHydration = true
            try {
                options.wrapMode.value = defaults.wrapMode
            } finally {
                isApplyingHydration = false
            }
            applyServerPreferencesPayload(response)
        } finally {
            isSavingPreferences.value = false
        }
    }

    return {
        clientViews: clientViews as Readonly<Ref<readonly SavedViewSchema[]>>,
        isHydrated: isHydrated as Readonly<Ref<boolean>>,
        isSavingPreferences: isSavingPreferences as Readonly<Ref<boolean>>,
        getStorageKey,
        getViewsStorageKey,
        hydrateFromStorage,
        savePreferences,
        resetPreferences,
        saveClientViews,
    }
}
