import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import { TabulaPlugin, type TableInitialPayload, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import DemoExtensionsPage from '@/Pages/Demo/Extensions.vue'
import DemoPublicEmbedPage from '@/Pages/Demo/PublicEmbed.vue'
import DemoScheduledExportsPage from '@/Pages/Demo/ScheduledExports.vue'
import type { DemoScheduledExportPreview, TabulaCellRecord } from '@/types/demo'
import type { ExtensionsShowcaseTableCells } from '@/types/tabula'

type ExtensionsCells = TabulaCellRecord<ExtensionsShowcaseTableCells>

interface PostOptions {
    preserveScroll?: boolean
    onSuccess?: () => void
    onError?: () => void
    onFinish?: () => void
}

const inertiaMocks = vi.hoisted(() => ({
    post: vi.fn<(url: string, data: Record<string, unknown>, options?: PostOptions) => void>(),
    get: vi.fn(),
    replace: vi.fn(),
    push: vi.fn(),
    reload: vi.fn(),
}))

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        name: 'InertiaHeadStub',
        props: {
            title: {
                type: String,
                default: '',
            },
        },
        setup() {
            return () => null
        },
    }),
    router: {
        post: inertiaMocks.post,
        get: inertiaMocks.get,
        replace: inertiaMocks.replace,
        push: inertiaMocks.push,
        reload: inertiaMocks.reload,
    },
}))

function makeExtensionRow(id: number): TableRow<ExtensionsCells> {
    return createTableRow<ExtensionsCells>(
        {
            _key: String(id),
            cells: {
                order_number: `ORD-${String(id).padStart(4, '0')}`,
                customer_name: `Customer ${id}`,
                tax_id: 'XX-XXX1234',
                status: 'completed',
                category: 'electronics',
                amount_cents: 15000 + id * 100,
                notes: 'Cached showcase row',
                ordered_at: '2026-11-15T14:30:00Z',
            },
        },
        id - 1,
    )
}

function makeExtensionsPayload(
    rows: TableRow<ExtensionsCells>[],
): TableInitialPayload<ExtensionsCells> {
    return createTablePayload<ExtensionsCells>({
        schema: {
            name: 'extensions',
            inertia_prop: 'extensionsTable',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            count_strategy: 'exact',
            per_page_options: [10, 25, 50],
            default_per_page: 10,
            default_sort: [{ column: 'ordered_at', direction: 'desc' }],
        },
        columns: [
            createColumnSchema({
                key: 'order_number',
                label: 'Order #',
                sortable: true,
                searchable: true,
            }),
            createColumnSchema({
                key: 'customer_name',
                label: 'Customer',
                sortable: true,
                searchable: true,
            }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                sortable: true,
            }),
            createColumnSchema({
                key: 'ordered_at',
                label: 'Ordered',
                sortable: true,
            }),
        ],
        filters: [],
        data: rows,
        state: {
            page: 1,
            per_page: 10,
            sort: [{ column: 'ordered_at', direction: 'desc' }],
        },
        meta: {
            mode: 'offset',
            current_page: 1,
            per_page: 10,
            total: rows.length,
            last_page: 1,
            from: rows.length > 0 ? 1 : null,
            to: rows.length > 0 ? rows.length : null,
            has_more: false,
            has_previous: false,
        },
        endpoints: {
            page: '/demo/extensions',
            get: '/demo/extensions/data',
            set: null,
            action: null,
        },
    })
}

function createTestQueryClient(): QueryClient {
    return new QueryClient({
        defaultOptions: {
            queries: {
                staleTime: 30_000,
                retry: false,
                gcTime: Infinity,
                refetchOnWindowFocus: false,
            },
        },
    })
}

const sampleScheduledExports: DemoScheduledExportPreview[] = [
    {
        key: 'daily_orders_csv',
        table: 'extensions',
        cron: '0 2 * * *',
        timezone: 'UTC',
        format: 'csv',
        scope: 'all',
        filename: 'orders-daily.csv',
        delivery_target: 'storage:exports',
        next_run_at: '2026-12-07T02:00:00Z',
    },
]

