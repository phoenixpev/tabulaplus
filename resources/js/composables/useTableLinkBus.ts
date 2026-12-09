import { computed, shallowRef, type ComputedRef } from 'vue'
import type { TableLinkSelection } from '../types/components'
import type { TableRow } from '../types/wire'

export interface LinkRegistrationResult {
    accepted: boolean
    unregister: () => void
}

export interface TableLinkBus {
    publish: <TCells extends Record<string, unknown> = Record<string, unknown>>(
        tableName: string,
        row: TableRow<TCells> | null,
    ) => void
    clear: (tableName: string) => void
    getSelection: (tableName: string) => ComputedRef<TableLinkSelection | null>
    registerLink: (targetTable: string, sourceTable: string) => LinkRegistrationResult
    getLinkedTargets: (sourceTable: string) => ComputedRef<readonly string[]>
    getCurrentSelection: (tableName: string) => TableLinkSelection | null
    restoreSelection: (tableName: string, selection: TableLinkSelection | null) => void
    reset: () => void
}

interface LinkEdgeEntry {
    sourceTable: string
    owner: symbol
}

const selections = shallowRef<Record<string, TableLinkSelection>>({})
const linkDependencies = new Map<string, LinkEdgeEntry>()
const linkRegistryVersion = shallowRef(0)
const activePublishing = new Set<string>()

function wouldCreateCycle(targetTable: string, sourceTable: string): boolean {
    if (targetTable === sourceTable) {
        return true
    }
    const visited = new Set<string>([targetTable])
    let current: string | undefined = sourceTable
    while (current !== undefined) {
        if (visited.has(current)) {
            return true
        }
        visited.add(current)
        current = linkDependencies.get(current)?.sourceTable
    }
    return false
}

export const tableLinkBus: TableLinkBus = {
    publish<TCells extends Record<string, unknown> = Record<string, unknown>>(
        tableName: string,
        row: TableRow<TCells> | null,
    ): void {
        if (row === null) {
            tableLinkBus.clear(tableName)
            return
        }

        const existing = selections.value[tableName]
        if (existing && existing.rowKey === row._key && existing.row === row) {
            return
        }

        if (activePublishing.has(tableName)) {
            return
        }

        activePublishing.add(tableName)
        try {
            selections.value = {
                ...selections.value,
                [tableName]: {
                    tableName,
                    rowKey: row._key,
                    row: row as TableRow,
                },
            }
        } finally {
            activePublishing.delete(tableName)
        }
    },

    clear(tableName: string): void {
        if (!(tableName in selections.value)) {
            return
        }
        const next = { ...selections.value }
        delete next[tableName]
        selections.value = next
    },

    getSelection(tableName: string): ComputedRef<TableLinkSelection | null> {
        return computed(() => selections.value[tableName] ?? null)
    },

    registerLink(targetTable: string, sourceTable: string): LinkRegistrationResult {
        if (wouldCreateCycle(targetTable, sourceTable)) {
            return {
                accepted: false,
                unregister: () => {},
            }
        }
        const owner = Symbol(targetTable)
        linkDependencies.set(targetTable, { sourceTable, owner })
        linkRegistryVersion.value++
        return {
            accepted: true,
            unregister: () => {
                if (linkDependencies.get(targetTable)?.owner === owner) {
                    linkDependencies.delete(targetTable)
                    linkRegistryVersion.value++
                }
            },
        }
    },

    getLinkedTargets(sourceTable: string): ComputedRef<readonly string[]> {
        return computed(() => {
            void linkRegistryVersion.value
            if (!sourceTable) {
                return []
            }
            const targets: string[] = []
            for (const [targetTable, entry] of linkDependencies.entries()) {
                if (entry.sourceTable === sourceTable) {
                    targets.push(targetTable)
                }
            }
            return targets
        })
    },

    getCurrentSelection(tableName: string): TableLinkSelection | null {
        return selections.value[tableName] ?? null
    },

    restoreSelection(tableName: string, selection: TableLinkSelection | null): void {
        if (selection === null) {
            tableLinkBus.clear(tableName)
            return
        }
        const existing = selections.value[tableName]
        if (existing && existing.rowKey === selection.rowKey && existing.row === selection.row) {
            return
        }
        selections.value = {
            ...selections.value,
            [tableName]: {
                tableName,
                rowKey: selection.rowKey,
                row: selection.row,
            },
        }
    },

    reset(): void {
        selections.value = {}
        linkDependencies.clear()
        linkRegistryVersion.value++
        activePublishing.clear()
    },
}

export function useTableLinkBus(): TableLinkBus {
    return tableLinkBus
}
