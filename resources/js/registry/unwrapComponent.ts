import { defineAsyncComponent, type Component } from 'vue'
import type { AsyncComponentLoader, TableComponentEntry } from '../types/components'

const asyncComponentCache = new WeakMap<AsyncComponentLoader, Component>()

function isAsyncLoader(entry: TableComponentEntry): entry is AsyncComponentLoader {
    if (typeof entry !== 'function' || entry.length !== 0) {
        return false
    }

    return ['props', 'setup', 'render', 'displayName'].every(
        (key) => Reflect.get(entry, key) === undefined,
    )
}

export function unwrapComponentEntry(entry: TableComponentEntry): Component {
    if (!isAsyncLoader(entry)) {
        return entry
    }

    const cached = asyncComponentCache.get(entry)
    if (cached) {
        return cached
    }

    const wrapped = defineAsyncComponent(async () => {
        const loaded = await entry()
        if (typeof loaded === 'object' && loaded !== null && 'default' in loaded) {
            return loaded.default
        }
        return loaded
    })
    asyncComponentCache.set(entry, wrapped)
    return wrapped
}

export interface ResolveComponentRegistryOptions {
    local?: Record<string, TableComponentEntry> | undefined
    global?: Record<string, TableComponentEntry> | undefined
    builtIn?: Record<string, TableComponentEntry> | undefined
    fallbackKey?: string | undefined
    warnedKeys?: Set<string> | undefined
    warningMessage?: ((name: string) => string) | undefined
}

export function resolveComponentFromRegistries(
    componentName: string,
    options: ResolveComponentRegistryOptions,
): Component | null {
    const localMatch = options.local?.[componentName]
    if (localMatch) {
        return unwrapComponentEntry(localMatch)
    }

    const globalMatch = options.global?.[componentName]
    if (globalMatch) {
        return unwrapComponentEntry(globalMatch)
    }

    const builtInMatch = options.builtIn?.[componentName]
    if (builtInMatch) {
        return unwrapComponentEntry(builtInMatch)
    }

    if (
        options.warningMessage &&
        typeof console !== 'undefined' &&
        typeof console.warn === 'function' &&
        !options.warnedKeys?.has(componentName)
    ) {
        options.warnedKeys?.add(componentName)
        console.warn(options.warningMessage(componentName))
    }

    if (options.fallbackKey) {
        const fallbackMatch = options.builtIn?.[options.fallbackKey]
        if (fallbackMatch) {
            return unwrapComponentEntry(fallbackMatch)
        }
    }

    return null
}
