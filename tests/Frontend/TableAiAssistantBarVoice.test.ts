import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { TabulaPlugin } from '../../resources/js/plugin'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type {
    TabulaSpeechRecognitionErrorCode,
    TabulaSpeechRecognitionErrorEvent,
    TabulaSpeechRecognitionEvent,
    TabulaSpeechRecognitionInstance,
} from '../../resources/js/types/speech'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type { AiQueryProposalResponse } from '../../resources/js/types/wire'
import tabula from '../../resources/js/vite-plugin.mjs'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

class FakeSpeechRecognition implements TabulaSpeechRecognitionInstance {
    static instances: FakeSpeechRecognition[] = []

    lang = ''
    continuous = false
    interimResults = false
    maxAlternatives = 1
    onstart: ((event: Event) => void) | null = null
    onresult: ((event: TabulaSpeechRecognitionEvent) => void) | null = null
    onerror: ((event: TabulaSpeechRecognitionErrorEvent) => void) | null = null
    onend: ((event: Event) => void) | null = null
    onspeechend: ((event: Event) => void) | null = null

    started = false
    stopped = false
    aborted = false

    constructor() {
        FakeSpeechRecognition.instances.push(this)
    }

    start(): void {
        this.started = true
        this.onstart?.(new Event('start'))
    }

    stop(): void {
        this.stopped = true
        this.onend?.(new Event('end'))
    }

    abort(): void {
        this.aborted = true
        this.onend?.(new Event('end'))
    }

    emitResults(entries: Array<{ transcript: string; isFinal: boolean; confidence?: number }>): void {
        const list = entries.map((e) => {
            const alt = { transcript: e.transcript, confidence: e.confidence ?? 0.95 }
            return Object.assign([alt], {
                isFinal: e.isFinal,
                length: 1,
                item: (idx: number) => (idx === 0 ? alt : undefined)!,
            })
        })
        const results = Object.assign(list, {
            length: list.length,
            item: (idx: number) => list[idx]!,
        })
        this.onresult?.({ resultIndex: 0, results })
    }

    emitError(error: TabulaSpeechRecognitionErrorCode, message?: string): void {
        this.onerror?.({ error, message })
        this.onend?.(new Event('end'))
    }
}

interface SpeechWindowStub {
    SpeechRecognition?: unknown
    webkitSpeechRecognition?: unknown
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

function createVoiceAiPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const {
        capabilities: capOverride,
        ai: aiOverride,
        ...restSchema
    } = overrides?.schema ?? {}

    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_voice',
            locale: 'en-US',
            ...restSchema,
            capabilities: {
                ai_query: true,
                ai_voice_input: true,
                ...(capOverride ?? {}),
            },
            ai: {
                query: true,
                summarize: false,
                import_assist: false,
                voice_input: true,
                voice_auto_submit_to_preview: false,
                voice_max_duration_seconds: 30,
                max_prompt_length: 120,
                merge_mode: 'merge',
                example_prompts: ['Unpaid orders over $10k'],
                allow_row_sample: false,
                ...(aiOverride ?? {}),
            },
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
                    { value: 'paid', label: 'Paid' },
                    { value: 'unpaid', label: 'Unpaid' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, total: 15000 } }),
        ],
    })
}

async function openAssistantBar(wrapper: ReturnType<typeof mount>): Promise<void> {
    await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
    await vi.dynamicImportSettled()
    await flushPromises()
}

