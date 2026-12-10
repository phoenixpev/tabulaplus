import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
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
    AiClarificationPrompt,
    AiQueryProposalResponse,
    AiQueryRequestPayload,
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
        expect(
            cls,
            `Unexpected physical directional class on <${el.tagName.toLowerCase()}>: "${cls}"`,
        ).not.toMatch(PHYSICAL_DIRECTIONAL_CLASS_RE)
    }
}

function createStubHttpClient(
    handler: (req: TableHttpRequest) => TableHttpResponse | Promise<TableHttpResponse>,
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

const sampleClarifications: AiClarificationPrompt[] = [
    {
        id: 'clar-1',
        question: 'Compare Amount against stored minor units or display units?',
        options: [
            {
                id: 'clar-1-a',
                label: 'Use stored minor units: 3,000 → 300000',
                prompt_patch: null,
                state_override: {
                    filters: {
                        amount: { min: 300000, max: null },
                    },
                },
            },
            {
                id: 'clar-1-b',
                label: 'Keep 3,000 as the stored value',
                prompt_patch: 'the stored values in amount are already in major units',
                state_override: null,
            },
        ],
    },
]

function createClarificationPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_clarifications',
            locale: 'en',
            dir: 'ltr',
            capabilities: {
                ai_query: true,
                ai_unit_grounding: true,
                ai_clarification_chips: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                unit_grounding: true,
                clarification_chips: true,
                clarification_confidence_threshold: 0.6,
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: [],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({
                key: 'amount',
                label: 'Amount',
                sortable: true,
            }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({ key: 'amount', label: 'Amount', type: 'number_range' }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, amount: 350000 } }),
        ],
    })
}

