import { computed, onScopeDispose, shallowRef, type Ref } from 'vue'
import { translate } from '../formatters'
import { TableHttpError } from '../transports/types'
import { buildInitialFieldValues } from '../utils/actionFields'
import {
    cleanFilterMap,
    cloneQueryState,
    isEmptyFilterValue,
    sanitizeViewOptions,
    toNonPaginatedQueryState,
} from '../utils/queryState'
import type {
    AiAsyncStatus,
    AiConversationTurnEntry,
    AiQueryStatus,
    AiSavedViewDraft,
    AiSavedViewStatus,
    SaveViewInput,
    UpdateViewInput,
    UseTableAiOptions,
    UseTableAiReturn,
} from '../types/components'
import type { ActionFieldSchema, TableSchema } from '../types/schema'
import type { FilterValue, TableQueryState } from '../types/state'
import type {
    AiAlertPrefill,
    AiConversationTurnWire,
    AiExportPrefill,
    AiImportAssistRequestPayload,
    AiImportAssistResponse,
    AiOutlierInvestigationCard,
    AiOutlierInvestigationRequestPayload,
    AiOutlierInvestigationResponse,
    AiProposedChip,
    AiQueryIntent,
    AiQueryPatch,
    AiQueryProposalResponse,
    AiQueryRequestPayload,
    AiQuickCreateFieldMeta,
    AiQuickCreateMergeMode,
    AiQuickCreateMissingField,
    AiQuickCreateProposalResponse,
    AiQuickCreateRequestPayload,
    AiSavedViewClientViewSummary,
    AiSavedViewProposalResponse,
    AiSavedViewRequestPayload,
    AiSchedulePrefill,
    AiSummaryRequestPayload,
    AiSummaryResponse,
    AiWhatIfRequestPayload,
    AiWhatIfSimulationResponse,
    AiWhatIfSpecOverride,
    AiWorkflowPrefill,
    SavedViewSchema,
    SavedViewStateSchema,
} from '../types/wire'

const GENERIC_HTTP_STATUS_MESSAGES = new Set([
    'bad gateway',
    'service unavailable',
    'too many requests',
    'gateway timeout',
    'internal server error',
    'unprocessable content',
    'unprocessable entity',
])

function isNonHtmlErrorMessage(value: unknown): value is string {
    if (typeof value !== 'string') {
        return false
    }
    const trimmed = value.trim()
    return trimmed !== '' && !trimmed.startsWith('<') && !/^HTTP \d{3}$/i.test(trimmed)
}

function extractServerErrorMessage(err: TableHttpError): string | null {
    const payloadMessage = err.payload?.message
    if (isNonHtmlErrorMessage(payloadMessage)) {
        return payloadMessage.trim()
    }

    const payloadError = err.payload?.error
    if (isNonHtmlErrorMessage(payloadError)) {
        return payloadError.trim()
    }

    if (isNonHtmlErrorMessage(err.message)) {
        const trimmed = err.message.trim()
        if (!GENERIC_HTTP_STATUS_MESSAGES.has(trimmed.toLowerCase())) {
            return trimmed
        }
    }

    return null
}

function formatAiErrorDetail(err: unknown, primaryMessage: string): string | null {
    if (!(err instanceof TableHttpError)) {
        return null
    }
    const rawDetail = err.detail ?? err.payload?.detail
    if (typeof rawDetail !== 'string') {
        return null
    }
    const trimmed = rawDetail.trim()
    if (trimmed === '' || trimmed === primaryMessage.trim()) {
        return null
    }
    return trimmed
}

function isAbortError(err: unknown): boolean {
    if (err instanceof DOMException && err.name === 'AbortError') {
        return true
    }
    return err instanceof Error && err.name === 'AbortError'
}

function isUnsafeObjectKey(key: string): boolean {
    return key === '__proto__' || key === 'constructor' || key === 'prototype'
}

function cloneRecordValues(source: Record<string, unknown>): Record<string, unknown> {
    const cloned: Record<string, unknown> = {}
    for (const [key, value] of Object.entries(source)) {
        if (isUnsafeObjectKey(key)) {
            continue
        }
        if (Array.isArray(value)) {
            cloned[key] = [...value]
        } else if (value !== null && typeof value === 'object') {
            cloned[key] = { ...(value as Record<string, unknown>) }
        } else {
            cloned[key] = value
        }
    }
    return cloned
}

function cloneErrorsMap(source: Record<string, string[]>): Record<string, string[]> {
    const cloned: Record<string, string[]> = {}
    for (const [key, msgs] of Object.entries(source)) {
        if (isUnsafeObjectKey(key) || !Array.isArray(msgs)) {
            continue
        }
        cloned[key] = [...msgs]
    }
    return cloned
}

function buildQuickCreateHighlightMap(
    proposal: AiQuickCreateProposalResponse,
): Record<string, AiQuickCreateFieldMeta> {
    const highlights: Record<string, AiQuickCreateFieldMeta> = {}
    for (const [fieldName, meta] of Object.entries(proposal.fields ?? {})) {
        if (isUnsafeObjectKey(fieldName)) {
            continue
        }
        if (
            meta.status === 'filled' ||
            meta.status === 'needs_review' ||
            meta.status === 'missing_required'
        ) {
            highlights[fieldName] = meta
        }
    }
    for (const missing of proposal.missing_required_fields ?? []) {
        if (isUnsafeObjectKey(missing.field)) {
            continue
        }
        if (!(missing.field in highlights)) {
            highlights[missing.field] = {
                field: missing.field,
                label: missing.label,
                status: 'missing_required',
                value: null,
                confidence: 0,
                source_excerpt: null,
                normalized_note: null,
                warnings: [],
                validation_errors: [],
            }
        }
    }
    return highlights
}

function buildMergedQuickCreateErrors(
    priorErrors: Record<string, string[]>,
    proposal: AiQuickCreateProposalResponse,
): Record<string, string[]> {
    const merged: Record<string, string[]> = {}
    for (const [key, msgs] of Object.entries(priorErrors)) {
        if (
            !isUnsafeObjectKey(key) &&
            key !== '_form' &&
            !Object.hasOwn(proposal.values ?? {}, key) &&
            !Object.hasOwn(proposal.fields ?? {}, key) &&
            msgs.length > 0
        ) {
            merged[key] = [...msgs]
        }
    }
    for (const [key, msgs] of Object.entries(proposal.validation_errors ?? {})) {
        if (!isUnsafeObjectKey(key) && Array.isArray(msgs) && msgs.length > 0) {
            merged[key] = [...msgs]
        }
    }
    return merged
}

function extractNonDefaultQuickCreateValues(
    fields: readonly ActionFieldSchema[],
    rawExisting: Record<string, unknown>,
): Record<string, unknown> {
    const defaultValues = buildInitialFieldValues(fields)
    const allowedFieldNames = new Set(fields.map((field) => field.name))
    const existingValues: Record<string, unknown> = {}

    for (const [key, val] of Object.entries(rawExisting)) {
        if (isUnsafeObjectKey(key) || !allowedFieldNames.has(key)) {
            continue
        }
        if (val === undefined || val === null || val === '') {
            continue
        }
        if (Object.hasOwn(defaultValues, key) && val === defaultValues[key]) {
            continue
        }
        existingValues[key] = val
    }

    return existingValues
}

function countExtractedQuickCreateFields(
    proposal: AiQuickCreateProposalResponse | null,
): number {
    if (!proposal) {
        return 0
    }
    return Object.values(proposal.fields).filter(
        (entry) => entry.status === 'filled' || entry.status === 'needs_review',
    ).length
}

const DATE_PAGINATED_VIEW_KEYS = new Set(['calendar', 'timeline', 'gantt'])
const DATE_PAGINATED_COMPONENTS = new Set([
    'tabula:view-calendar',
    'tabula:view-timeline',
    'tabula:view-gantt',
])

export function isViewModeDatePaginated(
    schema: Pick<TableSchema, 'view_modes'>,
    modeKey: string | null | undefined,
): boolean {
    const resolvedKey =
        modeKey && modeKey !== ''
            ? modeKey
            : schema.view_modes.find((mode) => mode.default)?.key ??
              schema.view_modes[0]?.key ??
              'table'

    const matched = schema.view_modes.find((mode) => mode.key === resolvedKey)
    if (matched?.date_paginated === false || matched?.props?.['date_paginated'] === false) {
        return false
    }
    if (matched?.date_paginated === true || matched?.props?.['date_paginated'] === true) {
        return true
    }

    return (
        DATE_PAGINATED_VIEW_KEYS.has(resolvedKey) ||
        (matched?.component !== undefined && DATE_PAGINATED_COMPONENTS.has(matched.component))
    )
}

function buildProposalChipKey(chip: Pick<AiProposedChip, 'type' | 'key'>): string {
    return `${chip.type}:${chip.key}`
}

function clonePlainValue<T>(value: T): T {
    if (Array.isArray(value)) {
        return value.map((item) => clonePlainValue(item)) as unknown as T
    }
    if (value !== null && typeof value === 'object') {
        const copy: Record<string, unknown> = {}
        for (const [key, entry] of Object.entries(value)) {
            if (entry !== undefined) {
                copy[key] = clonePlainValue(entry)
            }
        }
        return copy as T
    }
    return value
}

function cloneSavedViewColumns(
    columns: SavedViewStateSchema['columns'],
): NonNullable<SavedViewStateSchema['columns']> {
    if (!columns) {
        return {}
    }
    return {
        ...(columns.visible !== undefined ? { visible: [...columns.visible] } : {}),
        ...(columns.order !== undefined ? { order: [...columns.order] } : {}),
        ...(columns.pinned !== undefined
            ? {
                  pinned: {
                      left: [...columns.pinned.left],
                      right: [...columns.pinned.right],
                  },
              }
            : {}),
        ...(columns.widths !== undefined ? { widths: { ...columns.widths } } : {}),
    }
}

