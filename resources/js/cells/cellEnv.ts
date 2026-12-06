import {
    computed,
    hasInjectionContext,
    inject,
    provide,
    shallowRef,
    type ComputedRef,
    type InjectionKey,
    type Ref,
} from 'vue'
import { useTabulaContext } from '../plugin'
import type {
    DirtyCellChange,
    TableIconName,
    TabulaFormatters,
    TabulaIconEntry,
} from '../types/components'

export interface TabulaCellEnvironment {
    searchTerm: ComputedRef<string>
    highlightSearch: ComputedRef<boolean>
    locale: ComputedRef<string>
    timezone: ComputedRef<string>
    precognitionEnabled: ComputedRef<boolean>
    formatters: TabulaFormatters
    icons: Partial<Record<TableIconName, TabulaIconEntry>>
    isBatchEditMode: Readonly<Ref<boolean>>
    dirtyCells: Readonly<Ref<ReadonlyMap<string, DirtyCellChange>>>
    stageCellChange?:
        | ((
              rowKey: string,
              columnKey: string,
              value: unknown,
              options?: {
                  interaction?: string | undefined
                  payload?: Record<string, unknown> | undefined
                  version?: string | null | undefined
              },
          ) => void)
        | undefined
    validateCellInteraction?:
        | ((
              rowKey: string,
              colKey: string | null,
              interaction: string,
              payload?: Record<string, unknown>,
              validateOnly?: string[],
          ) => Promise<boolean>)
        | undefined
}

export type TabulaCellEnvironmentInput = Omit<
    TabulaCellEnvironment,
    'isBatchEditMode' | 'dirtyCells'
> & {
    isBatchEditMode?: Readonly<Ref<boolean>> | undefined
    dirtyCells?: Readonly<Ref<ReadonlyMap<string, DirtyCellChange>>> | undefined
}

const CELL_ENV_KEY: InjectionKey<TabulaCellEnvironment> = Symbol('tabula-cell-env')
const EMPTY_BATCH_MODE = shallowRef(false)
const EMPTY_DIRTY_CELLS = shallowRef<ReadonlyMap<string, DirtyCellChange>>(new Map())

export function provideTabulaCellEnv(env: TabulaCellEnvironmentInput): void {
    provide(CELL_ENV_KEY, {
        ...env,
        isBatchEditMode: env.isBatchEditMode ?? EMPTY_BATCH_MODE,
        dirtyCells: env.dirtyCells ?? EMPTY_DIRTY_CELLS,
    })
}

export function useTabulaCellEnv(): TabulaCellEnvironment {
    const injected = hasInjectionContext() ? inject(CELL_ENV_KEY, null) : null
    if (injected !== null) {
        return injected
    }

    const plugin = useTabulaContext()
    return {
        searchTerm: computed(() => ''),
        highlightSearch: computed(() => false),
        locale: computed(() => 'en'),
        timezone: computed(() => 'UTC'),
        precognitionEnabled: computed(() => false),
        formatters: plugin.formatters,
        icons: plugin.icons,
        isBatchEditMode: EMPTY_BATCH_MODE,
        dirtyCells: EMPTY_DIRTY_CELLS,
    }
}
