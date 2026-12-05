import { hasInjectionContext, inject, type InjectionKey, type ObjectPlugin } from 'vue'
import type { TabulaContext, TabulaPluginOptions } from './types/components'

export const TABULA_INJECTION_KEY: InjectionKey<TabulaContext> = Symbol('tabula')

export function createDefaultTabulaContext(): TabulaContext {
    return {
        transport: undefined,
        httpClient: undefined,
        icons: {},
        formatters: {},
        components: {},
        views: {},
        themes: {},
        mapAdapter: undefined,
        echo: undefined,
        t: undefined,
    }
}

export const TabulaPlugin: ObjectPlugin<[TabulaPluginOptions?]> = {
    install(app, options = {}) {
        const context: TabulaContext = {
            transport: options.transport,
            httpClient: options.httpClient,
            icons: options.icons ?? {},
            formatters: options.formatters ?? {},
            components: options.components ?? {},
            views: options.views ?? {},
            themes: options.themes ?? {},
            mapAdapter: options.mapAdapter,
            echo: options.echo,
            t: options.t,
        }

        app.provide(TABULA_INJECTION_KEY, context)
    },
}

export function useTabulaContext(): TabulaContext {
    if (!hasInjectionContext()) {
        return createDefaultTabulaContext()
    }

    return inject(TABULA_INJECTION_KEY, createDefaultTabulaContext, true)
}
