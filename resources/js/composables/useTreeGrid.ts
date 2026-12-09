import {
    computed,
    nextTick,
    onScopeDispose,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue'
import { translate } from '../formatters'
import { useTabulaContext } from '../plugin'
import {
    buildTreeChildrenUrl,
    generateIdempotencyKey,
    getServerTableRuntimeBridge,
    TableHttpError,
    type ServerTableRuntimeBridge,
} from '../transports/types'
import { isAbortError } from '../utils/http'
import type { UseServerTableReturn } from '../types/components'
import type { TreeGridViewProps } from '../types/schema'
import type {
    ReparentRowResponse,
    TableRow,
    TreeChildrenResponse,
    TreeRowMeta,
} from '../types/wire'
import type { TreeDropPosition } from '../utils/treeDnd'

export interface TreeChildBucket<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    rows: readonly TableRow<TCells>[]
    page: number
    total: number | null
    hasMore: boolean
    isLoading: boolean
    error: string | null
}

export interface FlattenedTreeRowNode<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    kind: 'row'
    key: string
    row: TableRow<TCells>
    parentKey: string | null
    depth: number
    posInSet: number
    setSize: number
    hasChildren: boolean
    isExpanded: boolean
    isLeaf: boolean
    depthCapped: boolean
    isLoadingChildren: boolean
    isMatched: boolean
    isAncestorContext: boolean
    ancestorKeys: readonly string[]
}

export interface FlattenedTreeLoadMoreNode {
    kind: 'load_more'
    key: string
    parentKey: string
    depth: number
    remainingCount: number | null
    isLoading: boolean
}

export interface FlattenedTreeErrorNode {
    kind: 'error'
    key: string
    parentKey: string
    depth: number
    error: string
}

export type FlattenedTreeNode<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> =
    | FlattenedTreeRowNode<TCells>
    | FlattenedTreeLoadMoreNode
    | FlattenedTreeErrorNode

export interface UseTreeGridOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    bridge?: ServerTableRuntimeBridge<TCells> | undefined
}

const LAZY_BULK_EXPAND_CAP = 10

function normalizeTreeGridProps(raw: Partial<TreeGridViewProps> | undefined): TreeGridViewProps {
    return {
        strategy: raw?.strategy === 'eager' ? 'eager' : 'lazy',
        storage:
            raw?.storage === 'materialized_path' || raw?.storage === 'nested_set'
                ? raw.storage
                : 'adjacency_list',
        hierarchy_column:
            typeof raw?.hierarchy_column === 'string' && raw.hierarchy_column !== ''
                ? raw.hierarchy_column
                : null,
        max_depth:
            typeof raw?.max_depth === 'number' && Number.isFinite(raw.max_depth)
                ? Math.max(0, Math.floor(raw.max_depth))
                : 5,
        default_expanded_depth:
            typeof raw?.default_expanded_depth === 'number' &&
            Number.isFinite(raw.default_expanded_depth)
                ? Math.max(0, Math.floor(raw.default_expanded_depth))
                : 0,
        children_per_page:
            typeof raw?.children_per_page === 'number' && Number.isFinite(raw.children_per_page)
                ? Math.max(1, Math.floor(raw.children_per_page))
                : 50,
        indent_px:
            typeof raw?.indent_px === 'number' && Number.isFinite(raw.indent_px)
                ? Math.max(0, raw.indent_px)
                : 24,
        show_connectors: raw?.show_connectors ?? true,
        show_child_counts: raw?.show_child_counts ?? false,
        include_ancestors_on_match: raw?.include_ancestors_on_match ?? true,
        selection_mode:
            raw?.selection_mode === 'cascade_descendants' ? 'cascade_descendants' : 'independent',
        can_reparent: raw?.can_reparent === true,
        allow_root_drop: raw?.allow_root_drop === true,
        has_order_column: raw?.has_order_column === true,
        rollups: raw?.rollups ?? {},
    }
}

function mergeRowsUnique<TCells extends Record<string, unknown>>(
    existing: readonly TableRow<TCells>[],
    incoming: readonly TableRow<TCells>[],
): TableRow<TCells>[] {
    const merged = [...existing]
    const indexByKey = new Map<string, number>()
    merged.forEach((row, index) => indexByKey.set(row._key, index))
    for (const row of incoming) {
        const idx = indexByKey.get(row._key)
        if (idx !== undefined) {
            merged[idx] = row
        } else {
            indexByKey.set(row._key, merged.length)
            merged.push(row)
        }
    }
    return merged
}

function applySiblingOrder<TCells extends Record<string, unknown>>(
    rows: readonly TableRow<TCells>[],
    orderedKeys: readonly string[] | undefined,
): readonly TableRow<TCells>[] {
    if (!orderedKeys || orderedKeys.length === 0 || rows.length <= 1) {
        return rows
    }
    const byKey = new Map<string, TableRow<TCells>>()
    for (const row of rows) {
        byKey.set(row._key, row)
    }
    const sorted: TableRow<TCells>[] = []
    const seen = new Set<string>()
    for (const key of orderedKeys) {
        const match = byKey.get(key)
        if (match) {
            sorted.push(match)
            seen.add(key)
        }
    }
    for (const row of rows) {
        if (!seen.has(row._key)) {
            sorted.push(row)
        }
    }
    return sorted
}

