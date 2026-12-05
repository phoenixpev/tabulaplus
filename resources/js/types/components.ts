import type { Component, ComputedRef, Ref } from 'vue'
import type {
    Cell,
    ColumnOrderState,
    ColumnPinningState,
    ColumnSizingState,
    ColumnVisibilityState,
    ExpandedState,
    Header,
    RowPinningState,
    RowSelectionState,
    VueTable,
    columnFilteringFeature,
    columnOrderingFeature,
    columnPinningFeature,
    columnResizingFeature,
    columnSizingFeature,
    columnVisibilityFeature,
    globalFilteringFeature,
    rowExpandingFeature,
    rowPaginationFeature,
    rowPinningFeature,
    rowSelectionFeature,
    rowSortingFeature,
} from '@tanstack/vue-table'
import type {
    ActionConfirmSchema,
    ActionSchema,
    ColumnAlignment,
    ColumnSchema,
    EmptyStateSchema,
    FilterSchema,
    ModalActionSchema,
    PinPosition,
    QuickCreateSchema,
    TableDensity,
    TableSchema,
    TransportMode,
} from './schema'
import type { ActiveFilterChip, FilterValue, TableQueryState } from './state'
import type { TableHttpClient, TableTransport } from './transport'
import type {
    ActionResult,
    BatchComponentInteractionItem,
    BulkActionBatchStatus,
    ComponentInteractionError,
    ComponentInteractionResponse,
    PaginationMeta,
    SelectionDriftConflict,
    TableDebugTelemetry,
    TableDynamicPayload,
    TableInitialPayload,
    TableRow,
    TableSummaries,
} from './wire'

export type ServerTableFeatures = {
    rowPaginationFeature: typeof rowPaginationFeature
    rowSortingFeature: typeof rowSortingFeature
    columnFilteringFeature: typeof columnFilteringFeature
    globalFilteringFeature: typeof globalFilteringFeature
    columnVisibilityFeature: typeof columnVisibilityFeature
    columnOrderingFeature: typeof columnOrderingFeature
    columnPinningFeature: typeof columnPinningFeature
    columnSizingFeature: typeof columnSizingFeature
    columnResizingFeature: typeof columnResizingFeature
    rowExpandingFeature: typeof rowExpandingFeature
    rowPinningFeature: typeof rowPinningFeature
    rowSelectionFeature: typeof rowSelectionFeature
    columnMeta: ServerTableColumnMeta
}

export type VueComponentLike = Component
export type AsyncComponentLoader = () => Promise<Component | { default: Component }>
export type TableComponentEntry = VueComponentLike | AsyncComponentLoader

export type TableIconName =
    | 'sortAsc'
    | 'sortDesc'
    | 'sortNeutral'
    | 'search'
    | 'clear'
    | 'filter'
    | 'chevronLeft'
    | 'chevronRight'
    | 'chevronsLeft'
    | 'chevronsRight'
    | 'alertCircle'
    | 'refresh'
    | 'check'
    | 'x'
    | 'info'
    | 'copy'
    | 'eye'
    | 'eyeOff'
    | 'pencil'
    | 'plus'
    | 'chevronDown'
    | 'trash'
    | 'inbox'
    | 'arrowDownTray'
    | 'arrowUturnLeft'
    | 'moreVertical'
    | (string & {})

export type TabulaIconEntry = Component

export interface TabulaFormatterContext {
    locale: string
    timezone: string
    column?: ColumnSchema | undefined
    row?: TableRow | undefined
    format?: string | undefined
}

export interface TabulaFormatters {
    date?: ((value: string | number | Date | null | undefined, ctx: TabulaFormatterContext) => string) | undefined
    relativeDate?: ((value: string | number | Date | null | undefined, ctx: TabulaFormatterContext) => string) | undefined
    number?: ((value: number | string | null | undefined, ctx: TabulaFormatterContext) => string) | undefined
    money?:
        | ((
              amount: number | string | null | undefined,
              currency: string,
              ctx: TabulaFormatterContext & { inCents?: boolean | undefined },
          ) => string)
        | undefined
}

export type TabulaTranslator = (key: string, params?: Record<string, string | number>) => string

export interface DataTableUiClasses {
    root?: string | undefined
    toolbar?: string | undefined
    filters?: string | undefined
    filterChips?: string | undefined
    tableWrapper?: string | undefined
    table?: string | undefined
    thead?: string | undefined
    th?: string | undefined
    tbody?: string | undefined
    tr?: string | undefined
    td?: string | undefined
    pagination?: string | undefined
    empty?: string | undefined
    error?: string | undefined
    skeleton?: string | undefined
    debug?: string | undefined
    bulkBar?: string | undefined
    quickCreate?: string | undefined
    modal?: string | undefined
    undoToast?: string | undefined
}

