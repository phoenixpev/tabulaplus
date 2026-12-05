import { computed, shallowRef, type ComputedRef } from 'vue'
import type { TableLinkSelection } from '../types/components'
import type { TableRow } from '../types/wire'

export interface TableLinkBus {
    publish: <TCells extends Record<string, unknown> = Record<string, unknown>>(
        tableName: string,
        row: TableRow<TCells> | null,
    ) => void
    clear: (tableName: string) => void
    getSelection: (tableName: string) => ComputedRef<TableLinkSelection | null>
    reset: () => void
}

const selections = shallowRef<Record<string, TableLinkSelection>>({})

export const tableLinkBus: TableLinkBus = {
    publish<TCells extends Record<string, unknown> = Record<string, unknown>>(
        tableName: string,
        row: TableRow<TCells> | null,
    ): void {
        if (row === null) {
            tableLinkBus.clear(tableName)
            return
        }

        selections.value = {
            ...selections.value,
            [tableName]: {
                tableName,
                rowKey: row._key,
                row: row as TableRow,
            },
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

    reset(): void {
        selections.value = {}
    },
}

export function useTableLinkBus(): TableLinkBus {
    return tableLinkBus
}
