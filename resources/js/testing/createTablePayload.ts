import type {
    ActionMergeConfigSchema,
    ActionModalSchema,
    ColumnComponentSchema,
    ColumnSchema,
    ConditionalFormattingConfigSchema,
    EmptyStateSchema,
    FilterSchema,
    MobileLayoutSchema,
    ModalActionSchema,
    PaginationMode,
    PeriodComparisonSchema,
    SearchSchema,
    SelectionConfigSchema,
    TableAiSchema,
    TableCapabilities,
    TableChangeHistorySchema,
    TableCommentsSchema,
    TableSchema,
    VirtualizationSchema,
} from '../types/schema'
import type { TableQueryState } from '../types/state'
import type {
    AttachmentCellValue,
    AttachmentItem,
    ColumnPinningPreference,
    ColumnPreferencesState,
    CursorPaginationMeta,
    NonePaginationMeta,
    OffsetPaginationMeta,
    PaginationMeta,
    PivotPayload,
    SimplePaginationMeta,
    TableChartSeries,
    TableDebugTelemetry,
    TableDynamicPayload,
    TableEndpoints,
    TableGroupItem,
    TableInitialPayload,
    TableRow,
    TableSummaries,
} from '../types/wire'

export type CreateColumnSchemaOverrides = Partial<Omit<ColumnSchema, 'component'>> & {
    key: string
    component?: Partial<ColumnComponentSchema> | undefined
}

export type CreateFilterSchemaOverrides = Partial<FilterSchema> & {
    key: string
}

export type TableSchemaOverrides = Partial<
    Omit<
        TableSchema,
        | 'capabilities'
        | 'selection'
        | 'empty_state'
        | 'search'
        | 'mobile_layout'
        | 'virtualization'
        | 'columns'
        | 'filters'
        | 'conditional_formatting'
        | 'ai'
        | 'change_history'
        | 'comments'
        | 'period_comparison'
    >
> & {
    capabilities?: Partial<TableCapabilities> | undefined
    selection?: Partial<SelectionConfigSchema> | undefined
    empty_state?: Partial<EmptyStateSchema> | undefined
    search?: Partial<SearchSchema> | null | undefined
    mobile_layout?: Partial<MobileLayoutSchema> | undefined
    virtualization?: Partial<VirtualizationSchema> | null | undefined
    columns?: ColumnSchema[] | undefined
    filters?: FilterSchema[] | undefined
    conditional_formatting?: Partial<ConditionalFormattingConfigSchema> | null | undefined
    ai?: Partial<TableAiSchema> | null | undefined
    change_history?: Partial<TableChangeHistorySchema> | null | undefined
    comments?: Partial<TableCommentsSchema> | null | undefined
    period_comparison?: Partial<PeriodComparisonSchema> | null | undefined
}

export type TableDynamicOverrides = Partial<Omit<TableDynamicPayload, 'preferences'>> & {
    preferences?:
        | (Partial<Omit<TableDynamicPayload['preferences'], 'columns'>> & {
              columns?:
                  | (Partial<Omit<ColumnPreferencesState, 'pinned'>> & {
                        pinned?: Partial<ColumnPinningPreference> | undefined
                    })
                  | undefined
          })
        | undefined
}

export interface CreateTablePayloadOverrides<
    TCells extends Record<string, unknown> = Record<string, unknown>,
    TRow extends TableRow<TCells> = TableRow<TCells>,
> {
    contract_version?: number | undefined
    schema_hash?: string | undefined
    schema?: TableSchemaOverrides | undefined
    columns?: ColumnSchema[] | undefined
    filters?: FilterSchema[] | undefined
    rows?: TRow[] | undefined
    data?: TRow[] | undefined
    dynamic?: TableDynamicOverrides | undefined
    summaries?: TableSummaries | undefined
    groups?: TableGroupItem[] | undefined
    charts?: Record<string, TableChartSeries> | undefined
    pivot?: PivotPayload | null | undefined
    meta?: Partial<PaginationMeta> | undefined
    state?: Partial<TableQueryState> | undefined
    endpoints?: Partial<TableEndpoints> | undefined
    debug?: TableDebugTelemetry | null | undefined
}

function titleCaseKey(key: string): string {
    return key
        .replace(/[_-]+/g, ' ')
        .replace(/\b\w/g, (ch) => ch.toUpperCase())
}