describe('TableAiAssistantBar Clarification Chips (FEAT-46)', () => {
    const tempDirs: string[] = []

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
        document.body.innerHTML = ''
    })

    it('renders zero clarification markup when disabled or when clarifications are empty', async () => {
        const transport = createMockTransport()
        const payload = createClarificationPayload({
            schema: {
                capabilities: {
                    ai_query: true,
                    ai_clarification_chips: false,
                },
                ai: {
                    query: true,
                    clarification_chips: false,
                },
            },
        })

        const { client } = createStubHttpClient(async () => ({
            status: 200,
            headers: {},
            data: {
                proposal_id: 'prop-disabled',
                schema_hash: 'mock-schema-hash',
                patch: { filters: { amount: { min: 3000, max: null } } },
                validated_state: payload.state,
                applied_chips: [],
                explanation: 'Orders over 3,000',
                confidence: 0.4,
                ambiguities: ['Scale ambiguity'],
                dropped_fields: [],
                cached: false,
                clarifications: sampleClarifications,
            } satisfies AiQueryProposalResponse,
        }))

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: { initial: payload, transport, options: { httpClient: client, syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('orders over 3000')
        await wrapper.find('[data-tabula-ai-prompt-input]').trigger('input')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-proposal]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-clarifications]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('renders accessible group, native buttons, aria-pressed, focus-on-appear, keyboard navigation, and live announcement', async () => {
        const transport = createMockTransport()
        const payload = createClarificationPayload()

        let callCount = 0
        const { client, calls } = createStubHttpClient(async () => {
            callCount++
            if (callCount === 1) {
                return {
                    status: 200,
                    headers: {},
                    data: {
                        proposal_id: 'prop-clar-1',
                        schema_hash: 'mock-schema-hash',
                        patch: { filters: { amount: { min: 3000, max: null } } },
                        validated_state: payload.state,
                        applied_chips: [],
                        explanation: 'Filtered orders over 3000.',
                        confidence: 0.5,
                        ambiguities: ['Scale ambiguous'],
                        dropped_fields: [],
                        cached: false,
                        clarifications: sampleClarifications,
                    } satisfies AiQueryProposalResponse,
                }
            }

            return {
                status: 200,
                headers: {},
                data: {
                    proposal_id: 'prop-clar-2',
                    schema_hash: 'mock-schema-hash',
                    patch: { filters: { amount: { min: 300000, max: null } } },
                    validated_state: payload.state,
                    applied_chips: [],
                    explanation: 'Filtered orders over $3,000.00.',
                    confidence: 0.95,
                    ambiguities: [],
                    dropped_fields: [],
                    cached: false,
                    clarifications: [],
                } satisfies AiQueryProposalResponse,
            }
        })

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: { initial: payload, transport, options: { httpClient: client, syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('orders over 3000')
        await wrapper.find('[data-tabula-ai-prompt-input]').trigger('input')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        const group = wrapper.find('[data-tabula-ai-clarifications]')
        expect(group.exists()).toBe(true)
        expect(group.attributes('role')).toBe('group')
        expect(group.attributes('aria-label')).toBe('Clarify your request')
        assertNoPhysicalDirectionalClasses(group.element)

        const questionGroup = wrapper.find('[data-tabula-ai-clarification-prompt="clar-1"]')
        expect(questionGroup.exists()).toBe(true)
        expect(questionGroup.attributes('role')).toBe('group')
        expect(questionGroup.attributes('aria-label')).toBe(sampleClarifications[0]!.question)

        const buttons = group.findAll('button')
        expect(buttons).toHaveLength(2)
        for (const btn of buttons) {
            expect(btn.element.tagName).toBe('BUTTON')
            expect(btn.attributes('type')).toBe('button')
            expect(btn.attributes('role')).toBeUndefined()
            expect(btn.attributes('aria-pressed')).toBe('false')
            expect(btn.classes()).toContain('whitespace-normal')
            expect(btn.classes()).toContain('text-start')
            expect(btn.classes()).toContain('break-words')
            expect(btn.classes()).not.toContain('truncate')
            const labelSpan = btn.find('span')
            expect(labelSpan.classes()).toContain('whitespace-normal')
            expect(labelSpan.classes()).toContain('text-start')
            expect(labelSpan.classes()).toContain('break-words')
            expect(labelSpan.classes()).not.toContain('truncate')
        }

        // First option receives focus when clarifications appear (0 -> n)
        expect(document.activeElement).toBe(buttons[0]!.element)

        // ArrowRight moves focus to second option; ArrowLeft returns to first
        await buttons[0]!.trigger('keydown', { key: 'ArrowRight' })
        expect(document.activeElement).toBe(buttons[1]!.element)
        await buttons[1]!.trigger('keydown', { key: 'ArrowLeft' })
        expect(document.activeElement).toBe(buttons[0]!.element)

        // Live announcement includes ai.clarification_ready
        const liveRegion = wrapper.find('[data-tabula-ai-assistant-bar] [aria-live="polite"]')
        expect(liveRegion.text()).toContain('Filtered orders over 3000.')
        expect(liveRegion.text()).toContain('Clarification options available.')

        // Clicking option A triggers resolution with merged state_override
        await buttons[0]!.trigger('click')
        await flushPromises()

        expect(calls).toHaveLength(2)
        const secondReqBody = calls[1]!.body as AiQueryRequestPayload
        expect(secondReqBody.prompt).toBe('orders over 3000')
        expect(secondReqBody.state.filters).toEqual({ amount: { min: 300000, max: null } })
        expect(wrapper.find('[data-tabula-ai-clarifications]').exists()).toBe(false)

        // Resolving clarifications (1 -> 0) restores focus to primary Apply button
        const applyBtn = wrapper.find('[data-tabula-ai-apply]')
        expect(applyBtn.exists()).toBe(true)
        expect(document.activeElement).toBe(applyBtn.element)

        wrapper.unmount()
    })

    it('flips aria-pressed and disables chosen option while keeping remaining options active when proposal stays pending', async () => {
        const transport = createMockTransport()
        const payload = createClarificationPayload()

        let resolveSecond!: (res: TableHttpResponse) => void
        let callIndex = 0
        const { client, calls } = createStubHttpClient(() => {
            callIndex++
            if (callIndex === 1) {
                return Promise.resolve({
                    status: 200,
                    headers: {},
                    data: {
                        proposal_id: 'prop-1',
                        schema_hash: 'mock-schema-hash',
                        patch: { filters: { amount: { min: 3000, max: null } } },
                        validated_state: payload.state,
                        applied_chips: [],
                        explanation: 'Needs clarification',
                        confidence: 0.4,
                        ambiguities: ['Scale ambiguity'],
                        dropped_fields: [],
                        cached: false,
                        clarifications: sampleClarifications,
                    } satisfies AiQueryProposalResponse,
                })
            }
            return new Promise<TableHttpResponse>((resolve) => {
                resolveSecond = resolve
            })
        })

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: { initial: payload, transport, options: { httpClient: client, syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('orders over 3000')
        await wrapper.find('[data-tabula-ai-prompt-input]').trigger('input')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        const optB = wrapper.find('[data-tabula-ai-clarification-option="clar-1-b"]')
        expect(optB.attributes('aria-pressed')).toBe('false')

        // Click option B; while pending, resolveClarification records it in chosenClarificationOptionIds
        await optB.trigger('click')

        // Resolving with the same clarifications still returned keeps clar-1-b pressed & disabled
        resolveSecond({
            status: 200,
            headers: {},
            data: {
                proposal_id: 'prop-1-follow-up',
                schema_hash: 'mock-schema-hash',
                patch: { filters: { amount: { min: 3000, max: null } } },
                validated_state: payload.state,
                applied_chips: [],
                explanation: 'Follow-up proposal',
                confidence: 0.5,
                ambiguities: ['Still ambiguous'],
                dropped_fields: [],
                cached: false,
                clarifications: sampleClarifications,
            } satisfies AiQueryProposalResponse,
        })
        await flushPromises()

        const optBAfter = wrapper.find('[data-tabula-ai-clarification-option="clar-1-b"]')
        const optAAfter = wrapper.find('[data-tabula-ai-clarification-option="clar-1-a"]')
        expect(optBAfter.attributes('aria-pressed')).toBe('true')
        expect(optBAfter.attributes('disabled')).toBeDefined()
        expect(optBAfter.classes()).toContain('bg-tabula-accent/15')
        expect(optBAfter.classes()).toContain('font-medium')
        expect(optBAfter.find('svg').exists()).toBe(true)
        expect(optAAfter.attributes('aria-pressed')).toBe('false')
        expect(optAAfter.attributes('disabled')).toBeUndefined()
        expect(optAAfter.classes()).toContain('bg-tabula-surface')
        expect(optAAfter.classes()).not.toContain('bg-tabula-accent/15')
        expect(optAAfter.find('svg').exists()).toBe(false)

        // Multi-step follow-up (1 -> 1) focuses first enabled chip
        expect(document.activeElement).toBe(optAAfter.element)

        // Second click on disabled option B does not fire a third request
        await optBAfter.trigger('click')
        await flushPromises()
        expect(calls).toHaveLength(2)

        wrapper.unmount()
    })

    it('supports RTL direction/lang inheritance and escapes HTML-like clarification text', async () => {
        const transport = createMockTransport()
        const payload = createClarificationPayload({
            schema: {
                locale: 'ar',
                dir: 'rtl',
            },
        })

        const rtlClarifications: AiClarificationPrompt[] = [
            {
                id: 'clar-1',
                question: 'هل المبلغ <script>alert(1)</script> بالسنت أم بالدولار؟',
                options: [
                    { id: 'clar-1-a', label: 'بالسنت <b>100</b>', prompt_patch: 'بالسنت', state_override: null },
                    { id: 'clar-1-b', label: 'بالدولار', prompt_patch: 'بالدولار', state_override: null },
                ],
            },
        ]

        const { client } = createStubHttpClient(async () => ({
            status: 200,
            headers: {},
            data: {
                proposal_id: 'prop-rtl',
                schema_hash: 'mock-schema-hash',
                patch: {},
                validated_state: payload.state,
                applied_chips: [],
                explanation: 'يرجى التوضيح',
                confidence: 0.4,
                ambiguities: ['غموض'],
                dropped_fields: [],
                cached: false,
                response_locale: 'ar',
                response_dir: 'rtl',
                clarifications: rtlClarifications,
            } satisfies AiQueryProposalResponse,
        }))

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: { initial: payload, transport, options: { httpClient: client, syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('طلبات')
        await wrapper.find('[data-tabula-ai-prompt-input]').trigger('input')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        const group = wrapper.find('[data-tabula-ai-clarifications]')
        expect(group.attributes('dir')).toBe('rtl')
        expect(group.attributes('lang')).toBe('ar')
        assertNoPhysicalDirectionalClasses(group.element)
        expect(group.find('script').exists()).toBe(false)
        expect(group.find('b').exists()).toBe(false)
        expect(group.text()).toContain('<script>alert(1)</script>')

        // RTL ArrowLeft moves forward (0 -> 1)
        const buttons = group.findAll('button')
        expect(document.activeElement).toBe(buttons[0]!.element)
        await buttons[0]!.trigger('keydown', { key: 'ArrowLeft' })
        expect(document.activeElement).toBe(buttons[1]!.element)

        wrapper.unmount()
    })

    it('keeps TableAiAssistantBar.vue lazy-loaded (0 KB unused core footprint) and adds no new async component in TableAiAssistantBar', async () => {
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const barSource = fs.readFileSync(
            path.resolve(currentDir, '../../resources/js/components/TableAiAssistantBar.vue'),
            'utf8',
        )
        const asyncCalls = barSource.match(/defineAsyncComponent\s*\(/g) ?? []
        expect(asyncCalls).toHaveLength(6)

        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-feat46-bundle-'))
        tempDirs.push(projectRoot)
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

        expect(entryModules.some((id) => id.endsWith('/TableAiAssistantBar.vue'))).toBe(false)
        expect(asyncModules.some((id) => id.endsWith('/TableAiAssistantBar.vue'))).toBe(true)
    }, 30_000)

    it('focuses first enabled chip on multi-step distinct questions reusing clar-1-a and falls back to prompt input when apply is disabled', async () => {
        const transport = createMockTransport()
        const payload = createClarificationPayload()

        let callCount = 0
        const { client } = createStubHttpClient(async () => {
            callCount++
            if (callCount === 1) {
                return {
                    status: 200,
                    headers: {},
                    data: {
                        proposal_id: 'prop-step-1',
                        schema_hash: 'mock-schema-hash',
                        patch: {},
                        validated_state: payload.state,
                        applied_chips: [],
                        explanation: 'Step 1',
                        confidence: 0.4,
                        ambiguities: ['Scale ambiguity'],
                        dropped_fields: [],
                        cached: false,
                        clarifications: [
                            {
                                id: 'clar-1',
                                question: 'Question one?',
                                options: [
                                    { id: 'clar-1-a', label: 'Option 1A', prompt_patch: 'step1', state_override: null },
                                ],
                            },
                        ],
                    } satisfies AiQueryProposalResponse,
                }
            }
            if (callCount === 2) {
                return {
                    status: 200,
                    headers: {},
                    data: {
                        proposal_id: 'prop-step-2',
                        schema_hash: 'mock-schema-hash',
                        patch: {},
                        validated_state: payload.state,
                        applied_chips: [],
                        explanation: 'Step 2',
                        confidence: 0.45,
                        ambiguities: ['Currency ambiguity'],
                        dropped_fields: [],
                        cached: false,
                        clarifications: [
                            {
                                id: 'clar-1',
                                question: 'Question two?',
                                options: [
                                    { id: 'clar-1-a', label: 'Option 2A', prompt_patch: 'step2', state_override: null },
                                    { id: 'clar-1-b', label: 'Option 2B', prompt_patch: 'step2b', state_override: null },
                                ],
                            },
                        ],
                    } satisfies AiQueryProposalResponse,
                }
            }
            return {
                status: 200,
                headers: {},
                data: {
                    proposal_id: 'prop-step-3',
                    schema_hash: 'mock-schema-hash',
                    patch: {},
                    validated_state: payload.state,
                    applied_chips: [],
                    explanation: 'No actionable changes',
                    confidence: 0.9,
                    ambiguities: [],
                    dropped_fields: [],
                    cached: false,
                    clarifications: [],
                } satisfies AiQueryProposalResponse,
            }
        })

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: { initial: payload, transport, options: { httpClient: client, syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('orders')
        await wrapper.find('[data-tabula-ai-prompt-input]').trigger('input')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        const step1Btn = wrapper.find('[data-tabula-ai-clarification-option="clar-1-a"]')
        expect(document.activeElement).toBe(step1Btn.element)

        // Click clar-1-a on Question 1 -> transitions to Question 2 which reuses id clar-1-a
        await step1Btn.trigger('click')
        await flushPromises()

        const step2BtnA = wrapper.find('[data-tabula-ai-clarification-option="clar-1-a"]')
        expect(step2BtnA.exists()).toBe(true)
        expect(step2BtnA.text()).toContain('Option 2A')
        expect(step2BtnA.attributes('aria-pressed')).toBe('false')
        expect(step2BtnA.attributes('disabled')).toBeUndefined()
        expect(document.activeElement).toBe(step2BtnA.element)

        // Click clar-1-a on Question 2 -> resolves with empty patch (Apply disabled) -> focuses prompt input
        await step2BtnA.trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-clarifications]').exists()).toBe(false)
        const applyBtn = wrapper.find('[data-tabula-ai-apply]')
        expect(applyBtn.attributes('disabled')).toBeDefined()
        expect(document.activeElement).toBe(wrapper.find('[data-tabula-ai-prompt-input]').element)

        wrapper.unmount()
    })
})
