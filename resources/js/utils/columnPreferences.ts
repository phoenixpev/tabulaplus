import type {
    ConditionalFormattingConfigSchema,
    FormattingFieldSchema,
    TableDensity,
    TableSchema,
    WrapMode,
} from '../types/schema'
import type {
    ColumnPinningPreference,
    ConditionalFormattingConditionGroup,
    ConditionalFormattingConditionLeaf,
    ConditionalFormattingRule,
    TableInitialPayload,
} from '../types/wire'
import { isPlainRecord } from './guards'
import { parseNumericPx } from './layout'

export type ColumnVisibilityMap = Record<string, boolean>
export type ColumnOrderList = string[]
export interface ColumnPinningPositions {
    start: string[]
    end: string[]
}
export type ColumnSizingMap = Record<string, number>

export interface StoredPreferencesEnvelope {
    density?: TableDensity | undefined
    per_page?: number | undefined
    wrap_mode?: WrapMode | undefined
    formatting_rules?: ConditionalFormattingRule[] | undefined
    columns?:
        | {
              visible?: string[] | undefined
              order?: string[] | undefined
              pinned?:
                  | {
                        left?: string[] | undefined
                        right?: string[] | undefined
                    }
                  | undefined
              widths?: Record<string, number> | undefined
              wrap_modes?: Record<string, WrapMode> | undefined
          }
        | undefined
}

const FORBIDDEN_PROTOTYPE_KEYS = new Set(['__proto__', 'constructor', 'prototype'])

function hasForbiddenPrototypeKey(value: unknown, depth = 0): boolean {
    if (depth > 20 || value === null || typeof value !== 'object') {
        return false
    }
    if (Array.isArray(value)) {
        return value.some((item) => hasForbiddenPrototypeKey(item, depth + 1))
    }
    for (const key of Object.getOwnPropertyNames(value)) {
        if (FORBIDDEN_PROTOTYPE_KEYS.has(key)) {
            return true
        }
        const entry = (value as Record<string, unknown>)[key]
        if (hasForbiddenPrototypeKey(entry, depth + 1)) {
            return true
        }
    }
    return false
}

function sanitizeStoredFormattingRules(raw: unknown): ConditionalFormattingRule[] | undefined {
    if (!Array.isArray(raw)) {
        return undefined
    }
    const rules: ConditionalFormattingRule[] = []
    for (const entry of raw) {
        if (rules.length >= 50) {
            break
        }
        if (
            !isPlainRecord(entry) ||
            hasForbiddenPrototypeKey(entry) ||
            typeof entry['id'] !== 'string' ||
            entry['id'].trim() === '' ||
            typeof entry['name'] !== 'string' ||
            entry['name'].trim() === '' ||
            (entry['scope'] !== 'cell' && entry['scope'] !== 'row') ||
            !isPlainRecord(entry['condition']) ||
            !isPlainRecord(entry['style'])
        ) {
            continue
        }
        const cloned = JSON.parse(JSON.stringify(entry)) as ConditionalFormattingRule
        rules.push({
            ...cloned,
            enabled: Boolean(cloned.enabled),
            priority:
                typeof cloned.priority === 'number' && Number.isFinite(cloned.priority)
                    ? cloned.priority
                    : rules.length,
            target_column:
                cloned.scope === 'row'
                    ? null
                    : typeof cloned.target_column === 'string' && cloned.target_column !== ''
                      ? cloned.target_column
                      : null,
        })
    }
    return rules
}

export const VALID_DENSITIES = new Set<string>(['compact', 'comfortable', 'spacious'])
export const VALID_WRAP_MODES = new Set<string>(['truncate', 'wrap', 'nowrap'])
const DANGEROUS_PROPERTY_KEYS = new Set<string>(['__proto__', 'constructor', 'prototype'])

/** Returns true when a key is safe against prototype pollution. */
export function isSafePreferenceKey(key: string): boolean {
    return key !== '' && !DANGEROUS_PROPERTY_KEYS.has(key)
}

