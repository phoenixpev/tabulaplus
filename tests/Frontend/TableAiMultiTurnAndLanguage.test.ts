import { flushPromises, mount } from '@vue/test-utils'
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
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type {
    AiQueryPatch,
    AiQueryProposalResponse,
    AiQueryRequestPayload,
} from '../../resources/js/types/wire'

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
        expect(
            cls,
            `Unexpected physical directional class on <${el.tagName.toLowerCase()}>: "${cls}"`,
        ).not.toMatch(PHYSICAL_DIRECTIONAL_CLASS_RE)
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

function createMultiTurnAndLanguagePayload(
    overrides?: Parameters<typeof createTablePayload>[0],
) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_ai_combo',
            locale: 'en',
            dir: 'ltr',
            capabilities: {
                ai_query: true,
                ai_multi_turn: true,
                ai_multi_language: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: false,
                import_assist: false,
                multi_language: true,
                response_locale_mode: 'match_prompt',
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: ['Pending USD orders'],
                allow_row_sample: false,
                multi_turn: true,
                max_turns: 5,
                ...(overrides?.schema?.ai ?? {}),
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
                options: [
                    { value: 'pending', label: 'Pending' },
                    { value: 'paid', label: 'Paid' },
                ],
            }),
            createFilterSchema({
                key: 'currency',
                label: 'Currency',
                type: 'select',
                options: [
                    { value: 'USD', label: 'USD' },
                    { value: 'EUR', label: 'EUR' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, total: 5000 } }),
        ],
    })
}

