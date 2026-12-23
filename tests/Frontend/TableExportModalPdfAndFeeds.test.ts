import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import TableExportModal from '../../resources/js/components/TableExportModal.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    buildFeedItemUrl,
    sanitizeFeedUrl,
    useTableFeeds,
} from '../../resources/js/composables/useTableFeeds'
import { TabulaPlugin } from '../../resources/js/plugin'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    ExportRequestPayload,
    FeedCreateResponse,
    FeedListResponse,
    FeedRevokeResponse,
    FeedSubscriptionItem,
    TableInitialPayload,
} from '../../resources/js/types/wire'
import type { TableFeedsSchema } from '../../resources/js/types/schema'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

vi.mock('@inertiajs/vue3', () => ({
    router: {
        get: vi.fn(),
        reload: vi.fn(),
        prefetch: vi.fn(),
        visit: vi.fn(),
    },
}))

function sampleFeed(overrides: Partial<FeedSubscriptionItem> = {}): FeedSubscriptionItem {
    return {
        id: '01JFEED0000000000000000001',
        name: 'Q4 Delivery Schedule',
        format: 'ics',
        token_prefix: 'tb_fd_9a3f1c2e',
        columns: ['order_number', 'due_date'],
        expires_at: '2027-03-23T19:00:00Z',
        revoked_at: null,
        last_accessed_at: null,
        access_count: 4,
        created_at: '2026-12-23T19:00:00Z',
        status: 'active',
        ...overrides,
    }
}

function createMockHttpClient(
    handler: (req: TableHttpRequest) => Promise<TableHttpResponse<unknown>>,
): { client: TableHttpClient; spy: ReturnType<typeof vi.fn<(req: TableHttpRequest) => Promise<TableHttpResponse<unknown>>>> } {
    const spy = vi.fn<(req: TableHttpRequest) => Promise<TableHttpResponse<unknown>>>((req) =>
        handler(req),
    )
    return {
        client: {
            request<TResponse = unknown>(req: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
                return spy(req) as Promise<TableHttpResponse<TResponse>>
            },
        },
        spy,
    }
}