/** Sanitizes a per-column wrap mode record against prototype-pollution keys, allowed column keys, and valid WrapMode values. */
export function sanitizeWrapModes(
    raw: unknown,
    allowedKeys?: ReadonlySet<string>,
): Record<string, WrapMode> {
    if (!isPlainRecord(raw)) {
        return {}
    }
    const result: Record<string, WrapMode> = {}
    for (const [key, value] of Object.entries(raw)) {
        if (!isSafePreferenceKey(key)) {
            continue
        }
        if (allowedKeys !== undefined && !allowedKeys.has(key)) {
            continue
        }
        if (typeof value === 'string' && VALID_WRAP_MODES.has(value)) {
            result[key] = value as WrapMode
        }
    }
    return result
}

/** Converts an unknown value into a deduplicated array of non-empty strings. */
export function toStringArray(value: unknown): string[] {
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

function isStoredFormattingRuleCandidate(entry: unknown): entry is ConditionalFormattingRule {
    if (!isPlainRecord(entry) || hasForbiddenPrototypeKey(entry)) {
        return false
    }
    if (
        typeof entry['id'] !== 'string' ||
        entry['id'] === '' ||
        typeof entry['name'] !== 'string' ||
        entry['name'].trim() === '' ||
        typeof entry['enabled'] !== 'boolean' ||
        typeof entry['priority'] !== 'number' ||
        !Number.isFinite(entry['priority']) ||
        (entry['scope'] !== 'cell' && entry['scope'] !== 'row')
    ) {
        return false
    }
    if (entry['scope'] === 'cell' && (typeof entry['target_column'] !== 'string' || entry['target_column'] === '')) {
        return false
    }
    if (!isPlainRecord(entry['condition']) || !Array.isArray(entry['condition']['rules'])) {
        return false
    }
    if (!isPlainRecord(entry['style'])) {
        return false
    }
    return true
}

function isValidConditionGroupForConfig(
    group: unknown,
    fieldsByKey: ReadonlyMap<string, FormattingFieldSchema>,
    config: ConditionalFormattingConfigSchema,
    depth: number,
    predicateCounter: { count: number },
): boolean {
    if (depth > config.max_condition_depth || !isPlainRecord(group) || !Array.isArray(group['rules'])) {
        return false
    }
    const rules = group['rules'] as unknown[]
    if (rules.length === 0) {
        return false
    }
    for (const child of rules) {
        if (!isPlainRecord(child)) {
            return false
        }
        if (Array.isArray(child['rules'])) {
            if (
                !isValidConditionGroupForConfig(
                    child as unknown as ConditionalFormattingConditionGroup,
                    fieldsByKey,
                    config,
                    depth + 1,
                    predicateCounter,
                )
            ) {
                return false
            }
            continue
        }
        predicateCounter.count += 1
        if (predicateCounter.count > config.max_predicates_per_rule) {
            return false
        }
        const leaf = child as unknown as ConditionalFormattingConditionLeaf
        if (typeof leaf.field !== 'string' || typeof leaf.operator !== 'string') {
            return false
        }
        const fieldSchema = fieldsByKey.get(leaf.field)
        if (!fieldSchema) {
            return false
        }
        if (leaf.value_type === 'column') {
            if (
                !config.allow_column_comparison ||
                typeof leaf.compare_column !== 'string' ||
                !fieldsByKey.has(leaf.compare_column) ||
                !fieldSchema.column_compare_operators.includes(leaf.operator)
            ) {
                return false
            }
        } else if (!fieldSchema.operators.includes(leaf.operator)) {
            return false
        }
    }
    return true
}

/** Reconciles conditional formatting rules against schema fields, scopes, and guardrails. */
export function reconcileFormattingRules(
    rawRules: readonly ConditionalFormattingRule[] | undefined,
    schema: TableSchema,
): ConditionalFormattingRule[] {
    if (schema.capabilities.conditional_formatting !== true) {
        return []
    }
    const config = schema.conditional_formatting
    if (!config || !Array.isArray(rawRules) || rawRules.length === 0) {
        return []
    }
    const fieldsByKey = new Map(config.fields.map((field) => [field.key, field]))
    const sorted = rawRules
        .map((rule, index) => ({ rule, index }))
        .filter(({ rule }) => isStoredFormattingRuleCandidate(rule))
        .sort((a, b) => a.rule.priority - b.rule.priority || a.index - b.index)

    const valid: ConditionalFormattingRule[] = []
    for (const { rule } of sorted) {
        if (rule.scope === 'cell') {
            if (!config.allow_cell_scope || !rule.target_column || !fieldsByKey.has(rule.target_column)) {
                continue
            }
        } else if (!config.allow_row_scope) {
            continue
        }

        const counter = { count: 0 }
        if (!isValidConditionGroupForConfig(rule.condition, fieldsByKey, config, 0, counter)) {
            continue
        }

        valid.push({
            ...rule,
            target_column: rule.scope === 'row' ? null : rule.target_column,
            priority: valid.length,
        })

        if (valid.length >= config.max_rules) {
            break
        }
    }
    return valid
}

/** Parses and validates a serialized localStorage preferences JSON string. */
export function parseStoredPreferences(raw: string): StoredPreferencesEnvelope | null {
    try {
        const parsed: unknown = JSON.parse(raw)
        if (!isPlainRecord(parsed)) {
            return null
        }

        const columnsRaw = isPlainRecord(parsed['columns']) ? parsed['columns'] : parsed
        const pinnedRaw = isPlainRecord(columnsRaw['pinned']) ? columnsRaw['pinned'] : undefined
        const widthsRaw = isPlainRecord(columnsRaw['widths']) ? columnsRaw['widths'] : undefined

        const widths: Record<string, number> = {}
        if (widthsRaw) {
            for (const [k, v] of Object.entries(widthsRaw)) {
                if (isSafePreferenceKey(k) && typeof v === 'number' && Number.isFinite(v) && v > 0) {
                    widths[k] = v
                }
            }
        }
        const wrapModes = sanitizeWrapModes(columnsRaw['wrap_modes'])

        const rawDensity = parsed['density']
        const rawWrap = parsed['wrap_mode'] ?? columnsRaw['wrap_mode']
        const rawPerPage = parsed['per_page']
        const formattingRules = sanitizeStoredFormattingRules(parsed['formatting_rules'])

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
            ...(formattingRules !== undefined ? { formatting_rules: formattingRules } : {}),
            columns: {
                visible: toStringArray(columnsRaw['visible']),
                order: toStringArray(columnsRaw['order']),
                pinned: {
                    left: pinnedRaw ? toStringArray(pinnedRaw['left']) : [],
                    right: pinnedRaw ? toStringArray(pinnedRaw['right']) : [],
                },
                widths,
                ...(Object.keys(wrapModes).length > 0 ? { wrap_modes: wrapModes } : {}),
            },
        }
    } catch {
        return null
    }
}

