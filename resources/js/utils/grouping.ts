import type { TableGroupItem, TableRow } from '../types/wire'

/** Returns true when a wire row belongs to a server-defined group bucket. */
export function doesRowMatchGroup(
    row: Pick<TableRow, '_key' | 'cells' | 'meta'>,
    group: TableGroupItem,
    groupByKey: string,
): boolean {
    if (Array.isArray(group.rows) && group.rows.some((entry) => entry._key === row._key)) {
        return true
    }
    const metaGroup = row.meta['_group_key'] ?? row.meta['_group']
    if (typeof metaGroup === 'string' && metaGroup === group.key) {
        return true
    }
    const rawVal = row.cells[groupByKey]
    if (rawVal === null || rawVal === undefined) {
        return group.key === '' || group.key === '__null__'
    }
    const strVal = String(rawVal)
    if (strVal === group.key) {
        return true
    }
    if (!/^\d{4}(?:-\d{2}(?:-\d{2})?)?$/.test(group.key) || !strVal.startsWith(group.key)) {
        return false
    }
    const boundary = strVal.charAt(group.key.length)
    return boundary === '-' || boundary === 'T' || boundary === ' '
}