export interface TabulaPluginOptions {
    transport?: TableTransport | TransportMode | undefined
    httpClient?: TableHttpClient | undefined
    icons?: Partial<Record<TableIconName, TabulaIconEntry>> | undefined
    formatters?: TabulaFormatters | undefined
    components?: Record<string, TableComponentEntry> | undefined
    themes?: Record<string, DataTableUiClasses> | undefined
    t?: TabulaTranslator | undefined
}

export interface TabulaContext {
    transport: TableTransport | TransportMode | undefined
    httpClient: TableHttpClient | undefined
    icons: Partial<Record<TableIconName, TabulaIconEntry>>
    formatters: TabulaFormatters
    components: Record<string, TableComponentEntry>
    themes: Record<string, DataTableUiClasses>
    t: TabulaTranslator | undefined
}

export interface InvokeInteractionOptions {
    optimisticValue?: unknown
    skipConfirm?: boolean | undefined
}

export interface CellComponentProps<
    TValue = unknown,
    TComponentProps extends object = Record<string, unknown>,
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    value: TValue
    row: TableRow<TCells>
    column: ColumnSchema
    componentProps: TComponentProps
    allowedInteractions: readonly string[]
    isBusy: boolean
    error: string | null
    invoke: (
        interaction: string,
        payload?: Record<string, unknown>,
        options?: InvokeInteractionOptions,
    ) => Promise<ComponentInteractionResponse<TCells>>
    validate?:
        | ((
              interaction: string,
              payload?: Record<string, unknown>,
              validateOnly?: string[],
          ) => Promise<boolean>)
        | undefined
}

export interface FrontendActionEvent<TCells extends Record<string, unknown> = Record<string, unknown>> {
    action: string
    event: string
    scope: 'row' | 'bulk' | 'table' | 'detail'
    data: Record<string, unknown>
    row?: TableRow<TCells> | undefined
    selectedRows?: TableRow<TCells>[] | undefined
    selectedKeys?: string[] | undefined
    isAllMatchingSelected?: boolean | undefined
    input?: Record<string, unknown> | undefined
    refresh: () => Promise<void>
    clearSelection: () => void
}

export interface UseServerTableOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    transport?: TableTransport<TableRow<TCells>> | TransportMode | undefined
    httpClient?: TableHttpClient | undefined
    syncUrl?: boolean | undefined
    urlHistoryMode?: 'replace' | 'push' | undefined
    staleTime?: number | undefined
    prefetchNextPage?: boolean | undefined
    prefetchDetailsOnHover?: boolean | undefined
    precognition?: boolean | undefined
    flashUpdatedRows?: boolean | undefined
    cookieMirrorPreferences?: boolean | undefined
    components?: Record<string, TableComponentEntry> | undefined
    views?: Record<string, TableComponentEntry> | undefined
    frontendActions?:
        | Record<string, (event: FrontendActionEvent<TCells>) => void | Promise<void>>
        | undefined
    onFrontendAction?: ((event: FrontendActionEvent<TCells>) => void | Promise<void>) | undefined
    onActionResult?: ((result: ActionResult) => void) | undefined
    onInteractionResult?: ((result: ComponentInteractionResponse<TCells>) => void) | undefined
    onInteractionError?: ((error: ComponentInteractionError) => void) | undefined
    onError?: ((error: Error) => void) | undefined
}

export interface ServerTableColumnMeta {
    schema: ColumnSchema
    align: ColumnAlignment
}

export interface PendingInteractionConfirm {
    rowKey: string
    column: string | null
    interaction: string
    payload: Record<string, unknown>
    options: InvokeInteractionOptions
    confirm: ActionConfirmSchema
}

export interface PendingActionDialogState<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    action: ActionSchema
    scope: 'table' | 'row' | 'detail' | 'bulk'
    row?: TableRow<TCells> | undefined
    isBulkEdit: boolean
}

export interface ManagedModalState<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    action: ModalActionSchema
    scope: 'table' | 'row' | 'detail' | 'bulk'
    row?: TableRow<TCells> | undefined
    component: string
    presentation: 'modal' | 'slide_over'
    drawerWidth: string
    props: Record<string, unknown>
    isLoading: boolean
    error: string | null
}

export interface UndoToastItem {
    token: string
    label: string
    expiresAt: string
    expiresAtMs: number
    remainingSeconds: number
    isExecuting: boolean
    error: string | null
}