/** Resolves the default wrap mode from column schema hints, defaulting to 'truncate'. */
export function resolveDefaultWrapMode(schema: TableSchema): WrapMode {
    for (const col of schema.columns) {
        if (col.wrap && VALID_WRAP_MODES.has(col.wrap)) {
            return col.wrap
        }
    }
    return 'truncate'
}

/** Builds clean default visibility, order, pinning, sizing, density, wrap, and perPage state from schema. */
export function buildSchemaDefaultColumnState(schema: TableSchema): {
    visibility: ColumnVisibilityMap
    order: ColumnOrderList
    pinning: ColumnPinningPositions
    sizing: ColumnSizingMap
    density: TableDensity
    wrapMode: WrapMode
    wrapModes: Record<string, WrapMode>
    perPage: number
} {
    const visibility: ColumnVisibilityMap = {}
    const order: ColumnOrderList = []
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
        wrapModes: {} as Record<string, WrapMode>,
        perPage: schema.default_per_page,
    }
}

/** Reconciles stored/server preferences against the current schema while preserving newly added columns. */
export function reconcileColumnPreferences(
    stored: StoredPreferencesEnvelope,
    schema: TableSchema,
): {
    visibility: ColumnVisibilityMap
    order: ColumnOrderList
    pinning: ColumnPinningPositions
    sizing: ColumnSizingMap
    density: TableDensity
    wrapMode: WrapMode
    wrapModes: Record<string, WrapMode>
    perPage: number | null
    formattingRules: ConditionalFormattingRule[]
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

    const visibility: ColumnVisibilityMap = {}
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

    const sizing: ColumnSizingMap = {}
    for (const [key, width] of Object.entries(stored.columns?.widths ?? {})) {
        const col = colMap.get(key)
        if (!col || !Number.isFinite(width) || width <= 0) {
            continue
        }
        const minPx = parseNumericPx(col.min_width) ?? 40
        const maxPx = parseNumericPx(col.max_width) ?? 2000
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
        wrapModes: sanitizeWrapModes(stored.columns?.wrap_modes, allowedSet),
        perPage,
        formattingRules: reconcileFormattingRules(stored.formatting_rules, schema),
    }
}