function createDefaultCapabilities(): TableCapabilities {
    return {
        search: true,
        multi_sort: true,
        max_sort_columns: 3,
        column_visibility: true,
        column_ordering: true,
        column_pinning: true,
        column_resizing: true,
        density_toggle: true,
        keyboard_navigation: false,
        row_expanding: false,
        row_selection: false,
        select_all_matching: false,
        selection_summaries: false,
        saved_views: false,
        shared_views: false,
        component_interactions: false,
        precognition: false,
        batch_cell_editing: false,
        row_pinning: false,
        highlight_search: true,
        context_menu: false,
        exports: false,
        imports: false,
        import_mapping_profiles: false,
        printable: false,
        reorderable: false,
        shareable_snapshots: false,
        clipboard_copy: false,
        wrap_toggle: true,
        record_merge: false,
        scheduled_reports: false,
        table_alerts: false,
        conditional_formatting: false,
        formula_columns_manage: false,
        attachments: false,
        attachments_upload: false,
        attachments_delete: false,
        ai_query: false,
        ai_summarize: false,
        ai_import_assist: false,
        ai_column_visibility: false,
        ai_column_layout: false,
        ai_pin_rows: false,
        ai_compare_rows: false,
        ai_actions: false,
        ai_bulk_actions: false,
        ai_batch_edits: false,
        ai_conditional_formatting: false,
        ai_formula_columns: false,
        ai_saved_views: false,
        ai_quick_create: false,
        ai_export_prefill: false,
        ai_schedule_prefill: false,
        ai_alert_prefill: false,
        ai_view_navigation: false,
        ai_multi_turn: false,
        ai_multi_language: false,
        ai_outlier_investigation: false,
        ai_what_if_simulation: false,
        ai_row_drill_down: false,
        ai_approval_triage: false,
        ai_diagnostics: false,
        ai_chart_composer: false,
        ai_copyable_brief: false,
        ai_voice_input: false,
        ai_prompt_library: false,
        ai_unit_grounding: false,
        ai_value_hints: false,
        ai_clarification_chips: false,
        ai_dry_run_preview: false,
        ai_feedback: false,
        ai_intent_routing: false,
        ai_compound_proposals: false,
        ai_transient_highlights: false,
        ai_column_resize: false,
        change_history: false,
        break_glass_reveal: false,
        comments: false,
        period_comparison: false,
    }
}

function createDefaultChangeHistorySchema(): TableChangeHistorySchema {
    return {
        enabled: true,
        per_page: 20,
        drawer_width: 'xl',
        point_in_time_diff: true,
        show_ip: false,
        show_user_agent: false,
        show_in_row_actions_menu: true,
        show_in_context_menu: true,
        can_revert_field: false,
        can_restore_version: false,
        require_revert_reason: false,
        revert_reason_min_length: 5,
        revert_uses_approval: false,
        tracked_columns: [],
    }
}

function createDefaultPeriodComparisonSchema(): PeriodComparisonSchema {
    return {
        enabled: true,
        date_column: 'created_at',
        date_filter_key: 'date',
        allowed_modes: ['previous_period', 'mom', 'qoq', 'yoy', 'custom'],
        default_mode: 'off',
        default_polarity: 'higher_is_better',
        default_format: 'delta_and_percent',
        zero_baseline_behavior: 'na',
        infinity_cap_percent: 999.9,
        compare_summaries: true,
        compare_groups: true,
        row_comparison_enabled: false,
        sparkline_buckets: 7,
        max_window_days: 366,
        allow_custom_range: true,
    }
}

function createDefaultConditionalFormattingSchema(): ConditionalFormattingConfigSchema {
    return {
        can_manage: true,
        max_rules: 20,
        max_condition_depth: 2,
        max_predicates_per_rule: 10,
        max_in_values: 50,
        precedence: 'php_wins',
        merge_strategy: 'first_match',
        allow_row_scope: true,
        allow_cell_scope: true,
        allow_column_comparison: true,
        allow_curated_palette: true,
        allow_export_styling: false,
        fields: [],
    }
}

function createDefaultCommentsSchema(): TableCommentsSchema {
    return {
        enabled: true,
        allow_cell_comments: true,
        allow_replies: true,
        allow_resolve: true,
        track_unread: true,
        mentions_enabled: false,
        show_row_indicator: true,
        show_cell_indicators: true,
        can_create: true,
        can_resolve: true,
        can_moderate: false,
        max_body_length: 2000,
        max_mentions: 10,
        edit_window_minutes: 15,
        drawer_width: 'lg',
        commentable_columns: [],
    }
}

function createDefaultAiSchema(): TableAiSchema {
    return {
        query: true,
        summarize: false,
        import_assist: false,
        column_visibility: false,
        column_layout: false,
        pin_rows: false,
        pin_rows_max: 10,
        compare_rows: false,
        compare_rows_min: 2,
        compare_rows_max: 4,
        actions: false,
        bulk_actions: false,
        require_typed_confirm_for_danger: true,
        batch_edits: false,
        conditional_formatting: false,
        saved_views: false,
        quick_create: false,
        export_prefill: false,
        schedule_prefill: false,
        alert_prefill: false,
        view_navigation: false,
        multi_language: false,
        outlier_investigation: false,
        what_if_simulation: false,
        diagnostics: false,
        chart_composer: false,
        chart_types: [],
        copyable_brief: false,
        voice_input: false,
        voice_auto_submit_to_preview: false,
        voice_max_duration_seconds: 30,
        prompt_library: null,
        max_prompt_length: 500,
        max_quick_create_snippet_length: 2000,
        merge_mode: 'merge',
        formatting_merge_mode: 'merge',
        example_prompts: [],
        formatting_example_prompts: [],
        quick_create_example_snippets: [],
        what_if_example_prompts: [],
        allow_row_sample: false,
        multi_turn: false,
        max_turns: 0,
        row_drill_down: null,
        unit_grounding: false,
        value_hints: false,
        clarification_chips: false,
        clarification_confidence_threshold: 0.6,
        intent_routing: false,
        intent_routing_max_capabilities: 0,
        two_stage_schemas: false,
        compound_proposals: false,
        transient_highlights: false,
    }
}

function createDefaultSelectionConfig(): SelectionConfigSchema {
    return {
        enabled: false,
        select_all_matching: false,
        summaries: [],
        match_columns: [],
        match_reason: null,
    }
}