function resolveReparentErrorMessage(
    err: unknown,
    schema: UseServerTableReturn['schema']['value'],
    pluginT: ReturnType<typeof useTabulaContext>['t'],
): string {
    if (err instanceof TableHttpError) {
        if (err.message && err.message.trim() !== '') {
            return err.message
        }
        if (err.code === 'tree_cycle_detected') {
            return translate(schema, pluginT, 'errors.tree_cycle_detected')
        }
        if (err.code === 'tree_max_depth_exceeded') {
            return translate(schema, pluginT, 'errors.tree_max_depth_exceeded')
        }
        if (err.code === 'tree_invalid_target') {
            return translate(schema, pluginT, 'errors.tree_invalid_target')
        }
        return translate(schema, pluginT, 'errors.generic')
    }
    return err instanceof Error && err.message !== ''
        ? err.message
        : translate(schema, pluginT, 'errors.generic')
}

export interface UseTreeGridReturn<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    config: ComputedRef<TreeGridViewProps>
    expandedKeys: Readonly<Ref<ReadonlySet<string>>>
    childBuckets: Readonly<Ref<ReadonlyMap<string, TreeChildBucket<TCells>>>>
    reparentingKeys: Readonly<Ref<ReadonlySet<string>>>
    reparentError: Readonly<Ref<string | null>>
    visibleNodes: ComputedRef<readonly FlattenedTreeNode<TCells>[]>
    childrenByParent: ComputedRef<ReadonlyMap<string, readonly TableRow<TCells>[]>>
    allLoadedRowsByKey: ComputedRef<ReadonlyMap<string, TableRow<TCells>>>
    hasLoadedChildrenInBucket: (parentKey: string) => boolean
    clearReparentError: () => void
    toggleNode: (rowKey: string, options?: { unfiltered?: boolean | undefined }) => Promise<void>
    expandNode: (rowKey: string, options?: { unfiltered?: boolean | undefined }) => Promise<void>
    collapseNode: (rowKey: string) => void
    loadMoreChildren: (parentKey: string) => Promise<void>
    retryChildren: (parentKey: string) => Promise<void>
    expandAll: () => Promise<void>
    collapseAll: () => void
    expandSiblings: (rowKey: string) => Promise<void>
    reparentRow: (
        rowKey: string,
        targetParentKey: string | null,
        position?: TreeDropPosition,
        siblingKey?: string | null,
    ) => Promise<boolean>
}

