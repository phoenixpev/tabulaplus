import type { Plugin, ResolvedConfig, UserConfig } from 'vite'

export interface TabulaVitePluginOptions {
    vendorDir?: string | undefined
    ejectedDir?: string | undefined
    hasTanStackQuery?: boolean | undefined
}

export interface TabulaVitePlugin extends Plugin {
    name: 'tabula'
    enforce: 'pre'
    config: (userConfig?: UserConfig) => Omit<UserConfig, 'plugins'>
    configResolved: (resolvedConfig: Pick<ResolvedConfig, 'root'>) => void
    resolveId: (source: string) => string | null
    load: (id: string) => string | null
}

export default function tabula(options?: TabulaVitePluginOptions): TabulaVitePlugin
