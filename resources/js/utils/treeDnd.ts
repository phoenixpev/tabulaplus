import type { TableRow } from '../types/wire'

export const TREE_NODE_MIME = 'application/x-tabula-tree-node'

export type TreeDropPosition = 'inside' | 'before' | 'after'

export type TreeDropInvalidReason =
    | 'disabled'
    | 'self'
    | 'cycle'
    | 'disallowed_target'
    | 'root_disallowed'
    | 'max_depth'

export interface TreeDropValidationResult {
    valid: boolean
    reason: TreeDropInvalidReason | null
    targetParentKey: string | null
}

/**
 * Resolves the drop zone (`before`, `inside`, `after`) from vertical pointer offset inside a target row.
 * Falls back to `inside` whenever `hasOrderColumn` is false.
 */
export function resolveDropPosition(input: {
    clientY: number
    rowRect: { top: number; height: number }
    hasOrderColumn: boolean
}): TreeDropPosition {
    if (!input.hasOrderColumn || !Number.isFinite(input.rowRect.height) || input.rowRect.height <= 0) {
        return 'inside'
    }
    const ratio = (input.clientY - input.rowRect.top) / input.rowRect.height
    if (ratio < 0.25) {
        return 'before'
    }
    if (ratio > 0.75) {
        return 'after'
    }
    return 'inside'
}

/**
 * Computes the height of the loaded subtree rooted at `rowKey` (`0` for leaves or unloaded nodes).
 */
export function computeKnownSubtreeHeight<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    rowKey: string,
    childrenByParent: ReadonlyMap<string, readonly TableRow<TCells>[]>,
    visited: Set<string> = new Set(),
): number {
    if (visited.has(rowKey)) {
        return 0
    }
    const children = childrenByParent.get(rowKey)
    if (!children || children.length === 0) {
        return 0
    }
    visited.add(rowKey)
    let maxChildHeight = 0
    for (const child of children) {
        if (visited.has(child._key)) {
            continue
        }
        const childHeight = 1 + computeKnownSubtreeHeight(child._key, childrenByParent, visited)
        if (childHeight > maxChildHeight) {
            maxChildHeight = childHeight
        }
    }
    visited.delete(rowKey)
    return maxChildHeight
}

/**
 * Returns true if `candidateKey` equals `ancestorKey` or is a descendant of `ancestorKey`
 * according to loaded `ancestor_keys` or `parent_key` chains.
 */
export function isNodeDescendant<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    candidateKey: string,
    ancestorKey: string,
    rowsByKey: ReadonlyMap<string, TableRow<TCells>>,
): boolean {
    if (candidateKey === ancestorKey) {
        return true
    }

    const visited = new Set<string>()
    let cursor: string | null = candidateKey

    while (cursor !== null && !visited.has(cursor)) {
        visited.add(cursor)
        const row = rowsByKey.get(cursor)
        if (!row?._tree) {
            return false
        }
        if (row._tree.ancestor_keys?.includes(ancestorKey)) {
            return true
        }
        if (row._tree.parent_key === ancestorKey) {
            return true
        }
        cursor = row._tree.parent_key
    }

    return false
}

/**
 * Performs fast client-side pre-validation before issuing `reparent_row` to the server.
 */
export function validateTreeDrop<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(input: {
    sourceKey: string
    targetKey: string | null
    position: TreeDropPosition
    rowsByKey: ReadonlyMap<string, TableRow<TCells>>
    childrenByParent: ReadonlyMap<string, readonly TableRow<TCells>[]>
    maxDepth: number
    allowRootDrop: boolean
    canReparent: boolean
}): TreeDropValidationResult {
    const sourceRow = input.rowsByKey.get(input.sourceKey)
    if (!input.canReparent || !sourceRow || sourceRow._tree?.can_reparent === false) {
        return { valid: false, reason: 'disabled', targetParentKey: null }
    }

    let targetParentKey: string | null
    if (input.targetKey === null) {
        targetParentKey = null
    } else {
        if (input.targetKey === input.sourceKey) {
            return { valid: false, reason: 'self', targetParentKey: null }
        }
        const targetRow = input.rowsByKey.get(input.targetKey)
        if (!targetRow) {
            return { valid: false, reason: 'disallowed_target', targetParentKey: null }
        }
        targetParentKey =
            input.position === 'inside' ? input.targetKey : (targetRow._tree?.parent_key ?? null)
    }

    if (targetParentKey === null) {
        if (!input.allowRootDrop) {
            return { valid: false, reason: 'root_disallowed', targetParentKey: null }
        }
        const subtreeHeight = computeKnownSubtreeHeight(input.sourceKey, input.childrenByParent)
        if (subtreeHeight > input.maxDepth) {
            return { valid: false, reason: 'max_depth', targetParentKey: null }
        }
        return { valid: true, reason: null, targetParentKey: null }
    }

    if (targetParentKey === input.sourceKey) {
        return { valid: false, reason: 'self', targetParentKey }
    }

    if (isNodeDescendant(targetParentKey, input.sourceKey, input.rowsByKey)) {
        return { valid: false, reason: 'cycle', targetParentKey }
    }

    const targetParentRow = input.rowsByKey.get(targetParentKey)
    if (!targetParentRow || targetParentRow._tree?.can_accept_children === false) {
        return { valid: false, reason: 'disallowed_target', targetParentKey }
    }

    const targetParentDepth = targetParentRow._tree?.depth ?? 0
    const subtreeHeight = computeKnownSubtreeHeight(input.sourceKey, input.childrenByParent)
    if (targetParentDepth + 1 + subtreeHeight > input.maxDepth) {
        return { valid: false, reason: 'max_depth', targetParentKey }
    }

    return { valid: true, reason: null, targetParentKey }
}

export interface DwellExpanderHandle {
    schedule: (rowKey: string) => void
    cancel: () => void
    dispose: () => void
}

/**
 * Auto-expands a collapsed parent row after dwelling a dragged node over it for `delayMs` (default 600ms).
 */
export function createDwellExpander(
    delayMs: number,
    onExpand: (rowKey: string) => void,
): DwellExpanderHandle {
    let activeKey: string | null = null
    let timer: ReturnType<typeof setTimeout> | undefined

    function cancel(): void {
        if (timer !== undefined) {
            clearTimeout(timer)
            timer = undefined
        }
        activeKey = null
    }

    function schedule(rowKey: string): void {
        if (activeKey === rowKey && timer !== undefined) {
            return
        }
        cancel()
        activeKey = rowKey
        timer = setTimeout(() => {
            const target = activeKey
            timer = undefined
            activeKey = null
            if (target !== null) {
                onExpand(target)
            }
        }, delayMs)
    }

    return {
        schedule,
        cancel,
        dispose: cancel,
    }
}