describe('Demo/Extensions.vue', () => {
    beforeEach(() => {
        inertiaMocks.post.mockReset()
    })

    it('defers queryClient cache removal and invalidation until router.post onSuccess fires', async () => {
        const queryClient = createTestQueryClient()
        const removeQueriesSpy = vi.spyOn(queryClient, 'removeQueries')
        const invalidateQueriesSpy = vi.spyOn(queryClient, 'invalidateQueries')

        let capturedOptions: PostOptions | undefined
        inertiaMocks.post.mockImplementation((_url, _data, options) => {
            capturedOptions = options
        })

        const wrapper = mount(DemoExtensionsPage, {
            props: {
                extensionsTable: makeExtensionsPayload([makeExtensionRow(1)]),
                transport: createMockTransport<TableRow<ExtensionsCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        const cacheSection = wrapper.get('[data-testid="extensions-cache-panel"]')
        const flushButton = cacheSection.get('[data-testid="flush-table-cache"]')
        await flushButton.trigger('click')

        expect(inertiaMocks.post).toHaveBeenCalledTimes(1)
        expect(inertiaMocks.post).toHaveBeenCalledWith(
            '/demo/extensions/flush-cache',
            {},
            expect.objectContaining({
                preserveScroll: true,
                onSuccess: expect.any(Function),
                onFinish: expect.any(Function),
            }),
        )

        // Zero queryClient mutations while the POST is still pending.
        expect(removeQueriesSpy).not.toHaveBeenCalled()
        expect(invalidateQueriesSpy).not.toHaveBeenCalled()
        expect((flushButton.element as HTMLButtonElement).disabled).toBe(true)
        expect(cacheSection.find('[role="status"]').exists()).toBe(false)

        // Guard prevents duplicate concurrent flush requests.
        await flushButton.trigger('click')
        expect(inertiaMocks.post).toHaveBeenCalledTimes(1)

        // Complete POST with success.
        capturedOptions?.onSuccess?.()
        capturedOptions?.onFinish?.()
        await flushPromises()

        expect(removeQueriesSpy).toHaveBeenCalledTimes(1)
        expect(removeQueriesSpy).toHaveBeenCalledWith({
            queryKey: ['/demo/extensions/data'],
        })
        expect(invalidateQueriesSpy).not.toHaveBeenCalled()
        expect(cacheSection.get('[role="status"]').text()).toBe('Tagged server query cache flushed.')
        expect((flushButton.element as HTMLButtonElement).disabled).toBe(false)

        wrapper.unmount()
    })

    it('does not mutate queryClient cache or show status message when POST finishes without onSuccess', async () => {
        const queryClient = createTestQueryClient()
        const removeQueriesSpy = vi.spyOn(queryClient, 'removeQueries')
        const invalidateQueriesSpy = vi.spyOn(queryClient, 'invalidateQueries')

        inertiaMocks.post.mockImplementation((_url, _data, options) => {
            options?.onError?.()
            options?.onFinish?.()
        })

        const wrapper = mount(DemoExtensionsPage, {
            props: {
                extensionsTable: makeExtensionsPayload([makeExtensionRow(1)]),
                transport: createMockTransport<TableRow<ExtensionsCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        const cacheSection = wrapper.get('[data-testid="extensions-cache-panel"]')
        const flushButton = cacheSection.get('[data-testid="flush-table-cache"]')
        await flushButton.trigger('click')
        await flushPromises()

        expect(inertiaMocks.post).toHaveBeenCalledTimes(1)
        expect(removeQueriesSpy).not.toHaveBeenCalled()
        expect(invalidateQueriesSpy).not.toHaveBeenCalled()
        expect(cacheSection.find('[role="status"]').exists()).toBe(false)
        expect((flushButton.element as HTMLButtonElement).disabled).toBe(false)

        wrapper.unmount()
    })

    it('handles missing VueQueryPlugin (queryClient === null) safely on flush', async () => {
        inertiaMocks.post.mockImplementation((_url, _data, options) => {
            options?.onSuccess?.()
            options?.onFinish?.()
        })

        const wrapper = mount(DemoExtensionsPage, {
            props: {
                extensionsTable: makeExtensionsPayload([makeExtensionRow(1)]),
                transport: createMockTransport<TableRow<ExtensionsCells>>(),
            },
            global: {
                plugins: [TabulaPlugin],
            },
        })
        await flushPromises()

        const cacheSection = wrapper.get('[data-testid="extensions-cache-panel"]')
        const flushButton = cacheSection.get('[data-testid="flush-table-cache"]')
        await flushButton.trigger('click')
        await flushPromises()

        expect(inertiaMocks.post).toHaveBeenCalledWith(
            '/demo/extensions/flush-cache',
            {},
            expect.objectContaining({
                preserveScroll: true,
            }),
        )
        expect(cacheSection.get('[role="status"]').text()).toBe('Tagged server query cache flushed.')
        expect((flushButton.element as HTMLButtonElement).disabled).toBe(false)

        wrapper.unmount()
    })

    it('renders signed embed iframe and copy button on PublicEmbed.vue, and schedule registry on ScheduledExports.vue', async () => {
        const embedWrapper = mount(DemoPublicEmbedPage, {
            props: {
                embedUrl: 'https://example.test/tabula/embed/signed-token',
            },
        })
        await flushPromises()

        expect(embedWrapper.get('[data-testid="signed-embed-url"]').text()).toContain('signed-token')
        expect(embedWrapper.get('iframe').attributes('src')).toBe(
            'https://example.test/tabula/embed/signed-token',
        )
        expect(embedWrapper.get('[data-testid="open-embed-new-tab"]').attributes('href')).toBe(
            'https://example.test/tabula/embed/signed-token',
        )
        embedWrapper.unmount()

        const scheduleWrapper = mount(DemoScheduledExportsPage, {
            props: {
                scheduledExportsPreview: sampleScheduledExports,
            },
        })
        await flushPromises()

        const scheduleTable = scheduleWrapper.get('[data-testid="scheduled-exports-table"]')
        expect(scheduleTable.text()).toContain('daily_orders_csv')
        expect(scheduleTable.text()).toContain('0 2 * * *')
        expect(scheduleTable.text()).toContain('storage:exports')
        scheduleWrapper.unmount()
    })
})
