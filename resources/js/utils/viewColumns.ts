import type { ColumnSchema } from '../types/schema'

/** Finds a column schema matching `key`, returning null if omitted or not present. */
export function findColumnByKey(
    columns: readonly ColumnSchema[],
    key: string | null | undefined,
): ColumnSchema | null {
    if (!key) {
        return null
    }
    return columns.find((col) => col.key === key) ?? null
}

/** Orders column schemas according to a user-defined key array, appending any remaining schema columns. */
export function resolveOrderedSchemaColumns(
    columns: readonly ColumnSchema[],
    columnOrder: readonly string[],
): ColumnSchema[] {
    const byKey = new Map<string, ColumnSchema>()
    for (const col of columns) {
        byKey.set(col.key, col)
    }

    const result: ColumnSchema[] = []
    const seen = new Set<string>()
    for (const key of columnOrder) {
        const col = byKey.get(key)
        if (col && !seen.has(key)) {
            result.push(col)
            seen.add(key)
        }
    }
    for (const col of columns) {
        if (!seen.has(col.key)) {
            result.push(col)
        }
    }
    return result
}

/** Filters columns to those not explicitly hidden (`visibility[key] !== false`). */
export function filterVisibleColumns(
    columns: readonly ColumnSchema[],
    visibility: Readonly<Record<string, boolean | undefined>>,
): ColumnSchema[] {
    return columns.filter((col) => visibility[col.key] !== false)
}

/** Resolves the primary date/date-editable column for calendar and timeline views. */
export function resolveDateColumn(
    columns: readonly ColumnSchema[],
    explicitKey?: string | null | undefined,
    fallbackExplicitKey?: string | null | undefined,
): ColumnSchema | null {
    const explicit = findColumnByKey(columns, explicitKey ?? fallbackExplicitKey)
    if (explicit) {
        return explicit
    }
    return (
        columns.find(
            (col) =>
                col.component.name === 'tabula:date' ||
                col.component.name === 'tabula:editable-date',
        ) ?? null
    )
}

/** Resolves the primary avatar column for list views. */
export function resolveAvatarColumn(
    visibleColumns: readonly ColumnSchema[],
    allColumns: readonly ColumnSchema[],
    explicitKey?: string | null | undefined,
): ColumnSchema | null {
    const explicit = findColumnByKey(allColumns, explicitKey)
    if (explicit) {
        return explicit
    }
    return visibleColumns.find((col) => col.component.name === 'tabula:avatar') ?? null
}

/** Resolves a secondary timestamp/date column while avoiding excluded role columns. */
export function resolveTimestampColumn(
    visibleColumns: readonly ColumnSchema[],
    allColumns: readonly ColumnSchema[],
    explicitKey?: string | null | undefined,
    excludedKeys: readonly (string | null | undefined)[] = [],
): ColumnSchema | null {
    const explicit = findColumnByKey(allColumns, explicitKey)
    if (explicit) {
        return explicit
    }
    const excluded = new Set(excludedKeys.filter((k): k is string => Boolean(k)))
    return (
        visibleColumns.find(
            (col) =>
                (col.component.name === 'tabula:date' ||
                    col.component.name === 'tabula:editable-date') &&
                !excluded.has(col.key),
        ) ?? null
    )
}

/** Resolves the title/primary display column across card, list, split, calendar, timeline, kanban, and map views. */
export function resolveTitleColumn(
    columns: readonly ColumnSchema[],
    options: {
        allColumns?: readonly ColumnSchema[] | undefined
        explicitKey?: string | null | undefined
        excludedKeys?: readonly (string | null | undefined)[] | undefined
        fallbackToFirst?: boolean | undefined
        preferMobilePrimaryBeforeExclusions?: boolean | undefined
    } = {},
): ColumnSchema | null {
    const lookupPool = options.allColumns ?? columns
    const explicit = findColumnByKey(lookupPool, options.explicitKey)
    if (explicit) {
        return explicit
    }

    const excluded = new Set(
        (options.excludedKeys ?? []).filter((k): k is string => Boolean(k)),
    )

    if (options.preferMobilePrimaryBeforeExclusions) {
        const mobilePrimary = columns.find((col) => col.mobile_primary === true)
        if (mobilePrimary) {
            return mobilePrimary
        }
    } else {
        const mobilePrimary = columns.find(
            (col) => !excluded.has(col.key) && col.mobile_primary === true,
        )
        if (mobilePrimary) {
            return mobilePrimary
        }
    }

    const firstNonExcluded = columns.find((col) => !excluded.has(col.key))
    if (firstNonExcluded) {
        return firstNonExcluded
    }

    if (options.fallbackToFirst !== false) {
        return columns[0] ?? null
    }
    return null
}

