import '../css/app.css'

import { createInertiaApp } from '@inertiajs/vue3'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { TabulaPlugin } from '@tabula'
import ChannelPillCell from '@/components/tabula/ChannelPillCell.vue'
import CompactLedgerView from '@/components/tabula/CompactLedgerView.vue'
import InvoiceStripView from '@/components/tabula/InvoiceStripView.vue'
import OrderMarginCell from '@/components/tabula/OrderMarginCell.vue'
import OrderPayloadModal from '@/components/tabula/OrderPayloadModal.vue'
import PriorityRatingCell from '@/components/tabula/PriorityRatingCell.vue'
import QuantityStepperCell from '@/components/tabula/QuantityStepperCell.vue'
import SlaCountdownCell from '@/components/tabula/SlaCountdownCell.vue'
import { DEMO_THEME_PRESETS } from '@/types/demo'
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

        app.use(plugin)
            .use(VueQueryPlugin, { queryClient })
            .use(TabulaPlugin, {
                components: {
                    'demo:quantity-stepper': QuantityStepperCell,
                    'demo:channel-pill': ChannelPillCell,
                    'demo:order-payload-modal': OrderPayloadModal,
                    'demo:sla-countdown': SlaCountdownCell,
                    'demo:order-margin': OrderMarginCell,
                    'demo:priority-rating': PriorityRatingCell,
                },
                views: {
                    'demo:view-invoice-strip': InvoiceStripView,
                    'demo:compact-ledger': CompactLedgerView,
                },
                themes: DEMO_THEME_PRESETS,
            })

        if (el) {
            app.mount(el)
        }

        return app
    },
})