function cloneSavedViewState(state: SavedViewStateSchema): SavedViewStateSchema {
    return {
        ...(state.filters !== undefined
            ? { filters: clonePlainValue(state.filters) }
            : {}),
        ...(state.search !== undefined ? { search: state.search } : {}),
        ...(state.sort !== undefined
            ? { sort: state.sort.map((clause) => ({ ...clause })) }
            : {}),
        ...(state.per_page !== undefined ? { per_page: state.per_page } : {}),
        ...(state.tab !== undefined ? { tab: state.tab } : {}),
        ...(state.filter_presets !== undefined
            ? { filter_presets: [...state.filter_presets] }
            : {}),
        ...(state.group_by !== undefined ? { group_by: state.group_by } : {}),
        ...(state.mode !== undefined ? { mode: state.mode } : {}),
        ...(state.columns !== undefined
            ? { columns: cloneSavedViewColumns(state.columns) }
            : {}),
    }
}

function buildFallbackViewState(queryState: TableQueryState): SavedViewStateSchema {
    return {
        filters: cleanFilterMap(clonePlainValue(queryState.filters)),
        search: queryState.search,
        sort: queryState.sort.map((clause) => ({ ...clause })),
        per_page: queryState.per_page,
        tab: queryState.tab,
        filter_presets: [...queryState.filter_presets],
        group_by: queryState.group_by,
        mode: queryState.mode,
    }
}

function buildEffectiveSavedViewState(
    proposal: AiSavedViewProposalResponse,
    baseState: SavedViewStateSchema,
    excluded: ReadonlySet<string>,
): SavedViewStateSchema {
    const next = cloneSavedViewState(proposal.proposed_state)
    if (excluded.size === 0) {
        return next
    }

    if (excluded.has('search:search')) {
        if (baseState.search !== undefined) {
            next.search = baseState.search
        } else {
            delete next.search
        }
    }

    const excludedFilterChips = proposal.applied_chips.filter(
        (chip) => chip.type === 'filter' && excluded.has(buildProposalChipKey(chip)),
    )
    if (excludedFilterChips.length > 0) {
        const nextFilters: Record<string, FilterValue> = { ...(next.filters ?? {}) }
        for (const chip of excludedFilterChips) {
            if (
                baseState.filters !== undefined &&
                Object.hasOwn(baseState.filters, chip.key) &&
                baseState.filters[chip.key] !== undefined
            ) {
                nextFilters[chip.key] = clonePlainValue(baseState.filters[chip.key]) as FilterValue
            } else {
                delete nextFilters[chip.key]
            }
        }
        next.filters = cleanFilterMap(nextFilters)
    }

    if (
        proposal.applied_chips.some(
            (chip) => chip.type === 'sort' && excluded.has(buildProposalChipKey(chip)),
        )
    ) {
        const keptSorts = (next.sort ?? []).filter(
            (clause) => !excluded.has(`sort:${clause.column}`),
        )
        if (keptSorts.length > 0) {
            next.sort = keptSorts.map((clause) => ({ ...clause }))
        } else if (baseState.sort !== undefined) {
            next.sort = baseState.sort.map((clause) => ({ ...clause }))
        } else {
            next.sort = []
        }
    }

    if (
        proposal.applied_chips.some(
            (chip) => chip.type === 'tab' && excluded.has(buildProposalChipKey(chip)),
        )
    ) {
        if (baseState.tab !== undefined) {
            next.tab = baseState.tab
        } else {
            delete next.tab
        }
    }

    const excludedPresetKeys = new Set(
        proposal.applied_chips
            .filter((chip) => chip.type === 'preset' && excluded.has(buildProposalChipKey(chip)))
            .map((chip) => chip.key),
    )
    if (excludedPresetKeys.size > 0) {
        const remaining = (next.filter_presets ?? []).filter(
            (key) => !excludedPresetKeys.has(key),
        )
        if (remaining.length > 0) {
            next.filter_presets = remaining
        } else if (baseState.filter_presets !== undefined) {
            next.filter_presets = [...baseState.filter_presets]
        } else {
            next.filter_presets = []
        }
    }

    if (
        proposal.applied_chips.some(
            (chip) => chip.type === 'group_by' && excluded.has(buildProposalChipKey(chip)),
        )
    ) {
        if (baseState.group_by !== undefined) {
            next.group_by = baseState.group_by
        } else {
            delete next.group_by
        }
    }

    if (
        proposal.applied_chips.some(
            (chip) => chip.type === 'mode' && excluded.has(buildProposalChipKey(chip)),
        )
    ) {
        if (baseState.mode !== undefined) {
            next.mode = baseState.mode
        } else {
            delete next.mode
        }
    }

    if (excluded.has('per_page:per_page')) {
        if (baseState.per_page !== undefined) {
            next.per_page = baseState.per_page
        } else {
            delete next.per_page
        }
    }

    if (excluded.has('columns_visible:columns.visible')) {
        if (baseState.columns?.visible !== undefined) {
            next.columns = { ...(next.columns ?? {}), visible: [...baseState.columns.visible] }
        } else if (next.columns) {
            delete next.columns.visible
        }
    }

    if (excluded.has('columns_order:columns.order')) {
        if (baseState.columns?.order !== undefined) {
            next.columns = { ...(next.columns ?? {}), order: [...baseState.columns.order] }
        } else if (next.columns) {
            delete next.columns.order
        }
    }

    if (excluded.has('columns_pinned:columns.pinned')) {
        if (baseState.columns?.pinned !== undefined) {
            next.columns = {
                ...(next.columns ?? {}),
                pinned: {
                    left: [...baseState.columns.pinned.left],
                    right: [...baseState.columns.pinned.right],
                },
            }
        } else if (next.columns) {
            delete next.columns.pinned
        }
    } else {
        if (excluded.has('columns_pinned:columns.pinned.left')) {
            if (baseState.columns?.pinned?.left !== undefined) {
                next.columns = {
                    ...(next.columns ?? {}),
                    pinned: {
                        left: [...baseState.columns.pinned.left],
                        right: [...(next.columns?.pinned?.right ?? [])],
                    },
                }
            } else if (next.columns?.pinned) {
                next.columns = {
                    ...next.columns,
                    pinned: { left: [], right: [...next.columns.pinned.right] },
                }
            }
        }
        if (excluded.has('columns_pinned:columns.pinned.right')) {
            if (baseState.columns?.pinned?.right !== undefined) {
                next.columns = {
                    ...(next.columns ?? {}),
                    pinned: {
                        left: [...(next.columns?.pinned?.left ?? [])],
                        right: [...baseState.columns.pinned.right],
                    },
                }
            } else if (next.columns?.pinned) {
                next.columns = {
                    ...next.columns,
                    pinned: { left: [...next.columns.pinned.left], right: [] },
                }
            }
        }
    }

    if (excluded.has('columns_widths:columns.widths')) {
        if (baseState.columns?.widths !== undefined) {
            next.columns = { ...(next.columns ?? {}), widths: { ...baseState.columns.widths } }
        } else if (next.columns) {
            delete next.columns.widths
        }
    }

    if (next.columns && Object.keys(next.columns).length === 0) {
        delete next.columns
    }

    return next
}

export function findExcludedModeChip(
    chips: readonly AiProposedChip[],
    excluded: ReadonlySet<string>,
): AiProposedChip | null {
    return (
        chips.find((chip) => chip.type === 'mode' && excluded.has(buildProposalChipKey(chip))) ??
        null
    )
}

export function isProposalChipDisabledByExcludedMode(
    chip: AiProposedChip,
    excludedModeChip: AiProposedChip | null,
    currentModeIsDatePaginated: boolean,
): boolean {
    if (!excludedModeChip) {
        return false
    }
    if (chip.type === 'view_option') {
        const optionMode = chip.meta?.mode
        return optionMode === undefined || optionMode === excludedModeChip.key
    }
    if (chip.type === 'date_window') {
        return !currentModeIsDatePaginated
    }
    return false
}

export function isProposalChipEffectivelyExcluded(
    chip: AiProposedChip,
    excluded: ReadonlySet<string>,
    excludedModeChip: AiProposedChip | null,
    currentModeIsDatePaginated: boolean,
): boolean {
    return (
        excluded.has(buildProposalChipKey(chip)) ||
        isProposalChipDisabledByExcludedMode(chip, excludedModeChip, currentModeIsDatePaginated)
    )
}

