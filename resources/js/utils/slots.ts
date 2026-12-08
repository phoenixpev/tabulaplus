/**
 * Returns true for dynamic per-filter slot names (`filter-<key>`), excluding `filter-chips`.
 */
export function isFilterSlotName(name: string): name is `filter-${string}` {
    return name.startsWith('filter-') && name !== 'filter-chips'
}

/**
 * Returns all per-filter slot names (`filter-<key>`) present on a `slots` object.
 */
export function getFilterSlotNames(slots: Record<string, unknown>): Array<`filter-${string}`> {
    return Object.keys(slots).filter(isFilterSlotName)
}

/**
 * Returns all slot names starting with `prefix` (e.g. `cell-`, `header-`, `summary-`, `chart-`).
 */
export function getPrefixedSlotNames<P extends string>(
    slots: Record<string, unknown>,
    prefix: P,
): Array<`${P}${string}`> {
    return Object.keys(slots).filter((name): name is `${P}${string}` => name.startsWith(prefix))
}
