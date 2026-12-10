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
    ConditionalFormattingRule,
    SavePreferencesResponse,
    SavedViewSchema,
    TableDynamicPayload,
    TableEndpoints,
} from '../types/wire'
import { resolveModePerPageConfig } from '../utils/gridPagination'
import { isPlainRecord } from '../utils/guards'
import {
    buildSchemaDefaultColumnState,
    parseStoredPreferences,
    reconcileColumnPreferences,
    resolveDefaultWrapMode,
    sanitizeWrapModes,
    type StoredPreferencesEnvelope,
} from '../utils/columnPreferences'

export {
    buildSchemaDefaultColumnState,
    reconcileColumnPreferences,
    resolveDefaultWrapMode,
}

export interface UseClientPreferencesOptions {
    schema: ComputedRef<TableSchema>
    dynamic: ComputedRef<TableDynamicPayload>
    endpoints: ComputedRef<TableEndpoints>
    transport: TableTransport
    storagePrefix?: string | undefined
    cookieMirrorPreferences?: boolean | undefined
    mode?: ComputedRef<string> | undefined
    paused?: Readonly<Ref<boolean>> | undefined
    columnVisibility: Ref<ColumnVisibilityState>
    columnOrder: Ref<ColumnOrderState>
    columnPinning: Ref<ColumnPinningState>
    columnSizing: Ref<ColumnSizingState>
    density: Ref<TableDensity>
    wrapMode: Ref<WrapMode>
    columnWrapModes?: Ref<Record<string, WrapMode>> | undefined
    perPage: ComputedRef<number>
    onPerPageChange: (size: number) => void
    formattingRules?: Ref<readonly ConditionalFormattingRule[]> | undefined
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

const PERSIST_DEBOUNCE_MS = 200
const EMPTY_FORMATTING_RULES: readonly ConditionalFormattingRule[] = Object.freeze([])

type ClientPrefsTuple = readonly [
    ColumnVisibilityState,
    ColumnOrderState,
    ColumnPinningState,
    ColumnSizingState,
    TableDensity,
    WrapMode,
    Record<string, WrapMode> | undefined,
    number,
    readonly ConditionalFormattingRule[],
]

type WrapTuple = readonly [WrapMode, Record<string, WrapMode> | undefined]

function tuplesEqual(a: ClientPrefsTuple, b: ClientPrefsTuple): boolean {
    for (let i = 0; i < a.length; i++) {
        if (a[i] !== b[i]) {
            return false
        }
    }
    return true
}

function wrapTuplesEqual(a: WrapTuple, b: WrapTuple): boolean {
    return a[0] === b[0] && a[1] === b[1]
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
    let suppressedWrapTuple: WrapTuple | null = null

    function readClientPrefsTuple(): ClientPrefsTuple {
        return [
            options.columnVisibility.value,
            options.columnOrder.value,
            options.columnPinning.value,
            options.columnSizing.value,
            options.density.value,
            options.wrapMode.value,
            options.columnWrapModes?.value,
            options.perPage.value,
            options.formattingRules?.value ?? EMPTY_FORMATTING_RULES,
        ]
    }

    function readWrapTuple(): WrapTuple {
        return [options.wrapMode.value, options.columnWrapModes?.value] as const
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
        if (options.paused?.value === true || !hasPendingPersist) {
            return
        }
        cancelPendingPersist()
        if (options.schema.value.preference_driver === 'client') {
            persistToLocalStorage()
        }
    }

    function scheduleClientPersist(): void {
        if (options.paused?.value === true) {
            return
        }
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
            if (options.paused?.value === true) {
                return
            }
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

    function applyServerPreferencesPayload(
        payload: {
            columns: ColumnPreferencesState
            density: TableDensity
            per_page: number
            formatting_rules?: ConditionalFormattingRule[] | undefined
        },
        forceClearFormatting = false,
    ): void {
        const reconciled = reconcileColumnPreferences(
            {
                density: payload.density,
                per_page: payload.per_page,
                wrap_mode: options.wrapMode.value,
                columns: payload.columns,
                ...(Array.isArray(payload.formatting_rules)
                    ? { formatting_rules: payload.formatting_rules }
                    : {}),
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
            if (options.formattingRules !== undefined) {
                if (options.schema.value.capabilities.conditional_formatting !== true) {
                    options.formattingRules.value = []
                } else if (Array.isArray(payload.formatting_rules)) {
                    options.formattingRules.value = reconciled.formattingRules
                } else if (forceClearFormatting) {
                    options.formattingRules.value = []
                }
            }
            if (
                options.schema.value.pagination_mode !== 'none' &&
                !isGridPaginationMode() &&
                reconciled.perPage !== null &&
                reconciled.perPage !== options.perPage.value
            ) {
                options.onPerPageChange(reconciled.perPage)
            }
            suppressedClientTuple = readClientPrefsTuple()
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

        const nextWrapModes = sanitizeWrapModes(options.columnWrapModes?.value)

        const canPersistFormatting =
            options.schema.value.capabilities.conditional_formatting === true &&
            options.formattingRules !== undefined
        const formattingRulesToPersist =
            canPersistFormatting &&
            (options.formattingRules!.value.length > 0 ||
                (options.dynamic.value.preferences.formatting_rules?.length ?? 0) > 0)
                ? (JSON.parse(
                      JSON.stringify(options.formattingRules!.value),
                  ) as ConditionalFormattingRule[])
                : undefined
        const envelope: StoredPreferencesEnvelope = {
            density: options.density.value,
            ...(persistedPerPage !== undefined ? { per_page: persistedPerPage } : {}),
            wrap_mode: options.wrapMode.value,
            ...(formattingRulesToPersist !== undefined
                ? { formatting_rules: formattingRulesToPersist }
                : {}),
            columns: {
                visible: colState.visible,
                order: colState.order,
                pinned: colState.pinned,
                ...(colState.widths !== undefined ? { widths: colState.widths } : {}),
                ...(Object.keys(nextWrapModes).length > 0 ? { wrap_modes: nextWrapModes } : {}),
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
                    isPlainRecord(entry) &&
                    typeof entry['id'] === 'string' &&
                    typeof entry['name'] === 'string' &&
                    isPlainRecord(entry['state'])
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

        if (storage && driver !== 'null') {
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
                            if (options.columnWrapModes) {
                                options.columnWrapModes.value = reconciled.wrapModes
                            }
                            if (options.formattingRules !== undefined) {
                                if (options.schema.value.capabilities.conditional_formatting !== true) {
                                    options.formattingRules.value = []
                                } else if (parsed.formatting_rules !== undefined) {
                                    options.formattingRules.value = reconciled.formattingRules
                                }
                            }
                            if (
                                options.schema.value.pagination_mode !== 'none' &&
                                !isGridPaginationMode() &&
                                reconciled.perPage !== null &&
                                reconciled.perPage !== options.perPage.value &&
                                options.dynamic.value.prefill?.rows_prefilled !== true
                            ) {
                                options.onPerPageChange(reconciled.perPage)
                            }
                        } else {
                            if (parsed.wrap_mode !== undefined) {
                                options.wrapMode.value = parsed.wrap_mode
                            }
                            if (
                                options.columnWrapModes &&
                                parsed.columns?.wrap_modes !== undefined
                            ) {
                                const reconciled = reconcileColumnPreferences(
                                    parsed,
                                    options.schema.value,
                                )
                                options.columnWrapModes.value = reconciled.wrapModes
                            }
                        }
                    } finally {
                        isApplyingHydration = false
                    }
                }
            }
        }

        suppressedClientTuple = readClientPrefsTuple()
        suppressedWrapTuple = readWrapTuple()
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
            if (options.paused?.value === true) {
                cancelPendingPersist()
                return
            }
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
                options.columnWrapModes?.value,
                options.perPage.value,
                options.formattingRules?.value ?? EMPTY_FORMATTING_RULES,
            ] as const,
        (nextTuple) => {
            if (!isHydrated.value || isApplyingHydration || options.paused?.value === true) {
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
        () => [options.wrapMode.value, options.columnWrapModes?.value] as const,
        (nextWrapTuple) => {
            if (!isHydrated.value || isApplyingHydration || options.paused?.value === true) {
                return
            }
            const driver = options.schema.value.preference_driver
            if (driver === 'client' || driver === 'null') {
                suppressedWrapTuple = null
                return
            }
            if (suppressedWrapTuple !== null) {
                const isSuppressed = wrapTuplesEqual(nextWrapTuple, suppressedWrapTuple)
                suppressedWrapTuple = null
                if (isSuppressed) {
                    return
                }
            }
            // Keep wrap_mode and columns.wrap_modes locally without hitting server for wrap changes alone.
            const [nextWrapMode, nextColumnWrapModes] = nextWrapTuple
            const storage = getSafeLocalStorage()
            if (storage) {
                try {
                    const existingRaw = storage.getItem(getStorageKey())
                    const existing = existingRaw ? parseStoredPreferences(existingRaw) : null
                    const sanitizedWrapModes = sanitizeWrapModes(nextColumnWrapModes)
                    const hasWrapModes = Object.keys(sanitizedWrapModes).length > 0
                    const nextColumns = existing?.columns ? { ...existing.columns } : undefined
                    if (nextColumns) {
                        delete nextColumns.wrap_modes
                    }
                    const nextEnvelope: StoredPreferencesEnvelope = {
                        ...(existing ?? {}),
                        wrap_mode: nextWrapMode,
                        ...(hasWrapModes
                            ? {
                                  columns: {
                                      ...(nextColumns ?? {}),
                                      wrap_modes: sanitizedWrapModes,
                                  },
                              }
                            : nextColumns !== undefined
                              ? { columns: nextColumns }
                              : {}),
                    }
                    storage.setItem(getStorageKey(), JSON.stringify(nextEnvelope))
                } catch {
                    // Ignore storage errors.
                }
            }
        },
    )

    async function savePreferences(): Promise<void> {
        if (options.paused?.value === true) {
            return
        }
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

            const includeFormattingRules =
                options.schema.value.capabilities.conditional_formatting === true &&
                options.schema.value.conditional_formatting?.can_manage !== false &&
                options.formattingRules !== undefined
            const serializedFormattingRules = includeFormattingRules
                ? (JSON.parse(
                      JSON.stringify(options.formattingRules!.value),
                  ) as ConditionalFormattingRule[])
                : undefined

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
                    ...(serializedFormattingRules !== undefined
                        ? { formatting_rules: serializedFormattingRules }
                        : {}),
                },
                { idempotencyKey: generateIdempotencyKey() },
            )

            applyServerPreferencesPayload(response)
        } finally {
            isSavingPreferences.value = false
        }
    }

    async function resetPreferences(): Promise<void> {
        if (options.paused?.value === true) {
            return
        }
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
                if (options.columnWrapModes && Object.keys(options.columnWrapModes.value).length > 0) {
                    options.columnWrapModes.value = {}
                }
                if (options.formattingRules !== undefined) {
                    options.formattingRules.value = []
                }
                if (
                    options.schema.value.pagination_mode !== 'none' &&
                    resetPerPageTarget !== options.perPage.value
                ) {
                    options.onPerPageChange(resetPerPageTarget)
                }
                suppressedClientTuple = readClientPrefsTuple()
                suppressedWrapTuple = readWrapTuple()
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
                if (options.columnWrapModes && Object.keys(options.columnWrapModes.value).length > 0) {
                    options.columnWrapModes.value = {}
                }
                if (options.formattingRules !== undefined) {
                    options.formattingRules.value = []
                }
                suppressedWrapTuple = readWrapTuple()
            } finally {
                isApplyingHydration = false
            }
            applyServerPreferencesPayload(response, true)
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