export interface UseServerTableReturn<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    table: VueTable<ServerTableFeatures, TableRow<TCells>>
    schema: ComputedRef<TableSchema>
    dynamic: ComputedRef<TableDynamicPayload>
    rows: ComputedRef<readonly TableRow<TCells>[]>
    meta: ComputedRef<PaginationMeta>
    queryState: Readonly<Ref<TableQueryState>>
    searchInput: Readonly<Ref<string>>
    isFetching: ComputedRef<boolean>
    isPlaceholderData: ComputedRef<boolean>
    isError: ComputedRef<boolean>
    error: ComputedRef<Error | null>
    hasActiveFilters: ComputedRef<boolean>
    activeFilterChips: ComputedRef<ActiveFilterChip[]>
    debug: ComputedRef<TableDebugTelemetry | null>
    transportMode: ComputedRef<TransportMode | (string & {})>
    density: Ref<TableDensity>
    columnVisibility: Ref<ColumnVisibilityState>
    columnOrder: Ref<ColumnOrderState>
    columnPinning: Ref<ColumnPinningState>
    columnSizing: Ref<ColumnSizingState>
    expanded: Ref<ExpandedState>
    rowPinning: Ref<RowPinningState>
    rowSelection: Ref<RowSelectionState>
    retry: () => Promise<void>
    setSearch: (value: string) => void
    setTab: (tabKey: string | null) => void
    setFilter: (key: string, value: FilterValue) => void
    clearFilter: (key: string) => void
    clearAllFilters: () => void
    resetAll: () => void
    toggleSort: (columnKey: string, multi?: boolean) => void
    setPage: (page: number) => void
    setCursor: (cursor: string | null) => void
    nextPage: () => void
    previousPage: () => void
    firstPage: () => void
    lastPage: () => void
    setPerPage: (size: number) => void
    prefetchNextPage: () => void
    setColumnVisible: (key: string, visible: boolean) => void
    reorderColumns: (keys: string[]) => void
    pinColumn: (key: string, position: PinPosition | false) => void
    setDensity: (nextDensity: TableDensity) => void
    resolveCellComponent: (column: ColumnSchema) => Component
    invokeCellInteraction: (
        rowKey: string,
        colKey: string | null,
        interaction: string,
        payload?: Record<string, unknown>,
        options?: InvokeInteractionOptions,
    ) => Promise<ComponentInteractionResponse<TCells>>
    validateCellInteraction: (
        rowKey: string,
        colKey: string | null,
        interaction: string,
        payload?: Record<string, unknown>,
        validateOnly?: string[],
    ) => Promise<boolean>
    invokeBatchCellInteractions: (
        changes: BatchComponentInteractionItem[],
    ) => Promise<{ ok: boolean; updated_rows: TableRow<TCells>[]; count: number }>
    busyCells: Readonly<Ref<ReadonlySet<string>>>
    cellErrors: Readonly<Ref<Record<string, string>>>
    clearCellError: (rowKey: string, colKey: string | null) => void
    pendingInteractionConfirm: Readonly<Ref<PendingInteractionConfirm | null>>
    confirmPendingInteraction: () => Promise<void>
    cancelPendingInteraction: () => void
    selectedKeys: ComputedRef<string[]>
    selectedCount: ComputedRef<number>
    selectedRowsOnPage: ComputedRef<readonly TableRow<TCells>[]>
    selectAllMatching: Readonly<Ref<boolean>>
    excludedKeys: ComputedRef<string[]>
    activeSelectionCohort: ComputedRef<Record<string, unknown> | null>
    selectedTotals: ComputedRef<TableSummaries>
    isLoadingSelectionSummary: ComputedRef<boolean>
    isRowSelected: (row: TableRow<TCells>) => boolean
    isRowSelectable: (row: TableRow<TCells>) => boolean
    getRowDisabledReason: (row: TableRow<TCells>) => string | null
    toggleRowSelection: (row: TableRow<TCells>, checked?: boolean) => void
    isAllOnPageSelected: ComputedRef<boolean>
    isSomeOnPageSelected: ComputedRef<boolean>
    toggleSelectAllOnPage: (checked?: boolean) => void
    enableSelectAllMatching: () => void
    clearSelection: () => void
    canRunBulkAction: (action: ActionSchema) => boolean
    getBulkActionDisabledReason: (action: ActionSchema) => string | null
    triggerAction: (
        action: ActionSchema,
        scope: 'table' | 'row' | 'detail' | 'bulk',
        row?: TableRow<TCells>,
    ) => Promise<void>
    pendingActionDialog: Readonly<Ref<PendingActionDialogState<TCells> | null>>
    actionModalValues: Ref<Record<string, unknown>>
    actionModalCheckedFields: Ref<Record<string, boolean>>
    actionModalErrors: Readonly<Ref<Record<string, string[]>>>
    isSubmittingAction: ComputedRef<boolean>
    isLoadingActionProps: ComputedRef<boolean>
    selectionDrift: Readonly<Ref<SelectionDriftConflict | null>>
    submitActionDialog: (acceptDrift?: boolean) => Promise<void>
    validateActionField: (fieldName: string) => Promise<boolean>
    closeActionDialog: () => void
    managedModal: Readonly<Ref<ManagedModalState<TCells> | null>>
    closeManagedModal: () => void
    bulkActionBatch: Readonly<Ref<BulkActionBatchStatus | null>>
    dismissBulkActionBatch: () => void
    undoToasts: Readonly<Ref<readonly UndoToastItem[]>>
    executeUndo: (token: string) => Promise<void>
    dismissUndo: (token: string) => void
    quickCreateValues: Ref<Record<string, unknown>>
    quickCreateErrors: Readonly<Ref<Record<string, string[]>>>
    isCreatingRow: ComputedRef<boolean>
    validateQuickCreateField: (fieldName: string) => Promise<boolean>
    submitQuickCreate: () => Promise<boolean>
    resetQuickCreate: () => void
}