describe('TableAiAssistantBar Voice Input (FEAT-34)', () => {
    const tempDirs: string[] = []

    function installSpeech(
        opts: { standard?: boolean; webkit?: boolean; isSecureContext?: boolean } = {},
    ): void {
        const win = window as unknown as SpeechWindowStub
        if (opts.standard ?? true) {
            win.SpeechRecognition = FakeSpeechRecognition
        } else {
            delete win.SpeechRecognition
        }
        if (opts.webkit ?? false) {
            win.webkitSpeechRecognition = FakeSpeechRecognition
        } else {
            delete win.webkitSpeechRecognition
        }
        Object.defineProperty(window, 'isSecureContext', {
            value: opts.isSecureContext ?? true,
            configurable: true,
        })
    }

    function uninstallSpeech(): void {
        const win = window as unknown as SpeechWindowStub
        delete win.SpeechRecognition
        delete win.webkitSpeechRecognition
        Object.defineProperty(window, 'isSecureContext', {
            value: true,
            configurable: true,
        })
    }

    beforeEach(() => {
        FakeSpeechRecognition.instances = []
        window.history.replaceState(null, '', '/')
        installSpeech({ standard: true, webkit: false, isSecureContext: true })
    })

    afterEach(() => {
        uninstallSpeech()
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
        vi.restoreAllMocks()
    })

    it('hides mic button when disabled by schema/capability, unsupported browser, or insecure context', async () => {
        const scenarios: Array<{
            name: string
            setup?: () => void
            payload: ReturnType<typeof createVoiceAiPayload>
        }> = [
            {
                name: 'voice_input false',
                payload: createVoiceAiPayload({
                    schema: {
                        capabilities: { ai_query: true, ai_voice_input: false },
                        ai: { voice_input: false },
                    },
                }),
            },
            {
                name: 'capability false despite ai.voice_input true',
                payload: createVoiceAiPayload({
                    schema: {
                        capabilities: { ai_query: true, ai_voice_input: false },
                        ai: { voice_input: true },
                    },
                }),
            },
            {
                name: 'unsupported browser',
                setup: () => installSpeech({ standard: false, webkit: false, isSecureContext: true }),
                payload: createVoiceAiPayload(),
            },
            {
                name: 'insecure context',
                setup: () => installSpeech({ standard: true, webkit: false, isSecureContext: false }),
                payload: createVoiceAiPayload(),
            },
        ]

        for (const scenario of scenarios) {
            installSpeech({ standard: true, webkit: false, isSecureContext: true })
            scenario.setup?.()
            const transport = createMockTransport()
            const wrapper = mount(DataTable, {
                props: { initial: scenario.payload, transport, options: { syncUrl: false } },
                attachTo: document.body,
            })
            await vi.dynamicImportSettled()
            await flushPromises()
            await openAssistantBar(wrapper)

            expect(
                wrapper.find('[data-tabula-ai-voice-toggle]').exists(),
                scenario.name,
            ).toBe(false)
            wrapper.unmount()
        }

        // Renders when opted in and webkitSpeechRecognition is available
        installSpeech({ standard: false, webkit: true, isSecureContext: true })
        const transport = createMockTransport()
        const wrapper = mount(DataTable, {
            props: { initial: createVoiceAiPayload(), transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await openAssistantBar(wrapper)

        expect(wrapper.find('[data-tabula-ai-voice-toggle]').exists()).toBe(true)
        expect(FakeSpeechRecognition.instances).toHaveLength(0) // Never auto-starts
        wrapper.unmount()
    })

    it('gates table.ai.canVoiceInput across query, schema.ai.voice_input, and capabilities.ai_voice_input', async () => {
        const cases = [
            {
                expected: false,
                overrides: {
                    schema: {
                        capabilities: { ai_query: false, ai_voice_input: true },
                        ai: { query: false, voice_input: true },
                    },
                },
            },
            {
                expected: false,
                overrides: {
                    schema: {
                        capabilities: { ai_query: true, ai_voice_input: false },
                        ai: { query: true, voice_input: true },
                    },
                },
            },
            {
                expected: false,
                overrides: {
                    schema: {
                        capabilities: { ai_query: true, ai_voice_input: true },
                        ai: { query: true, voice_input: false },
                    },
                },
            },
            {
                expected: true,
                overrides: {
                    schema: {
                        capabilities: { ai_query: true, ai_voice_input: true },
                        ai: { query: true, voice_input: true },
                    },
                },
            },
        ]

        for (const testCase of cases) {
            const { useServerTable } = await import('../../resources/js/composables/useServerTable')
            const transport = createMockTransport()
            let canVoice = false
            const Host = defineComponent({
                setup() {
                    const table = useServerTable(createVoiceAiPayload(testCase.overrides), {
                        transport,
                        syncUrl: false,
                    })
                    canVoice = table.ai.canVoiceInput.value
                    return () => h('div')
                },
            })
            const hostWrapper = mount(Host)
            expect(canVoice).toBe(testCase.expected)
            hostWrapper.unmount()
        }
    })

    it('handles live dictation UX, custom ui/icon slots, append/replace toggle, and manual submit by default', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {},
        }))
        const CustomMicIcon = defineComponent({
            render: () => h('svg', { 'data-custom-mic': 'true' }),
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: createVoiceAiPayload(),
                transport,
                options: { syncUrl: false, httpClient: client },
                ui: {
                    aiVoiceToggle: 'custom-voice-toggle',
                    aiVoiceStatus: 'custom-voice-status',
                },
            },
            global: {
                plugins: [[TabulaPlugin, { icons: { microphone: CustomMicIcon } }]],
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await openAssistantBar(wrapper)

        const micBtn = wrapper.find('[data-tabula-ai-voice-toggle]')
        expect(micBtn.exists()).toBe(true)
        expect(micBtn.classes()).toContain('custom-voice-toggle')
        expect(micBtn.find('[data-custom-mic="true"]').exists()).toBe(true)
        expect(micBtn.attributes('aria-pressed')).toBe('false')
        const descId = micBtn.attributes('aria-describedby')
        expect(descId).toBeTruthy()
        expect(wrapper.find(`#${descId}`).text()).toContain('No audio is sent to the server')

        // Start listening
        await micBtn.trigger('click')
        await flushPromises()
        expect(FakeSpeechRecognition.instances).toHaveLength(1)
        const rec1 = FakeSpeechRecognition.instances[0]!
        expect(micBtn.attributes('aria-pressed')).toBe('true')
        expect(wrapper.find('[data-tabula-ai-voice-status]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-voice-status]').classes()).toContain(
            'custom-voice-status',
        )
        expect(wrapper.find('[data-tabula-ai-voice-privacy]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-voice-mode]').exists()).toBe(false)

        const input = wrapper.find<HTMLInputElement>('[data-tabula-ai-prompt-input]')
        rec1.emitResults([{ transcript: 'unpaid orders', isFinal: false }])
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-voice-interim]').text()).toBe('unpaid orders')
        expect(input.element.value).toBe('unpaid orders')

        rec1.emitResults([{ transcript: 'unpaid orders', isFinal: true }])
        await flushPromises()

        await wrapper.find('[data-tabula-ai-voice-stop]').trigger('click')
        await flushPromises()
        expect(rec1.stopped).toBe(true)
        expect(input.element.value).toBe('unpaid orders')
        expect(calls).toHaveLength(0) // voice_auto_submit_to_preview is false

        // Second session with existing prompt shows Append/Replace toggle
        await micBtn.trigger('click')
        await flushPromises()
        const rec2 = FakeSpeechRecognition.instances[1]!
        const modeBtn = wrapper.find('[data-tabula-ai-voice-mode]')
        expect(modeBtn.exists()).toBe(true)
        expect(modeBtn.text()).toBe('Append')

        rec2.emitResults([{ transcript: 'sorted by total', isFinal: true }])
        await flushPromises()
        expect(input.element.value).toBe('unpaid orders sorted by total')

        await modeBtn.trigger('click')
        await flushPromises()
        expect(modeBtn.text()).toBe('Replace')
        expect(modeBtn.attributes('aria-pressed')).toBe('true')
        expect(input.element.value).toBe('sorted by total')

        wrapper.unmount()
    })

    it('submits proposal preview only when voice_auto_submit_to_preview is true and NEVER auto-applies', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: '01HQVOICE_PREVIEW',
            schema_hash: 'mock-schema-hash',
            patch: { filters: { status: 'unpaid' } },
            validated_state: createVoiceAiPayload().state,
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Unpaid' },
            ],
            explanation: 'Showing unpaid orders.',
            confidence: 0.93,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createVoiceAiPayload({
            schema: {
                ai: {
                    voice_input: true,
                    voice_auto_submit_to_preview: true,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await openAssistantBar(wrapper)

        await wrapper.find('[data-tabula-ai-voice-toggle]').trigger('click')
        await flushPromises()
        const rec = FakeSpeechRecognition.instances[0]!
        rec.emitResults([{ transcript: 'show unpaid orders', isFinal: true }])
        await wrapper.find('[data-tabula-ai-voice-stop]').trigger('click')
        await flushPromises()

        // Only POST /ai/query preview ran; NO table reload / queryState mutation occurred
        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/query')
        expect(wrapper.find('[data-tabula-ai-proposal]').exists()).toBe(true)
        expect(transport.getCalls).toHaveLength(0)

        // Human confirmation via Apply commits the query
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()
        expect(transport.getCalls).toHaveLength(1)
        expect(transport.getCalls[0]?.state.filters).toEqual({ status: 'unpaid' })

        wrapper.unmount()
    })

    it('never auto-submits on speech error or abort, coordinates Escape/close/input/submit/unmount, and guards XSS & a11y', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: '01HQVOICE_MANUAL',
            schema_hash: 'mock-schema-hash',
            patch: { search: 'manual' },
            validated_state: createVoiceAiPayload().state,
            applied_chips: [
                { type: 'search', key: 'search', label: 'Search', value_label: 'manual' },
            ],
            explanation: 'Searching manual',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createVoiceAiPayload({
            schema: {
                ai: {
                    voice_input: true,
                    voice_auto_submit_to_preview: true,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await openAssistantBar(wrapper)

        const bar = wrapper.find('[data-tabula-ai-assistant-bar]')
        const liveRegion = bar.find('[aria-live="polite"]')
        const micBtn = wrapper.find('[data-tabula-ai-voice-toggle]')

        // 1. Speech error -> alert shown, 0 POST /ai/query
        await micBtn.trigger('click')
        await flushPromises()
        expect(liveRegion.text()).toBe('Listening for voice query...')
        FakeSpeechRecognition.instances[0]!.emitError('no-speech')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-voice-error]').attributes('role')).toBe('alert')
        expect(calls).toHaveLength(0)
        await wrapper.find('[data-tabula-ai-voice-error-dismiss]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-voice-error]').exists()).toBe(false)

        // 2. XSS escaping & non-spammy aria-live (interim tokens NEVER enter aria-live)
        await micBtn.trigger('click')
        await flushPromises()
        const recXss = FakeSpeechRecognition.instances[1]!
        const xssPayload = '<img src=x onerror=alert(1)><script>window.__voiceXss=1</script>'
        recXss.emitResults([{ transcript: xssPayload, isFinal: false }])
        await flushPromises()

        const interimEl = wrapper.find('[data-tabula-ai-voice-interim]')
        expect(interimEl.text()).toBe(xssPayload)
        expect(interimEl.attributes('aria-hidden')).toBe('true')
        expect(bar.findAll('img')).toHaveLength(0)
        expect(bar.findAll('script')).toHaveLength(0)
        expect(liveRegion.text()).toBe('Listening for voice query...')
        expect(liveRegion.text()).not.toContain('onerror')

        // 3. First Escape aborts mic and keeps bar open; second Escape closes bar
        await bar.trigger('keydown.escape')
        await flushPromises()
        expect(recXss.aborted).toBe(true)
        expect(calls).toHaveLength(0)
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)
        expect(document.activeElement).toBe(
            wrapper.find('[data-tabula-ai-prompt-input]').element,
        )

        await bar.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(false)

        // 4. Re-open, type manually while listening -> aborts without clobbering manual input; Submit aborts and sends once
        await openAssistantBar(wrapper)
        await wrapper.find('[data-tabula-ai-voice-toggle]').trigger('click')
        await flushPromises()
        const recInput = FakeSpeechRecognition.instances[2]!
        recInput.emitResults([{ transcript: 'voice text', isFinal: false }])
        await flushPromises()

        const inputEl = wrapper.find<HTMLInputElement>('[data-tabula-ai-prompt-input]')
        await inputEl.setValue('manual')
        await flushPromises()
        expect(recInput.aborted).toBe(true)
        expect(inputEl.element.value).toBe('manual')

        await wrapper.find('[data-tabula-ai-voice-toggle]').trigger('click')
        await flushPromises()
        const recSubmit = FakeSpeechRecognition.instances[3]!
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()
        expect(recSubmit.aborted).toBe(true)
        expect(calls).toHaveLength(1)
        expect(calls[0]?.body).toMatchObject({ prompt: 'manual' })

        // 5. Clicking example prompt while listening aborts mic and submits once
        await wrapper.find('[data-tabula-ai-dismiss]').trigger('click')
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-voice-toggle]').trigger('click')
        await flushPromises()
        const recExample = FakeSpeechRecognition.instances[4]!
        await wrapper.find('[data-tabula-ai-example-prompt]').trigger('click')
        await flushPromises()
        expect(recExample.aborted).toBe(true)
        expect(calls).toHaveLength(2)
        expect(calls[1]?.body).toMatchObject({ prompt: 'Unpaid orders over $10k' })

        // 6. Close button aborts active recognition
        await wrapper.find('[data-tabula-ai-voice-toggle]').trigger('click')
        await flushPromises()
        const recClose = FakeSpeechRecognition.instances[5]!
        await wrapper.find('[data-tabula-ai-close]').trigger('click')
        await flushPromises()
        expect(recClose.aborted).toBe(true)

        // 7. Unmount aborts active recognition
        await openAssistantBar(wrapper)
        await wrapper.find('[data-tabula-ai-voice-toggle]').trigger('click')
        await flushPromises()
        const recUnmount = FakeSpeechRecognition.instances[6]!
        wrapper.unmount()
        expect(recUnmount.aborted).toBe(true)
    })

    it('keeps useAiVoiceInput.ts and TableAiAssistantBar.vue out of the DataTable entry chunk (0 KB unused overhead)', async () => {
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-voice-vite-'))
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

        const previousNodeEnv = process.env.NODE_ENV
        process.env.NODE_ENV = 'production'
        let result: Awaited<ReturnType<typeof build>>
        try {
            result = await build({
                root: projectRoot,
                logLevel: 'silent',
                plugins: [tabula({ hasTanStackQuery: false }), vue()],
                build: {
                    write: false,
                    minify: true,
                    rollupOptions: { input: entryPath },
                },
            })
        } finally {
            if (previousNodeEnv === undefined) {
                delete process.env.NODE_ENV
            } else {
                process.env.NODE_ENV = previousNodeEnv
            }
        }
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
        expect(entryModules.some((id) => id.endsWith('/useAiVoiceInput.ts'))).toBe(false)
        expect(entryChunk?.code).not.toContain('webkitSpeechRecognition')
        expect(asyncModules.some((id) => id.endsWith('/TableAiAssistantBar.vue'))).toBe(true)
        expect(asyncModules.some((id) => id.endsWith('/useAiVoiceInput.ts'))).toBe(true)
    }, 30_000)
})
