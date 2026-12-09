import type { TreeSelectionMode } from '../types/schema'
import type { TableRow } from '../types/wire'

export interface TreeCheckboxState {
    checked: boolean
    indeterminate: boolean
    ariaChecked: 'true' | 'false' | 'mixed'
}

/**
 * Collects all loaded descendants of `parentKey` using a cycle-safe breadth/depth traversal.
 */
export function collectLoadedDescendants<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    parentKey: string,
    childrenByParent: ReadonlyMap<string, readonly TableRow<TCells>[]>,
): TableRow<TCells>[] {
    const descendants: TableRow<TCells>[] = []
    const visited = new Set<string>([parentKey])
    const stack: TableRow<TCells>[] = [...(childrenByParent.get(parentKey) ?? [])].reverse()

    while (stack.length > 0) {
        const current = stack.pop()
        if (!current || visited.has(current._key)) {
            continue
        }
        visited.add(current._key)
        descendants.push(current)

        const children = childrenByParent.get(current._key)
        if (children && children.length > 0) {
            for (let i = children.length - 1; i >= 0; i--) {
                const child = children[i]
                if (child && !visited.has(child._key)) {
                    stack.push(child)
                }
            }
        }
    }

    return descendants
}

/**
 * Computes checked/indeterminate/aria-checked state for a tree node checkbox.
 */
export function computeTreeCheckboxState<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(input: {
    row: TableRow<TCells>
    isRowSelected: (row: TableRow<TCells>) => boolean
    isRowSelectable: (row: TableRow<TCells>) => boolean
    childrenByParent: ReadonlyMap<string, readonly TableRow<TCells>[]>
    selectionMode: TreeSelectionMode
}): TreeCheckboxState {
    const selfSelected = input.isRowSelected(input.row)
    if (input.selectionMode !== 'cascade_descendants') {
        return {
            checked: selfSelected,
            indeterminate: false,
            ariaChecked: selfSelected ? 'true' : 'false',
        }
    }

    const selectableDescendants = collectLoadedDescendants(
        input.row._key,
        input.childrenByParent,
    ).filter((desc) => input.isRowSelectable(desc))

    if (selectableDescendants.length === 0) {
        return {
            checked: selfSelected,
            indeterminate: false,
            ariaChecked: selfSelected ? 'true' : 'false',
        }
    }

    let selectedDescendantsCount = 0
    for (const descendant of selectableDescendants) {
        if (input.isRowSelected(descendant)) {
            selectedDescendantsCount++
        }
    }

    if (selfSelected && selectedDescendantsCount === selectableDescendants.length) {
        return {
            checked: true,
            indeterminate: false,
            ariaChecked: 'true',
        }
    }

    if (!selfSelected && selectedDescendantsCount === 0) {
        return {
            checked: false,
            indeterminate: false,
            ariaChecked: 'false',
        }
    }

    return {
        checked: selfSelected,
        indeterminate: true,
        ariaChecked: 'mixed',
    }
}

/**
 * Returns true when a parent row in cascade mode has server-side children that are not yet loaded.
 */
export function hasUnloadedChildrenHint<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    row: TableRow<TCells>,
    loadedChildrenCount: number,
    selectionMode: TreeSelectionMode,
): boolean {
    if (selectionMode !== 'cascade_descendants' || row._tree?.has_children !== true) {
        return false
    }
    if (loadedChildrenCount === 0) {
        return true
    }
    const totalDirect = row._tree.children_count
    return totalDirect !== null && totalDirect !== undefined && loadedChildrenCount < totalDirect
}

/**
 * Toggles selection for a row, cascading to all loaded descendants when in `cascade_descendants` mode.
 */
export function toggleTreeRowSelection<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(input: {
    row: TableRow<TCells>
    checked?: boolean | undefined
    selectionMode: TreeSelectionMode
    isRowSelected: (row: TableRow<TCells>) => boolean
    isRowSelectable: (row: TableRow<TCells>) => boolean
    childrenByParent: ReadonlyMap<string, readonly TableRow<TCells>[]>
    toggleRowSelection: (row: TableRow<TCells>, checked?: boolean) => void
    setRowsSelection?: ((rows: readonly TableRow<TCells>[], checked: boolean) => void) | undefined
}): void {
    const nextChecked = input.checked ?? !input.isRowSelected(input.row)
    if (input.selectionMode !== 'cascade_descendants') {
        input.toggleRowSelection(input.row, nextChecked)
        return
    }

    const targets = [
        input.row,
        ...collectLoadedDescendants(input.row._key, input.childrenByParent),
    ].filter((target) => !nextChecked || input.isRowSelectable(target))

    if (input.setRowsSelection) {
        input.setRowsSelection(targets, nextChecked)
        return
    }

    for (const target of targets) {
        input.toggleRowSelection(target, nextChecked)
    }
}
