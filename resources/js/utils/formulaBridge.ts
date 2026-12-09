import type { ComputedRef } from 'vue'
import type { UseServerTableReturn } from '../types/components'
import type { IncludeSection } from '../types/schema'
import type { TableTransport } from '../types/transport'
import type { TableEndpoints } from '../types/wire'

export interface FormulaTableBridge {
    readonly endpoints: ComputedRef<TableEndpoints>
    readonly transport: TableTransport
    readonly precognitionEnabled: ComputedRef<boolean>
    refresh: (options?: {
        forceWriteConnection?: boolean | undefined
        include?: readonly IncludeSection[] | undefined
    }) => Promise<void>
    stripSortColumn: (columnKey: string) => boolean
}

const formulaBridgeRegistry = new WeakMap<object, FormulaTableBridge>()

export function registerFormulaBridge<TCells extends Record<string, unknown>>(
    controller: UseServerTableReturn<TCells>,
    bridge: FormulaTableBridge,
): void {
    formulaBridgeRegistry.set(controller, bridge)
}

export function getFormulaBridge<TCells extends Record<string, unknown>>(
    controller: UseServerTableReturn<TCells>,
): FormulaTableBridge | undefined {
    return formulaBridgeRegistry.get(controller)
}