export interface CellSlotProps<
    TCells extends Record<string, unknown> = Record<string, unknown>,
    TValue = unknown,
> {
    row: TableRow<TCells>
    value: TValue
    cell: Cell<ServerTableFeatures, TableRow<TCells>, unknown>
    column: ColumnSchema
    invoke: (
        interaction: string,
        payload?: Record<string, unknown>,
        options?: InvokeInteractionOptions,
    ) => Promise<ComponentInteractionResponse<TCells>>
}

export interface HeaderSlotProps<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>
    column: ColumnSchema
    table: UseServerTableReturn<TCells>
}

export interface FilterSlotProps {
    filter: FilterSchema
    value: FilterValue
    setValue: (value: FilterValue) => void
}

export interface DataTableProps<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    initial: TableInitialPayload<TCells> | undefined
    options?: UseServerTableOptions<TCells> | undefined
    transport?: TableTransport<TableRow<TCells>> | TransportMode | undefined
    components?: Record<string, TableComponentEntry> | undefined
    ui?: DataTableUiClasses | undefined
    variant?: 'default' | 'embedded' | undefined
}

export interface DataTableEmits<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    'row-click': [row: TableRow<TCells>, event: MouseEvent]
    action: [event: FrontendActionEvent<TCells>]
    error: [error: Error]
}

export type DataTableDynamicSlots<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> = {
    [key: `cell-${string}`]: ((props: CellSlotProps<TCells>) => unknown) | undefined
    [key: `header-${string}`]: ((props: HeaderSlotProps<TCells>) => unknown) | undefined
    [key: `filter-${string}`]: ((props: FilterSlotProps) => unknown) | undefined
}

export type DataTableNamedSlots<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> = {
    loading?: (() => unknown) | undefined
    toolbar?: ((props: { table: UseServerTableReturn<TCells> }) => unknown) | undefined
    'bulk-bar'?: ((props: { table: UseServerTableReturn<TCells> }) => unknown) | undefined
    'quick-create'?:
        | ((props: { table: UseServerTableReturn<TCells>; config: QuickCreateSchema }) => unknown)
        | undefined
    'row-actions'?:
        | ((props: {
              row: TableRow<TCells>
              actions: readonly ActionSchema[]
              trigger: (action: ActionSchema, row: TableRow<TCells>) => Promise<void>
          }) => unknown)
        | undefined
    filters?:
        | ((props: {
              table: UseServerTableReturn<TCells>
              filters: readonly FilterSchema[]
          }) => unknown)
        | undefined
    'filter-chips'?:
        | ((props: {
              chips: readonly ActiveFilterChip[]
              clearFilter: (key: string) => void
              clearAll: () => void
          }) => unknown)
        | undefined
    error?: ((props: { error: Error; retry: () => void }) => unknown) | undefined
    empty?:
        | ((props: {
              hasActiveFilters: boolean
              emptyState: EmptyStateSchema
              clearFilters: () => void
          }) => unknown)
        | undefined
    pagination?:
        | ((props: {
              meta: PaginationMeta
              table: UseServerTableReturn<TCells>
          }) => unknown)
        | undefined
}

export type DataTableSlots<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> = DataTableDynamicSlots<TCells> & DataTableNamedSlots<TCells>