/** Converts left/right wire pinning preferences into start/end TanStack pinning state. */
export function toTanStackPinning(pinned: ColumnPinningPreference): ColumnPinningPositions {
    return {
        start: [...pinned.left],
        end: [...pinned.right],
    }
}

/** Resolves initial column visibility from server payload preferences or schema defaults. */
export function resolveInitialVisibility(payload: TableInitialPayload): ColumnVisibilityMap {
    const visibleList = payload.dynamic.preferences.columns.visible
    const hasPrefVisible = Array.isArray(visibleList) && visibleList.length > 0
    const visibleSet = new Set(visibleList)

    const map: ColumnVisibilityMap = {}
    for (const col of payload.schema.columns) {
        map[col.key] = hasPrefVisible ? visibleSet.has(col.key) : !col.hidden_by_default
    }
    return map
}

/** Merges an explicit key order list with full schema keys, stripping unknown keys and appending new ones. */
export function mergeColumnOrder(
    preferredOrder: readonly string[],
    schemaKeys: readonly string[],
): ColumnOrderList {
    if (preferredOrder.length === 0) {
        return [...schemaKeys]
    }

    const validSet = new Set(schemaKeys)
    const ordered: string[] = []
    for (const key of preferredOrder) {
        if (validSet.has(key) && !ordered.includes(key)) {
            ordered.push(key)
        }
    }
    for (const key of schemaKeys) {
        if (!ordered.includes(key)) {
            ordered.push(key)
        }
    }
    return ordered
}

/** Resolves initial column ordering from server payload preferences while keeping new schema columns. */
export function resolveInitialOrder(payload: TableInitialPayload): ColumnOrderList {
    const prefOrder = payload.dynamic.preferences.columns.order
    const schemaKeys = payload.schema.columns.map((col) => col.key)

    if (!Array.isArray(prefOrder)) {
        return schemaKeys
    }

    return mergeColumnOrder(prefOrder, schemaKeys)
}

/** Resolves initial column pinning from server payload preferences or schema column defaults. */
export function resolveInitialPinning(payload: TableInitialPayload): ColumnPinningPositions {
    const prefPinned = payload.dynamic.preferences.columns.pinned
    if (prefPinned.left.length > 0 || prefPinned.right.length > 0) {
        return toTanStackPinning(prefPinned)
    }

    const start: string[] = []
    const end: string[] = []
    for (const col of payload.schema.columns) {
        if (col.default_pin === 'left') {
            start.push(col.key)
        } else if (col.default_pin === 'right') {
            end.push(col.key)
        }
    }
    return { start, end }
}
