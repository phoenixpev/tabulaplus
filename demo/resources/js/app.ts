import '../css/app.css'

import { createInertiaApp } from '@inertiajs/vue3'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { TabulaPlugin } from '@tabula'
import { createApp, createSSRApp, h } from 'vue'

/**
 * Build the application QueryClient with defaults tuned for Inertia cache seeding.
 */
export function createAppQueryClient(): QueryClient {
    return new QueryClient({
        defaultOptions: {
            queries: {
                staleTime: 30_000,
                retry: 1,
                refetchOnWindowFocus: false,
            },
        },
    })
}

createInertiaApp({
    pages: './Pages',
    title: (title) => (title ? title : 'Orders Directory'),
    setup({ el, App, props, plugin }) {
        const queryClient = createAppQueryClient()
        const app = el?.hasAttribute('data-server-rendered')
            ? createSSRApp({ render: () => h(App, props) })
            : createApp({ render: () => h(App, props) })

        app.use(plugin).use(VueQueryPlugin, { queryClient }).use(TabulaPlugin)

        if (el) {
            app.mount(el)
        }

        return app
    },
})