/** Resolves a single badge/status column when an explicit key is configured or via mobile/badge hints. */
export function resolvePrimaryBadgeColumn(
    columns: readonly ColumnSchema[],
    options: {
        allColumns?: readonly ColumnSchema[] | undefined
        explicitKey?: string | null | undefined
        excludedKeys?: readonly (string | null | undefined)[] | undefined
        matchBadgeComponents?: boolean | undefined
    } = {},
): ColumnSchema | null {
    const lookupPool = options.allColumns ?? columns
    const explicit = findColumnByKey(lookupPool, options.explicitKey)
    if (explicit) {
        return explicit
    }

    const excluded = new Set(
        (options.excludedKeys ?? []).filter((k): k is string => Boolean(k)),
    )

    return (
        columns.find(
            (col) =>
                !excluded.has(col.key) &&
                (col.mobile_badge === true ||
                    (options.matchBadgeComponents === true &&
                        (col.component.name === 'tabula:badge' ||
                            col.component.name === 'tabula:status-dot'))),
        ) ?? null
    )
}

/** Resolves multiple badge/status columns (e.g. for list and split-inbox items). */
export function resolveBadgeColumns(
    columns: readonly ColumnSchema[],
    options: {
        allColumns?: readonly ColumnSchema[] | undefined
        explicitKeys?: readonly string[] | undefined
        excludedKeys?: readonly (string | null | undefined)[] | undefined
        limit?: number | undefined
    } = {},
): ColumnSchema[] {
    const lookupPool = options.allColumns ?? columns
    if (Array.isArray(options.explicitKeys) && options.explicitKeys.length > 0) {
        return options.explicitKeys
            .map((key) => findColumnByKey(lookupPool, key))
            .filter((col): col is ColumnSchema => col !== null)
    }

    const excluded = new Set(
        (options.excludedKeys ?? []).filter((k): k is string => Boolean(k)),
    )

    const matched = columns.filter(
        (col) =>
            !excluded.has(col.key) &&
            (col.mobile_badge === true ||
                col.component.name === 'tabula:badge' ||
                col.component.name === 'tabula:status-dot'),
    )
    return options.limit !== undefined ? matched.slice(0, options.limit) : matched
}

/** Resolves the first eligible subtitle column after role exclusions. */
export function resolveSubtitleColumn(
    columns: readonly ColumnSchema[],
    options: {
        allColumns?: readonly ColumnSchema[] | undefined
        explicitKey?: string | null | undefined
        excludedKeys?: readonly (string | null | undefined)[] | undefined
    } = {},
): ColumnSchema | null {
    const lookupPool = options.allColumns ?? columns
    const explicit = findColumnByKey(lookupPool, options.explicitKey)
    if (explicit) {
        return explicit
    }

    const excluded = new Set(
        (options.excludedKeys ?? []).filter((k): k is string => Boolean(k)),
    )
    return columns.find((col) => !excluded.has(col.key)) ?? null
}

/** Resolves metadata/detail columns after role exclusions, preserving explicit key selection when provided. */
export function resolveMetaColumns(
    columns: readonly ColumnSchema[],
    options: {
        allColumns?: readonly ColumnSchema[] | undefined
        explicitKeys?: readonly string[] | undefined
        excludedKeys?: readonly (string | null | undefined)[] | undefined
        limit?: number | undefined
    } = {},
): ColumnSchema[] {
    const lookupPool = options.allColumns ?? columns
    if (Array.isArray(options.explicitKeys) && options.explicitKeys.length > 0) {
        return options.explicitKeys
            .map((key) => findColumnByKey(lookupPool, key))
            .filter((col): col is ColumnSchema => col !== null)
    }

    const excluded = new Set(
        (options.excludedKeys ?? []).filter((k): k is string => Boolean(k)),
    )
    const remaining = columns.filter((col) => !excluded.has(col.key))
    return options.limit !== undefined ? remaining.slice(0, options.limit) : remaining
}