function makeProposal(
    id: string,
    patch: AiQueryPatch,
    explanation: string,
    locale?: string | null,
    dir?: 'ltr' | 'rtl' | null,
): AiQueryProposalResponse {
    return {
        proposal_id: id,
        schema_hash: 'mock-schema-hash',
        patch,
        validated_state: createMultiTurnAndLanguagePayload().state,
        applied_chips: [{ type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' }],
        explanation,
        confidence: 0.94,
        ambiguities: [],
        dropped_fields: [],
        cached: false,
        ...(locale !== undefined ? { response_locale: locale } : {}),
        ...(dir !== undefined ? { response_dir: dir } : {}),
    }
}

describe('FEAT-23 + FEAT-33: AI Multi-Turn + Multi-Language & RTL Integration', () => {
    const activeScopes: EffectScope[] = []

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
        document.body.innerHTML = ''
    })

    it('forwards both history and response_locale and keeps lastAppliedLocale/Dir synced across apply, stepBackToTurn, undoLastAiQuery, and resetConversation', async () => {
        const transport = createMockTransport()
        const proposals: AiQueryProposalResponse[] = [
            makeProposal(
                'p-ar',
                { filters: { status: 'pending' } },
                'تمت تصفية الطلبات المعلقة.',
                'ar',
                'rtl',
            ),
            makeProposal(
                'p-es',
                { filters: { currency: 'USD' } },
                'Filtrado por moneda USD.',
                'es',
                'ltr',
            ),
            makeProposal(
                'p-en',
                { sort: [{ column: 'total', direction: 'desc' }] },
                'Sorted by total descending.',
            ),
        ]
        let idx = 0
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposals[idx++]!,
        }))

        const table = createScopedTable(createMultiTurnAndLanguagePayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        expect(table.ai.canMultiTurn.value).toBe(true)
        expect(table.ai.canMultiLanguage.value).toBe(true)
        expect(table.ai.maxTurns.value).toBe(5)
        expect(table.ai.lastAppliedLocale.value).toBeNull()
        expect(table.ai.lastAppliedDir.value).toBeNull()

        // Turn 1: Arabic RTL
        await table.ai.submitAiQuery('الطلبات المعلقة', { responseLocale: 'ar' })
        const body1 = calls[0]?.body as AiQueryRequestPayload
        expect(body1.response_locale).toBe('ar')
        expect('history' in body1).toBe(false)

        table.ai.applyAiProposal()
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(1)
        expect(table.ai.lastAppliedLocale.value).toBe('ar')
        expect(table.ai.lastAppliedDir.value).toBe('rtl')
        expect(table.ai.conversationHistory.value[0]?.response_locale).toBe('ar')
        expect(table.ai.conversationHistory.value[0]?.response_dir).toBe('rtl')

        // Turn 2: Spanish LTR (must send both wire history and response_locale)
        await table.ai.submitAiQuery('solo pedidos en USD', { responseLocale: 'es' })
        const body2 = calls[1]?.body as AiQueryRequestPayload
        expect(body2.response_locale).toBe('es')
        expect(body2.history).toEqual([
            {
                prompt: 'الطلبات المعلقة',
                applied_explanation: 'تمت تصفية الطلبات المعلقة.',
                applied_patch: { filters: { status: 'pending' } },
            },
        ])
        expect('response_locale' in (body2.history?.[0] ?? {})).toBe(false)
        expect('response_dir' in (body2.history?.[0] ?? {})).toBe(false)

        table.ai.applyAiProposal()
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(2)
        expect(table.ai.lastAppliedLocale.value).toBe('es')
        expect(table.ai.lastAppliedDir.value).toBe('ltr')

        // Turn 3: Omitted locale/dir resets applied locale/dir to null and omits keys from turn entry
        await table.ai.submitAiQuery('sort by total desc')
        const body3 = calls[2]?.body as AiQueryRequestPayload
        expect(body3.history).toHaveLength(2)
        expect('response_locale' in body3).toBe(false)

        table.ai.applyAiProposal()
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(3)
        expect(table.ai.lastAppliedLocale.value).toBeNull()
        expect(table.ai.lastAppliedDir.value).toBeNull()
        expect('response_locale' in (table.ai.conversationHistory.value[2] ?? {})).toBe(false)
        expect('response_dir' in (table.ai.conversationHistory.value[2] ?? {})).toBe(false)

        // stepBackToTurn(2) restores Turn 2 ('es' / 'ltr')
        table.ai.stepBackToTurn(2)
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(2)
        expect(table.ai.lastAppliedLocale.value).toBe('es')
        expect(table.ai.lastAppliedDir.value).toBe('ltr')
        expect(table.ai.lastAppliedExplanation.value).toBe('Filtrado por moneda USD.')

        // stepBackToTurn(1) restores Turn 1 ('ar' / 'rtl')
        table.ai.stepBackToTurn(1)
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(1)
        expect(table.ai.lastAppliedLocale.value).toBe('ar')
        expect(table.ai.lastAppliedDir.value).toBe('rtl')
        expect(table.ai.lastAppliedExplanation.value).toBe('تمت تصفية الطلبات المعلقة.')

        // stepBackToTurn(0) clears locale/dir to null
        table.ai.stepBackToTurn(0)
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(0)
        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.ai.lastAppliedLocale.value).toBeNull()
        expect(table.ai.lastAppliedDir.value).toBeNull()

        // Re-apply Turn 1 & Turn 2 -> undoLastAiQuery() restores Turn 1 ('ar'/'rtl'), second undo clears to null
        idx = 0
        await table.ai.submitAiQuery('الطلبات المعلقة', { responseLocale: 'ar' })
        table.ai.applyAiProposal()
        await table.ai.submitAiQuery('solo pedidos en USD', { responseLocale: 'es' })
        table.ai.applyAiProposal()
        await flushPromises()

        table.ai.undoLastAiQuery()
        await flushPromises()
        expect(table.ai.lastAppliedLocale.value).toBe('ar')
        expect(table.ai.lastAppliedDir.value).toBe('rtl')

        table.ai.undoLastAiQuery()
        await flushPromises()
        expect(table.ai.lastAppliedLocale.value).toBeNull()
        expect(table.ai.lastAppliedDir.value).toBeNull()

        // Re-apply Turn 1 & Turn 2 -> resetConversation() clears locale/dir while keeping filters
        idx = 0
        await table.ai.submitAiQuery('الطلبات المعلقة', { responseLocale: 'ar' })
        table.ai.applyAiProposal()
        await table.ai.submitAiQuery('solo pedidos en USD', { responseLocale: 'es' })
        table.ai.applyAiProposal()
        await flushPromises()

        table.ai.resetConversation()
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(0)
        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.ai.lastAppliedLocale.value).toBeNull()
        expect(table.ai.lastAppliedDir.value).toBeNull()
        expect(table.queryState.value.filters).toEqual({
            status: 'pending',
            currency: 'USD',
        })
    })

    it('renders per-turn <bdi dir="auto"> prompts, per-turn :lang/:dir explanations, applied banner sync, and UI-locale thread live notices', async () => {
        const transport = createMockTransport()
        const proposals: AiQueryProposalResponse[] = [
            makeProposal(
                'bar-ar',
                { filters: { status: 'pending' } },
                'تمت تصفية الطلبات المعلقة.',
                'ar',
                'rtl',
            ),
            makeProposal(
                'bar-es',
                { filters: { currency: 'USD' } },
                'Solo moneda USD.',
                'es',
                'ltr',
            ),
            makeProposal(
                'bar-he-derived',
                { sort: [{ column: 'total', direction: 'desc' }] },
                'ממוין לפי סכום בסדר יורד.',
                'he',
            ),
            makeProposal(
                'bar-ar-pending',
                { search: 'vip' },
                'البحث عن كبار العملاء.',
                'ar',
                'rtl',
            ),
        ]
        let idx = 0
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposals[idx++]!,
        }))

        const wrapper = mount(DataTable, {
            props: {
                initial: createMultiTurnAndLanguagePayload(),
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
        const liveRegion = bar.find('[aria-live="polite"]')

        // Turn 1: Arabic RTL
        await input.setValue('الطلبات المعلقة')
        await bar.find('form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-response-locale]').text()).toBe('AR')
        expect(liveRegion.attributes('lang')).toBe('ar')
        expect(liveRegion.attributes('dir')).toBe('rtl')

        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        let appliedBdi = wrapper.find('bdi[data-tabula-ai-applied-explanation]')
        expect(appliedBdi.attributes('lang')).toBe('ar')
        expect(appliedBdi.attributes('dir')).toBe('rtl')
        expect(appliedBdi.text()).toBe('تمت تصفية الطلبات المعلقة.')

        // Turn 2: Spanish LTR
        await input.setValue('solo en USD')
        await bar.find('form').trigger('submit')
        await flushPromises()

        const body2 = calls[1]?.body as AiQueryRequestPayload
        expect(body2.history).toHaveLength(1)
        expect(wrapper.find('[data-tabula-ai-response-locale]').text()).toBe('ES')

        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        appliedBdi = wrapper.find('bdi[data-tabula-ai-applied-explanation]')
        expect(appliedBdi.attributes('lang')).toBe('es')
        expect(appliedBdi.attributes('dir')).toBe('ltr')
        expect(appliedBdi.text()).toBe('Solo moneda USD.')

        // Turn 3: Hebrew with omitted response_dir (derives RTL from response_locale)
        await input.setValue('ממוין לפי סכום')
        await bar.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        // Expand thread and verify per-turn <bdi dir="auto"> prompt and :lang/:dir on explanation <p>
        await wrapper.find('[data-tabula-ai-thread-toggle]').trigger('click')
        await flushPromises()

        const turn0 = wrapper.find('[data-tabula-ai-thread-turn="0"]')
        const turn0Prompt = turn0.find('bdi')
        expect(turn0Prompt.exists()).toBe(true)
        expect(turn0Prompt.attributes('dir')).toBe('auto')
        expect(turn0Prompt.text()).toBe('الطلبات المعلقة')
        const turn0Explanation = turn0.find('p')
        expect(turn0Explanation.attributes('lang')).toBe('ar')
        expect(turn0Explanation.attributes('dir')).toBe('rtl')
        expect(turn0Explanation.text()).toBe('تمت تصفية الطلبات المعلقة.')

        const turn1 = wrapper.find('[data-tabula-ai-thread-turn="1"]')
        const turn1Prompt = turn1.find('bdi')
        expect(turn1Prompt.exists()).toBe(true)
        expect(turn1Prompt.attributes('dir')).toBe('auto')
        expect(turn1Prompt.text()).toBe('solo en USD')
        const turn1Explanation = turn1.find('p')
        expect(turn1Explanation.attributes('lang')).toBe('es')
        expect(turn1Explanation.attributes('dir')).toBe('ltr')
        expect(turn1Explanation.text()).toBe('Solo moneda USD.')

        const turn2 = wrapper.find('[data-tabula-ai-thread-turn="2"]')
        const turn2Explanation = turn2.find('p')
        expect(turn2Explanation.attributes('lang')).toBe('he')
        expect(turn2Explanation.attributes('dir')).toBe('rtl')

        assertNoPhysicalDirectionalClasses(bar.element)

        // Step back turn 2 (index 1) -> applied banner restores Turn 1's ar/rtl, live notice announces in table UI en/ltr
        await wrapper.find('[data-tabula-ai-turn-undo="1"]').trigger('click')
        await flushPromises()

        appliedBdi = wrapper.find('bdi[data-tabula-ai-applied-explanation]')
        expect(appliedBdi.attributes('lang')).toBe('ar')
        expect(appliedBdi.attributes('dir')).toBe('rtl')
        expect(appliedBdi.text()).toBe('تمت تصفية الطلبات المعلقة.')
        expect(liveRegion.text()).toBe('Reverted AI refinement turn.')
        expect(liveRegion.attributes('lang')).toBe('en')
        expect(liveRegion.attributes('dir')).toBe('ltr')

        // Open a new Arabic RTL proposal, then reset conversation -> notice announces in UI en/ltr
        await input.setValue('كبار العملاء')
        await bar.find('form').trigger('submit')
        await flushPromises()
        expect(liveRegion.attributes('lang')).toBe('ar')
        expect(liveRegion.attributes('dir')).toBe('rtl')

        await wrapper.find('[data-tabula-ai-reset-conversation]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-thread]').exists()).toBe(false)
        expect(liveRegion.text()).toBe('Started a new AI conversation.')
        expect(liveRegion.attributes('lang')).toBe('en')
        expect(liveRegion.attributes('dir')).toBe('ltr')

        wrapper.unmount()
    })
})
