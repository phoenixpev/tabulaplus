import { computed, hasInjectionContext, inject, provide, type ComputedRef, type InjectionKey } from 'vue'
import { useTabulaContext } from '../plugin'
import type { TableIconName, TabulaFormatters, TabulaIconEntry } from '../types/components'

export interface TabulaCellEnvironment {
    searchTerm: ComputedRef<string>
    highlightSearch: ComputedRef<boolean>
    locale: ComputedRef<string>
    timezone: ComputedRef<string>
    formatters: TabulaFormatters
    icons: Partial<Record<TableIconName, TabulaIconEntry>>
}

const CELL_ENV_KEY: InjectionKey<TabulaCellEnvironment> = Symbol('tabula-cell-env')

export function provideTabulaCellEnv(env: TabulaCellEnvironment): void {
    provide(CELL_ENV_KEY, env)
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
        formatters: plugin.formatters,
        icons: plugin.icons,
    }
}