function createDefaultEmptyState(): EmptyStateSchema {
    return {
        heading: 'No records found',
        description: 'There are no records to display yet.',
        icon: null,
        action: null,
        filtered_heading: 'No matching records',
        filtered_description: 'Try adjusting or clearing your search and filters.',
    }
}

function createDefaultSearch(): SearchSchema {
    return {
        placeholder: 'Search...',
        debounce_ms: 250,
        min_length: 1,
        max_length: 100,
    }
}

function createDefaultMobileLayout(): MobileLayoutSchema {
    return {
        mode: 'scroll',
        breakpoint: '640px',
    }
}

function createDefaultRows(): TableRow[] {
    return [
        createTableRow({
            _key: '1',
            cells: { id: 1, name: 'Alice Johnson' },
        }),
        createTableRow({
            _key: '2',
            cells: { id: 2, name: 'Bob Smith' },
        }),
    ]
}

export function createAttachmentItem(
    overrides: Partial<AttachmentItem> = {},
): AttachmentItem {
    const id = overrides.id ?? 'att_1'
    const name = overrides.name ?? 'document.pdf'
    const ext =
        overrides.extension !== undefined
            ? overrides.extension
            : name.includes('.')
              ? (name.split('.').pop() ?? null)
              : null
    return {
        id,
        name,
        extension: ext,
        mime_type: overrides.mime_type ?? 'application/pdf',
        size_bytes: overrides.size_bytes ?? 1024,
        preview_kind: overrides.preview_kind ?? 'pdf',
        thumbnail_url: overrides.thumbnail_url ?? null,
        ...(overrides.preview_url !== undefined ? { preview_url: overrides.preview_url } : {}),
        ...(overrides.download_url !== undefined ? { download_url: overrides.download_url } : {}),
        scan_status: overrides.scan_status ?? 'clean',
        can_preview: overrides.can_preview ?? true,
        can_download: overrides.can_download ?? true,
        can_delete: overrides.can_delete ?? true,
        uploaded_at: overrides.uploaded_at ?? '2026-01-01T00:00:00Z',
        ...(overrides.meta !== undefined ? { meta: overrides.meta } : {}),
    }
}

export function createAttachmentCellValue(
    items: AttachmentItem[] = [],
    overrides: Partial<Omit<AttachmentCellValue, 'items'>> = {},
): AttachmentCellValue {
    return {
        count: overrides.count ?? items.length,
        can_upload: overrides.can_upload ?? true,
        can_delete: overrides.can_delete ?? true,
        items,
    }
}

export function createColumnSchema(overrides: CreateColumnSchemaOverrides): ColumnSchema {
    const defaultComponent: ColumnComponentSchema = {
        name: 'tabula:text',
        props: {},
        interactions: [],
    }

    const mergedComponent: ColumnComponentSchema = overrides.component
        ? {
              name: overrides.component.name ?? defaultComponent.name,
              props: overrides.component.props ?? defaultComponent.props,
              interactions: overrides.component.interactions ?? defaultComponent.interactions,
          }
        : defaultComponent

    return {
        ...overrides,
        key: overrides.key,
        label: overrides.label ?? titleCaseKey(overrides.key),
        description: overrides.description ?? null,
        unit: overrides.unit ?? null,
        dynamic: overrides.dynamic ?? false,
        align: overrides.align ?? 'left',
        sortable: overrides.sortable ?? false,
        nulls: overrides.nulls ?? null,
        searchable: overrides.searchable ?? false,
        toggleable: overrides.toggleable ?? true,
        hidden_by_default: overrides.hidden_by_default ?? false,
        pinnable: overrides.pinnable ?? false,
        default_pin: overrides.default_pin ?? null,
        width: overrides.width ?? null,
        min_width: overrides.min_width ?? null,
        component: mergedComponent,
        meta: overrides.meta ?? {},
    }
}

export function createFilterSchema(overrides: CreateFilterSchemaOverrides): FilterSchema {
    return {
        ...overrides,
        key: overrides.key,
        label: overrides.label ?? titleCaseKey(overrides.key),
        type: overrides.type ?? 'select',
        placeholder: overrides.placeholder ?? null,
        default: overrides.default ?? null,
        meta: overrides.meta ?? {},
    }
}

export function createTableRow<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    overrides: Partial<Omit<TableRow<TCells>, 'cells'>> & { cells: TCells },
    index = 0,
): TableRow<TCells> {
    return {
        ...overrides,
        _key: overrides._key ?? String(index + 1),
        cells: overrides.cells,
        meta: overrides.meta ?? {},
    }
}

