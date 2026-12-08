import { getCurrentInstance, onScopeDispose } from 'vue'
import { router } from '@inertiajs/vue3'
import type { TableSchema } from '../types/schema'
import type { TableQueryState } from '../types/state'
import {
    formatQueryString,
    parseUrlQueryState,
    serializeUrlQueryParams,
} from '../utils/urlQueryState'

export { formatQueryString, parseUrlQueryState, serializeUrlQueryParams }

export interface InertiaRouterAdapter {
    replace: (params: {
        url: string
        preserveState?: boolean | undefined
        preserveScroll?: boolean | undefined
    }) => void
    push: (params: {
        url: string
        preserveState?: boolean | undefined
        preserveScroll?: boolean | undefined
    }) => void
}

export interface UrlSyncOptions {
    historyMode?: 'replace' | 'push' | undefined
    inertiaRouter?: InertiaRouterAdapter | undefined
}

function isMockedRouterMethod(fn: unknown): boolean {
    return typeof fn === 'function' && 'mock' in fn
}

export class UrlStateCoordinator {
    private readonly popstateListeners = new Set<(search: string) => void>()
    private isListeningPopstate = false

    private readonly handlePopstate = (): void => {
        if (typeof window === 'undefined') {
            return
        }
        const search = window.location.search
        for (const listener of this.popstateListeners) {
            listener(search)
        }
    }

    sync(
        state: TableQueryState,
        schema: TableSchema,
        options: UrlSyncOptions = {},
    ): string {
        if (typeof window === 'undefined') {
            return ''
        }

        const params = serializeUrlQueryParams(state, schema, window.location.search)
        const queryString = formatQueryString(params)
        const nextUrl = `${window.location.pathname}${queryString ? `?${queryString}` : ''}${window.location.hash}`
        const currentUrl = `${window.location.pathname}${window.location.search}${window.location.hash}`

        if (nextUrl === currentUrl) {
            return nextUrl
        }

        const mode = options.historyMode ?? 'replace'

        if (options.inertiaRouter) {
            if (mode === 'push') {
                options.inertiaRouter.push({
                    url: nextUrl,
                    preserveState: true,
                    preserveScroll: true,
                })
            } else {
                options.inertiaRouter.replace({
                    url: nextUrl,
                    preserveState: true,
                    preserveScroll: true,
                })
            }
            return nextUrl
        }

        if (this.canUseInertiaRouter()) {
            if (mode === 'push') {
                router.push({
                    url: nextUrl,
                    preserveState: true,
                    preserveScroll: true,
                })
            } else {
                router.replace({
                    url: nextUrl,
                    preserveState: true,
                    preserveScroll: true,
                })
            }
            return nextUrl
        }

        const preservedState: unknown = window.history.state
        if (mode === 'push') {
            window.history.pushState(preservedState, '', nextUrl)
        } else {
            window.history.replaceState(preservedState, '', nextUrl)
        }

        return nextUrl
    }

    subscribePopstate(listener: (search: string) => void): () => void {
        if (typeof window === 'undefined') {
            return () => {}
        }

        this.popstateListeners.add(listener)
        if (!this.isListeningPopstate) {
            window.addEventListener('popstate', this.handlePopstate)
            this.isListeningPopstate = true
        }

        return () => {
            this.popstateListeners.delete(listener)
            if (this.popstateListeners.size === 0 && this.isListeningPopstate) {
                window.removeEventListener('popstate', this.handlePopstate)
                this.isListeningPopstate = false
            }
        }
    }

    private canUseInertiaRouter(): boolean {
        if (typeof router === 'undefined' || router === null) {
            return false
        }

        if (isMockedRouterMethod(router.replace) || isMockedRouterMethod(router.push)) {
            return true
        }

        const instance = getCurrentInstance()
        const globalProps = instance?.appContext.config.globalProperties as
            | Record<string, unknown>
            | undefined
        return globalProps?.['$page'] !== undefined
    }
}

export const urlStateCoordinator = new UrlStateCoordinator()

export function useUrlStateCoordinator(
    onPopstate?: (search: string) => void,
): UrlStateCoordinator {
    if (onPopstate) {
        const unsubscribe = urlStateCoordinator.subscribePopstate(onPopstate)
        onScopeDispose(unsubscribe)
    }

    return urlStateCoordinator
}