function buildAppliedPatch(
    patch: AiQueryPatch,
    snapshot: TableQueryState,
    excluded: ReadonlySet<string>,
    mergeMode: 'merge' | 'replace',
    schema: TableSchema,
): Partial<TableQueryState> {
    const defaultSort = schema.default_sort
    const defaultTab = schema.tabs[0]?.key ?? null
    const hasModePatch = patch.mode !== undefined
    const modeExcluded = hasModePatch && excluded.has(`mode:${patch.mode}`)
    const modeApplied = hasModePatch && !modeExcluded
    const effectiveMode = modeApplied && patch.mode !== undefined ? patch.mode : snapshot.mode
    const modeIsSwitching = modeApplied && patch.mode !== snapshot.mode
    const effectiveModeIsDatePaginated = isViewModeDatePaginated(schema, effectiveMode)

    const nextPatch: Partial<TableQueryState> =
        mergeMode === 'replace'
            ? {
                  search: '',
                  filters: {},
                  sort: defaultSort.map((clause) => ({ ...clause })),
                  tab: defaultTab,
                  filter_presets: [],
                  group_by: null,
                  ...(snapshot.date_start !== undefined ? { date_start: null } : {}),
                  ...(snapshot.date_end !== undefined ? { date_end: null } : {}),
                  ...(snapshot.date_period !== undefined ? { date_period: null } : {}),
                  ...(snapshot.view_options !== undefined && !modeExcluded
                      ? { view_options: {} }
                      : {}),
                  page: 1,
                  cursor: null,
              }
            : {
                  page: 1,
                  cursor: null,
              }

    if (patch.search !== undefined && !excluded.has('search:search')) {
        nextPatch.search = patch.search ?? ''
    } else if (mergeMode === 'replace' && excluded.has('search:search')) {
        nextPatch.search = snapshot.search
    }

    if (patch.filters !== undefined) {
        const nextFilters: Record<string, FilterValue> =
            mergeMode === 'replace' ? {} : { ...snapshot.filters }

        for (const [key, value] of Object.entries(patch.filters)) {
            if (excluded.has(`filter:${key}`)) {
                if (mergeMode === 'replace' && key in snapshot.filters) {
                    const prior = snapshot.filters[key]
                    if (prior !== undefined) {
                        nextFilters[key] = prior
                    }
                }
                continue
            }
            if (value === null || isEmptyFilterValue(value)) {
                delete nextFilters[key]
            } else {
                nextFilters[key] = value
            }
        }
        nextPatch.filters = cleanFilterMap(nextFilters)
    }

    if (patch.sort !== undefined) {
        const keptSorts = patch.sort.filter(
            (clause) => !excluded.has(`sort:${clause.column}`),
        )
        if (keptSorts.length > 0 || patch.sort.length === 0) {
            nextPatch.sort = keptSorts.map((clause) => ({ ...clause }))
        } else if (mergeMode === 'replace') {
            nextPatch.sort = snapshot.sort.map((clause) => ({ ...clause }))
        }
    }

    if (patch.tab !== undefined) {
        const isTabExcluded = patch.tab !== null && excluded.has(`tab:${patch.tab}`)
        if (!isTabExcluded) {
            nextPatch.tab = patch.tab
        } else if (mergeMode === 'replace') {
            nextPatch.tab = snapshot.tab
        }
    }

    if (patch.filter_presets !== undefined) {
        const keptPresets = patch.filter_presets.filter(
            (presetKey) => !excluded.has(`preset:${presetKey}`),
        )
        if (mergeMode === 'replace') {
            nextPatch.filter_presets = keptPresets
        } else if (keptPresets.length > 0) {
            nextPatch.filter_presets = Array.from(
                new Set([...snapshot.filter_presets, ...keptPresets]),
            )
        } else if (patch.filter_presets.length === 0) {
            nextPatch.filter_presets = []
        }
    }

    if (patch.group_by !== undefined) {
        const isGroupExcluded =
            patch.group_by !== null && excluded.has(`group_by:${patch.group_by}`)
        if (!isGroupExcluded) {
            nextPatch.group_by = patch.group_by
        } else if (mergeMode === 'replace') {
            nextPatch.group_by = snapshot.group_by
        }
    }

    if (modeApplied && patch.mode !== undefined) {
        nextPatch.mode = patch.mode
    }

    if (patch.per_page !== undefined && !modeExcluded) {
        nextPatch.per_page = patch.per_page
    }

    const shouldClearStaleDates =
        modeIsSwitching &&
        !effectiveModeIsDatePaginated &&
        (snapshot.date_start !== undefined ||
            snapshot.date_end !== undefined ||
            snapshot.date_period !== undefined ||
            isViewModeDatePaginated(schema, snapshot.mode))

    if (shouldClearStaleDates) {
        nextPatch.date_start = null
        nextPatch.date_end = null
        nextPatch.date_period = null
    } else if (!(modeExcluded && !effectiveModeIsDatePaginated)) {
        if (!excluded.has('date_window:date_window')) {
            if (patch.date_start !== undefined) {
                nextPatch.date_start = patch.date_start
            }
            if (patch.date_end !== undefined) {
                nextPatch.date_end = patch.date_end
            }
            if (patch.date_period !== undefined) {
                nextPatch.date_period = patch.date_period
            }
        } else if (mergeMode === 'replace') {
            if (snapshot.date_start !== undefined) {
                nextPatch.date_start = snapshot.date_start
            }
            if (snapshot.date_end !== undefined) {
                nextPatch.date_end = snapshot.date_end
            }
            if (snapshot.date_period !== undefined) {
                nextPatch.date_period = snapshot.date_period
            }
        }
    } else if (mergeMode === 'replace') {
        if (snapshot.date_start !== undefined) {
            nextPatch.date_start = snapshot.date_start
        }
        if (snapshot.date_end !== undefined) {
            nextPatch.date_end = snapshot.date_end
        }
        if (snapshot.date_period !== undefined) {
            nextPatch.date_period = snapshot.date_period
        }
    }

    if (!modeExcluded) {
        if (patch.view_options !== undefined) {
            const sanitizedIncoming = sanitizeViewOptions(patch.view_options)
            const keptOptions: Record<string, string | number | boolean | null> = {}
            if (sanitizedIncoming) {
                for (const [optKey, optVal] of Object.entries(sanitizedIncoming)) {
                    if (!excluded.has(`view_option:${optKey}`)) {
                        keptOptions[optKey] = optVal
                    }
                }
            }

            if (Object.keys(keptOptions).length > 0) {
                if (modeIsSwitching || mergeMode === 'replace') {
                    nextPatch.view_options = keptOptions
                } else {
                    const existingOptions = sanitizeViewOptions(snapshot.view_options) ?? {}
                    nextPatch.view_options = {
                        ...existingOptions,
                        ...keptOptions,
                    }
                }
            } else if (modeIsSwitching && snapshot.view_options !== undefined) {
                nextPatch.view_options = {}
            }
        } else if (modeIsSwitching && snapshot.view_options !== undefined) {
            nextPatch.view_options = {}
        }
    }

    return nextPatch
}

function buildEffectiveAiPatch(
    patch: AiQueryPatch,
    excluded: ReadonlySet<string>,
): AiQueryPatch {
    const effective: AiQueryPatch = {}

    if (patch.search !== undefined && !excluded.has('search:search')) {
        effective.search = patch.search
    }

    if (patch.filters !== undefined) {
        const keptFilters: Record<string, FilterValue> = {}
        for (const [key, value] of Object.entries(patch.filters)) {
            if (!excluded.has(`filter:${key}`)) {
                keptFilters[key] = value
            }
        }
        if (Object.keys(keptFilters).length > 0) {
            effective.filters = keptFilters
        }
    }

    if (patch.sort !== undefined) {
        const keptSorts = patch.sort.filter(
            (clause) => !excluded.has(`sort:${clause.column}`),
        )
        if (keptSorts.length > 0 || patch.sort.length === 0) {
            effective.sort = keptSorts.map((clause) => ({ ...clause }))
        }
    }

    if (patch.tab !== undefined) {
        const isExcluded = patch.tab !== null && excluded.has(`tab:${patch.tab}`)
        if (!isExcluded) {
            effective.tab = patch.tab
        }
    }

    if (patch.filter_presets !== undefined) {
        const keptPresets = patch.filter_presets.filter(
            (presetKey) => !excluded.has(`preset:${presetKey}`),
        )
        if (keptPresets.length > 0 || patch.filter_presets.length === 0) {
            effective.filter_presets = keptPresets
        }
    }

    if (patch.group_by !== undefined) {
        const isExcluded =
            patch.group_by !== null && excluded.has(`group_by:${patch.group_by}`)
        if (!isExcluded) {
            effective.group_by = patch.group_by
        }
    }

    if (patch.mode !== undefined && !excluded.has(`mode:${patch.mode}`)) {
        effective.mode = patch.mode
    }

    if (patch.per_page !== undefined) {
        effective.per_page = patch.per_page
    }

    if (!excluded.has('date_window:date_window')) {
        if (patch.date_start !== undefined) {
            effective.date_start = patch.date_start
        }
        if (patch.date_end !== undefined) {
            effective.date_end = patch.date_end
        }
        if (patch.date_period !== undefined) {
            effective.date_period = patch.date_period
        }
    }

    const modeExcluded = patch.mode !== undefined && excluded.has(`mode:${patch.mode}`)
    if (!modeExcluded && patch.view_options !== undefined) {
        const sanitized = sanitizeViewOptions(patch.view_options)
        if (sanitized) {
            const keptOptions: Record<string, string | number | boolean | null> = {}
            for (const [optKey, optVal] of Object.entries(sanitized)) {
                if (!excluded.has(`view_option:${optKey}`)) {
                    keptOptions[optKey] = optVal
                }
            }
            if (Object.keys(keptOptions).length > 0) {
                effective.view_options = keptOptions
            }
        }
    }

    return effective
}

