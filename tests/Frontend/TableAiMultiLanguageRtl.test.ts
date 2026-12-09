import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiImportAssistResponse,
    AiQueryProposalResponse,
    AiSummaryResponse,
    ImportPreviewResponse,
} from '../../resources/js/types/wire'
import tabula from '../../resources/js/vite-plugin.mjs'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

const PHYSICAL_DIRECTIONAL_CLASS_RE =
    /(?:^|\s)(?:(?:ml|mr|pl|pr|left|right|border-l|border-r)-[^\s]+|text-left|text-right)(?=\s|$)/

function assertNoPhysicalDirectionalClasses(rootEl: Element): void {
    const elements = [rootEl, ...Array.from(rootEl.querySelectorAll('*'))]
    for (const el of elements) {
        const cls = el.getAttribute('class') ?? ''
        expect(cls, `Unexpected physical directional class on <${el.tagName.toLowerCase()}>: "${cls}"`).not.toMatch(
            PHYSICAL_DIRECTIONAL_CLASS_RE,
        )
    }
}

function createStubHttpClient(
    handler: (
        req: TableHttpRequest,
    ) => TableHttpResponse | Promise<TableHttpResponse>,
): {
    client: TableHttpClient
    calls: TableHttpRequest[]
} {
    const calls: TableHttpRequest[] = []
    const client: TableHttpClient = {
        async request<TResponse = unknown>(
            input: TableHttpRequest,
        ): Promise<TableHttpResponse<TResponse>> {
            calls.push(input)
            const response = await handler(input)
            return response as TableHttpResponse<TResponse>
        },
    }
    return { client, calls }
}

function createMultiLanguagePayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_i18n',
            locale: 'en',
            dir: 'ltr',
            capabilities: {
                ai_query: true,
                ai_summarize: true,
                ai_import_assist: true,
                ai_multi_language: true,
                imports: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: true,
                import_assist: true,
                multi_language: true,
                response_locale_mode: 'match_prompt',
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: ['Muéstrame pedidos pendientes en USD'],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            imports: overrides?.schema?.imports ?? {
                formats: ['csv'],
                max_rows: 500,
                max_file_size_kb: 2048,
                columns: [
                    { key: 'email', label: 'Email', required: true, default: null },
                    { key: 'total', label: 'Total', required: false, default: null },
                ],
            },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'total', label: 'Total', sortable: true }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [{ value: 'pending', label: 'Pending' }],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, total: 1500 } }),
        ],
    })
}