export function createMergeAction(
    overrides: Partial<
        Omit<ModalActionSchema, 'type' | 'route' | 'frontend' | 'modal' | 'merge_config'>
    > & {
        modal?: Partial<ActionModalSchema> | undefined
        merge_config?: Partial<ActionMergeConfigSchema> | undefined
    } = {},
): ModalActionSchema {
    const minRows = Math.max(
        2,
        Math.min(6, overrides.min_rows ?? overrides.merge_config?.min_rows ?? 2),
    )
    const maxRows = Math.max(
        minRows,
        Math.min(
            6,
            overrides.max_rows ??
                overrides.max_records ??
                overrides.merge_config?.max_rows ??
                4,
        ),
    )
    const mergeConfig: ActionMergeConfigSchema = {
        min_rows: minRows,
        max_rows: maxRows,
        differences_only_default: false,
        disposition: 'soft_delete',
        has_danger_confirm: false,
        danger_confirm_phrase: null,
        danger_confirm_title: null,
        danger_confirm_message: null,
        has_approval_gate: false,
        ...(overrides.merge_config ?? {}),
    }

    return {
        key: overrides.key ?? 'merge_records',
        label: overrides.label ?? 'Merge Records',
        icon: overrides.icon === undefined ? 'git-merge' : overrides.icon,
        variant: overrides.variant ?? 'default',
        confirm: overrides.confirm ?? null,
        fields: overrides.fields ?? [],
        type: 'modal',
        route: null,
        frontend: null,
        modal: {
            component: 'tabula:merge-records',
            presentation: 'modal',
            drawer_width: '2xl',
            props: {},
            lazy: false,
            ...(overrides.modal ?? {}),
        },
        max_records: overrides.max_records ?? maxRows,
        min_rows: minRows,
        max_rows: maxRows,
        merge_config: mergeConfig,
        ...(overrides.match_columns !== undefined ? { match_columns: overrides.match_columns } : {}),
        ...(overrides.match_reason !== undefined ? { match_reason: overrides.match_reason } : {}),
        ...(overrides.icon_only !== undefined ? { icon_only: overrides.icon_only } : {}),
    }
}