export function useTreeGrid<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    tableController: UseServerTableReturn<TCells>,
    viewProps: MaybeRefOrGetter<Partial<TreeGridViewProps> | undefined>,
    options: UseTreeGridOptions<TCells> = {},
): UseTreeGridReturn<TCells> {
    const plugin = useTabulaContext()
    const bridge = options.bridge ?? getServerTableRuntimeBridge<TCells>(tableController)

    const config = computed<TreeGridViewProps>(() => normalizeTreeGridProps(toValue(viewProps)))

    const expandedKeys = shallowRef<ReadonlySet<string>>(new Set())
    const childBuckets = shallowRef<ReadonlyMap<string, TreeChildBucket<TCells>>>(new Map())
    const reparentingKeys = shallowRef<ReadonlySet<string>>(new Set())
    const reparentError = shallowRef<string | null>(null)
    const reorderedSiblingKeys = shallowRef<ReadonlyMap<string, readonly string[]>>(new Map())
    const promotedRootRows = shallowRef<readonly TableRow<TCells>[]>([])

    const inFlightControllers = new Map<string, AbortController>()
    const manuallyToggledKeys = new Set<string>()
    const pendingLazyRefreshKeys = new Set<string>()
    let queryEpoch = 0

    function abortAllChildFetches(): void {
        if (inFlightControllers.size === 0) {
            return
        }
        for (const controller of inFlightControllers.values()) {
            controller.abort()
        }
        inFlightControllers.clear()
    }

    function clearReparentError(): void {
        reparentError.value = null
    }

    const queryFingerprint = computed<string>(() => {
        const s = tableController.queryState.value
        return JSON.stringify({
            page: s.page,
            per_page: s.per_page,
            sort: s.sort,
            search: s.search,
            filters: s.filters,
            tab: s.tab,
            filter_presets: s.filter_presets,
            mode: s.mode,
            view: s.view,
        })
    })

    function seedExpandedFromRows(
        rowsToScan: readonly TableRow<TCells>[],
        replaceAll: boolean,
    ): void {
        const next = replaceAll ? new Set<string>() : new Set(expandedKeys.value)
        let changed = replaceAll && expandedKeys.value.size > 0
        for (const row of rowsToScan) {
            if (manuallyToggledKeys.has(row._key)) {
                continue
            }
            if (
                row._tree?.expanded === true ||
                (row._tree &&
                    row._tree.expanded === undefined &&
                    row._tree.depth < config.value.default_expanded_depth)
            ) {
                if (!row._tree.depth_capped && !next.has(row._key)) {
                    next.add(row._key)
                    changed = true
                }
            }
        }
        if (changed) {
            expandedKeys.value = next
        }
    }

    let prevFingerprint = queryFingerprint.value
    let awaitingResetRows = false

    watch(
        [queryFingerprint, () => tableController.rows.value] as const,
        ([nextFp, nextRows], [prevFp, prevRows]) => {
            if (nextFp !== prevFp) {
                prevFingerprint = nextFp
                queryEpoch++
                abortAllChildFetches()
                manuallyToggledKeys.clear()
                pendingLazyRefreshKeys.clear()
                childBuckets.value = new Map()
                reorderedSiblingKeys.value = new Map()
                promotedRootRows.value = []
                reparentError.value = null
                expandedKeys.value = new Set()

                if (nextRows === prevRows && tableController.isFetching.value) {
                    awaitingResetRows = true
                    return
                }
                awaitingResetRows = false
                seedExpandedFromRows(nextRows, true)
                return
            }

            if (awaitingResetRows) {
                awaitingResetRows = false
                seedExpandedFromRows(nextRows, true)
                return
            }

            seedExpandedFromRows(nextRows, false)
        },
        { immediate: true, flush: 'sync' },
    )

    function isDeferredTableRowSync(): boolean {
        const schema = tableController.schema.value
        return (
            schema.pagination_mode === 'load_more' ||
            (schema.virtualization?.enabled === true && schema.pagination_mode === 'none')
        )
    }

    function reconcileLazyBucketsAfterRefresh(expectedEpoch: number): void {
        if (expectedEpoch !== queryEpoch || config.value.strategy !== 'lazy') {
            return
        }
        if (
            childBuckets.value.size === 0 &&
            promotedRootRows.value.length === 0 &&
            pendingLazyRefreshKeys.size === 0
        ) {
            return
        }
        const snapshotRows = new Map(allLoadedRowsByKey.value)
        abortAllChildFetches()
        childBuckets.value = new Map()
        promotedRootRows.value = []

        const hadPendingRefresh = new Set(pendingLazyRefreshKeys)
        pendingLazyRefreshKeys.clear()

        for (const key of expandedKeys.value) {
            const freshRootRow = allLoadedRowsByKey.value.get(key)
            if (freshRootRow) {
                if (freshRootRow._tree?.has_children && !freshRootRow._tree.depth_capped) {
                    void fetchChildren(key, { page: 1, force: true })
                }
            } else if (snapshotRows.has(key) || hadPendingRefresh.has(key)) {
                pendingLazyRefreshKeys.add(key)
            }
        }

        if (inFlightControllers.size === 0) {
            pendingLazyRefreshKeys.clear()
        }
    }

    // Refresh open lazy buckets when a non-loadMore table refresh finishes (e.g. Undo / server refresh).
    let wasLoadingMoreDuringFetch = false
    watch(
        () => [tableController.isFetching.value, tableController.isLoadingMore.value] as const,
        ([fetching, loadingMore], [prevFetching]) => {
            if (fetching && loadingMore) {
                wasLoadingMoreDuringFetch = true
            }
            if (prevFetching && !fetching) {
                const ignoreBuckets = wasLoadingMoreDuringFetch
                wasLoadingMoreDuringFetch = false
                if (!ignoreBuckets && config.value.strategy === 'lazy') {
                    const epochAtFinish = queryEpoch
                    if (isDeferredTableRowSync()) {
                        void nextTick(() => reconcileLazyBucketsAfterRefresh(epochAtFinish))
                    } else {
                        reconcileLazyBucketsAfterRefresh(epochAtFinish)
                    }
                }
            }
        },
        { flush: 'sync' },
    )

    const bucketRowKeys = computed<ReadonlySet<string>>(() => {
        const keys = new Set<string>()
        for (const bucket of childBuckets.value.values()) {
            for (const row of bucket.rows) {
                keys.add(row._key)
            }
        }
        return keys
    })

    const parsedPayloadTree = computed(() => {
        const payloadRows = tableController.rows.value
        const payloadKeySet = new Set(payloadRows.map((row) => row._key))
        const knownBucketKeys = bucketRowKeys.value
        const rootRows: TableRow<TCells>[] = []
        const embeddedChildrenByParent = new Map<string, TableRow<TCells>[]>()

        for (const row of payloadRows) {
            const pKey = row._tree?.parent_key ?? null
            if (pKey !== null && (payloadKeySet.has(pKey) || knownBucketKeys.has(pKey))) {
                let list = embeddedChildrenByParent.get(pKey)
                if (!list) {
                    list = []
                    embeddedChildrenByParent.set(pKey, list)
                }
                list.push(row)
            } else {
                rootRows.push(row)
            }
        }

        for (const promoted of promotedRootRows.value) {
            if (!payloadKeySet.has(promoted._key)) {
                rootRows.push(promoted)
            }
        }

        return { rootRows, embeddedChildrenByParent }
    })

    const childrenByParent = computed<ReadonlyMap<string, readonly TableRow<TCells>[]>>(() => {
        const map = new Map<string, readonly TableRow<TCells>[]>()
        const overrides = reorderedSiblingKeys.value

        for (const [parentKey, embedded] of parsedPayloadTree.value.embeddedChildrenByParent.entries()) {
            map.set(parentKey, applySiblingOrder(embedded, overrides.get(parentKey)))
        }
        for (const [parentKey, bucket] of childBuckets.value.entries()) {
            map.set(parentKey, applySiblingOrder(bucket.rows, overrides.get(parentKey)))
        }

        return map
    })

    const allLoadedRowsByKey = computed<ReadonlyMap<string, TableRow<TCells>>>(() => {
        const map = new Map<string, TableRow<TCells>>()
        for (const row of tableController.rows.value) {
            map.set(row._key, row)
        }
        for (const bucket of childBuckets.value.values()) {
            for (const row of bucket.rows) {
                map.set(row._key, row)
            }
        }
        for (const row of promotedRootRows.value) {
            map.set(row._key, row)
        }
        return map
    })

    const visibleNodes = computed<readonly FlattenedTreeNode<TCells>[]>(() => {
        const { rootRows, embeddedChildrenByParent } = parsedPayloadTree.value
        const overrides = reorderedSiblingKeys.value
        const buckets = childBuckets.value
        const expanded = expandedKeys.value
        const maxDepth = config.value.max_depth

        const nodes: FlattenedTreeNode<TCells>[] = []
        const visited = new Set<string>()

        const visitList = (
            rowsList: readonly TableRow<TCells>[],
            depth: number,
            parentKey: string | null,
            inheritedAncestors: readonly string[],
        ): void => {
            const orderedRows = applySiblingOrder(rowsList, overrides.get(parentKey ?? '__root__'))
            const setSize = orderedRows.length

            for (let i = 0; i < setSize; i++) {
                const row = orderedRows[i]
                if (!row || visited.has(row._key)) {
                    continue
                }
                const tree = row._tree
                const nodeDepth = parentKey !== null ? depth : (tree?.depth ?? depth)
                const depthCapped = tree?.depth_capped === true || nodeDepth >= maxDepth
                const bucket = buckets.get(row._key)
                const embeddedKids = embeddedChildrenByParent.get(row._key)
                const hasLoadedKids =
                    (bucket?.rows.length ?? 0) > 0 || (embeddedKids?.length ?? 0) > 0
                const hasChildren = !depthCapped && (tree?.has_children === true || hasLoadedKids)
                const isExpanded = hasChildren && expanded.has(row._key)
                const isLoadingChildren = Boolean(bucket?.isLoading)
                const ancestorKeys =
                    parentKey !== null
                        ? inheritedAncestors
                        : (tree?.ancestor_keys ?? inheritedAncestors)

                nodes.push({
                    kind: 'row',
                    key: row._key,
                    row,
                    parentKey,
                    depth: nodeDepth,
                    posInSet: i + 1,
                    setSize,
                    hasChildren,
                    isExpanded,
                    isLeaf: !hasChildren,
                    depthCapped,
                    isLoadingChildren,
                    isMatched: tree?.matched === true,
                    isAncestorContext: tree?.is_ancestor_context === true,
                    ancestorKeys,
                })

                if (isExpanded) {
                    visited.add(row._key)
                    const kids = bucket ? bucket.rows : (embeddedKids ?? [])
                    if (kids.length > 0) {
                        visitList(kids, nodeDepth + 1, row._key, [...ancestorKeys, row._key])
                    }
                    if (bucket) {
                        if (bucket.error !== null) {
                            nodes.push({
                                kind: 'error',
                                key: `__tree_error__:${row._key}`,
                                parentKey: row._key,
                                depth: nodeDepth + 1,
                                error: bucket.error,
                            })
                        } else if (bucket.hasMore) {
                            const remaining =
                                bucket.total !== null
                                    ? Math.max(0, bucket.total - bucket.rows.length)
                                    : null
                            nodes.push({
                                kind: 'load_more',
                                key: `__tree_load_more__:${row._key}`,
                                parentKey: row._key,
                                depth: nodeDepth + 1,
                                remainingCount: remaining,
                                isLoading: bucket.isLoading,
                            })
                        }
                    }
                    visited.delete(row._key)
                }
            }
        }

        visitList(rootRows, 0, null, [])
        return nodes
    })

    function hasLoadedChildrenInBucket(parentKey: string): boolean {
        return (childBuckets.value.get(parentKey)?.rows.length ?? 0) > 0
    }

    function updateBucket(parentKey: string, nextBucket: TreeChildBucket<TCells>): void {
        const nextMap = new Map(childBuckets.value)
        nextMap.set(parentKey, nextBucket)
        childBuckets.value = nextMap
    }

    function patchBucketRows(nextRows: readonly TableRow<TCells>[]): void {
        if (
            nextRows.length === 0 ||
            (childBuckets.value.size === 0 && promotedRootRows.value.length === 0)
        ) {
            return
        }
        const byKey = new Map<string, TableRow<TCells>>()
        for (const row of nextRows) {
            byKey.set(row._key, row)
        }

        let mapChanged = false
        const nextBuckets = new Map(childBuckets.value)

        for (const [parentKey, bucket] of childBuckets.value.entries()) {
            let bucketChanged = false
            const updatedRows = bucket.rows.map((existing) => {
                const replacement = byKey.get(existing._key)
                if (replacement === undefined || replacement === existing) {
                    return existing
                }
                bucketChanged = true
                return replacement._tree === undefined && existing._tree !== undefined
                    ? { ...replacement, _tree: existing._tree }
                    : replacement
            })
            if (bucketChanged) {
                nextBuckets.set(parentKey, { ...bucket, rows: updatedRows })
                mapChanged = true
            }
        }

        if (mapChanged) {
            childBuckets.value = nextBuckets
        }

        if (promotedRootRows.value.length > 0) {
            let promotedChanged = false
            const nextPromoted = promotedRootRows.value.map((existing) => {
                const replacement = byKey.get(existing._key)
                if (replacement === undefined || replacement === existing) {
                    return existing
                }
                promotedChanged = true
                return replacement._tree === undefined && existing._tree !== undefined
                    ? { ...replacement, _tree: existing._tree }
                    : replacement
            })
            if (promotedChanged) {
                promotedRootRows.value = nextPromoted
            }
        }
    }

    function findBucketRow(rowKey: string): TableRow<TCells> | undefined {
        for (const bucket of childBuckets.value.values()) {
            const match = bucket.rows.find((row) => row._key === rowKey)
            if (match !== undefined) {
                return match
            }
        }
        return promotedRootRows.value.find((row) => row._key === rowKey)
    }

    if (bridge) {
        const unregisterExternalSource = bridge.registerExternalRowSource({
            findRow: findBucketRow,
            patchRows: patchBucketRows,
        })
        onScopeDispose(unregisterExternalSource)
    }

    onScopeDispose(() => {
        abortAllChildFetches()
    })

    async function fetchChildren(
        parentKey: string,
        fetchOptions: {
            page?: number | undefined
            unfiltered?: boolean | undefined
            force?: boolean | undefined
        } = {},
    ): Promise<void> {
        if (!bridge) {
            return
        }
        const template = bridge.endpoints.value.tree_children
        if (!template) {
            return
        }
        if (inFlightControllers.has(parentKey)) {
            return
        }

        const page = fetchOptions.page ?? 1
        const existing = childBuckets.value.get(parentKey)
        if (
            page === 1 &&
            !fetchOptions.force &&
            existing &&
            existing.error === null &&
            existing.rows.length > 0
        ) {
            return
        }

        const requestEpoch = queryEpoch
        const requestFingerprint = prevFingerprint
        const controller = new AbortController()
        inFlightControllers.set(parentKey, controller)

        updateBucket(parentKey, {
            rows: page > 1 && existing ? existing.rows : [],
            page: existing?.page ?? 0,
            total: existing?.total ?? null,
            hasMore: existing?.hasMore ?? false,
            isLoading: true,
            error: null,
        })

        try {
            const url = buildTreeChildrenUrl(
                template,
                parentKey,
                tableController.queryState.value,
                {
                    page,
                    perPage: config.value.children_per_page,
                    unfiltered: fetchOptions.unfiltered,
                },
            )
            const response = await bridge.httpClient.request<TreeChildrenResponse<TCells>>({
                url,
                method: 'GET',
                signal: controller.signal,
            })

            if (
                controller.signal.aborted ||
                requestEpoch !== queryEpoch ||
                requestFingerprint !== queryFingerprint.value
            ) {
                return
            }

            const payload = response.data
            const priorRows = page > 1 ? (childBuckets.value.get(parentKey)?.rows ?? []) : []
            const mergedRows =
                page > 1 ? mergeRowsUnique(priorRows, payload.data) : [...payload.data]

            updateBucket(parentKey, {
                rows: mergedRows,
                page: payload.meta.current_page,
                total: payload.meta.total,
                hasMore: payload.meta.has_more,
                isLoading: false,
                error: null,
            })

            seedExpandedFromRows(payload.data, false)

            if (config.value.strategy === 'lazy' && pendingLazyRefreshKeys.size > 0) {
                for (const childRow of payload.data) {
                    if (!pendingLazyRefreshKeys.has(childRow._key)) {
                        continue
                    }
                    pendingLazyRefreshKeys.delete(childRow._key)
                    if (
                        expandedKeys.value.has(childRow._key) &&
                        childRow._tree?.has_children &&
                        !childRow._tree.depth_capped
                    ) {
                        void fetchChildren(childRow._key, { page: 1, force: true })
                    }
                }
            }
        } catch (err) {
            if (
                controller.signal.aborted ||
                isAbortError(err) ||
                requestEpoch !== queryEpoch ||
                requestFingerprint !== queryFingerprint.value
            ) {
                return
            }
            const message =
                err instanceof Error && err.message !== ''
                    ? err.message
                    : translate(tableController.schema.value, plugin.t, 'tree.children_load_error')
            const current = childBuckets.value.get(parentKey)
            updateBucket(parentKey, {
                rows: current?.rows ?? [],
                page: current?.page ?? 0,
                total: current?.total ?? null,
                hasMore: current?.hasMore ?? false,
                isLoading: false,
                error: message,
            })
        } finally {
            if (inFlightControllers.get(parentKey) === controller) {
                inFlightControllers.delete(parentKey)
                if (inFlightControllers.size === 0 && pendingLazyRefreshKeys.size > 0) {
                    let hasBucketError = false
                    for (const bucket of childBuckets.value.values()) {
                        if (bucket.error !== null) {
                            hasBucketError = true
                            break
                        }
                    }
                    if (!hasBucketError) {
                        pendingLazyRefreshKeys.clear()
                    }
                }
            }
        }
    }

    async function expandNode(
        rowKey: string,
        expandOptions?: { unfiltered?: boolean | undefined },
    ): Promise<void> {
        const row = allLoadedRowsByKey.value.get(rowKey)
        const embeddedCount = parsedPayloadTree.value.embeddedChildrenByParent.get(rowKey)?.length ?? 0
        const bucket = childBuckets.value.get(rowKey)
        const maxDepth = config.value.max_depth
        const depthCapped =
            row?._tree?.depth_capped === true || (row?._tree?.depth ?? 0) >= maxDepth
        const hasChildren =
            !depthCapped &&
            (row?._tree?.has_children === true ||
                embeddedCount > 0 ||
                (bucket?.rows.length ?? 0) > 0)

        if (!hasChildren) {
            return
        }

        manuallyToggledKeys.add(rowKey)
        if (!expandedKeys.value.has(rowKey)) {
            const next = new Set(expandedKeys.value)
            next.add(rowKey)
            expandedKeys.value = next
        }

        if (config.value.strategy === 'eager') {
            return
        }

        const hasEmbeddedSearchContext =
            embeddedCount > 0 &&
            (row?._tree?.is_ancestor_context === true || tableController.hasActiveFilters.value)
        if (hasEmbeddedSearchContext && !bucket && expandOptions?.unfiltered !== true) {
            return
        }

        if (bucket && bucket.error === null && (bucket.rows.length > 0 || !bucket.isLoading)) {
            return
        }

        await fetchChildren(rowKey, {
            page: 1,
            unfiltered: expandOptions?.unfiltered,
        })
    }

    function collapseNode(rowKey: string): void {
        manuallyToggledKeys.add(rowKey)
        pendingLazyRefreshKeys.delete(rowKey)
        const controller = inFlightControllers.get(rowKey)
        if (controller) {
            controller.abort()
            inFlightControllers.delete(rowKey)
        }
        if (expandedKeys.value.has(rowKey)) {
            const next = new Set(expandedKeys.value)
            next.delete(rowKey)
            expandedKeys.value = next
        }
    }

    async function toggleNode(
        rowKey: string,
        toggleOptions?: { unfiltered?: boolean | undefined },
    ): Promise<void> {
        if (expandedKeys.value.has(rowKey)) {
            collapseNode(rowKey)
            return
        }
        await expandNode(rowKey, toggleOptions)
    }

    async function loadMoreChildren(parentKey: string): Promise<void> {
        const bucket = childBuckets.value.get(parentKey)
        if (!bucket || bucket.isLoading || !bucket.hasMore) {
            return
        }
        await fetchChildren(parentKey, { page: bucket.page + 1, force: true })
    }

    async function retryChildren(parentKey: string): Promise<void> {
        const bucket = childBuckets.value.get(parentKey)
        if (!bucket) {
            await fetchChildren(parentKey, { page: 1, force: true })
            return
        }
        const nextPage = bucket.rows.length > 0 ? bucket.page + 1 : 1
        await fetchChildren(parentKey, { page: nextPage, force: true })
    }

    async function expandAll(): Promise<void> {
        const next = new Set(expandedKeys.value)
        const lazyQueue: string[] = []

        for (const row of allLoadedRowsByKey.value.values()) {
            const depthCapped =
                row._tree?.depth_capped === true || (row._tree?.depth ?? 0) >= config.value.max_depth
            if (depthCapped || row._tree?.has_children !== true) {
                continue
            }
            manuallyToggledKeys.add(row._key)
            next.add(row._key)

            if (config.value.strategy === 'lazy') {
                const embedded = parsedPayloadTree.value.embeddedChildrenByParent.get(row._key)
                const bucket = childBuckets.value.get(row._key)
                if (!bucket && (!embedded || embedded.length === 0)) {
                    lazyQueue.push(row._key)
                }
            }
        }

        expandedKeys.value = next
        if (lazyQueue.length > 0) {
            await Promise.all(
                lazyQueue.slice(0, LAZY_BULK_EXPAND_CAP).map((key) => fetchChildren(key, { page: 1 })),
            )
        }
    }

    function collapseAll(): void {
        abortAllChildFetches()
        pendingLazyRefreshKeys.clear()
        for (const key of expandedKeys.value) {
            manuallyToggledKeys.add(key)
        }
        expandedKeys.value = new Set()
    }

    async function expandSiblings(rowKey: string): Promise<void> {
        const current = visibleNodes.value.find(
            (node): node is FlattenedTreeRowNode<TCells> =>
                node.kind === 'row' && node.key === rowKey,
        )
        if (!current) {
            return
        }
        const siblingsToExpand = visibleNodes.value.filter(
            (node): node is FlattenedTreeRowNode<TCells> =>
                node.kind === 'row' &&
                node.parentKey === current.parentKey &&
                node.hasChildren &&
                !node.isExpanded &&
                !node.depthCapped,
        )
        const targets =
            config.value.strategy === 'lazy'
                ? siblingsToExpand.slice(0, LAZY_BULK_EXPAND_CAP)
                : siblingsToExpand
        await Promise.all(targets.map((node) => expandNode(node.key)))
    }

    function resolveAncestorsForParent(
        parentKey: string,
        rowsByKey: ReadonlyMap<string, TableRow<TCells>>,
    ): readonly string[] {
        const chain: string[] = []
        const seen = new Set<string>()
        let cursor: string | null = parentKey
        while (cursor !== null && !seen.has(cursor)) {
            seen.add(cursor)
            const row = rowsByKey.get(cursor)
            if (row?._tree?.ancestor_keys !== undefined) {
                return [...row._tree.ancestor_keys, cursor, ...chain]
            }
            chain.unshift(cursor)
            cursor = row?._tree?.parent_key ?? null
        }
        return chain
    }

    function updateLocalTreeAfterReparent(input: {
        rowKey: string
        oldParentKey: string | null
        targetParentKey: string | null
        position: TreeDropPosition
        siblingKey: string | null
        updatedRow: TableRow<TCells>
    }): void {
        const { rowKey, oldParentKey, targetParentKey, position, siblingKey, updatedRow } = input

        if (config.value.strategy === 'lazy') {
            const nextBuckets = new Map(childBuckets.value)
            let bucketsChanged = false

            if (oldParentKey !== null && oldParentKey !== targetParentKey) {
                const oldBucket = nextBuckets.get(oldParentKey)
                if (oldBucket) {
                    const filtered = oldBucket.rows.filter((r) => r._key !== rowKey)
                    if (filtered.length !== oldBucket.rows.length) {
                        nextBuckets.set(oldParentKey, {
                            ...oldBucket,
                            rows: filtered,
                            total:
                                oldBucket.total !== null
                                    ? Math.max(0, oldBucket.total - 1)
                                    : null,
                        })
                        bucketsChanged = true
                    }
                }
            }

            if (targetParentKey !== null) {
                const targetBucket = nextBuckets.get(targetParentKey)
                if (targetBucket) {
                    const without = targetBucket.rows.filter((r) => r._key !== rowKey)
                    let inserted: TableRow<TCells>[]
                    if ((position === 'before' || position === 'after') && siblingKey !== null) {
                        const sibIdx = without.findIndex((r) => r._key === siblingKey)
                        if (sibIdx >= 0) {
                            const insertAt = position === 'after' ? sibIdx + 1 : sibIdx
                            inserted = [...without]
                            inserted.splice(insertAt, 0, updatedRow)
                        } else {
                            inserted = [...without, updatedRow]
                        }
                    } else {
                        inserted = [...without, updatedRow]
                    }
                    nextBuckets.set(targetParentKey, {
                        ...targetBucket,
                        rows: inserted,
                        total:
                            oldParentKey !== targetParentKey && targetBucket.total !== null
                                ? targetBucket.total + 1
                                : targetBucket.total,
                    })
                    bucketsChanged = true
                }
            }

            if (bucketsChanged) {
                childBuckets.value = nextBuckets
            }

            if (targetParentKey === null) {
                const inPayload = tableController.rows.value.some((r) => r._key === rowKey)
                if (!inPayload) {
                    promotedRootRows.value = mergeRowsUnique(promotedRootRows.value, [updatedRow])
                }
            } else if (promotedRootRows.value.some((r) => r._key === rowKey)) {
                promotedRootRows.value = promotedRootRows.value.filter((r) => r._key !== rowKey)
            }
        }

        const loadedRows = allLoadedRowsByKey.value
        const parentRow = targetParentKey !== null ? loadedRows.get(targetParentKey) : undefined
        const movedDepth =
            updatedRow._tree?.depth ??
            (targetParentKey === null ? 0 : (parentRow?._tree?.depth ?? 0) + 1)
        const movedAncestors: readonly string[] =
            updatedRow._tree?.ancestor_keys ??
            (targetParentKey === null
                ? []
                : resolveAncestorsForParent(targetParentKey, loadedRows))

        const childrenMap = childrenByParent.value
        const descendantPatches: TableRow<TCells>[] = []
        const visited = new Set<string>([rowKey])

        const walkDescendants = (
            parentId: string,
            parentDepth: number,
            parentAncestors: readonly string[],
        ): void => {
            const children = childrenMap.get(parentId)
            if (!children || children.length === 0) {
                return
            }
            const childDepth = parentDepth + 1
            const childAncestors = [...parentAncestors, parentId]
            const childDepthCapped = childDepth >= config.value.max_depth

            for (const child of children) {
                if (visited.has(child._key)) {
                    continue
                }
                visited.add(child._key)
                if (child._tree) {
                    const currentAncestors = child._tree.ancestor_keys
                    const ancestorsMatch =
                        currentAncestors !== undefined &&
                        currentAncestors.length === childAncestors.length &&
                        currentAncestors.every((key, idx) => key === childAncestors[idx])
                    if (
                        child._tree.depth !== childDepth ||
                        child._tree.depth_capped !== childDepthCapped ||
                        !ancestorsMatch
                    ) {
                        const nextTree: TreeRowMeta = {
                            ...child._tree,
                            depth: childDepth,
                            depth_capped: childDepthCapped,
                            ancestor_keys: childAncestors,
                        }
                        descendantPatches.push({
                            ...child,
                            _tree: nextTree,
                        })
                    }
                }
                walkDescendants(child._key, childDepth, childAncestors)
            }
        }

        walkDescendants(rowKey, movedDepth, movedAncestors)
        if (descendantPatches.length > 0) {
            bridge?.patchRows(descendantPatches)
            patchBucketRows(descendantPatches)
        }

        if (position === 'before' || position === 'after' || oldParentKey === targetParentKey) {
            const bucketId = targetParentKey ?? '__root__'
            const currentSiblings =
                targetParentKey === null
                    ? parsedPayloadTree.value.rootRows
                    : (childrenByParent.value.get(targetParentKey) ?? [])
            const baseOrder = currentSiblings
                .map((r) => r._key)
                .filter((k) => k !== rowKey)
            if (siblingKey !== null && (position === 'before' || position === 'after')) {
                const sibIdx = baseOrder.indexOf(siblingKey)
                if (sibIdx >= 0) {
                    baseOrder.splice(position === 'after' ? sibIdx + 1 : sibIdx, 0, rowKey)
                } else {
                    baseOrder.push(rowKey)
                }
            } else {
                baseOrder.push(rowKey)
            }
            const nextOrderMap = new Map(reorderedSiblingKeys.value)
            nextOrderMap.set(bucketId, baseOrder)
            reorderedSiblingKeys.value = nextOrderMap
        }
    }

    async function reparentRow(
        rowKey: string,
        targetParentKey: string | null,
        position: TreeDropPosition = 'inside',
        siblingKey: string | null = null,
    ): Promise<boolean> {
        if (!bridge || !config.value.can_reparent) {
            return false
        }
        const setEndpoint = bridge.endpoints.value.set
        if (!setEndpoint) {
            return false
        }

        const sourceRow = allLoadedRowsByKey.value.get(rowKey)
        const oldParentKey = sourceRow?._tree?.parent_key ?? null

        reparentError.value = null
        const nextBusy = new Set(reparentingKeys.value)
        nextBusy.add(rowKey)
        reparentingKeys.value = nextBusy

        try {
            const response = await bridge.transport.mutateSet<ReparentRowResponse<TCells>>(
                setEndpoint,
                {
                    operation: 'reparent_row',
                    row_key: rowKey,
                    target_parent_key: targetParentKey,
                    position,
                    sibling_key: siblingKey,
                    version: sourceRow?._version ?? null,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )

            if (response.message) {
                bridge.pushActionToast(response.message, response.status)
            }
            if (response.undo) {
                bridge.registerUndoToast(response.undo)
            }

            if (response.refresh === 'table') {
                if (targetParentKey !== null) {
                    manuallyToggledKeys.add(targetParentKey)
                    const nextExp = new Set(expandedKeys.value)
                    nextExp.add(targetParentKey)
                    expandedKeys.value = nextExp
                }
                pendingLazyRefreshKeys.clear()
                if (config.value.strategy === 'lazy') {
                    for (const key of expandedKeys.value) {
                        pendingLazyRefreshKeys.add(key)
                    }
                }
                abortAllChildFetches()
                childBuckets.value = new Map()
                reorderedSiblingKeys.value = new Map()
                promotedRootRows.value = []
                await bridge.refresh({ forceWriteConnection: true })
                if (isDeferredTableRowSync()) {
                    await nextTick()
                }
                return true
            }

            const rowsToPatch: TableRow<TCells>[] = []
            if (response.row) {
                rowsToPatch.push(response.row)
            }
            if (Array.isArray(response.affected_rows) && response.affected_rows.length > 0) {
                rowsToPatch.push(...response.affected_rows)
            }
            if (rowsToPatch.length > 0) {
                bridge.patchRows(rowsToPatch)
                patchBucketRows(rowsToPatch)
            }

            if (response.row) {
                updateLocalTreeAfterReparent({
                    rowKey,
                    oldParentKey,
                    targetParentKey,
                    position,
                    siblingKey,
                    updatedRow: response.row,
                })
            }

            if (targetParentKey !== null && config.value.strategy === 'eager') {
                manuallyToggledKeys.add(targetParentKey)
                const nextExp = new Set(expandedKeys.value)
                nextExp.add(targetParentKey)
                expandedKeys.value = nextExp
            }

            return true
        } catch (err) {
            if (!tableController.isFetching.value) {
                pendingLazyRefreshKeys.clear()
            }
            if (err instanceof TableHttpError && err.isVersionConflict && err.payload?.row) {
                const freshRow = err.payload.row as TableRow<TCells>
                bridge.patchRows([freshRow])
                patchBucketRows([freshRow])
            }
            const message = resolveReparentErrorMessage(
                err,
                tableController.schema.value,
                plugin.t,
            )
            reparentError.value = message
            bridge.pushActionToast(message, 'error')
            return false
        } finally {
            const afterBusy = new Set(reparentingKeys.value)
            afterBusy.delete(rowKey)
            reparentingKeys.value = afterBusy
        }
    }

    return {
        config,
        expandedKeys: expandedKeys as Readonly<Ref<ReadonlySet<string>>>,
        childBuckets: childBuckets as Readonly<Ref<ReadonlyMap<string, TreeChildBucket<TCells>>>>,
        reparentingKeys: reparentingKeys as Readonly<Ref<ReadonlySet<string>>>,
        reparentError: reparentError as Readonly<Ref<string | null>>,
        visibleNodes,
        childrenByParent,
        allLoadedRowsByKey,
        hasLoadedChildrenInBucket,
        clearReparentError,
        toggleNode,
        expandNode,
        collapseNode,
        loadMoreChildren,
        retryChildren,
        expandAll,
        collapseAll,
        expandSiblings,
        reparentRow,
    }
}