describe('FEAT-33: AI Multi-Language & RTL', () => {
    const activeScopes: EffectScope[] = []
    const tempDirs: string[] = []

    function createScopedTable(
        ...args: Parameters<typeof useServerTable>
    ): ReturnType<typeof useServerTable> {
        const scope = effectScope()
        activeScopes.push(scope)
        let instance: ReturnType<typeof useServerTable> | undefined
        scope.run(() => {
            instance = useServerTable(...args)
        })
        if (!instance) {
            throw new Error('Failed to create scoped table.')
        }
        return instance
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    it('keeps resources/js/utils/locale.ts strictly in lazy AI chunks (0 KB entry bundle impact)', async () => {
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-ai-i18n-vite-'))
        tempDirs.push(projectRoot)
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')

        const vendorPkgParent = path.join(projectRoot, 'vendor', 'resurgencebird')
        fs.mkdirSync(vendorPkgParent, { recursive: true })
        fs.symlinkSync(packageRoot, path.join(vendorPkgParent, 'tabulaplus'), 'dir')
        fs.symlinkSync(
            path.join(packageRoot, 'node_modules'),
            path.join(projectRoot, 'node_modules'),
            'dir',
        )
        const entryPath = path.join(projectRoot, 'entry.ts')
        fs.writeFileSync(
            entryPath,
            `import { DataTable } from '@tabula'\nexport { DataTable }\n`,
            'utf8',
        )

        const result = await build({
            root: projectRoot,
            logLevel: 'silent',
            plugins: [tabula({ hasTanStackQuery: false }), vue()],
            build: {
                write: false,
                minify: true,
                rollupOptions: { input: entryPath },
            },
        })
        const rawOutputs = Array.isArray(result) ? result : [result]
        const chunks = rawOutputs
            .flatMap((item) => ('output' in item ? item.output : []))
            .filter(
                (chunk): chunk is Extract<typeof chunk, { type: 'chunk' }> =>
                    chunk.type === 'chunk',
            )

        const entryChunk = chunks.find((c) => c.isEntry)
        expect(entryChunk).toBeDefined()
        const entryModules = entryChunk?.moduleIds ?? []
        const asyncModules = chunks.filter((c) => !c.isEntry).flatMap((c) => c.moduleIds)

        expect(entryModules.some((id) => id.endsWith('/utils/locale.ts'))).toBe(false)
        expect(asyncModules.some((id) => id.endsWith('/utils/locale.ts'))).toBe(true)
    }, 30_000)

    it('useTableAi exposes canMultiLanguage, forwards response_locale only when enabled, and tracks lastAppliedLocale/Dir across Apply & Undo', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: 'prop-ar-1',
            schema_hash: 'mock-schema-hash',
            patch: { filters: { status: 'pending' } },
            validated_state: createMultiLanguagePayload().state,
            applied_chips: [{ type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' }],
            explanation: 'عرض الطلبات المعلقة',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
            response_locale: 'ar',
            response_dir: 'rtl',
        }
        const summary: AiSummaryResponse = {
            headline: 'ملخص الطلبات',
            bullets: ['تم العثور على 12 طلباً'],
            anomalies: [],
            suggested_follow_ups: [],
            based_on_row_count: 12,
            included_row_sample: false,
            cached: false,
            generated_at: '2026-01-01T00:00:00Z',
            response_locale: 'ar',
            response_dir: 'rtl',
        }

        const { client, calls } = createStubHttpClient((req) => ({
            status: 200,
            headers: {},
            data: req.url.endsWith('/ai/summarize') ? summary : proposal,
        }))

        const disabledPayload = createMultiLanguagePayload({
            schema: {
                capabilities: {
                    ai_query: true,
                    ai_summarize: true,
                    ai_multi_language: false,
                },
                ai: {
                    query: true,
                    summarize: true,
                    multi_language: false,
                },
            },
        })
        const disabledTable = createScopedTable(disabledPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(disabledTable.ai.canMultiLanguage.value).toBe(false)
        await disabledTable.ai.submitAiQuery('pending orders', { responseLocale: 'es' })
        await disabledTable.ai.requestAiSummary('focus', { responseLocale: 'fr' })
        expect(calls[0]?.body).not.toHaveProperty('response_locale')
        expect(calls[1]?.body).not.toHaveProperty('response_locale')

        const enabledTable = createScopedTable(createMultiLanguagePayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(enabledTable.ai.canMultiLanguage.value).toBe(true)
        expect(enabledTable.ai.lastAppliedLocale.value).toBeNull()
        expect(enabledTable.ai.lastAppliedDir.value).toBeNull()

        await enabledTable.ai.submitAiQuery('pending orders', { responseLocale: '   ' })
        expect(calls[2]?.body).not.toHaveProperty('response_locale')

        await enabledTable.ai.submitAiQuery('الطلبات المعلقة', { responseLocale: ' ar-SA ' })
        expect(calls[3]?.body).toMatchObject({ response_locale: 'ar-SA' })

        await enabledTable.ai.requestAiSummary('الاحصائيات', { responseLocale: 'he' })
        expect(calls[4]?.body).toMatchObject({ response_locale: 'he' })

        enabledTable.ai.applyAiProposal()
        await flushPromises()
        expect(enabledTable.ai.lastAppliedLocale.value).toBe('ar')
        expect(enabledTable.ai.lastAppliedDir.value).toBe('rtl')

        enabledTable.ai.undoLastAiQuery()
        await flushPromises()
        expect(enabledTable.ai.lastAppliedLocale.value).toBeNull()
        expect(enabledTable.ai.lastAppliedDir.value).toBeNull()
    })

    it('renders TableAiAssistantBar with dir=auto input, Arabic RTL prose, locale badge, BiDi chips/dropped fields, and logical CSS', async () => {
        const transport = createMockTransport()
        let nextProposal: AiQueryProposalResponse = {
            proposal_id: 'prop-ar-bar',
            schema_hash: 'mock-schema-hash',
            patch: { filters: { status: 'pending' } },
            validated_state: createMultiLanguagePayload().state,
            applied_chips: [
                { type: 'filter', key: 'status', label: 'الحالة', value_label: 'USD >= 500' },
            ],
            explanation: 'تمت تصفية الطلبات المعلقة بعملة USD.',
            confidence: 0.94,
            ambiguities: ['تم افتراض العملة USD'],
            dropped_fields: ['filters.estado', 'sort.0.direction'],
            cached: false,
            response_locale: 'ar',
            response_dir: 'rtl',
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: nextProposal,
        }))

        const wrapper = mount(DataTable, {
            props: {
                initial: createMultiLanguagePayload(),
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const bar = wrapper.find('[data-tabula-ai-assistant-bar]')
        const input = wrapper.find('[data-tabula-ai-prompt-input]')
        expect(input.attributes('dir')).toBe('auto')

        await input.setValue('الطلبات المعلقة')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        const explanation = wrapper.find('[data-tabula-ai-explanation]')
        expect(explanation.attributes('lang')).toBe('ar')
        expect(explanation.attributes('dir')).toBe('rtl')
        expect(explanation.classes()).toContain('text-start')

        const ambiguities = wrapper.find('[data-tabula-ai-ambiguities]')
        expect(ambiguities.attributes('lang')).toBe('ar')
        expect(ambiguities.attributes('dir')).toBe('rtl')
        expect(ambiguities.classes()).toContain('text-start')

        const localeBadge = wrapper.find('[data-tabula-ai-response-locale]')
        expect(localeBadge.exists()).toBe(true)
        expect(localeBadge.text()).toBe('AR')
        expect(localeBadge.attributes('aria-label')).toBe('Response language: ar')

        const chipBdi = wrapper.find('[data-tabula-ai-proposal-chip="filter:status"] bdi')
        expect(chipBdi.exists()).toBe(true)
        expect(chipBdi.attributes('dir')).toBe('auto')
        expect(chipBdi.text()).toBe('USD >= 500')

        const droppedBdis = wrapper.findAll('[data-tabula-ai-dropped-warning] bdi')
        expect(droppedBdis).toHaveLength(2)
        expect(droppedBdis.map((b) => b.attributes('dir'))).toEqual(['ltr', 'ltr'])
        expect(droppedBdis.map((b) => b.text())).toEqual(['filters.estado', 'sort.0.direction'])

        const liveRegion = bar.find('[aria-live="polite"]')
        expect(liveRegion.attributes('lang')).toBe('ar')
        expect(liveRegion.attributes('dir')).toBe('rtl')

        assertNoPhysicalDirectionalClasses(bar.element)

        // Apply proposal -> applied banner explanation uses <bdi lang="ar" dir="rtl">
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        const appliedBdi = wrapper.find('bdi[data-tabula-ai-applied-explanation]')
        expect(appliedBdi.exists()).toBe(true)
        expect(appliedBdi.attributes('lang')).toBe('ar')
        expect(appliedBdi.attributes('dir')).toBe('rtl')
        expect(appliedBdi.text()).toBe('تمت تصفية الطلبات المعلقة بعملة USD.')
        expect(liveRegion.attributes('lang')).toBe('en')
        expect(liveRegion.attributes('dir')).toBe('ltr')

        // Spanish proposal on English table shows ES badge + lang="es" dir="ltr"
        nextProposal = {
            ...nextProposal,
            proposal_id: 'prop-es-bar',
            explanation: 'Mostrando pedidos pendientes.',
            ambiguities: [],
            dropped_fields: [],
            response_locale: 'es',
            response_dir: 'ltr',
        }
        await input.setValue('pedidos pendientes')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-explanation]').attributes('lang')).toBe('es')
        expect(wrapper.find('[data-tabula-ai-explanation]').attributes('dir')).toBe('ltr')
        expect(wrapper.find('[data-tabula-ai-response-locale]').text()).toBe('ES')
        expect(wrapper.find('[data-tabula-ai-response-locale]').attributes('aria-label')).toBe(
            'Response language: es',
        )

        // Same primary language ('en-GB' on 'en') hides badge
        nextProposal = {
            ...nextProposal,
            proposal_id: 'prop-en-gb',
            explanation: 'Showing pending orders.',
            response_locale: 'en-GB',
            response_dir: 'ltr',
        }
        await input.setValue('pending orders')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-response-locale]').exists()).toBe(false)

        // Omitted response_dir derives RTL from response_locale ('he')
        nextProposal = {
            proposal_id: 'prop-he-derived',
            schema_hash: 'mock-schema-hash',
            patch: { filters: { status: 'pending' } },
            validated_state: createMultiLanguagePayload().state,
            applied_chips: [
                { type: 'filter', key: 'status', label: 'סטטוס', value_label: 'ממתין' },
            ],
            explanation: 'מציג הזמנות ממתינות.',
            confidence: 0.92,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
            response_locale: 'he',
        }
        await input.setValue('הזמנות ממתינות')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-explanation]').attributes('lang')).toBe('he')
        expect(wrapper.find('[data-tabula-ai-explanation]').attributes('dir')).toBe('rtl')
        expect(wrapper.find('[data-tabula-ai-response-locale]').text()).toBe('HE')

        wrapper.unmount()
    })

    it('contains zero v-html and zero physical directional Tailwind classes in AI component SFC templates', () => {
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const componentsDir = path.resolve(currentDir, '../../resources/js/components')

        for (const file of [
            'TableAiAssistantBar.vue',
            'TableAiSummaryDrawer.vue',
            'TableAiImportSuggestions.vue',
        ]) {
            const source = fs.readFileSync(path.join(componentsDir, file), 'utf8')
            expect(source, `${file} must never use v-html`).not.toContain('v-html')
            const templateMatch = /<template>([\s\S]*)<\/template>/.exec(source)
            const templateBody = templateMatch?.[1] ?? ''
            expect(templateBody, `${file} template must use logical directional classes only`).not.toMatch(
                /(?:^|[\s"'`])(?:(?:ml|mr|pl|pr|left|right|border-l|border-r)-[^\s"'`]+|text-left|text-right)(?=[\s"'`]|$)/,
            )
        }
    })

    it('renders TableAiAssistantBar in disabled mode using schema locale/dir without locale badge', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: 'prop-disabled',
            schema_hash: 'mock-schema-hash',
            patch: { filters: { status: 'pending' } },
            validated_state: createMultiLanguagePayload().state,
            applied_chips: [{ type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' }],
            explanation: 'Showing pending orders.',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createMultiLanguagePayload({
            schema: {
                locale: 'en',
                dir: 'ltr',
                capabilities: { ai_query: true, ai_multi_language: false },
                ai: { query: true, multi_language: false },
            },
        })
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('pending')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-explanation]').attributes('lang')).toBe('en')
        expect(wrapper.find('[data-tabula-ai-explanation]').attributes('dir')).toBe('ltr')
        expect(wrapper.find('[data-tabula-ai-response-locale]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('renders TableAiSummaryDrawer with dir=auto input, Hebrew RTL prose, <bdi> metric, UI-locale chrome, and localized row count', async () => {
        const transport = createMockTransport()
        const summary: AiSummaryResponse = {
            headline: 'סיכום הזמנות לרבעון',
            bullets: ['42 הזמנות תואמות'],
            anomalies: [
                {
                    severity: 'warning',
                    title: 'עלייה בהחזרים',
                    detail: 'ירידה בהכנסות נטו',
                    metric: '-18.4%',
                },
            ],
            suggested_follow_ups: ['הצג הזמנות פתוחות'],
            based_on_row_count: 42,
            included_row_sample: false,
            cached: false,
            generated_at: '2026-01-01T00:00:00Z',
            response_locale: 'he',
            response_dir: 'rtl',
        }
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: summary,
        }))

        const payload = createMultiLanguagePayload({
            schema: {
                locale: 'en',
                dir: 'ltr',
                i18n: {
                    ai: {
                        summary_based_on_rows: 'Computed from :count matching records',
                    },
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-summarize-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const drawer = wrapper.find('[data-tabula-ai-summary-drawer]')
        expect(wrapper.find('[data-tabula-ai-summary-focus-input]').attributes('dir')).toBe('auto')

        const content = wrapper.find('[data-tabula-ai-summary-content]')
        expect(content.attributes('lang')).toBe('he')
        expect(content.attributes('dir')).toBe('rtl')
        expect(content.classes()).toContain('text-start')

        expect(wrapper.find('[data-tabula-ai-summary-headline]').attributes('lang')).toBe('he')
        expect(wrapper.find('[data-tabula-ai-summary-headline]').attributes('dir')).toBe('rtl')
        expect(wrapper.find('[data-tabula-ai-summary-bullets]').attributes('lang')).toBe('he')
        expect(wrapper.find('[data-tabula-ai-summary-bullets]').attributes('dir')).toBe('rtl')

        const anomaly = wrapper.find('[data-tabula-ai-anomaly="warning"]')
        expect(anomaly.attributes('lang')).toBe('he')
        expect(anomaly.attributes('dir')).toBe('rtl')
        const metricBdi = anomaly.find('bdi')
        expect(metricBdi.exists()).toBe(true)
        expect(metricBdi.attributes('dir')).toBe('auto')
        expect(metricBdi.text()).toBe('-18.4%')

        const followUp = wrapper.find('[data-tabula-ai-follow-up]')
        expect(followUp.attributes('lang')).toBe('he')
        expect(followUp.attributes('dir')).toBe('rtl')

        const rowCountText = content.find('p')
        expect(rowCountText.attributes('lang')).toBe('en')
        expect(rowCountText.attributes('dir')).toBe('ltr')
        expect(rowCountText.text()).toBe('Computed from 42 matching records')

        for (const h5 of content.findAll('h5')) {
            expect(h5.attributes('lang')).toBe('en')
            expect(h5.attributes('dir')).toBe('ltr')
        }

        assertNoPhysicalDirectionalClasses(drawer.element)
        wrapper.unmount()
    })

    it('renders TableAiImportSuggestions with Arabic RTL prose, <bdi> headers/examples, rtl:rotate-180 arrows, and localized Rationale', async () => {
        const transport = createMockTransport()
        const preview: ImportPreviewResponse = {
            import_token: 'imp_tok_ar',
            headers: ['البريد الإلكتروني', 'الإجمالي'],
            detected_mapping: {},
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            total_rows: 3,
            valid_rows: 3,
            invalid_rows: 0,
            sample_rows: [],
            errors: [],
        }
        transport.enqueueImportPreviewResponse(preview)

        const assistResponse: AiImportAssistResponse = {
            import_token: 'imp_tok_ar',
            suggestions: [
                {
                    column_key: 'email',
                    suggested_header: 'cust_email',
                    confidence: 0.96,
                    reason: 'العمود يطابق البريد الإلكتروني للعميل',
                    source: 'ai',
                },
            ],
            normalizations: [
                {
                    column_key: 'total',
                    header: 'الإجمالي',
                    kind: 'currency_strip',
                    description: 'إزالة رمز العملة والفواصل',
                    example_before: '$1,250.00',
                    example_after: '1250.00',
                },
            ],
            unmapped_headers: [],
            warnings: ['تم تجاهل عمود غير معروف'],
            cached: false,
            response_locale: 'ar',
            response_dir: 'rtl',
        }
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: assistResponse,
        }))

        const payload = createMultiLanguagePayload({
            schema: {
                i18n: {
                    ai: {
                        import_rationale: 'التعليل',
                    },
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-import-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const file = new File(['cust_email,total\na@b.com,$1,250.00'], 'orders.csv', {
            type: 'text/csv',
        })
        const fileInput = wrapper.find<HTMLInputElement>('[data-tabula-import-file]')
        Object.defineProperty(fileInput.element, 'files', { value: [file], configurable: true })
        await fileInput.trigger('change')
        await wrapper.find('[data-tabula-import-preview-btn]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-import-assist-trigger]').trigger('click')
        await flushPromises()

        const panel = wrapper.find('[data-tabula-ai-import-suggestions]')
        const warnings = panel.find('[data-tabula-ai-import-warnings]')
        expect(warnings.exists()).toBe(true)
        expect(warnings.attributes('lang')).toBe('ar')
        expect(warnings.attributes('dir')).toBe('rtl')
        expect(warnings.classes()).toContain('text-start')

        const details = panel.find('details')
        expect(details.find('summary').text()).toBe('التعليل')
        const reasonEl = details.find('p')
        expect(reasonEl.attributes('lang')).toBe('ar')
        expect(reasonEl.attributes('dir')).toBe('rtl')
        expect(reasonEl.classes()).toContain('text-start')

        const headerBdi = panel.find('ul:not([data-tabula-ai-import-warnings]) bdi')
        expect(headerBdi.exists()).toBe(true)
        expect(headerBdi.attributes('dir')).toBe('auto')
        expect(headerBdi.text()).toBe('cust_email')

        const normPanel = panel.find('[data-tabula-ai-import-normalizations]')
        const normDesc = normPanel.find('li p:first-of-type')
        expect(normDesc.attributes('lang')).toBe('ar')
        expect(normDesc.attributes('dir')).toBe('rtl')
        expect(normDesc.classes()).toContain('text-start')
        expect(normPanel.text()).toContain('$1,250.00 → 1250.00')

        const exampleBdis = normPanel.findAll('bdi')
        expect(exampleBdis.map((b) => b.attributes('dir'))).toEqual(['auto', 'auto'])
        expect(exampleBdis.map((b) => b.text())).toEqual(['$1,250.00', '1250.00'])

        const arrows = panel.findAll('span').filter((s) => s.text() === '→')
        expect(arrows).toHaveLength(2)
        for (const arrow of arrows) {
            expect(arrow.classes()).toContain('inline-block')
            expect(arrow.classes()).toContain('rtl:rotate-180')
        }

        assertNoPhysicalDirectionalClasses(panel.element)
        wrapper.unmount()
    })
})