export function useTableAi(options: UseTableAiOptions): UseTableAiReturn {
    const queryStatus = shallowRef<AiQueryStatus>('idle')
    const prompt = shallowRef('')
    const proposal = shallowRef<AiQueryProposalResponse | null>(null)
    const excludedChipKeys = shallowRef<ReadonlySet<string>>(new Set())
    const previousStateSnapshot = shallowRef<TableQueryState | null>(null)
    const lastAppliedExplanation = shallowRef<string | null>(null)
    const conversationHistory = shallowRef<readonly AiConversationTurnEntry[]>([])
    const lastAppliedLocale = shallowRef<string | null>(null)
    const lastAppliedDir = shallowRef<'ltr' | 'rtl' | null>(null)
    const queryError = shallowRef<string | null>(null)
    const queryErrorDetail = shallowRef<string | null>(null)
    const pendingExportPrefill = shallowRef<AiExportPrefill | null>(null)
    const pendingSchedulePrefill = shallowRef<AiSchedulePrefill | null>(null)
    const pendingAlertPrefill = shallowRef<AiAlertPrefill | null>(null)

    const summaryStatus = shallowRef<AiAsyncStatus>('idle')
    const summary = shallowRef<AiSummaryResponse | null>(null)
    const summaryError = shallowRef<string | null>(null)
    const summaryErrorDetail = shallowRef<string | null>(null)

    const importAssistStatus = shallowRef<AiAsyncStatus>('idle')
    const importAssist = shallowRef<AiImportAssistResponse | null>(null)
    const importAssistError = shallowRef<string | null>(null)
    const importAssistErrorDetail = shallowRef<string | null>(null)

    const savedViewStatus = shallowRef<AiSavedViewStatus>('idle')
    const savedViewPrompt = shallowRef('')
    const savedViewProposal = shallowRef<AiSavedViewProposalResponse | null>(null)
    const savedViewDraft = shallowRef<AiSavedViewDraft | null>(null)
    const excludedSavedViewChipKeys = shallowRef<ReadonlySet<string>>(new Set())
    const savedViewError = shallowRef<string | null>(null)
    const savedViewErrorDetail = shallowRef<string | null>(null)
    const lastSavedView = shallowRef<SavedViewSchema | null>(null)

    const quickCreateStatus = shallowRef<AiAsyncStatus>('idle')
    const quickCreateSnippet = shallowRef('')
    const quickCreateProposal = shallowRef<AiQuickCreateProposalResponse | null>(null)
    const quickCreateFilledFields = shallowRef<Readonly<Record<string, AiQuickCreateFieldMeta>>>({})
    const quickCreateError = shallowRef<string | null>(null)
    const quickCreateErrorDetail = shallowRef<string | null>(null)
    const quickCreatePreviousSnapshot = shallowRef<{
        values: Record<string, unknown>
        errors: Record<string, string[]>
    } | null>(null)

    const outlierStatus = shallowRef<AiAsyncStatus>('idle')
    const outlierInvestigation = shallowRef<AiOutlierInvestigationResponse | null>(null)
    const outlierError = shallowRef<string | null>(null)
    const outlierErrorDetail = shallowRef<string | null>(null)
    const activeOutlierCardId = shallowRef<string | null>(null)

    const whatIfStatus = shallowRef<AiAsyncStatus>('idle')
    const whatIfPrompt = shallowRef('')
    const whatIfResult = shallowRef<AiWhatIfSimulationResponse | null>(null)
    const whatIfError = shallowRef<string | null>(null)
    const whatIfErrorDetail = shallowRef<string | null>(null)

    let lastProposalMergeMode: 'merge' | 'replace' | null = null
    let lastSubmittedPrompt = ''
    let turnSeq = 0
    let hasNonTurnAppliedSnapshot = false
    let queryController: AbortController | null = null
    let summaryController: AbortController | null = null
    let importController: AbortController | null = null
    let savedViewController: AbortController | null = null
    let quickCreateController: AbortController | null = null
    let outlierController: AbortController | null = null
    let whatIfController: AbortController | null = null
    let savedViewBaseStateSnapshot: SavedViewStateSchema | null = null
    let querySeq = 0
    let summarySeq = 0
    let importSeq = 0
    let savedViewSeq = 0
    let quickCreateSeq = 0
    let outlierSeq = 0
    let whatIfSeq = 0

    const canQuery = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.query &&
                s.capabilities.ai_query &&
                options.endpoints.value.ai_query,
        )
    })

    const canSummarize = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.summarize &&
                s.capabilities.ai_summarize &&
                options.endpoints.value.ai_summarize,
        )
    })

    const canImportAssist = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.import_assist &&
                s.capabilities.ai_import_assist &&
                options.endpoints.value.ai_import_assist,
        )
    })

    const canSavedViews = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.saved_views &&
                s.capabilities.ai_saved_views &&
                options.endpoints.value.ai_saved_views,
        )
    })

    const canQuickCreatePrefill = computed<boolean>(() => {
        const s = options.schema.value
        if (
            !s.capabilities.ai_quick_create ||
            s.quick_create === null ||
            s.quick_create === undefined ||
            s.quick_create.fields.length === 0 ||
            !options.endpoints.value.ai_quick_create
        ) {
            return false
        }
        return s.ai === null || s.ai === undefined || s.ai.quick_create !== false
    })

    const quickCreateMissingFields = computed<readonly AiQuickCreateMissingField[]>(() => {
        const currentProposal = quickCreateProposal.value
        if (!currentProposal) {
            return []
        }
        const activeHighlights = quickCreateFilledFields.value
        return currentProposal.missing_required_fields.filter(
            (missing) => activeHighlights[missing.field]?.status === 'missing_required',
        )
    })

    const canUndoQuickCreatePrefill = computed<boolean>(
        () => quickCreatePreviousSnapshot.value !== null,
    )

    const canExportPrefill = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.export_prefill &&
                s.capabilities.ai_export_prefill &&
                s.capabilities.exports &&
                options.endpoints.value.ai_query,
        )
    })

    const canSchedulePrefill = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.schedule_prefill &&
                s.capabilities.ai_schedule_prefill &&
                s.capabilities.scheduled_reports &&
                options.endpoints.value.ai_query,
        )
    })

    const canAlertPrefill = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.alert_prefill &&
                s.capabilities.ai_alert_prefill &&
                s.capabilities.table_alerts &&
                options.endpoints.value.ai_query,
        )
    })

    const canViewNavigation = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canQuery.value &&
                s.ai?.view_navigation === true &&
                s.capabilities.ai_view_navigation === true,
        )
    })

    const canMultiTurn = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            canQuery.value &&
                s.ai?.multi_turn === true &&
                s.capabilities.ai_multi_turn === true &&
                (s.ai.max_turns ?? 0) > 0,
        )
    })

    const maxTurns = computed<number>(() => {
        if (!canMultiTurn.value) {
            return 0
        }
        const rawConfigured = options.schema.value.ai?.max_turns
        const configured =
            typeof rawConfigured === 'number' && Number.isFinite(rawConfigured)
                ? rawConfigured
                : 5
        return Math.max(1, Math.min(10, Math.floor(configured)))
    })

    const turnCount = computed<number>(() => conversationHistory.value.length)

    function restoreSnapshot(snapshot: TableQueryState): void {
        const currentState = options.queryState.value
        const restored = cloneQueryState(snapshot)
        if (currentState.date_start !== undefined && snapshot.date_start === undefined) {
            restored.date_start = undefined
        }
        if (currentState.date_end !== undefined && snapshot.date_end === undefined) {
            restored.date_end = undefined
        }
        if (currentState.date_period !== undefined && snapshot.date_period === undefined) {
            restored.date_period = undefined
        }
        if (currentState.view_options !== undefined && snapshot.view_options === undefined) {
            restored.view_options = undefined
        } else if (snapshot.view_options !== undefined) {
            restored.view_options = { ...snapshot.view_options }
        }
        options.applyQueryState(restored)
    }

    const canMultiLanguage = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(s.ai?.multi_language && s.capabilities.ai_multi_language)
    })

    const canInvestigateOutliers = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.outlier_investigation &&
                s.capabilities.ai_outlier_investigation &&
                options.endpoints.value.ai_investigate,
        )
    })

    const canWhatIfSimulation = computed<boolean>(() => {
        const s = options.schema.value
        return Boolean(
            s.ai !== null &&
                s.ai !== undefined &&
                s.ai.what_if_simulation &&
                s.capabilities.ai_what_if_simulation &&
                options.endpoints.value.ai_what_if,
        )
    })
    function formatAiError(err: unknown): string {
        const s = options.schema.value
        const t = options.pluginTranslator

        if (err instanceof TableHttpError) {
            if (err.status === 422) {
                const firstErrors = Object.values(err.errors)[0]
                if (typeof firstErrors?.[0] === 'string' && firstErrors[0].trim() !== '') {
                    return firstErrors[0]
                }
            }

            const serverMessage = extractServerErrorMessage(err)
            if (serverMessage !== null) {
                return serverMessage
            }

            if (err.code === 'ai_view_quota_exceeded') {
                const quota = err.payload?.quota
                return translate(s, t, 'ai.saved_view_quota_exceeded', {
                    used: typeof quota?.used === 'number' ? quota.used : 0,
                    max: typeof quota?.max === 'number' ? quota.max : 0,
                })
            }
            if (err.code === 'ai_proposal_empty') {
                return translate(s, t, 'ai.proposal_empty')
            }
            if (err.status === 429 || err.code === 'ai_rate_limited') {
                return translate(s, t, 'ai.rate_limited')
            }
            if (err.status === 502 || err.code === 'ai_driver_error') {
                return translate(s, t, 'ai.driver_error')
            }
            if (err.status === 503 || err.code === 'ai_driver_unavailable') {
                return translate(s, t, 'ai.unavailable')
            }
            if (err.status === 504 || err.code === 'query_timeout') {
                return translate(s, t, 'errors.query_timeout')
            }
            return translate(s, t, 'errors.generic')
        }

        if (err instanceof Error && err.message.trim() !== '') {
            return err.message
        }

        return translate(s, t, 'errors.generic')
    }

    function setPrompt(value: string): void {
        prompt.value = value
    }

    function abortQueryRequest(): void {
        querySeq++
        if (queryController !== null) {
            queryController.abort()
            queryController = null
        }
    }

    function abortSummaryRequest(): void {
        summarySeq++
        if (summaryController !== null) {
            summaryController.abort()
            summaryController = null
        }
    }

    function abortImportRequest(): void {
        importSeq++
        if (importController !== null) {
            importController.abort()
            importController = null
        }
    }

    function abortSavedViewRequest(): void {
        savedViewSeq++
        if (savedViewController !== null) {
            savedViewController.abort()
            savedViewController = null
        }
    }

    function abortQuickCreateRequest(): void {
        quickCreateSeq++
        if (quickCreateController !== null) {
            quickCreateController.abort()
            quickCreateController = null
        }
    }

    function abortOutlierRequest(): void {
        outlierSeq++
        if (outlierController !== null) {
            outlierController.abort()
            outlierController = null
        }
    }

    function abortWhatIfRequest(): void {
        whatIfSeq++
        if (whatIfController !== null) {
            whatIfController.abort()
            whatIfController = null
        }
    }

    function canSubmitWithIntent(intent?: AiQueryIntent): boolean {
        if (intent === undefined || intent === 'auto') {
            return (
                canQuery.value ||
                canExportPrefill.value ||
                canSchedulePrefill.value ||
                canAlertPrefill.value
            )
        }
        if (intent === 'query') {
            return canQuery.value
        }
        if (intent === 'export') {
            return canExportPrefill.value
        }
        if (intent === 'schedule') {
            return canSchedulePrefill.value
        }
        return canAlertPrefill.value
    }
    async function submitAiQuery(
        rawPrompt: string,
        requestOptions?: {
            mergeMode?: 'merge' | 'replace' | undefined
            intent?: AiQueryIntent | undefined
            responseLocale?: string | null | undefined
        },
    ): Promise<AiQueryProposalResponse | null> {
        prompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_query
        if (trimmed === '' || !canSubmitWithIntent(requestOptions?.intent) || !endpoint) {
            return null
        }

        abortQueryRequest()
        const seq = querySeq
        const controller = new AbortController()
        queryController = controller

        const mergeMode =
            requestOptions?.mergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'
        lastProposalMergeMode = mergeMode
        lastSubmittedPrompt = trimmed

        queryStatus.value = 'loading'
        queryError.value = null
        queryErrorDetail.value = null
        excludedChipKeys.value = new Set()

        const rawState = toNonPaginatedQueryState(options.queryState.value)
        let requestState: Partial<TableQueryState> = rawState
        if (canViewNavigation.value) {
            // Omit stale SSR/page-load timestamp so PHP resolves relative dates in live timezone.
            const { now: _omittedNow, ...rest } = rawState
            requestState = rest
        }

        const wireHistory: AiConversationTurnWire[] | undefined =
            canMultiTurn.value && conversationHistory.value.length > 0
                ? conversationHistory.value.slice(-maxTurns.value).map((turn) => ({
                      prompt: turn.prompt,
                      applied_explanation: turn.applied_explanation,
                      applied_patch: turn.applied_patch,
                  }))
                : undefined

        const trimmedLocale =
            canMultiLanguage.value && typeof requestOptions?.responseLocale === 'string'
                ? requestOptions.responseLocale.trim()
                : ''
        const body: AiQueryRequestPayload = {
            prompt: trimmed,
            state: requestState,
            merge_mode: mergeMode,
            ...(requestOptions?.intent !== undefined ? { intent: requestOptions.intent } : {}),
            ...(wireHistory ? { history: wireHistory } : {}),
            ...(trimmedLocale !== '' ? { response_locale: trimmedLocale } : {}),
        }

        try {
            const response = await options.httpClient.request<AiQueryProposalResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== querySeq || controller.signal.aborted) {
                return null
            }

            queryController = null
            proposal.value = response.data
            excludedChipKeys.value = new Set()
            queryError.value = null
            queryErrorDetail.value = null
            queryStatus.value = 'proposal'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== querySeq || controller.signal.aborted) {
                return null
            }

            queryController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            proposal.value = null
            queryError.value = primaryMessage
            queryErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            queryStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function toggleProposalChip(chipKey: string): void {
        const next = new Set(excludedChipKeys.value)
        if (next.has(chipKey)) {
            next.delete(chipKey)
        } else {
            next.add(chipKey)
        }
        excludedChipKeys.value = next
    }

    function hasApplicableQueryPatch(currentProposal: AiQueryProposalResponse): boolean {
        const hasPatchEntries = Object.values(currentProposal.patch).some(
            (value) => value !== undefined,
        )
        if (!hasPatchEntries) {
            return false
        }
        if (currentProposal.applied_chips.length === 0) {
            return true
        }
        const excluded = excludedChipKeys.value
        const excludedMode = findExcludedModeChip(currentProposal.applied_chips, excluded)
        const currentModeDatePaginated =
            excludedMode !== null
                ? isViewModeDatePaginated(options.schema.value, options.queryState.value.mode)
                : false

        return !currentProposal.applied_chips.every((chip) =>
            isProposalChipEffectivelyExcluded(
                chip,
                excluded,
                excludedMode,
                currentModeDatePaginated,
            ),
        )
    }

    function clearProposalUiState(nextStatus: AiQueryStatus): void {
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = nextStatus
    }

    function applyAiProposal(): void {
        const currentProposal = proposal.value
        if (!currentProposal) {
            return
        }

        if (!hasApplicableQueryPatch(currentProposal)) {
            clearProposalUiState(previousStateSnapshot.value !== null ? 'applied' : 'idle')
            return
        }

        const currentState = options.queryState.value
        const snapshot = cloneQueryState(currentState)
        const mergeMode =
            lastProposalMergeMode ?? options.schema.value.ai?.merge_mode ?? 'merge'

        const appliedPatch = buildAppliedPatch(
            currentProposal.patch,
            snapshot,
            excludedChipKeys.value,
            mergeMode,
            options.schema.value,
        )

        if (canMultiTurn.value) {
            const effectivePatch = buildEffectiveAiPatch(
                currentProposal.patch,
                excludedChipKeys.value,
            )
            const entry: AiConversationTurnEntry = {
                id: `turn-${++turnSeq}`,
                prompt: lastSubmittedPrompt || prompt.value.trim(),
                applied_explanation: currentProposal.explanation,
                applied_patch: effectivePatch,
                previous_state: snapshot,
                applied_at: Date.now(),
                ...(currentProposal.response_locale !== undefined
                    ? { response_locale: currentProposal.response_locale }
                    : {}),
                ...(currentProposal.response_dir !== undefined
                    ? { response_dir: currentProposal.response_dir }
                    : {}),
            }
            conversationHistory.value = [...conversationHistory.value, entry].slice(
                -maxTurns.value,
            )
            prompt.value = ''
            lastSubmittedPrompt = ''
        }

        hasNonTurnAppliedSnapshot = false
        previousStateSnapshot.value = snapshot
        activeOutlierCardId.value = null
        lastAppliedExplanation.value = currentProposal.explanation
        lastAppliedLocale.value = currentProposal.response_locale ?? null
        lastAppliedDir.value = currentProposal.response_dir ?? null
        clearProposalUiState('applied')

        options.applyQueryState(appliedPatch)
    }

    function stageWorkflowPrefill(
        prefill: AiWorkflowPrefill | null | undefined,
    ): AiWorkflowPrefill | null {
        if (!prefill) {
            return null
        }
        if (prefill.kind === 'export' && prefill.export) {
            pendingExportPrefill.value = {
                ...prefill.export,
                ...(prefill.export.columns ? { columns: [...prefill.export.columns] } : {}),
            }
            return prefill
        }
        if (prefill.kind === 'schedule' && prefill.schedule) {
            pendingSchedulePrefill.value = {
                ...prefill.schedule,
                ...(prefill.schedule.columns ? { columns: [...prefill.schedule.columns] } : {}),
                cadence: { ...prefill.schedule.cadence },
                recipients: [...prefill.schedule.recipients],
            }
            return prefill
        }
        if (prefill.kind === 'alert' && prefill.alert) {
            pendingAlertPrefill.value = {
                ...prefill.alert,
                condition: { ...prefill.alert.condition },
                cadence: { ...prefill.alert.cadence },
                recipients: [...prefill.alert.recipients],
            }
            return prefill
        }
        return null
    }

    function applyAiProposalAndStagePrefill(): AiWorkflowPrefill | null {
        const currentProposal = proposal.value
        if (!currentProposal) {
            return null
        }

        const staged = stageWorkflowPrefill(currentProposal.prefill)
        applyAiProposal()
        return staged
    }

    function clearPendingPrefill(kind?: 'export' | 'schedule' | 'alert'): void {
        if (kind === undefined || kind === 'export') {
            pendingExportPrefill.value = null
        }
        if (kind === undefined || kind === 'schedule') {
            pendingSchedulePrefill.value = null
        }
        if (kind === undefined || kind === 'alert') {
            pendingAlertPrefill.value = null
        }
    }

    function discardAiProposal(): void {
        abortQueryRequest()
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = previousStateSnapshot.value !== null ? 'applied' : 'idle'
    }

    function stepBackToTurn(turnIndex: number): void {
        if (
            !Number.isInteger(turnIndex) ||
            turnIndex < 0 ||
            turnIndex >= conversationHistory.value.length
        ) {
            return
        }
        const targetTurn = conversationHistory.value[turnIndex]
        if (!targetTurn) {
            return
        }

        abortQueryRequest()
        const nextHistory = conversationHistory.value.slice(0, turnIndex)
        const newTail = nextHistory[nextHistory.length - 1] ?? null

        hasNonTurnAppliedSnapshot = false
        conversationHistory.value = nextHistory
        previousStateSnapshot.value = newTail ? newTail.previous_state : null
        activeOutlierCardId.value = null
        lastAppliedExplanation.value = newTail ? newTail.applied_explanation : null
        lastAppliedLocale.value = newTail ? (newTail.response_locale ?? null) : null
        lastAppliedDir.value = newTail ? (newTail.response_dir ?? null) : null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        lastProposalMergeMode = null
        queryStatus.value = newTail ? 'applied' : 'idle'

        restoreSnapshot(targetTurn.previous_state)
    }

    function undoLastAiQuery(): void {
        if (!hasNonTurnAppliedSnapshot && canMultiTurn.value && conversationHistory.value.length > 0) {
            stepBackToTurn(conversationHistory.value.length - 1)
            return
        }

        const snapshot = previousStateSnapshot.value
        if (!snapshot) {
            return
        }

        hasNonTurnAppliedSnapshot = false
        const priorTurn =
            canMultiTurn.value && conversationHistory.value.length > 0
                ? (conversationHistory.value[conversationHistory.value.length - 1] ?? null)
                : null

        previousStateSnapshot.value = priorTurn ? priorTurn.previous_state : null
        activeOutlierCardId.value = null
        lastAppliedExplanation.value = priorTurn ? priorTurn.applied_explanation : null
        lastAppliedLocale.value = priorTurn ? (priorTurn.response_locale ?? null) : null
        lastAppliedDir.value = priorTurn ? (priorTurn.response_dir ?? null) : null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = priorTurn ? 'applied' : 'idle'

        restoreSnapshot(snapshot)
    }

    function resetConversation(resetOptions?: {
        restoreInitialState?: boolean | undefined
    }): void {
        abortQueryRequest()
        const initialSnapshot =
            resetOptions?.restoreInitialState === true
                ? (conversationHistory.value[0]?.previous_state ?? previousStateSnapshot.value)
                : null

        hasNonTurnAppliedSnapshot = false
        conversationHistory.value = []
        previousStateSnapshot.value = null
        activeOutlierCardId.value = null
        lastAppliedExplanation.value = null
        lastAppliedLocale.value = null
        lastAppliedDir.value = null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        prompt.value = ''
        lastSubmittedPrompt = ''
        lastProposalMergeMode = null
        queryStatus.value = 'idle'

        if (initialSnapshot !== null) {
            restoreSnapshot(initialSnapshot)
        }
    }

    async function requestAiSummary(
        focusPrompt?: string,
        requestOptions?: { responseLocale?: string | null | undefined },
    ): Promise<AiSummaryResponse | null> {
        const endpoint = options.endpoints.value.ai_summarize
        if (!canSummarize.value || !endpoint) {
            return null
        }

        abortSummaryRequest()
        const seq = summarySeq
        const controller = new AbortController()
        summaryController = controller

        summaryStatus.value = 'loading'
        summaryError.value = null
        summaryErrorDetail.value = null

        const trimmedFocus = focusPrompt?.trim()
        const trimmedLocale =
            canMultiLanguage.value && typeof requestOptions?.responseLocale === 'string'
                ? requestOptions.responseLocale.trim()
                : ''
        const body: AiSummaryRequestPayload = {
            state: toNonPaginatedQueryState(options.queryState.value),
            ...(trimmedFocus ? { prompt: trimmedFocus } : {}),
            ...(trimmedLocale !== '' ? { response_locale: trimmedLocale } : {}),
        }

        try {
            const response = await options.httpClient.request<AiSummaryResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== summarySeq || controller.signal.aborted) {
                return null
            }

            summaryController = null
            summary.value = response.data
            summaryError.value = null
            summaryErrorDetail.value = null
            summaryStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== summarySeq || controller.signal.aborted) {
                return null
            }

            summaryController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            summaryError.value = primaryMessage
            summaryErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            summaryStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function clearAiSummary(): void {
        abortSummaryRequest()
        summary.value = null
        summaryError.value = null
        summaryErrorDetail.value = null
        summaryStatus.value = 'idle'
    }

    async function requestAiImportAssist(
        importToken: string,
    ): Promise<AiImportAssistResponse | null> {
        const endpoint = options.endpoints.value.ai_import_assist
        const trimmedToken = importToken.trim()
        if (!canImportAssist.value || !endpoint || trimmedToken === '') {
            return null
        }

        abortImportRequest()
        const seq = importSeq
        const controller = new AbortController()
        importController = controller

        importAssistStatus.value = 'loading'
        importAssistError.value = null
        importAssistErrorDetail.value = null

        const body: AiImportAssistRequestPayload = {
            import_token: trimmedToken,
        }

        try {
            const response = await options.httpClient.request<AiImportAssistResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== importSeq || controller.signal.aborted) {
                return null
            }

            importController = null
            importAssist.value = response.data
            importAssistError.value = null
            importAssistErrorDetail.value = null
            importAssistStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== importSeq || controller.signal.aborted) {
                return null
            }

            importController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            importAssistError.value = primaryMessage
            importAssistErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            importAssistStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function applyAiImportSuggestions(minConfidence = 0.8): Record<string, string> {
        const mergedMapping: Record<string, string> = {
            ...(options.getImportMapping?.() ?? {}),
        }
        const current = importAssist.value
        if (!current) {
            return mergedMapping
        }

        for (const suggestion of current.suggestions) {
            if (
                suggestion.suggested_header !== null &&
                suggestion.suggested_header !== '' &&
                suggestion.confidence >= minConfidence
            ) {
                mergedMapping[suggestion.column_key] = suggestion.suggested_header
            }
        }

        options.setImportMapping?.(mergedMapping)
        return mergedMapping
    }

    function setSavedViewPrompt(value: string): void {
        savedViewPrompt.value = value
    }

    async function submitAiSavedView(
        rawPrompt: string,
    ): Promise<AiSavedViewProposalResponse | null> {
        savedViewPrompt.value = rawPrompt
        const trimmed = rawPrompt.trim()
        const endpoint = options.endpoints.value.ai_saved_views
        if (trimmed === '' || !canSavedViews.value || !endpoint) {
            return null
        }

        abortSavedViewRequest()
        const seq = savedViewSeq
        const controller = new AbortController()
        savedViewController = controller

        savedViewStatus.value = 'loading'
        savedViewError.value = null
        savedViewErrorDetail.value = null
        excludedSavedViewChipKeys.value = new Set()

        const currentViewState = cloneSavedViewState(
            options.getCurrentViewState
                ? options.getCurrentViewState()
                : buildFallbackViewState(options.queryState.value),
        )
        const activeViewId = options.getActiveViewId
            ? options.getActiveViewId()
            : (options.queryState.value.view ?? null)
        const allViews = options.getViews?.() ?? []
        const clientViews: AiSavedViewClientViewSummary[] | undefined =
            options.schema.value.preference_driver === 'client'
                ? allViews
                      .filter((view) => !view.is_preset)
                      .slice(0, 50)
                      .map((view) => ({
                          id: view.id,
                          name: view.name,
                          group: view.group,
                      }))
                : undefined

        const body: AiSavedViewRequestPayload = {
            prompt: trimmed,
            active_view_id: activeViewId,
            state: {
                ...toNonPaginatedQueryState(options.queryState.value),
                per_page: options.queryState.value.per_page,
            },
            ...(currentViewState.columns !== undefined
                ? { ui_state: { columns: cloneSavedViewColumns(currentViewState.columns) } }
                : {}),
            ...(clientViews !== undefined ? { client_views: clientViews } : {}),
        }

        try {
            const response = await options.httpClient.request<AiSavedViewProposalResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== savedViewSeq || controller.signal.aborted) {
                return null
            }

            savedViewController = null
            const data = response.data
            const sourceViewId = data.target_view_id ?? data.duplicate_source_view_id
            const matchedView = sourceViewId
                ? (options.getViews?.() ?? []).find((view) => view.id === sourceViewId)
                : undefined

            savedViewBaseStateSnapshot = matchedView
                ? cloneSavedViewState(matchedView.state)
                : currentViewState
            savedViewProposal.value = data
            savedViewDraft.value = {
                name: data.name,
                group: data.group ?? '',
                is_default: data.is_default,
                is_pinned: data.is_pinned,
                is_shared: data.permissions.can_share ? data.is_shared : false,
                is_locked:
                    data.permissions.can_share && data.permissions.can_lock && data.is_shared
                        ? data.is_locked
                        : false,
                apply_after_save: true,
            }
            excludedSavedViewChipKeys.value = new Set()
            savedViewError.value = null
            savedViewErrorDetail.value = null
            savedViewStatus.value = 'proposal'
            return data
        } catch (err) {
            if (isAbortError(err) || seq !== savedViewSeq || controller.signal.aborted) {
                return null
            }

            savedViewController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            savedViewProposal.value = null
            savedViewDraft.value = null
            savedViewBaseStateSnapshot = null
            savedViewError.value = primaryMessage
            savedViewErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            savedViewStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function updateSavedViewDraft(patch: Partial<AiSavedViewDraft>): void {
        const current = savedViewDraft.value
        if (!current) {
            return
        }
        const canShare = savedViewProposal.value?.permissions.can_share ?? true
        const canLock = savedViewProposal.value?.permissions.can_lock ?? true
        const nextIsShared = canShare
            ? (patch.is_shared !== undefined ? patch.is_shared : current.is_shared)
            : false
        const rawIsLocked = canLock
            ? (patch.is_locked !== undefined ? patch.is_locked : current.is_locked)
            : false

        savedViewDraft.value = {
            ...current,
            ...patch,
            is_shared: nextIsShared,
            is_locked: nextIsShared ? rawIsLocked : false,
        }
    }

    function toggleSavedViewProposalChip(chipKey: string): void {
        const next = new Set(excludedSavedViewChipKeys.value)
        if (next.has(chipKey)) {
            next.delete(chipKey)
        } else {
            next.add(chipKey)
        }
        excludedSavedViewChipKeys.value = next
    }

    async function confirmAiSavedView(): Promise<SavedViewSchema | null> {
        const currentProposal = savedViewProposal.value
        const currentDraft = savedViewDraft.value
        if (!currentProposal || !currentDraft) {
            return null
        }

        const trimmedName = currentDraft.name.trim()
        if (trimmedName === '') {
            savedViewError.value = 'Please enter a view name.'
            savedViewErrorDetail.value = null
            return null
        }

        const finalState = buildEffectiveSavedViewState(
            currentProposal,
            savedViewBaseStateSnapshot ?? currentProposal.proposed_state,
            excludedSavedViewChipKeys.value,
        )
        const trimmedGroup = currentDraft.group.trim()
        const canShare = currentProposal.permissions.can_share
        const canLock = canShare && currentProposal.permissions.can_lock
        const input: SaveViewInput | UpdateViewInput = {
            name: trimmedName,
            group: trimmedGroup !== '' ? trimmedGroup : null,
            is_default: currentDraft.is_default,
            is_pinned: currentDraft.is_pinned,
            ...(canShare
                ? {
                      is_shared: currentDraft.is_shared,
                      is_locked: canLock && currentDraft.is_shared && currentDraft.is_locked,
                  }
                : {}),
            state: finalState,
        }

        savedViewStatus.value = 'saving'
        savedViewError.value = null
        savedViewErrorDetail.value = null

        try {
            const saved =
                currentProposal.operation === 'update' && currentProposal.target_view_id !== null
                    ? await (options.updateView?.(
                          currentProposal.target_view_id,
                          input as UpdateViewInput,
                      ) ?? Promise.resolve(null))
                    : await (options.saveView?.(input as SaveViewInput) ?? Promise.resolve(null))

            if (!saved) {
                savedViewError.value =
                    options.getViewError?.() ??
                    translate(options.schema.value, options.pluginTranslator, 'errors.generic')
                savedViewStatus.value = 'proposal'
                return null
            }

            if (currentDraft.apply_after_save) {
                options.applyView?.(saved.id)
            }

            lastSavedView.value = saved
            savedViewProposal.value = null
            savedViewDraft.value = null
            excludedSavedViewChipKeys.value = new Set()
            savedViewBaseStateSnapshot = null
            savedViewError.value = null
            savedViewErrorDetail.value = null
            savedViewStatus.value = 'saved'
            return saved
        } catch (err) {
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            savedViewError.value = primaryMessage
            savedViewErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            savedViewStatus.value = 'proposal'
            options.onError?.(errObj)
            return null
        }
    }

    function discardAiSavedViewProposal(): void {
        abortSavedViewRequest()
        savedViewProposal.value = null
        savedViewDraft.value = null
        excludedSavedViewChipKeys.value = new Set()
        savedViewBaseStateSnapshot = null
        savedViewError.value = null
        savedViewErrorDetail.value = null
        savedViewStatus.value = 'idle'
    }

    function setQuickCreateSnippet(value: string): void {
        quickCreateSnippet.value = value
    }

    function buildSanitizedExistingQuickCreateValues(): Record<string, unknown> {
        const fields = options.schema.value.quick_create?.fields ?? []
        const rawExisting = options.getQuickCreateValues?.() ?? {}
        return extractNonDefaultQuickCreateValues(fields, rawExisting)
    }

    async function submitAiQuickCreate(
        rawSnippet: string,
        requestOptions?: { mergeMode?: AiQuickCreateMergeMode | undefined },
    ): Promise<AiQuickCreateProposalResponse | null> {
        quickCreateSnippet.value = rawSnippet
        const trimmed = rawSnippet.trim()
        const endpoint = options.endpoints.value.ai_quick_create
        if (trimmed === '' || !canQuickCreatePrefill.value || !endpoint) {
            return null
        }

        abortQuickCreateRequest()
        const seq = quickCreateSeq
        const controller = new AbortController()
        quickCreateController = controller

        const mergeMode: AiQuickCreateMergeMode = requestOptions?.mergeMode ?? 'fill_empty'

        quickCreateStatus.value = 'loading'
        quickCreateError.value = null
        quickCreateErrorDetail.value = null

        const body: AiQuickCreateRequestPayload = {
            snippet: trimmed,
            existing_values: buildSanitizedExistingQuickCreateValues(),
            merge_mode: mergeMode,
        }

        try {
            const response = await options.httpClient.request<AiQuickCreateProposalResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== quickCreateSeq || controller.signal.aborted) {
                return null
            }

            quickCreateController = null

            const priorValues = cloneRecordValues(options.getQuickCreateValues?.() ?? {})
            const priorErrors = cloneErrorsMap(options.getQuickCreateErrors?.() ?? {})
            quickCreatePreviousSnapshot.value = {
                values: priorValues,
                errors: priorErrors,
            }

            const sanitizedValues = cloneRecordValues(response.data.values ?? {})
            const mergedErrors = buildMergedQuickCreateErrors(priorErrors, response.data)

            quickCreateProposal.value = response.data
            quickCreateFilledFields.value = buildQuickCreateHighlightMap(response.data)
            quickCreateError.value = null
            quickCreateErrorDetail.value = null
            quickCreateStatus.value = 'ready'

            options.applyQuickCreatePrefill?.(sanitizedValues, mergedErrors)

            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== quickCreateSeq || controller.signal.aborted) {
                return null
            }

            quickCreateController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            quickCreateError.value = primaryMessage
            quickCreateErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            quickCreateStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function clearQuickCreateFieldHighlight(fieldName: string): void {
        if (!(fieldName in quickCreateFilledFields.value)) {
            return
        }
        const next = { ...quickCreateFilledFields.value }
        delete next[fieldName]
        quickCreateFilledFields.value = next
    }

    function undoQuickCreatePrefill(): void {
        const snapshot = quickCreatePreviousSnapshot.value
        if (!snapshot) {
            return
        }

        quickCreatePreviousSnapshot.value = null
        quickCreateProposal.value = null
        quickCreateFilledFields.value = {}
        quickCreateError.value = null
        quickCreateErrorDetail.value = null
        quickCreateStatus.value = 'idle'

        options.applyQuickCreatePrefill?.(
            cloneRecordValues(snapshot.values),
            cloneErrorsMap(snapshot.errors),
        )
    }

    function dismissQuickCreatePrefill(): void {
        abortQuickCreateRequest()
        quickCreatePreviousSnapshot.value = null
        quickCreateProposal.value = null
        quickCreateFilledFields.value = {}
        quickCreateError.value = null
        quickCreateErrorDetail.value = null
        quickCreateStatus.value = 'idle'
    }

    async function requestOutlierInvestigation(
        rawPrompt?: string | null,
    ): Promise<AiOutlierInvestigationResponse | null> {
        const endpoint = options.endpoints.value.ai_investigate
        if (!canInvestigateOutliers.value || !endpoint) {
            return null
        }

        abortOutlierRequest()
        const seq = outlierSeq
        const controller = new AbortController()
        outlierController = controller

        outlierStatus.value = 'loading'
        outlierError.value = null
        outlierErrorDetail.value = null

        const trimmed = typeof rawPrompt === 'string' ? rawPrompt.trim() : ''
        const body: AiOutlierInvestigationRequestPayload = {
            state: toNonPaginatedQueryState(options.queryState.value),
            prompt: trimmed === '' ? null : trimmed,
        }

        try {
            const response = await options.httpClient.request<AiOutlierInvestigationResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== outlierSeq || controller.signal.aborted) {
                return null
            }

            outlierController = null
            outlierInvestigation.value = response.data
            outlierError.value = null
            outlierErrorDetail.value = null
            activeOutlierCardId.value = null
            outlierStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== outlierSeq || controller.signal.aborted) {
                return null
            }

            outlierController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            outlierError.value = primaryMessage
            outlierErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            outlierStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    function applyOutlierCard(card: AiOutlierInvestigationCard): void {
        const snapshot = cloneQueryState(options.queryState.value)
        const nextPatch = buildAppliedPatch(
            card.patch,
            snapshot,
            new Set(),
            'merge',
            options.schema.value,
        )

        hasNonTurnAppliedSnapshot = true
        previousStateSnapshot.value = snapshot
        activeOutlierCardId.value = card.id
        lastAppliedExplanation.value = card.title
        lastAppliedLocale.value = null
        lastAppliedDir.value = null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'applied'

        options.applyQueryState(nextPatch)
    }

    function clearOutlierInvestigation(): void {
        abortOutlierRequest()
        outlierInvestigation.value = null
        outlierError.value = null
        outlierErrorDetail.value = null
        outlierStatus.value = 'idle'
        activeOutlierCardId.value = null
    }

    function setWhatIfPrompt(value: string): void {
        whatIfPrompt.value = value
    }

    async function executeWhatIfRequest(
        body: AiWhatIfRequestPayload,
    ): Promise<AiWhatIfSimulationResponse | null> {
        const endpoint = options.endpoints.value.ai_what_if
        if (!canWhatIfSimulation.value || !endpoint) {
            return null
        }

        abortWhatIfRequest()
        const seq = whatIfSeq
        const controller = new AbortController()
        whatIfController = controller

        whatIfStatus.value = 'loading'
        whatIfError.value = null
        whatIfErrorDetail.value = null

        try {
            const response = await options.httpClient.request<AiWhatIfSimulationResponse>({
                url: endpoint,
                method: 'POST',
                body,
                signal: controller.signal,
            })

            if (seq !== whatIfSeq || controller.signal.aborted) {
                return null
            }

            whatIfController = null
            whatIfResult.value = response.data
            whatIfError.value = null
            whatIfErrorDetail.value = null
            whatIfStatus.value = 'ready'
            return response.data
        } catch (err) {
            if (isAbortError(err) || seq !== whatIfSeq || controller.signal.aborted) {
                return null
            }

            whatIfController = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            const primaryMessage = formatAiError(err)
            whatIfError.value = primaryMessage
            whatIfErrorDetail.value = formatAiErrorDetail(err, primaryMessage)
            whatIfStatus.value = 'error'
            options.onError?.(errObj)
            return null
        }
    }

    async function submitWhatIfSimulation(
        rawPrompt?: string,
    ): Promise<AiWhatIfSimulationResponse | null> {
        if (rawPrompt !== undefined) {
            whatIfPrompt.value = rawPrompt
        }
        const trimmed = whatIfPrompt.value.trim()
        if (trimmed === '' || !canWhatIfSimulation.value || !options.endpoints.value.ai_what_if) {
            return null
        }

        return executeWhatIfRequest({
            prompt: trimmed,
            state: toNonPaginatedQueryState(options.queryState.value),
        })
    }

    async function recalculateWhatIfSimulation(
        override: AiWhatIfSpecOverride,
    ): Promise<AiWhatIfSimulationResponse | null> {
        if (!canWhatIfSimulation.value || !options.endpoints.value.ai_what_if) {
            return null
        }

        return executeWhatIfRequest({
            state: toNonPaginatedQueryState(options.queryState.value),
            spec_override: override,
        })
    }

    function applyWhatIfScopeToView(): boolean {
        const result = whatIfResult.value
        if (!result || !result.handoffs.filter_view.available) {
            return false
        }

        const currentState = options.queryState.value
        const snapshot = cloneQueryState(currentState)
        const mergeMode: 'merge' | 'replace' =
            result.spec.scope_application === 'full_table' ? 'replace' : 'merge'

        const appliedPatch = buildAppliedPatch(
            result.spec.scope_patch,
            snapshot,
            new Set<string>(),
            mergeMode,
            options.schema.value,
        )

        hasNonTurnAppliedSnapshot = true
        previousStateSnapshot.value = snapshot
        activeOutlierCardId.value = null
        lastAppliedExplanation.value =
            result.explanation.trim() !== ''
                ? result.explanation
                : result.scenario_label.trim() !== ''
                  ? result.scenario_label
                  : null
        lastAppliedLocale.value = null
        lastAppliedDir.value = null
        proposal.value = null
        excludedChipKeys.value = new Set()
        queryError.value = null
        queryErrorDetail.value = null
        queryStatus.value = 'applied'

        options.applyQueryState(appliedPatch)
        return true
    }

    function clearWhatIfSimulation(): void {
        abortWhatIfRequest()
        whatIfResult.value = null
        whatIfError.value = null
        whatIfErrorDetail.value = null
        whatIfStatus.value = 'idle'
    }

    function cancelAiRequests(): void {
        abortQueryRequest()
        abortSummaryRequest()
        abortImportRequest()
        abortSavedViewRequest()
        abortQuickCreateRequest()
        abortOutlierRequest()
        abortWhatIfRequest()

        if (queryStatus.value === 'loading') {
            queryStatus.value =
                proposal.value !== null
                    ? 'proposal'
                    : previousStateSnapshot.value !== null
                      ? 'applied'
                      : 'idle'
        }
        if (summaryStatus.value === 'loading') {
            summaryStatus.value = summary.value !== null ? 'ready' : 'idle'
        }
        if (importAssistStatus.value === 'loading') {
            importAssistStatus.value = importAssist.value !== null ? 'ready' : 'idle'
        }
        if (savedViewStatus.value === 'loading') {
            savedViewStatus.value = savedViewProposal.value !== null ? 'proposal' : 'idle'
        }
        if (quickCreateStatus.value === 'loading') {
            quickCreateStatus.value = quickCreateProposal.value !== null ? 'ready' : 'idle'
        }
        if (outlierStatus.value === 'loading') {
            outlierStatus.value = outlierInvestigation.value !== null ? 'ready' : 'idle'
        }
        if (whatIfStatus.value === 'loading') {
            whatIfStatus.value = whatIfResult.value !== null ? 'ready' : 'idle'
        }
    }

    onScopeDispose(() => {
        cancelAiRequests()
    })

    return {
        canQuery,
        canSummarize,
        canImportAssist,
        canSavedViews,
        canQuickCreatePrefill,
        canExportPrefill,
        canSchedulePrefill,
        canAlertPrefill,
        canViewNavigation,
        canMultiTurn,
        maxTurns,
        canMultiLanguage,
        canInvestigateOutliers,
        canWhatIfSimulation,
        queryStatus: queryStatus as Readonly<Ref<AiQueryStatus>>,
        prompt: prompt as Readonly<Ref<string>>,
        proposal: proposal as Readonly<Ref<AiQueryProposalResponse | null>>,
        excludedChipKeys: excludedChipKeys as Readonly<Ref<ReadonlySet<string>>>,
        previousStateSnapshot: previousStateSnapshot as Readonly<Ref<TableQueryState | null>>,
        lastAppliedExplanation: lastAppliedExplanation as Readonly<Ref<string | null>>,
        conversationHistory:
            conversationHistory as Readonly<Ref<readonly AiConversationTurnEntry[]>>,
        turnCount,
        lastAppliedLocale: lastAppliedLocale as Readonly<Ref<string | null>>,
        lastAppliedDir: lastAppliedDir as Readonly<Ref<'ltr' | 'rtl' | null>>,
        queryError: queryError as Readonly<Ref<string | null>>,
        queryErrorDetail: queryErrorDetail as Readonly<Ref<string | null>>,
        pendingExportPrefill: pendingExportPrefill as Readonly<Ref<AiExportPrefill | null>>,
        pendingSchedulePrefill: pendingSchedulePrefill as Readonly<Ref<AiSchedulePrefill | null>>,
        pendingAlertPrefill: pendingAlertPrefill as Readonly<Ref<AiAlertPrefill | null>>,
        summaryStatus: summaryStatus as Readonly<Ref<AiAsyncStatus>>,
        summary: summary as Readonly<Ref<AiSummaryResponse | null>>,
        summaryError: summaryError as Readonly<Ref<string | null>>,
        summaryErrorDetail: summaryErrorDetail as Readonly<Ref<string | null>>,
        importAssistStatus: importAssistStatus as Readonly<Ref<AiAsyncStatus>>,
        importAssist: importAssist as Readonly<Ref<AiImportAssistResponse | null>>,
        importAssistError: importAssistError as Readonly<Ref<string | null>>,
        importAssistErrorDetail: importAssistErrorDetail as Readonly<Ref<string | null>>,
        savedViewStatus: savedViewStatus as Readonly<Ref<AiSavedViewStatus>>,
        savedViewPrompt: savedViewPrompt as Readonly<Ref<string>>,
        savedViewProposal: savedViewProposal as Readonly<Ref<AiSavedViewProposalResponse | null>>,
        savedViewDraft: savedViewDraft as Readonly<Ref<AiSavedViewDraft | null>>,
        excludedSavedViewChipKeys: excludedSavedViewChipKeys as Readonly<Ref<ReadonlySet<string>>>,
        savedViewError: savedViewError as Readonly<Ref<string | null>>,
        savedViewErrorDetail: savedViewErrorDetail as Readonly<Ref<string | null>>,
        lastSavedView: lastSavedView as Readonly<Ref<SavedViewSchema | null>>,
        quickCreateStatus: quickCreateStatus as Readonly<Ref<AiAsyncStatus>>,
        quickCreateSnippet: quickCreateSnippet as Readonly<Ref<string>>,
        quickCreateProposal: quickCreateProposal as Readonly<Ref<AiQuickCreateProposalResponse | null>>,
        quickCreateFilledFields: quickCreateFilledFields as Readonly<
            Ref<Readonly<Record<string, AiQuickCreateFieldMeta>>>
        >,
        quickCreateMissingFields,
        quickCreateError: quickCreateError as Readonly<Ref<string | null>>,
        quickCreateErrorDetail: quickCreateErrorDetail as Readonly<Ref<string | null>>,
        canUndoQuickCreatePrefill,
        outlierStatus: outlierStatus as Readonly<Ref<AiAsyncStatus>>,
        outlierInvestigation: outlierInvestigation as Readonly<Ref<AiOutlierInvestigationResponse | null>>,
        outlierError: outlierError as Readonly<Ref<string | null>>,
        outlierErrorDetail: outlierErrorDetail as Readonly<Ref<string | null>>,
        activeOutlierCardId: activeOutlierCardId as Readonly<Ref<string | null>>,
        whatIfStatus: whatIfStatus as Readonly<Ref<AiAsyncStatus>>,
        whatIfPrompt: whatIfPrompt as Readonly<Ref<string>>,
        whatIfResult: whatIfResult as Readonly<Ref<AiWhatIfSimulationResponse | null>>,
        whatIfError: whatIfError as Readonly<Ref<string | null>>,
        whatIfErrorDetail: whatIfErrorDetail as Readonly<Ref<string | null>>,
        setPrompt,
        submitAiQuery,
        toggleProposalChip,
        applyAiProposal,
        applyAiProposalAndStagePrefill,
        clearPendingPrefill,
        discardAiProposal,
        undoLastAiQuery,
        stepBackToTurn,
        resetConversation,
        requestAiSummary,
        clearAiSummary,
        requestAiImportAssist,
        applyAiImportSuggestions,
        setSavedViewPrompt,
        submitAiSavedView,
        updateSavedViewDraft,
        toggleSavedViewProposalChip,
        confirmAiSavedView,
        discardAiSavedViewProposal,
        setQuickCreateSnippet,
        submitAiQuickCreate,
        clearQuickCreateFieldHighlight,
        undoQuickCreatePrefill,
        dismissQuickCreatePrefill,
        requestOutlierInvestigation,
        applyOutlierCard,
        clearOutlierInvestigation,
        setWhatIfPrompt,
        submitWhatIfSimulation,
        recalculateWhatIfSimulation,
        applyWhatIfScopeToView,
        clearWhatIfSimulation,
        cancelAiRequests,
    }
}

export {
    buildProposalChipKey,
    countExtractedQuickCreateFields,
    extractNonDefaultQuickCreateValues,
}