function buildPaginationMeta(
    mode: PaginationMode,
    override: Partial<PaginationMeta> | undefined,
    rowCount: number,
    perPage: number,
    currentPage: number,
    virtualization?: VirtualizationSchema | null | undefined,
): PaginationMeta {
    const optionalMetaFields = {
        ...(override?.date_window !== undefined ? { date_window: override.date_window } : {}),
        ...(override?.grid_pagination !== undefined
            ? { grid_pagination: override.grid_pagination }
            : {}),
        ...(override?.tree !== undefined ? { tree: override.tree } : {}),
        ...(override?.comparison !== undefined ? { comparison: override.comparison } : {}),
        ...(override?.fx !== undefined ? { fx: override.fx } : {}),
        ...(override?.groups_truncated !== undefined
            ? { groups_truncated: override.groups_truncated }
            : {}),
    }

    if (mode === 'simple') {
        const simpleOverride = override?.mode === 'simple' ? override : undefined
        const resolvedPage = simpleOverride?.current_page ?? override?.current_page ?? currentPage
        const resolvedPerPage = simpleOverride?.per_page ?? override?.per_page ?? perPage
        const defaultFrom = rowCount > 0 ? (resolvedPage - 1) * resolvedPerPage + 1 : null
        const defaultTo =
            rowCount > 0 ? (resolvedPage - 1) * resolvedPerPage + rowCount : null
        const meta: SimplePaginationMeta = {
            mode: 'simple',
            current_page: resolvedPage,
            per_page: resolvedPerPage,
            total: null,
            last_page: null,
            from: simpleOverride?.from !== undefined ? simpleOverride.from : (override?.from ?? defaultFrom),
            to: simpleOverride?.to !== undefined ? simpleOverride.to : (override?.to ?? defaultTo),
            has_more: simpleOverride?.has_more ?? override?.has_more ?? false,
            has_previous:
                simpleOverride?.has_previous ?? override?.has_previous ?? resolvedPage > 1,
            ...optionalMetaFields,
        }
        return meta
    }

    if (mode === 'cursor' || mode === 'load_more') {
        const cursorOverride =
            override?.mode === 'cursor' || override?.mode === 'load_more'
                ? override
                : undefined
        const resolvedPerPage = cursorOverride?.per_page ?? override?.per_page ?? perPage
        const nextCursor = cursorOverride?.next_cursor ?? null
        const prevCursor = cursorOverride?.prev_cursor ?? null
        const meta: CursorPaginationMeta = {
            mode,
            current_page:
                cursorOverride?.current_page !== undefined
                    ? cursorOverride.current_page
                    : override?.current_page ?? null,
            per_page: resolvedPerPage,
            total:
                cursorOverride?.total !== undefined
                    ? cursorOverride.total
                    : (override?.total ?? null),
            ...(cursorOverride?.total_is_estimate !== undefined
                ? { total_is_estimate: cursorOverride.total_is_estimate }
                : {}),
            ...(cursorOverride?.total_capped !== undefined
                ? { total_capped: cursorOverride.total_capped }
                : {}),
            last_page: null,
            from: cursorOverride?.from !== undefined ? cursorOverride.from : override?.from,
            to: cursorOverride?.to !== undefined ? cursorOverride.to : override?.to,
            next_cursor: nextCursor,
            prev_cursor: prevCursor,
            has_more:
                cursorOverride?.has_more ?? override?.has_more ?? nextCursor !== null,
            has_previous:
                cursorOverride?.has_previous ?? override?.has_previous ?? prevCursor !== null,
            ...optionalMetaFields,
        }
        return meta
    }

    if (mode === 'none') {
        const noneOverride = override?.mode === 'none' ? override : undefined
        const rawTotal = noneOverride?.total ?? override?.total
        const resolvedTotal = typeof rawTotal === 'number' ? rawTotal : rowCount
        const virtualMetaOverride = noneOverride?.virtual
        const isVirtualized =
            (virtualization?.enabled === true && virtualMetaOverride !== null) ||
            (virtualMetaOverride !== undefined && virtualMetaOverride !== null)

        if (isVirtualized) {
            const chunkSize = virtualization?.chunk_size ?? 200
            const vOffset = virtualMetaOverride?.offset ?? 0
            const vLimit =
                virtualMetaOverride?.limit ??
                noneOverride?.per_page ??
                override?.per_page ??
                chunkSize
            const vTotal = virtualMetaOverride?.total ?? resolvedTotal
            const resolvedPerPage = noneOverride?.per_page ?? override?.per_page ?? vLimit
            const defaultFrom = rowCount > 0 && resolvedTotal > 0 ? vOffset + 1 : null
            const defaultTo =
                rowCount > 0 && resolvedTotal > 0
                    ? Math.min(resolvedTotal, vOffset + rowCount)
                    : null

            const meta: NonePaginationMeta = {
                mode: 'none',
                current_page: 1,
                per_page: resolvedPerPage,
                total: resolvedTotal,
                total_is_estimate: false,
                total_capped: false,
                last_page: 1,
                from:
                    noneOverride?.from !== undefined
                        ? noneOverride.from
                        : override?.from !== undefined
                          ? override.from
                          : defaultFrom,
                to:
                    noneOverride?.to !== undefined
                        ? noneOverride.to
                        : override?.to !== undefined
                          ? override.to
                          : defaultTo,
                next_cursor: null,
                prev_cursor: null,
                has_more:
                    noneOverride?.has_more ??
                    override?.has_more ??
                    vOffset + rowCount < resolvedTotal,
                has_previous:
                    noneOverride?.has_previous ??
                    override?.has_previous ??
                    (vOffset > 0 && resolvedTotal > 0),
                virtual: {
                    offset: vOffset,
                    limit: vLimit,
                    total: vTotal,
                },
                ...optionalMetaFields,
            }
            return meta
        }

        const resolvedPerPage = noneOverride?.per_page ?? override?.per_page ?? resolvedTotal
        const defaultFrom = resolvedTotal > 0 ? 1 : null
        const defaultTo = resolvedTotal > 0 ? resolvedTotal : null
        const meta: NonePaginationMeta = {
            mode: 'none',
            current_page: 1,
            per_page: resolvedPerPage,
            total: resolvedTotal,
            total_is_estimate: false,
            total_capped: false,
            last_page: 1,
            from:
                noneOverride?.from !== undefined
                    ? noneOverride.from
                    : override?.from !== undefined
                      ? override.from
                      : defaultFrom,
            to:
                noneOverride?.to !== undefined
                    ? noneOverride.to
                    : override?.to !== undefined
                      ? override.to
                      : defaultTo,
            next_cursor: null,
            prev_cursor: null,
            has_more: false,
            has_previous: false,
            ...optionalMetaFields,
        }
        return meta
    }

    const offsetOverride =
        override !== undefined && (override.mode === undefined || override.mode === 'offset')
            ? (override as Partial<OffsetPaginationMeta>)
            : undefined
    const resolvedPage = offsetOverride?.current_page ?? currentPage
    const resolvedPerPage = offsetOverride?.per_page ?? perPage
    const resolvedTotal = offsetOverride?.total ?? rowCount
    const resolvedLastPage =
        offsetOverride?.last_page ??
        Math.max(1, Math.ceil(resolvedTotal / Math.max(1, resolvedPerPage)))
    const defaultFrom = resolvedTotal > 0 && rowCount > 0 ? (resolvedPage - 1) * resolvedPerPage + 1 : null
    const defaultTo =
        resolvedTotal > 0 && rowCount > 0 ? (resolvedPage - 1) * resolvedPerPage + rowCount : null

    const meta: OffsetPaginationMeta = {
        mode: 'offset',
        current_page: resolvedPage,
        per_page: resolvedPerPage,
        total: resolvedTotal,
        total_is_estimate: offsetOverride?.total_is_estimate ?? false,
        total_capped: offsetOverride?.total_capped ?? false,
        last_page: resolvedLastPage,
        from: offsetOverride?.from !== undefined ? offsetOverride.from : defaultFrom,
        to: offsetOverride?.to !== undefined ? offsetOverride.to : defaultTo,
        next_cursor: null,
        prev_cursor: null,
        has_more: offsetOverride?.has_more ?? resolvedPage < resolvedLastPage,
        has_previous: offsetOverride?.has_previous ?? resolvedPage > 1,
        ...optionalMetaFields,
    }
    return meta
}

export function createTablePayload(
    overrides?: CreateTablePayloadOverrides<
        Record<string, unknown>,
        TableRow<Record<string, unknown>>
    >,
): TableInitialPayload<Record<string, unknown>, TableRow<Record<string, unknown>>>
export function createTablePayload<
    TCells extends Record<string, unknown>,
    TRow extends TableRow<TCells> = TableRow<TCells>,
