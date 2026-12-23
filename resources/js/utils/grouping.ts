import type { TableGroupItem, TableRow } from '../types/wire'

function encodeGroupSegment(segment: string): string {
    if (segment === '') {
        return '__null__'
    }
    return encodeURIComponent(segment).replace(
        /[!'()*]/g,
        (ch) => `%${ch.charCodeAt(0).toString(16).toUpperCase()}`,
    )
}

/** Encodes raw group path segments into the canonical slash-delimited server `_group_path`. */
export function encodeGroupPath(segments: readonly string[]): string {
    return segments.map(encodeGroupSegment).join('/')
}

export interface FlattenedGroupNode {
    group: TableGroupItem
    depth: number
    path: string
    pathKeys: readonly string[]
    isLeaf: boolean
    isCollapsed: boolean
}

/** Flattens a single- or multi-level group tree while hiding descendants of collapsed nodes. */
export function flattenGroupTree(
    groups: readonly TableGroupItem[],
    collapsedPaths?: ReadonlySet<string>,
): FlattenedGroupNode[] {
    const result: FlattenedGroupNode[] = []

    const visit = (
        nodes: readonly TableGroupItem[],
        currentDepth: number,
        ancestorKeys: readonly string[],
    ): void => {
        for (const group of nodes) {
            const depth = typeof group.depth === 'number' ? group.depth : currentDepth
            const pathKeys =
                Array.isArray(group.path_keys) && group.path_keys.length > 0
                    ? group.path_keys
                    : [...ancestorKeys, group.key]
            const path =
                typeof group.path === 'string' && group.path !== ''
                    ? group.path
                    : encodeGroupPath(pathKeys)
            const children = Array.isArray(group.children) ? group.children : []
            const isLeaf = children.length === 0
            const isCollapsed =
                collapsedPaths !== undefined &&
                (collapsedPaths.has(path) ||
                    (depth === 0 && group.path === undefined && collapsedPaths.has(group.key)))

            result.push({
                group,
                depth,
                path,
                pathKeys,
                isLeaf,
                isCollapsed,
            })

            if (!isLeaf && !isCollapsed) {
                visit(children, depth + 1, pathKeys)
            }
        }
    }

    visit(groups, 0, [])
    return result
}

/** Returns true when a wire row belongs to a server-defined group bucket. */
export function doesRowMatchGroup(
    row: Pick<TableRow, '_key' | 'cells' | 'meta'>,
    group: TableGroupItem,
    groupByKey: string,
): boolean {
    if (Array.isArray(group.rows) && group.rows.some((entry) => entry._key === row._key)) {
        return true
    }
    const metaPath = row.meta['_group_path']
    const groupPath = typeof group.path === 'string' && group.path !== '' ? group.path : null
    if (typeof metaPath === 'string' && metaPath !== '' && groupPath !== null) {
        return metaPath === groupPath || metaPath.startsWith(`${groupPath}/`)
    }
    const metaGroup = row.meta['_group_key'] ?? row.meta['_group']
    if (typeof metaGroup === 'string' && metaGroup === group.key) {
        return true
    }
    const effectiveGroupKey =
        typeof group.group_by_key === 'string' && group.group_by_key !== ''
            ? group.group_by_key
            : groupByKey
    const rawVal = row.cells[effectiveGroupKey]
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