describe('TableExportModal PDF options & Live Data Feeds', () => {
    const activeScopes: EffectScope[] = []

    function stubBrowserDownload(): void {
        if (typeof URL.createObjectURL !== 'function') {
            Object.defineProperty(URL, 'createObjectURL', {
                value: vi.fn(() => 'blob:mock-pdf'),
                configurable: true,
            })
        }
        if (typeof URL.revokeObjectURL !== 'function') {
            Object.defineProperty(URL, 'revokeObjectURL', {
                value: vi.fn(),
                configurable: true,
            })
        }
        vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:mock-pdf')
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    }

    function createTable(
        payloadOverrides: Parameters<typeof createTablePayload>[0],
        httpClient?: TableHttpClient,
        exportHandler?: (payload: ExportRequestPayload) => Promise<unknown>,
        feedsSchemaOverride?: TableFeedsSchema | null,
    ) {
        const payload: TableInitialPayload = createTablePayload({
            columns: [
                createColumnSchema({ key: 'order_number', label: 'Order #' }),
                createColumnSchema({ key: 'due_date', label: 'Due Date' }),
                createColumnSchema({ key: 'status', label: 'Status' }),
            ],
            rows: [
                createTableRow({
                    _key: 'r1',
                    cells: { order_number: 'ORD-1', due_date: '2026-12-30', status: 'open' },
                }),
            ],
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 15,
                total: 25,
                last_page: 2,
            },
            ...payloadOverrides,
        })

        if (feedsSchemaOverride !== undefined) {
            payload.schema.feeds = feedsSchemaOverride
        }

        const transport = createMockTransport()
        const exportSpy = vi
            .spyOn(transport, 'requestExport')
            .mockImplementation(async (_endpoint: string, reqPayload: ExportRequestPayload) => {
                if (exportHandler) {
                    return (await exportHandler(reqPayload)) as Awaited<
                        ReturnType<typeof transport.requestExport>
                    >
                }
                return {
                    mode: 'download' as const,
                    filename: `orders.${reqPayload.format}`,
                    blob: new Blob(['%PDF-1.4'], { type: 'application/pdf' }),
                }
            })

        const scope = effectScope()
        activeScopes.push(scope)
        const table = scope.run(() =>
            useServerTable(payload, {
                transport,
                httpClient,
                syncUrl: false,
            }),
        )!

        return { table, exportSpy }
    }

    beforeEach(() => {
        stubBrowserDownload()
        document.body.innerHTML = ''
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        vi.restoreAllMocks()
    })

    it('sanitizes feed URLs strictly to http, https, webcal, or safe root-relative paths', () => {
        expect(sanitizeFeedUrl('https://app.example.com/orders/feeds/tb_fd_abc.ics')).toBe(
            'https://app.example.com/orders/feeds/tb_fd_abc.ics',
        )
        expect(sanitizeFeedUrl('http://localhost:8000/orders/feeds/tb_fd_abc.csv')).toBe(
            'http://localhost:8000/orders/feeds/tb_fd_abc.csv',
        )
        expect(sanitizeFeedUrl('webcal://app.example.com/orders/feeds/tb_fd_abc.ics')).toBe(
            'webcal://app.example.com/orders/feeds/tb_fd_abc.ics',
        )
        expect(sanitizeFeedUrl('/orders/feeds/tb_fd_abc.json')).toBe(
            '/orders/feeds/tb_fd_abc.json',
        )
        expect(sanitizeFeedUrl('javascript:alert(1)')).toBe('')
        expect(sanitizeFeedUrl('vbscript:msgbox(1)')).toBe('')
        expect(sanitizeFeedUrl('data:text/html,<script>alert(1)</script>')).toBe('')
        expect(sanitizeFeedUrl('//evil.example/feed.ics')).toBe('')
        expect(sanitizeFeedUrl('/\\evil.example/feed.ics')).toBe('')
        expect(sanitizeFeedUrl('https:alert(1)')).toBe('')
        expect(sanitizeFeedUrl('webcal:noauthority')).toBe('')
        expect(sanitizeFeedUrl('ftp://files.example.com/feed.csv')).toBe('')
        expect(sanitizeFeedUrl('not-a-url')).toBe('')
        expect(sanitizeFeedUrl(null)).toBe('')

        expect(buildFeedItemUrl('/orders/feeds/?tenant=1', 'feed/1')).toBe(
            '/orders/feeds/feed%2F1?tenant=1',
        )
    })

    it('shows PDF paper and orientation controls only for PDF when allowed and submits them', async () => {
        const { table, exportSpy } = createTable({
            schema: {
                name: 'orders',
                capabilities: { exports: true },
                exports: {
                    formats: [
                        { key: 'csv', label: 'CSV' },
                        { key: 'pdf', label: 'PDF (.pdf)' },
                    ],
                    allow_column_selection: true,
                    allow_scope_selection: true,
                    pdf: {
                        default_paper: 'a4',
                        default_orientation: 'auto',
                        allow_orientation_selection: true,
                        max_rows: 100,
                    },
                },
            },
        })

        const wrapper = mount(TableExportModal, {
            props: { table, open: true },
            global: { plugins: [TabulaPlugin] },
        })
        await flushPromises()

        expect(wrapper.find('[data-tabula-export-pdf-options]').exists()).toBe(false)

        await wrapper.find('[data-tabula-export-format="pdf"]').setValue(true)
        await flushPromises()

        expect(wrapper.find('[data-tabula-export-pdf-options]').exists()).toBe(true)
        await wrapper.find('[data-tabula-export-pdf-paper]').setValue('legal')
        await wrapper.find('[data-tabula-export-pdf-orientation]').setValue('landscape')
        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()

        expect(exportSpy).toHaveBeenCalledTimes(1)
        const submitted = exportSpy.mock.calls[0]?.[1]
        expect(submitted?.format).toBe('pdf')
        expect(submitted?.pdf_paper).toBe('legal')
        expect(submitted?.pdf_orientation).toBe('landscape')

        await wrapper.find('[data-tabula-export-format="csv"]').setValue(true)
        await flushPromises()
        expect(wrapper.find('[data-tabula-export-pdf-options]').exists()).toBe(false)

        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()
        const csvPayload = exportSpy.mock.calls[1]?.[1]
        expect(csvPayload?.format).toBe('csv')
        expect(csvPayload?.pdf_paper).toBeUndefined()
        expect(csvPayload?.pdf_orientation).toBeUndefined()

        wrapper.unmount()
    })

    it('hides PDF selectors when allow_orientation_selection is false and warns above max_rows', async () => {
        const { table } = createTable(
            {
                schema: {
                    name: 'orders',
                    capabilities: { exports: true },
                    exports: {
                        formats: [{ key: 'pdf', label: 'PDF (.pdf)' }],
                        allow_column_selection: true,
                        allow_scope_selection: true,
                        pdf: {
                            default_paper: 'letter',
                            default_orientation: 'portrait',
                            allow_orientation_selection: false,
                            max_rows: 10,
                        },
                    },
                },
                meta: {
                    mode: 'offset',
                    current_page: 1,
                    per_page: 15,
                    total: 25,
                    last_page: 2,
                },
            },
            undefined,
            async () => {
                throw new TableHttpError({
                    message: 'PDF export rows (25) exceed maximum allowed for PDF (10).',
                    status: 422,
                    code: 'pdf_max_rows_exceeded',
                    errors: { format: ['PDF export rows (25) exceed maximum allowed for PDF (10).'] },
                })
            },
        )

        const wrapper = mount(TableExportModal, {
            props: { table, open: true },
            global: { plugins: [TabulaPlugin] },
        })
        await flushPromises()

        expect(wrapper.find('[data-tabula-export-pdf-options]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-export-pdf-max-rows-warning]').text()).toContain('25')

        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[role="alert"]').text()).toContain('exceed maximum allowed for PDF')

        wrapper.unmount()
    })

    it('supports Live Data Feeds list, create, one-time URL & webcal:// copy, and revoke', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', {
            value: { writeText },
            configurable: true,
        })

        const createdFeed = sampleFeed({
            id: '01JFEEDNEW',
            name: 'Ops Calendar',
            format: 'ics',
            access_count: 0,
        })

        const { client, spy } = createMockHttpClient(async (req) => {
            if (req.method === 'GET' && req.url === '/orders/feeds') {
                const body: FeedListResponse = { feeds: [sampleFeed()] }
                return { status: 200, headers: {}, data: body }
            }
            if (req.method === 'POST' && req.url === '/orders/feeds') {
                const body: FeedCreateResponse = {
                    feed: createdFeed,
                    feed_url: 'https://app.example.com/orders/feeds/tb_fd_new.ics',
                    webcal_url: 'webcal://app.example.com/orders/feeds/tb_fd_new.ics',
                }
                return { status: 201, headers: {}, data: body }
            }
            if (req.method === 'DELETE' && req.url === '/orders/feeds/01JFEEDNEW') {
                const body: FeedRevokeResponse = {
                    ok: true,
                    id: '01JFEEDNEW',
                    revoked_at: '2026-12-23T20:00:00Z',
                }
                return { status: 200, headers: {}, data: body }
            }
            throw new Error(`Unexpected request: ${req.method} ${req.url}`)
        })

        const { table } = createTable(
            {
                schema: {
                    name: 'orders',
                    capabilities: { exports: true, feeds: true },
                    exports: {
                        formats: [{ key: 'csv', label: 'CSV' }],
                        allow_column_selection: true,
                        allow_scope_selection: true,
                    },
                },
                endpoints: {
                    feeds: '/orders/feeds',
                },
            },
            client,
            undefined,
            {
                enabled: true,
                formats: ['ics', 'csv', 'json'],
                can_create: true,
                default_ttl_days: 90,
                max_ttl_days: 365,
                max_rows: 1000,
                has_calendar_source: true,
            },
        )

        const wrapper = mount(TableExportModal, {
            props: { table, open: true },
            global: { plugins: [TabulaPlugin] },
        })
        await flushPromises()

        // Tabs visible and keyboard-navigable
        const exportTab = wrapper.find('[data-tabula-export-tab="export"]')
        const feedsTab = wrapper.find('[data-tabula-export-tab="feeds"]')
        expect(exportTab.attributes('aria-selected')).toBe('true')
        expect(feedsTab.attributes('aria-selected')).toBe('false')

        await exportTab.trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()

        expect(feedsTab.attributes('aria-selected')).toBe('true')
        expect(wrapper.find('[data-tabula-feeds-panel]').exists()).toBe(true)
        expect(wrapper.findAll('[data-tabula-feed-item]')).toHaveLength(1)
        expect(wrapper.text()).toContain('Q4 Delivery Schedule')
        expect(wrapper.text()).toContain('tb_fd_9a3f1c2e')

        await wrapper.find('[data-tabula-feed-name]').setValue('Ops Calendar')
        await wrapper.find('[data-tabula-feed-format]').setValue('ics')
        await wrapper.find('[data-tabula-feed-ttl]').setValue('30')
        await wrapper.find('[data-tabula-feed-form]').trigger('submit')
        await flushPromises()

        const postCall = spy.mock.calls.find(([req]) => req.method === 'POST')
        expect(postCall?.[0].body).toMatchObject({
            name: 'Ops Calendar',
            format: 'ics',
            ttl_days: 30,
        })

        expect(wrapper.find('[data-tabula-feed-created-banner]').exists()).toBe(true)
        expect(
            (wrapper.find('[data-tabula-feed-created-url]').element as HTMLInputElement).value,
        ).toBe('https://app.example.com/orders/feeds/tb_fd_new.ics')

        await wrapper.find('[data-tabula-feed-copy-url]').trigger('click')
        await flushPromises()
        expect(writeText).toHaveBeenCalledWith('https://app.example.com/orders/feeds/tb_fd_new.ics')

        await wrapper.find('[data-tabula-feed-copy-webcal]').trigger('click')
        await flushPromises()
        expect(writeText).toHaveBeenCalledWith('webcal://app.example.com/orders/feeds/tb_fd_new.ics')

        // Revoking the newly created feed requires two-step confirmation, clears its one-time URL banner, and marks it revoked
        const revokeButtons = wrapper.findAll('[data-tabula-feed-revoke]')
        await revokeButtons[0]!.trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-feed-created-banner]').exists()).toBe(true)
        const confirmRevokeBtn = wrapper.find('[data-tabula-feed-confirm-revoke]')
        expect(confirmRevokeBtn.exists()).toBe(true)
        await confirmRevokeBtn.trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-feed-created-banner]').exists()).toBe(false)
        expect(wrapper.text()).toContain('Revoked')
        expect(wrapper.findAll('[data-tabula-feed-revoke]')).toHaveLength(1)

        wrapper.unmount()
    })

    it('opens directly onto Feeds tab when exports are disabled and feeds are enabled', async () => {
        const { client } = createMockHttpClient(async () => ({
            status: 200,
            headers: {},
            data: { feeds: [] } satisfies FeedListResponse,
        }))

        const { table } = createTable(
            {
                schema: {
                    name: 'orders',
                    capabilities: { exports: false, feeds: true },
                    exports: null,
                },
                endpoints: {
                    feeds: '/orders/feeds',
                },
            },
            client,
            undefined,
            {
                enabled: true,
                formats: ['ics', 'csv', 'json'],
                can_create: true,
                default_ttl_days: 90,
                max_ttl_days: 180,
                max_rows: 1000,
                has_calendar_source: false,
            },
        )

        const wrapper = mount(TableExportModal, {
            props: { table, open: true },
            global: { plugins: [TabulaPlugin] },
        })
        await flushPromises()

        expect(wrapper.find('[role="tablist"]').exists()).toBe(false)
        const dialog = wrapper.find('[role="dialog"]')
        const titleId = dialog.attributes('aria-labelledby')
        expect(titleId).toBeTruthy()
        expect(wrapper.find(`[id="${titleId}"]`).text()).toBe('Live Data Feeds')
        expect(wrapper.find('[data-tabula-feeds-panel]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-export-submit]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-feed-empty]').exists()).toBe(true)

        // ICS is disabled and format defaults to csv when calendar source is unavailable
        const formatSelect = wrapper.find('[data-tabula-feed-format]').element as HTMLSelectElement
        expect(formatSelect.value).toBe('csv')
        expect(formatSelect.options[0]?.disabled).toBe(true)
        expect(wrapper.text()).toContain('Calendar (.ics) feeds require')

        wrapper.unmount()
    })

    it('drops unsafe created feed URLs, clears one-time secrets on close, and aborts on dispose', async () => {
        let abortSignal: AbortSignal | undefined
        const { client } = createMockHttpClient(async (req) => {
            abortSignal = req.signal
            if (req.method === 'POST') {
                return {
                    status: 201,
                    headers: {},
                    data: {
                        feed: sampleFeed({ id: 'unsafe-1', format: 'csv' }),
                        feed_url: 'javascript:alert(1)',
                        webcal_url: 'javascript:alert(2)',
                    } satisfies FeedCreateResponse,
                }
            }
            return new Promise(() => {})
        })

        const scope = effectScope()
        const feeds = scope.run(() =>
            useTableFeeds({
                endpoints: {
                    page: null,
                    get: '/orders/data',
                    set: null,
                    action: null,
                    action_modal: null,
                    action_status: null,
                    export: null,
                    import_template: null,
                    import_preview: null,
                    import: null,
                    filter_options: null,
                    row_details: null,
                    scoped: null,
                    feeds: '/orders/feeds',
                },
                httpClient: client,
            }),
        )!

        const created = await feeds.createFeed({ name: 'Bad URL', format: 'csv' })
        expect(created).toBeNull()
        expect(feeds.lastCreated.value).toBeNull()

        void feeds.fetchFeeds()
        expect(abortSignal?.aborted).toBe(false)
        scope.stop()
        expect(abortSignal?.aborted).toBe(true)
    })

    it('clears one-time URL banner when modal open prop becomes false', async () => {
        const { client } = createMockHttpClient(async (req) => {
            if (req.method === 'GET') {
                return { status: 200, headers: {}, data: { feeds: [] } satisfies FeedListResponse }
            }
            return {
                status: 201,
                headers: {},
                data: {
                    feed: sampleFeed({ id: '01JCLOSE', format: 'json' }),
                    feed_url: 'https://app.example.com/orders/feeds/tb_fd_close.json',
                } satisfies FeedCreateResponse,
            }
        })

        const { table } = createTable(
            {
                schema: {
                    name: 'orders',
                    capabilities: { exports: false, feeds: true },
                    exports: null,
                },
                endpoints: { feeds: '/orders/feeds' },
            },
            client,
            undefined,
            {
                enabled: true,
                formats: ['json'],
                can_create: true,
                default_ttl_days: 90,
                max_ttl_days: 365,
                max_rows: 1000,
                has_calendar_source: false,
            },
        )

        const wrapper = mount(TableExportModal, {
            props: { table, open: true },
            global: { plugins: [TabulaPlugin] },
        })
        await flushPromises()

        await wrapper.find('[data-tabula-feed-name]').setValue('JSON Feed')
        await wrapper.find('[data-tabula-feed-form]').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-feed-created-banner]').exists()).toBe(true)

        await wrapper.setProps({ open: false })
        await flushPromises()
        await wrapper.setProps({ open: true })
        await flushPromises()
        expect(wrapper.find('[data-tabula-feed-created-banner]').exists()).toBe(false)

        wrapper.unmount()
    })
})