>(
    overrides?: CreateTablePayloadOverrides<TCells, TRow>,
): TableInitialPayload<TCells, TRow>
export function createTablePayload(
    overrides: CreateTablePayloadOverrides = {},
): TableInitialPayload {
    const schemaOverride = overrides.schema
    const defaultColumns: ColumnSchema[] = [
        createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
        createColumnSchema({ key: 'name', label: 'Name', sortable: true, searchable: true }),
    ]

    const columns = overrides.columns ?? schemaOverride?.columns ?? defaultColumns
    const filters = overrides.filters ?? schemaOverride?.filters ?? []
    const defaultPerPage =
        schemaOverride?.default_per_page ?? overrides.state?.per_page ?? 15

    const defaultSearch = createDefaultSearch()
    const resolvedSearch: SearchSchema | null =
        schemaOverride?.search === null
            ? null
            : schemaOverride?.search
              ? { ...defaultSearch, ...schemaOverride.search }
              : defaultSearch

    const rawVirtualization = schemaOverride?.virtualization
    const resolvedVirtualization: VirtualizationSchema | null =
        rawVirtualization === null
            ? null
            : {
                  enabled: rawVirtualization?.enabled ?? false,
                  chunk_size: Math.max(
                      50,
                      Math.min(1000, Math.floor(rawVirtualization?.chunk_size ?? 200)),
                  ),
                  row_height: rawVirtualization?.row_height ?? null,
              }
    const isVirtualized = resolvedVirtualization?.enabled === true
    const resolvedConditionalFormatting: ConditionalFormattingConfigSchema | null | undefined =
        schemaOverride?.conditional_formatting === undefined
            ? schemaOverride?.capabilities?.conditional_formatting === true
                ? createDefaultConditionalFormattingSchema()
                : null
            : schemaOverride.conditional_formatting === null
              ? null
              : {
                    ...createDefaultConditionalFormattingSchema(),
                    ...schemaOverride.conditional_formatting,
                }
    const resolvedAi: TableAiSchema | null =
        schemaOverride?.ai === undefined || schemaOverride.ai === null
            ? null
            : {
                  ...createDefaultAiSchema(),
                  ...schemaOverride.ai,
              }
    const resolvedChangeHistory: TableChangeHistorySchema | null =
        schemaOverride?.change_history === undefined
            ? schemaOverride?.capabilities?.change_history === true
                ? createDefaultChangeHistorySchema()
                : null
            : schemaOverride.change_history === null
              ? null
              : {
                    ...createDefaultChangeHistorySchema(),
                    ...schemaOverride.change_history,
                    enabled: true,
                }
    const resolvedComments: TableCommentsSchema | null =
        schemaOverride?.comments === undefined
            ? schemaOverride?.capabilities?.comments === true
                ? createDefaultCommentsSchema()
                : null
            : schemaOverride.comments === null
              ? null
              : {
                    ...createDefaultCommentsSchema(),
                    ...schemaOverride.comments,
                    enabled: true,
                }
    const resolvedPeriodComparison: PeriodComparisonSchema | null =
        schemaOverride?.period_comparison === undefined
            ? schemaOverride?.capabilities?.period_comparison === true
                ? createDefaultPeriodComparisonSchema()
                : null
            : schemaOverride.period_comparison === null
              ? null
              : {
                    ...createDefaultPeriodComparisonSchema(),
                    ...schemaOverride.period_comparison,
                }

    const resolvedPaginationMode: PaginationMode =
        overrides.meta?.mode ??
        schemaOverride?.pagination_mode ??
        (isVirtualized ? 'none' : 'offset')

    const resolvedMaxHeight =
        schemaOverride?.max_height !== undefined
            ? schemaOverride.max_height
            : isVirtualized
              ? '600px'
              : null

    const schema: TableSchema = {
        name: schemaOverride?.name ?? 'test-table',
        schema_version: schemaOverride?.schema_version ?? 1,
        inertia_prop: schemaOverride?.inertia_prop ?? 'table',
        url_param_prefix: schemaOverride?.url_param_prefix ?? null,
        transport: schemaOverride?.transport ?? 'fetch',
        row_key: schemaOverride?.row_key ?? 'id',
        pagination_mode: resolvedPaginationMode,
        auto_load_on_scroll: schemaOverride?.auto_load_on_scroll ?? false,
        top_scrollbar: schemaOverride?.top_scrollbar ?? false,
        max_height: resolvedMaxHeight,
        virtualization: resolvedVirtualization,
        ...(schemaOverride?.count_strategy !== undefined
            ? { count_strategy: schemaOverride.count_strategy }
            : {}),
        per_page_options: schemaOverride?.per_page_options ?? [10, 15, 25, 50],
        default_per_page: defaultPerPage,
        default_sort: schemaOverride?.default_sort
            ? schemaOverride.default_sort.map((clause) => ({ ...clause }))
            : [],
        capabilities: {
            ...createDefaultCapabilities(),
            ...(resolvedChangeHistory !== null ? { change_history: true } : {}),
            ...(resolvedComments !== null ? { comments: true } : {}),
            ...(resolvedPeriodComparison !== null ? { period_comparison: true } : {}),
            ...(schemaOverride?.capabilities ?? {}),
        },
        locale: schemaOverride?.locale ?? 'en',
        dir: schemaOverride?.dir ?? 'ltr',
        timezone: schemaOverride?.timezone ?? 'UTC',
        i18n: schemaOverride?.i18n ?? {},
        ...(schemaOverride?.theme !== undefined ? { theme: schemaOverride.theme } : {}),
        view_modes: schemaOverride?.view_modes ?? [],
        group_by_options: schemaOverride?.group_by_options ?? [],
        column_sets: schemaOverride?.column_sets ?? [],
        charts_enabled: schemaOverride?.charts_enabled ?? false,
        filter_layout: schemaOverride?.filter_layout ?? 'toolbar',
        selection: {
            ...createDefaultSelectionConfig(),
            ...(schemaOverride?.selection ?? {}),
        },
        quick_create: schemaOverride?.quick_create ?? null,
        mobile_layout: {
            ...createDefaultMobileLayout(),
            ...(schemaOverride?.mobile_layout ?? {}),
        },
        broadcast: schemaOverride?.broadcast ?? null,
        poll_interval_ms: schemaOverride?.poll_interval_ms ?? null,
        ...(schemaOverride?.poll_include !== undefined
            ? { poll_include: schemaOverride.poll_include }
            : {}),
        default_density: schemaOverride?.default_density ?? 'comfortable',
        column_groups: schemaOverride?.column_groups ?? [],
        tabs: schemaOverride?.tabs ?? [],
        ...(schemaOverride?.filter_presets !== undefined
            ? { filter_presets: schemaOverride.filter_presets }
            : {}),
        header_actions: schemaOverride?.header_actions ?? [],
        empty_state: {
            ...createDefaultEmptyState(),
            ...(schemaOverride?.empty_state ?? {}),
        },
        search: resolvedSearch,
        row_component: schemaOverride?.row_component ?? null,
        columns,
        filters,
        row_actions: schemaOverride?.row_actions ?? [],
        ...(schemaOverride?.row_actions_menu !== undefined
            ? { row_actions_menu: schemaOverride.row_actions_menu }
            : {}),
        bulk_actions: schemaOverride?.bulk_actions ?? [],
        exports: schemaOverride?.exports ?? null,
        ...(schemaOverride?.imports !== undefined ? { imports: schemaOverride.imports } : {}),
        ...(schemaOverride?.linked_from !== undefined
            ? { linked_from: schemaOverride.linked_from }
            : {}),
        ...(schemaOverride?.printable_config !== undefined
            ? { printable_config: schemaOverride.printable_config }
            : {}),
        preference_driver: schemaOverride?.preference_driver ?? 'null',
        ...(schemaOverride?.state_driver !== undefined
            ? { state_driver: schemaOverride.state_driver }
            : {}),
        ...(schemaOverride?.url_history_mode !== undefined
            ? { url_history_mode: schemaOverride.url_history_mode }
            : {}),
        ...(schemaOverride?.command_palette !== undefined
            ? { command_palette: schemaOverride.command_palette }
            : {}),
        ...(schemaOverride?.lock_config !== undefined
            ? { lock_config: schemaOverride.lock_config }
            : {}),
        ...(schemaOverride?.reorder_config !== undefined
            ? { reorder_config: schemaOverride.reorder_config }
            : {}),
        scheduled_reports: schemaOverride?.scheduled_reports ?? null,
        alerts: schemaOverride?.alerts ?? null,
        conditional_formatting: resolvedConditionalFormatting,
        ...(schemaOverride?.formulas !== undefined ? { formulas: schemaOverride.formulas } : {}),
        ai: resolvedAi,
        change_history: resolvedChangeHistory,
        comments: resolvedComments,
        period_comparison: resolvedPeriodComparison,
        ...(schemaOverride?.max_group_levels !== undefined
            ? { max_group_levels: schemaOverride.max_group_levels }
            : {}),
        ...(schemaOverride?.fx !== undefined ? { fx: schemaOverride.fx } : {}),
        ...(schemaOverride?.feeds !== undefined ? { feeds: schemaOverride.feeds } : {}),
        ...(schemaOverride?.partner_portal !== undefined
            ? { partner_portal: schemaOverride.partner_portal }
            : {}),
        ...(schemaOverride?.batch_editing !== undefined
            ? { batch_editing: schemaOverride.batch_editing }
            : {}),
        ...(schemaOverride?.hygiene !== undefined ? { hygiene: schemaOverride.hygiene } : {}),
    }

    const data = overrides.data ?? overrides.rows ?? createDefaultRows()

    const defaultTab = schema.tabs[0]?.key ?? null
    const stateOverride = overrides.state
    const state: TableQueryState = {
        page: stateOverride?.page ?? 1,
        cursor: stateOverride?.cursor ?? null,
        per_page: stateOverride?.per_page ?? schema.default_per_page,
        sort: stateOverride?.sort
            ? stateOverride.sort.map((clause) => ({ ...clause }))
            : schema.default_sort.map((clause) => ({ ...clause })),
        search: stateOverride?.search ?? '',
        filters: { ...(stateOverride?.filters ?? {}) },
        tab: stateOverride?.tab !== undefined ? stateOverride.tab : defaultTab,
        filter_presets: stateOverride?.filter_presets
            ? [...stateOverride.filter_presets]
            : [],
        group_by: stateOverride?.group_by ?? null,
        ...(stateOverride?.group_by_levels !== undefined
            ? { group_by_levels: [...stateOverride.group_by_levels] }
            : {}),
        view: stateOverride?.view ?? null,
        mode: stateOverride?.mode ?? 'table',
        now: stateOverride?.now ?? '2026-01-01T00:00:00.000Z',
        timezone: stateOverride?.timezone ?? schema.timezone,
        ...(stateOverride?.date_start !== undefined
            ? { date_start: stateOverride.date_start }
            : {}),
        ...(stateOverride?.date_end !== undefined
            ? { date_end: stateOverride.date_end }
            : {}),
        ...(stateOverride?.date_period !== undefined
            ? { date_period: stateOverride.date_period }
            : {}),
        ...(stateOverride?.compare !== undefined ? { compare: stateOverride.compare } : {}),
        ...(stateOverride?.compare_start !== undefined
            ? { compare_start: stateOverride.compare_start }
            : {}),
        ...(stateOverride?.compare_end !== undefined
            ? { compare_end: stateOverride.compare_end }
            : {}),
        ...(stateOverride?.currency !== undefined ? { currency: stateOverride.currency } : {}),
        ...(stateOverride?.view_options !== undefined
            ? { view_options: { ...stateOverride.view_options } }
            : {}),
    }

    const dynamicOverride = overrides.dynamic
    const colPrefOverride = dynamicOverride?.preferences?.columns
    const visibleDefault = columns
        .filter((col) => !col.hidden_by_default)
        .map((col) => col.key)
    const orderDefault = columns.map((col) => col.key)

    const dynamic: TableDynamicPayload = {
        tab_counts: dynamicOverride?.tab_counts ?? {},
        views: dynamicOverride?.views ?? [],
        preferences: {
            density: dynamicOverride?.preferences?.density ?? schema.default_density,
            per_page: dynamicOverride?.preferences?.per_page ?? schema.default_per_page,
            columns: {
                visible: colPrefOverride?.visible ?? visibleDefault,
                order: colPrefOverride?.order ?? orderDefault,
                pinned: {
                    left: colPrefOverride?.pinned?.left ?? [],
                    right: colPrefOverride?.pinned?.right ?? [],
                },
                ...(colPrefOverride?.widths !== undefined
                    ? { widths: colPrefOverride.widths }
                    : {}),
                ...(colPrefOverride?.wrap_mode !== undefined
                    ? { wrap_mode: colPrefOverride.wrap_mode }
                    : {}),
                ...(colPrefOverride?.wrap_modes !== undefined
                    ? { wrap_modes: colPrefOverride.wrap_modes }
                    : {}),
            },
            ...(dynamicOverride?.preferences?.formatting_rules !== undefined
                ? { formatting_rules: dynamicOverride.preferences.formatting_rules }
                : {}),
        },
        client_storage_scope: dynamicOverride?.client_storage_scope ?? schema.name,
        ...(dynamicOverride?.prefill !== undefined
            ? { prefill: dynamicOverride.prefill }
            : {}),
        ...(dynamicOverride?.hygiene !== undefined
            ? { hygiene: dynamicOverride.hygiene }
            : {}),
    }

    const endpoints: TableEndpoints = {
        page: null,
        get: '/tabula/test-table/data',
        set: '/tabula/test-table/set',
        action: '/tabula/test-table/action',
        action_preview: '/tabula/test-table/action/preview',
        action_modal: null,
        action_status: null,
        export: '/tabula/test-table/export',
        import_template: '/tabula/test-table/import/template',
        import_preview: '/tabula/test-table/import/preview',
        import: '/tabula/test-table/import',
        import_profiles: null,
        filter_options: '/tabula/test-table/filters/{filter}/options',
        row_details: '/tabula/test-table/row/{rowKey}/details',
        row_history: null,
        row_history_snapshot: null,
        row_history_revert: null,
        reveal: null,
        reveal_copy: null,
        scoped: null,
        attachments: null,
        attachments_upload: null,
        attachments_delete: null,
        ai_query: '/tabula/test-table/ai/query',
        ai_summarize: '/tabula/test-table/ai/summarize',
        ai_import_assist: '/tabula/test-table/ai/import-assist',
        ai_action_propose: null,
        ai_action_items: null,
        ai_batch_edits: '/tabula/test-table/ai/batch-edits',
        ai_conditional_formatting: '/tabula/test-table/ai/conditional-formatting',
        ai_formula: '/tabula/test-table/ai/formula',
        ai_saved_views: '/tabula/test-table/ai/saved-views',
        ai_quick_create: '/tabula/test-table/ai/quick-create',
        ai_investigate: '/tabula/test-table/ai/investigate',
        ai_what_if: '/tabula/test-table/ai/what-if',
        ai_impact_preview: '/tabula/test-table/ai/impact-preview',
        ai_approval_triage: '/tabula/test-table/ai/approval-triage',
        ai_diagnose: '/tabula/test-table/ai/diagnose',
        ai_chart_resolve: '/tabula/test-table/ai/chart-resolve',
        ai_prompts: '/tabula/test-table/ai/prompts',
        ai_prompt_item: '/tabula/test-table/ai/prompts/{promptId}',
        ai_feedback: null,
        ai_route: null,
        ai_compound: schemaOverride?.capabilities?.ai_compound_proposals
            ? '/tabula/test-table/ai/compound'
            : null,
        comments: null,
        comment_mentions: null,
        feeds: null,
        portals: null,
        portal_logout: null,
        hygiene: null,
        hygiene_scan: null,
        hygiene_duplicate_dismiss: null,
        ...(overrides.endpoints ?? {}),
    }

    const meta = buildPaginationMeta(
        resolvedPaginationMode,
        overrides.meta,
        data.length,
        state.per_page,
        state.page,
        resolvedVirtualization,
    )

    return {
        contract_version: overrides.contract_version ?? 1,
        schema_hash: overrides.schema_hash ?? 'mock-schema-hash',
        schema,
        dynamic,
        data,
        summaries: overrides.summaries ?? {},
        groups: overrides.groups ?? [],
        charts: overrides.charts ?? {},
        ...(overrides.pivot !== undefined ? { pivot: overrides.pivot } : {}),
        meta,
        state,
        endpoints,
        debug: overrides.debug ?? null,
    }
}
