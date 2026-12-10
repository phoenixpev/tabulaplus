import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, effectScope, h, nextTick, ref, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import DataTableContent from '../../resources/js/components/DataTableContent.vue'
import TableAiFormattingPrompt from '../../resources/js/components/TableAiFormattingPrompt.vue'
import TableFormattingRulesModal from '../../resources/js/components/TableFormattingRulesModal.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { parseStoredPreferences } from '../../resources/js/utils/columnPreferences'
import {
    CURATED_PALETTE_BADGE_CLASSES,
    CURATED_PALETTE_DOT_CLASSES,
    resolveFormattingBadgeClasses,
    resolveFormattingDotClasses,
} from '../../resources/js/utils/styles'
import tabula from '../../resources/js/vite-plugin.mjs'
import type {
    EvaluatedRowFormatting,
    FormattingEvaluatorAdapter,
    ResolvedFormattingStyle,
} from '../../resources/js/types/components'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiFormattingProposalResponse,
    ConditionalFormattingRule,
    SavedViewSchema,
} from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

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

function createAbortablePromise<T>(signal?: AbortSignal): {
    promise: Promise<T>
    resolve: (value: T) => void
    reject: (reason?: unknown) => void
} {
    let resolveFn!: (value: T) => void
    let rejectFn!: (reason?: unknown) => void
    const promise = new Promise<T>((resolve, reject) => {
        resolveFn = resolve
        rejectFn = reject
        if (signal) {
            if (signal.aborted) {
                reject(new DOMException('Aborted', 'AbortError'))
                return
            }
            signal.addEventListener(
                'abort',
                () => reject(new DOMException('Aborted', 'AbortError')),
                { once: true },
            )
        }
    })
    return { promise, resolve: resolveFn, reject: rejectFn }
}

function createSampleRule(
    overrides: Partial<ConditionalFormattingRule> = {},
): ConditionalFormattingRule {
    return {
        id: 'ai_rule_1',
        name: 'High value pending orders',
        enabled: true,
        priority: 0,
        scope: 'row',
        target_column: null,
        condition: {
            combinator: 'and',
            rules: [
                { field: 'status', operator: 'equals', value_type: 'literal', value: 'pending' },
                { field: 'total', operator: 'gt', value_type: 'literal', value: 5000 },
            ],
        },
        style: {
            tone: 'danger',
            palette: null,
            emphasis: 'tinted',
            font_weight: 'semibold',
            text_decoration: null,
            indicator: { type: 'icon', icon: 'alertCircle', label: null },
            tooltip: 'Pending order over $5,000',
        },
        ...overrides,
    }
}

function createSecondSampleRule(
    overrides: Partial<ConditionalFormattingRule> = {},
): ConditionalFormattingRule {
    return {
        id: 'ai_rule_2',
        name: 'Rose curated status',
        enabled: true,
        priority: 1,
        scope: 'cell',
        target_column: 'status',
        condition: {
            combinator: 'and',
            rules: [
                { field: 'status', operator: 'equals', value_type: 'literal', value: 'review' },
            ],
        },
        style: {
            tone: null,
            palette: 'rose',
            emphasis: 'border_start',
            font_weight: 'bold',
            text_decoration: null,
            indicator: { type: 'badge', icon: null, label: 'Review' },
            tooltip: 'Order in review',
        },
        ...overrides,
    }
}

function createFormattingEvaluator(): FormattingEvaluatorAdapter {
    const matchesRule = (
        cells: Record<string, unknown>,
        rule: ConditionalFormattingRule,
    ): boolean => {
        if (!rule.enabled) {
            return false
        }
        return rule.condition.rules.every((leaf) => {
            if ('combinator' in leaf) {
                return false
            }
            const val = cells[leaf.field]
            if (leaf.operator === 'equals') {
                return val === leaf.value
            }
            if (leaf.operator === 'gt') {
                return typeof val === 'number' && typeof leaf.value === 'number' && val > leaf.value
            }
            return false
        })
    }

    return {
        evaluateFormattingForRows(rows, rules) {
            const map = new Map<string, EvaluatedRowFormatting>()
            for (const row of rows) {
                const matchedRowIds: string[] = []
                const cellMap = new Map<string, ResolvedFormattingStyle>()
                let rowStyle: EvaluatedRowFormatting['row'] = null

                for (const rule of rules) {
                    if (!matchesRule(row.cells, rule)) {
                        continue
                    }
                    if (rule.scope === 'row') {
                        matchedRowIds.push(rule.id)
                        if (rowStyle === null) {
                            rowStyle = {
                                tone: rule.style.tone ?? null,
                                palette: rule.style.palette ?? null,
                                emphasis: rule.style.emphasis ?? 'subtle',
                                fontWeight: rule.style.font_weight ?? null,
                                textDecoration: rule.style.text_decoration ?? null,
                                indicator: rule.style.indicator ?? null,
                                tooltip: rule.style.tooltip ?? null,
                                matchedRuleIds: matchedRowIds,
                            }
                        }
                    } else if (rule.target_column) {
                        cellMap.set(rule.target_column, {
                            tone: rule.style.tone ?? null,
                            palette: rule.style.palette ?? null,
                            emphasis: rule.style.emphasis ?? 'subtle',
                            fontWeight: rule.style.font_weight ?? null,
                            textDecoration: rule.style.text_decoration ?? null,
                            indicator: rule.style.indicator ?? null,
                            tooltip: rule.style.tooltip ?? null,
                            matchedRuleIds: [rule.id],
                        })
                    }
                }
                if (rowStyle !== null || cellMap.size > 0) {
                    map.set(row._key, { row: rowStyle, cells: cellMap })
                }
            }
            return map
        },
        countRuleMatches(rows, rule) {
            return rows.filter((row) => matchesRule(row.cells, rule)).length
        },
    }
}

function createFormattingAiPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const {
        capabilities: capOverrides,
        conditional_formatting: cfOverrides,
        ai: aiOverrides,
        ...restSchemaOverrides
    } = overrides?.schema ?? {}

    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_formatting',
            preference_driver: 'database',
            command_palette: true,
            ...restSchemaOverrides,
            capabilities: {
                keyboard_navigation: true,
                saved_views: true,
                conditional_formatting: true,
                ai_conditional_formatting: true,
                ...(capOverrides ?? {}),
            },
            conditional_formatting:
                cfOverrides === null
                    ? null
                    : {
                          can_manage: true,
                          max_rules: 20,
                          max_condition_depth: 2,
                          max_predicates_per_rule: 10,
                          precedence: 'php_wins',
                          merge_strategy: 'first_match',
                          allow_row_scope: true,
                          allow_cell_scope: true,
                          allow_column_comparison: true,
                          allow_curated_palette: true,
                          allow_export_styling: false,
                          fields: [
                              {
                                  key: 'status',
                                  label: 'Status',
                                  type: 'enum',
                                  operators: ['equals', 'not_equals', 'in'],
                                  column_compare_operators: ['equals', 'not_equals'],
                              },
                              {
                                  key: 'total',
                                  label: 'Total',
                                  type: 'number',
                                  operators: ['equals', 'gt', 'gte', 'lt', 'lte', 'between'],
                                  column_compare_operators: ['equals', 'gt', 'gte', 'lt', 'lte'],
                              },
                          ],
                          ...(cfOverrides ?? {}),
                      },
            ai:
                aiOverrides === null
                    ? null
                    : {
                          query: false,
                          summarize: false,
                          import_assist: false,
                          conditional_formatting: true,
                          max_prompt_length: 160,
                          merge_mode: 'merge',
                          formatting_merge_mode: 'merge',
                          example_prompts: [],
                          formatting_example_prompts: [
                              'Highlight pending orders over $5,000 in red',
                          ],
                          allow_row_sample: false,
                          ...(aiOverrides ?? {}),
                      },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'total', label: 'Total', sortable: true }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, status: 'pending', total: 8500 } }),
            createTableRow({ _key: '2', cells: { id: 2, status: 'review', total: 1200 } }),
        ],
    })
}

describe('FEAT-16: AI Conditional Formatting Rule Authoring', () => {
    const activeScopes: EffectScope[] = []
    const tempDirs: string[] = []

    function createScopedTable(
        ...args: Parameters<typeof useServerTable>
    ): {
        scope: EffectScope
        table: ReturnType<typeof useServerTable>
    } {
        const scope = effectScope()
        activeScopes.push(scope)
        let instance: ReturnType<typeof useServerTable> | undefined
        scope.run(() => {
            instance = useServerTable(...args)
        })
        if (!instance) {
            throw new Error('Failed to create scoped table.')
        }
        return { scope, table: instance }
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        window.localStorage.clear()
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
        vi.useRealTimers()
    })

    it('keeps 0 KB unused bundle impact and hides UI when dual gates are disabled', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {},
        }))

        const disabledCases = [
            createTablePayload({ schema: { name: 'plain', command_palette: true } }),
            createFormattingAiPayload({
                schema: { capabilities: { conditional_formatting: false } },
            }),
            createFormattingAiPayload({
                schema: { capabilities: { ai_conditional_formatting: false } },
            }),
            createFormattingAiPayload({
                schema: { ai: { conditional_formatting: false } },
            }),
            createFormattingAiPayload({
                endpoints: { ai_conditional_formatting: null },
            }),
        ]

        for (const payload of disabledCases) {
            const { table } = createScopedTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })
            expect(table.ai.canFormatRules.value).toBe(false)
            expect(await table.ai.submitAiFormatting('Highlight pending')).toBeNull()
            expect(table.countFormattingRuleMatches(createSampleRule())).toBeNull()
        }
        expect(calls).toHaveLength(0)

        // Component rendering & command palette hiding when disabled
        const wrapper = mount(DataTable, {
            props: {
                initial: disabledCases[1]!,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-formatting-prompt]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-formatting-preview]').exists()).toBe(false)
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-command-item="ai:conditional-formatting"]').exists()).toBe(
            false,
        )
        wrapper.unmount()

        // Vite build chunk isolation check: both formatting components must NOT be in entry chunk
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-ai-fmt-vite-'))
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
        fs.writeFileSync(entryPath, `import { DataTable } from '@tabula'\nexport { DataTable }\n`, 'utf8')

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

        for (const file of [
            'TableAiFormattingPrompt.vue',
            'TableAiFormattingPreviewBanner.vue',
        ]) {
            expect(entryModules.some((id) => id.endsWith(`/${file}`))).toBe(false)
            expect(asyncModules.some((id) => id.endsWith(`/${file}`))).toBe(true)
        }
    }, 30_000)

    it('previews proposed rules live without saving, toggles chips, and opens Edit in Rule Builder handoff', async () => {
        const transport = createMockTransport()
        const evaluator = createFormattingEvaluator()
        const rule1 = createSampleRule()
        const rule2 = createSecondSampleRule()
        const proposal: AiFormattingProposalResponse = {
            proposal_id: '01HQ_FMT_1',
            schema_hash: 'mock-schema-hash',
            merge_mode: 'merge',
            proposed_rules: [rule1, rule2],
            explanation: 'Created 2 formatting rules for pending and review orders.',
            confidence: 0.94,
            ambiguities: ['Assumed USD total amount.'],
            dropped_rules: [{ index: 2, name: 'Secret rule', reason: 'disallowed_field' }],
            cached: false,
        }

        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createFormattingAiPayload({
            schema: {
                capabilities: {
                    ai_query: true,
                },
                ai: {
                    query: true,
                },
            },
            endpoints: {
                ai_query: '/tabula/test-table/ai/query',
            },
        })
        const CustomFormattingModal = defineComponent({
            props: {
                table: { type: Object, required: true },
                open: { type: Boolean, required: true },
                initialShowAiPrompt: { type: Boolean, default: false },
            },
            emits: ['close'],
            setup(props, { emit }) {
                return () =>
                    props.open
                        ? h('div', { 'data-test-formatting-modal': 'true' }, [
                              h(
                                  'span',
                                  { 'data-test-modal-count': 'true' },
                                  String(
                                      (
                                          props.table as ReturnType<typeof useServerTable>
                                      ).effectiveFormattingRules.value.length,
                                  ),
                              ),
                              h(
                                  'span',
                                  { 'data-test-modal-show-ai': 'true' },
                                  String(props.initialShowAiPrompt),
                              ),
                              h(
                                  'button',
                                  {
                                      type: 'button',
                                      'data-test-modal-tweak': 'true',
                                      onClick: () => {
                                          ;(
                                              props.table as ReturnType<typeof useServerTable>
                                          ).setDraftFormattingRules([
                                              createSampleRule({ id: 'edited_rule_1' }),
                                          ])
                                      },
                                  },
                                  'Tweak',
                              ),
                              h(
                                  'button',
                                  {
                                      type: 'button',
                                      'data-test-modal-close': 'true',
                                      onClick: () => emit('close'),
                                  },
                                  'Close',
                              ),
                          ])
                        : null
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: {
                    syncUrl: false,
                    httpClient: client,
                    formattingEvaluator: evaluator,
                },
                components: {
                    'tabula:formatting-modal': CustomFormattingModal,
                },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Command palette ai:conditional-formatting opens the registered modal with initialShowAiPrompt=true
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const cmd = wrapper.find('[data-tabula-command-item="ai:conditional-formatting"]')
        expect(cmd.exists()).toBe(true)
        await cmd.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-test-formatting-modal="true"]').exists()).toBe(true)
        expect(wrapper.find('[data-test-modal-show-ai="true"]').text()).toBe('true')
        await wrapper.find('[data-test-modal-close="true"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-test-formatting-modal="true"]').exists()).toBe(false)

        // Open AI Assistant Bar and switch to formatting mode to generate a live preview
        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-mode-option="formatting"]').trigger('click')
        await nextTick()

        const input = wrapper.find<HTMLInputElement>('[data-tabula-ai-prompt-input]')
        expect(input.attributes('maxlength')).toBe('160')
        expect(document.activeElement).toBe(input.element)

        // Click formatting example prompt chip
        const exampleChip = wrapper.find('[data-tabula-ai-example-prompt]')
        expect(exampleChip.text()).toBe('Highlight pending orders over $5,000 in red')
        await exampleChip.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/conditional-formatting')
        expect(calls[0]?.method).toBe('POST')
        expect(calls[0]?.body).toEqual({
            prompt: 'Highlight pending orders over $5,000 in red',
            merge_mode: 'merge',
            existing_rules: [],
        })
        // Zero POST /set calls during live preview
        expect(transport.setCalls).toHaveLength(0)

        const previewBanner = wrapper.find('[data-tabula-ai-formatting-preview]')
        expect(previewBanner.exists()).toBe(true)
        expect(previewBanner.attributes('data-tabula-no-print')).toBeDefined()
        expect(previewBanner.text()).toContain(
            'Created 2 formatting rules for pending and review orders.',
        )

        const chip1 = previewBanner.find('[data-tabula-ai-formatting-rule-chip="ai_rule_1"]')
        const chip2 = previewBanner.find('[data-tabula-ai-formatting-rule-chip="ai_rule_2"]')
        expect(chip1.exists()).toBe(true)
        expect(chip1.attributes('aria-pressed')).toBe('true')
        expect(chip1.text()).toContain('Matches 1 of 2 rows')
        expect(chip2.exists()).toBe(true)
        expect(chip2.text()).toContain('Matches 1 of 2 rows')

        const warning = previewBanner.find('[data-tabula-ai-formatting-dropped-warning]')
        expect(warning.exists()).toBe(true)
        expect(warning.text()).toContain('Secret rule')
        expect(warning.text()).toContain('Disallowed or inaccessible column')
        expect(warning.text()).toContain('Assumed USD total amount.')

        // Toggle off rule 2 -> live preview immediately updates without saving
        await chip2.trigger('click')
        await nextTick()
        expect(chip2.attributes('aria-pressed')).toBe('false')
        expect(transport.setCalls).toHaveLength(0)

        // Toggle off rule 1 too -> Save Rules becomes disabled
        await chip1.trigger('click')
        await nextTick()
        expect(
            previewBanner.find<HTMLButtonElement>('[data-tabula-ai-formatting-save]').element
                .disabled,
        ).toBe(true)

        // Re-enable rule 1
        await chip1.trigger('click')
        await nextTick()
        expect(
            previewBanner.find<HTMLButtonElement>('[data-tabula-ai-formatting-save]').element
                .disabled,
        ).toBe(false)

        // Edit in Rule Builder opens registered tabula:formatting-modal with current draft rules
        await previewBanner.find('[data-tabula-ai-formatting-edit]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-test-formatting-modal="true"]').exists()).toBe(true)
        expect(wrapper.find('[data-test-modal-count="true"]').text()).toBe('1')
        await wrapper.find('[data-test-modal-tweak="true"]').trigger('click')
        await wrapper.find('[data-test-modal-close="true"]').trigger('click')
        expect(wrapper.find('[data-test-formatting-modal="true"]').exists()).toBe(false)

        // Discard clears draft preview without saving
        await previewBanner.find('[data-tabula-ai-formatting-discard]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-formatting-preview]').exists()).toBe(false)
        expect(transport.setCalls).toHaveLength(0)

        wrapper.unmount()
    })

    it('supports explicit Save Rules and 1-Click Undo across personal preferences and editable saved views', async () => {
        const initialRule = createSampleRule({ id: 'existing_1', name: 'Existing rule', priority: 0 })
        const proposedRule = createSecondSampleRule({ id: 'ai_new_1', priority: 0 })

        // 1. Personal preferences (database driver)
        const transport = createMockTransport()
        const { client } = createStubHttpClient((req) => {
            const reqBody = req.body as { merge_mode?: 'merge' | 'replace' } | undefined
            return {
                status: 200,
                headers: {},
                data: {
                    proposal_id: 'p_save_1',
                    schema_hash: 'mock-schema-hash',
                    merge_mode: reqBody?.merge_mode ?? 'merge',
                    proposed_rules: [proposedRule],
                    explanation: 'Added rose rule for review status.',
                    confidence: 0.9,
                    ambiguities: [],
                    dropped_rules: [],
                    cached: false,
                } satisfies AiFormattingProposalResponse,
            }
        })

        const payload = createFormattingAiPayload({
            dynamic: {
                preferences: {
                    formatting_rules: [initialRule],
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: {
                    syncUrl: false,
                    httpClient: client,
                    formattingEvaluator: createFormattingEvaluator(),
                },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-command-item="ai:conditional-formatting"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-formatting-input]').setValue('Highlight review in rose')
        await wrapper.find('[data-tabula-ai-formatting-prompt] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(transport.setCalls).toHaveLength(0)

        await wrapper.find('[data-tabula-ai-formatting-save]').trigger('click')
        await flushPromises()

        expect(transport.setCalls).toHaveLength(1)
        expect(transport.setCalls[0]?.payload).toMatchObject({
            operation: 'save_preferences',
            formatting_rules: [
                { id: 'existing_1', priority: 0 },
                { id: 'ai_new_1', priority: 1 },
            ],
        })
        expect(wrapper.find('[data-tabula-ai-formatting-undo]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-formatting-preview]').text()).toContain(
            'Saved 2 AI formatting rules.',
        )

        // 1-Click Undo restores exact prior personal rules
        await wrapper.find('[data-tabula-ai-formatting-undo]').trigger('click')
        await flushPromises()

        expect(transport.setCalls).toHaveLength(2)
        expect(transport.setCalls[1]?.payload).toMatchObject({
            operation: 'save_preferences',
            formatting_rules: [{ id: 'existing_1', priority: 0 }],
        })
        expect(wrapper.find('[data-tabula-ai-formatting-preview]').exists()).toBe(false)
        wrapper.unmount()

        // 2. Editable saved view routing (update_view) + error preservation on failed save
        const editableView: SavedViewSchema = {
            id: 'view_editable',
            name: 'Finance View',
            group: null,
            is_preset: false,
            is_shared: false,
            is_locked: false,
            is_pinned: false,
            is_default: false,
            can_edit: true,
            state: {
                formatting_rules: [initialRule],
            },
        }
        const viewTransport = createMockTransport()
        const viewPayload = createFormattingAiPayload({
            dynamic: {
                views: [editableView],
            },
            state: {
                view: 'view_editable',
            },
        })
        const { table: viewTable } = createScopedTable(viewPayload, {
            transport: viewTransport,
            httpClient: client,
            syncUrl: false,
        })

        expect(viewTable.canEditFormattingRules.value).toBe(true)
        expect(viewTable.ai.canFormatRules.value).toBe(true)

        await viewTable.ai.submitAiFormatting('Replace with rose rule', { mergeMode: 'replace' })
        expect(viewTable.ai.formattingStatus.value).toBe('preview')
        expect(viewTable.draftFormattingRules.value?.map((r) => r.id)).toEqual(['ai_new_1'])

        // Simulated 422 on save preserves draft preview and sets formattingError
        viewTransport.enqueueSetResponse(
            new TableHttpError({
                message: 'Formatting rule limit reached.',
                status: 422,
                errors: { formatting_rules: ['Maximum rule count exceeded.'] },
            }),
        )
        expect(await viewTable.ai.saveAiFormattingProposal()).toBe(false)
        expect(viewTable.ai.formattingStatus.value).toBe('preview')
        expect(viewTable.ai.formattingError.value).toBe('Maximum rule count exceeded.')
        expect(viewTable.draftFormattingRules.value?.map((r) => r.id)).toEqual(['ai_new_1'])

        // Retry save succeeds -> update_view called with state.formatting_rules
        expect(await viewTable.ai.saveAiFormattingProposal()).toBe(true)
        expect(viewTable.ai.formattingStatus.value).toBe('saved')
        expect(viewTable.formattingRules.value.map((r) => r.id)).toEqual(['ai_new_1'])
        const updateCall = viewTransport.setCalls.find(
            (c) => c.payload.operation === 'update_view',
        )
        expect(updateCall?.payload).toMatchObject({
            operation: 'update_view',
            view_id: 'view_editable',
            state: {
                formatting_rules: [{ id: 'ai_new_1', priority: 0 }],
            },
        })

        // Undo restores view's original rules via update_view
        expect(await viewTable.ai.undoLastAiFormatting()).toBe(true)
        expect(viewTable.formattingRules.value.map((r) => r.id)).toEqual(['existing_1'])
        expect(viewTable.ai.formattingStatus.value).toBe('idle')
    })

    it('guards locked/preset views, clears draft on view switch, and persists client-driver formatting_rules safely', async () => {
        const transport = createMockTransport()
        const rule1 = createSampleRule({ id: 'r_client_1' })

        // Prototype pollution is stripped when parsing stored preferences
        expect(
            parseStoredPreferences(
                '{"formatting_rules":[{"id":"bad","name":"x","scope":"row","condition":{},"style":{},"__proto__":{"polluted":true}},{"id":"ok","name":"Valid","enabled":true,"priority":0,"scope":"row","target_column":null,"condition":{"combinator":"and","rules":[]},"style":{"tone":"danger"}}]}',
            )?.formatting_rules?.map((r) => r.id),
        ).toEqual(['ok'])

        // Client driver persistence + resetPreferences clears formattingRules
        const clientPayload = createFormattingAiPayload({
            schema: { preference_driver: 'client' },
            dynamic: { client_storage_scope: 'tenant_1:user_1' },
        })
        const { table: clientTable } = createScopedTable(clientPayload, {
            transport,
            syncUrl: false,
        })
        await clientTable.saveFormattingRules([rule1])
        const storedRaw = window.localStorage.getItem(
            'tabula:tenant_1:user_1:orders_formatting:v1',
        )
        expect(storedRaw).not.toBeNull()
        expect(JSON.parse(storedRaw ?? '{}').formatting_rules).toHaveLength(1)

        await clientTable.resetPreferences()
        expect(clientTable.formattingRules.value).toEqual([])
        expect(
            window.localStorage.getItem('tabula:tenant_1:user_1:orders_formatting:v1'),
        ).toBeNull()

        // Locked view / PresetView guard
        const lockedView: SavedViewSchema = {
            id: 'preset:overdue',
            name: 'Overdue Preset',
            group: 'Presets',
            is_preset: true,
            is_shared: true,
            is_locked: true,
            is_pinned: false,
            is_default: false,
            can_edit: false,
            state: { formatting_rules: [rule1] },
        }
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {
                proposal_id: 'p_locked',
                schema_hash: 'h',
                merge_mode: 'merge',
                proposed_rules: [createSecondSampleRule()],
                explanation: 'Rule',
                confidence: 0.9,
                ambiguities: [],
                dropped_rules: [],
                cached: false,
            } satisfies AiFormattingProposalResponse,
        }))

        const viewSwitchPayload = createFormattingAiPayload({
            dynamic: { views: [lockedView] },
        })
        const { table: viewSwitchTable } = createScopedTable(viewSwitchPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        expect(viewSwitchTable.ai.canFormatRules.value).toBe(true)
        await viewSwitchTable.ai.submitAiFormatting('Highlight review')
        expect(viewSwitchTable.ai.formattingStatus.value).toBe('preview')
        expect(viewSwitchTable.draftFormattingRules.value).toHaveLength(1)

        // Switching to locked preset view clears draft proposal and disables AI formatting
        viewSwitchTable.applyView('preset:overdue')
        await nextTick()
        expect(viewSwitchTable.canEditFormattingRules.value).toBe(false)
        expect(viewSwitchTable.ai.canFormatRules.value).toBe(false)
        expect(viewSwitchTable.draftFormattingRules.value).toBeNull()
        expect(viewSwitchTable.ai.formattingStatus.value).toBe('idle')
        await expect(viewSwitchTable.saveFormattingRules([rule1])).rejects.toThrow()

        // can_manage: false also disables AI formatting
        const noManagePayload = createFormattingAiPayload({
            schema: { conditional_formatting: { can_manage: false } },
        })
        const { table: noManageTable } = createScopedTable(noManagePayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(noManageTable.ai.canFormatRules.value).toBe(false)
    })

    it('aborts stale requests on re-submit, cancelAiRequests, and scope disposal, and escapes XSS safely', async () => {
        const transport = createMockTransport()
        const signals: AbortSignal[] = []
        const deferreds: Array<ReturnType<typeof createAbortablePromise<TableHttpResponse>>> = []

        const { client } = createStubHttpClient((req) => {
            if (req.signal) {
                signals.push(req.signal)
            }
            const d = createAbortablePromise<TableHttpResponse>(req.signal)
            deferreds.push(d)
            return d.promise
        })

        const payload = createFormattingAiPayload()
        const { scope, table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const req1 = table.ai.submitAiFormatting('first rule')
        expect(signals).toHaveLength(1)
        expect(signals[0]?.aborted).toBe(false)

        const req2 = table.ai.submitAiFormatting('second rule')
        expect(signals[0]?.aborted).toBe(true)
        expect(signals[1]?.aborted).toBe(false)
        await req1

        const xssString = '<img src=x onerror=alert(1)><script>window.__xss=1</script>'
        const xssProposal: AiFormattingProposalResponse = {
            proposal_id: 'p_xss',
            schema_hash: 'mock-schema-hash',
            merge_mode: 'merge',
            proposed_rules: [
                createSampleRule({
                    id: 'xss_rule_1',
                    name: xssString,
                    style: {
                        tone: null,
                        palette: 'emerald',
                        emphasis: 'subtle',
                        tooltip: xssString,
                    },
                }),
            ],
            explanation: xssString,
            confidence: 0.88,
            ambiguities: [xssString],
            dropped_rules: [{ index: 1, name: xssString, reason: 'disallowed_style' }],
            cached: false,
        }
        deferreds[1]?.resolve({ status: 200, headers: {}, data: xssProposal })
        await req2
        expect(table.ai.formattingStatus.value).toBe('preview')

        // Manual cancel during loading
        const req3 = table.ai.submitAiFormatting('third rule')
        expect(signals[2]?.aborted).toBe(false)
        table.ai.cancelAiRequests()
        expect(signals[2]?.aborted).toBe(true)
        await req3
        expect(table.ai.formattingStatus.value).toBe('preview')

        // Standalone TableAiFormattingPrompt renders escaped XSS with zero injected elements and static palette classes
        const standalone = mount(TableAiFormattingPrompt, {
            props: { table, open: true },
        })
        await flushPromises()
        expect(standalone.text()).toContain(xssString)
        expect(standalone.findAll('img')).toHaveLength(0)
        expect(standalone.findAll('script')).toHaveLength(0)
        expect(standalone.find('[style]').exists()).toBe(false)
        const chip = standalone.find('[data-tabula-ai-formatting-rule-chip="xss_rule_1"]')
        expect(chip.classes().join(' ')).toContain('bg-emerald-50')
        standalone.unmount()

        // Verify static palette class dictionaries
        expect(resolveFormattingBadgeClasses({ palette: 'rose', tone: null })).toBe(
            CURATED_PALETTE_BADGE_CLASSES.rose,
        )
        expect(resolveFormattingDotClasses({ palette: 'amber', tone: null })).toBe(
            CURATED_PALETTE_DOT_CLASSES.amber,
        )

        // Scope disposal aborts active formatting request
        const req4 = table.ai.submitAiFormatting('fourth rule')
        expect(signals[3]?.aborted).toBe(false)
        scope.stop()
        expect(signals[3]?.aborted).toBe(true)
        await req4
    })

    it('supports #formatting-modal, #ai-formatting-prompt, #ai-formatting-preview slots, ui overrides, Escape discard, and evaluator updates', async () => {
        const transport = createMockTransport()
        const evaluator = createFormattingEvaluator()
        const proposal: AiFormattingProposalResponse = {
            proposal_id: 'p_slots',
            schema_hash: 'mock-schema-hash',
            merge_mode: 'merge',
            proposed_rules: [createSampleRule({ id: 'slot_rule_1' })],
            explanation: 'Created slot rule.',
            confidence: 0.95,
            ambiguities: [],
            dropped_rules: [],
            cached: false,
        }
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createFormattingAiPayload()

        // 1. Default modal mounts TableAiFormattingPrompt with ui classes + live evaluatedFormatting + Escape discard
        const wrapper = mount(DataTableContent, {
            props: {
                initial: payload,
                transport,
                options: {
                    syncUrl: false,
                    httpClient: client,
                    formattingEvaluator: evaluator,
                },
                ui: {
                    aiFormattingPrompt: 'custom-ai-fmt-prompt',
                    aiFormattingBanner: 'custom-ai-fmt-banner',
                },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // DataTableContent no longer mounts standalone prompt by default
        expect(wrapper.find('[data-tabula-ai-formatting-prompt]').exists()).toBe(false)

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-command-item="ai:conditional-formatting"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const promptEl = wrapper.find('[data-tabula-ai-formatting-prompt]')
        expect(promptEl.exists()).toBe(true)
        expect(promptEl.classes()).toContain('custom-ai-fmt-prompt')

        await wrapper.find('[data-tabula-ai-formatting-input]').setValue('Highlight pending > 5k')
        await wrapper.find('[data-tabula-ai-formatting-prompt] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        const previewEl = wrapper.find('[data-tabula-ai-formatting-preview]')
        expect(previewEl.classes()).toContain('custom-ai-fmt-banner')

        // Escape on prompt collapses prompt inside modal without closing modal
        await wrapper.find('[data-tabula-ai-formatting-prompt]').trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-formatting-prompt]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-formatting-modal]').exists()).toBe(true)

        // Escape on preview banner discards proposal
        await previewEl.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-formatting-preview]').exists()).toBe(false)
        wrapper.unmount()

        // 2. #ai-formatting-prompt, #ai-formatting-preview, and #formatting-modal custom slots on DataTableContent
        const slotted = mount(DataTableContent, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            slots: {
                'ai-formatting-prompt': ({ ai }) =>
                    h('div', { 'data-custom-fmt-prompt': 'true' }, String(ai.canFormatRules.value)),
                'ai-formatting-preview': ({ ai }) =>
                    h('div', { 'data-custom-fmt-preview': 'true' }, ai.formattingStatus.value),
                'formatting-modal': ({ open, close, table }) =>
                    open
                        ? h('div', { 'data-slot-formatting-modal': 'true' }, [
                              h(
                                  'span',
                                  { 'data-slot-rules-count': 'true' },
                                  String(table.effectiveFormattingRules.value.length),
                              ),
                              h(
                                  'button',
                                  { type: 'button', 'data-slot-modal-close': 'true', onClick: close },
                                  'Close',
                              ),
                          ])
                        : null,
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(slotted.find('[data-custom-fmt-prompt="true"]').text()).toBe('true')
        expect(slotted.find('[data-custom-fmt-preview="true"]').text()).toBe('idle')
        await slotted.find('[data-tabula-formatting-trigger]').trigger('click')
        await flushPromises()
        expect(slotted.find('[data-slot-formatting-modal="true"]').exists()).toBe(true)
        await slotted.find('[data-slot-modal-close="true"]').trigger('click')
        expect(slotted.find('[data-slot-formatting-modal="true"]').exists()).toBe(false)
        slotted.unmount()

        // 3. evaluatedFormatting live update check in headless composable + 503 error fallback
        const { client: errClient } = createStubHttpClient(() =>
            Promise.reject(
                new TableHttpError({
                    message: 'HTTP 503',
                    status: 503,
                    code: 'ai_driver_unavailable',
                }),
            ),
        )
        const { table: evalTable } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
            formattingEvaluator: evaluator,
        })
        expect(evalTable.evaluatedFormatting.value.size).toBe(0)
        await evalTable.ai.submitAiFormatting('Highlight pending > 5k')
        expect(evalTable.evaluatedFormatting.value.get('1')?.row?.matchedRuleIds).toEqual([
            'slot_rule_1',
        ])
        expect(evalTable.evaluatedFormatting.value.get('2')).toBeUndefined()
        evalTable.ai.discardAiFormattingProposal()
        expect(evalTable.evaluatedFormatting.value.size).toBe(0)

        const { table: errTable } = createScopedTable(payload, {
            transport,
            httpClient: errClient,
            syncUrl: false,
        })
        await errTable.ai.submitAiFormatting('Highlight pending')
        expect(errTable.ai.formattingStatus.value).toBe('error')
        expect(errTable.ai.formattingError.value).toBe(
            'AI assistant is currently unavailable for this table.',
        )
    })

    it('forwards #ai-formatting-prompt, #ai-formatting-preview, and #formatting-modal slots from DataTable to DataTableContent', async () => {
        const transport = createMockTransport()
        const proposal: AiFormattingProposalResponse = {
            proposal_id: 'p_dt_slots',
            schema_hash: 'mock-schema-hash',
            merge_mode: 'merge',
            proposed_rules: [createSampleRule({ id: 'dt_slot_rule_1' })],
            explanation: 'Created DataTable slot rule.',
            confidence: 0.92,
            ambiguities: [],
            dropped_rules: [],
            cached: false,
        }
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))
        const payload = createFormattingAiPayload()

        // 1. #ai-formatting-prompt, #ai-formatting-preview, and #formatting-modal slots forwarded via <DataTable>
        const dtSlotted = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            slots: {
                'ai-formatting-prompt': ({ ai, open, close }) =>
                    h('div', { 'data-dt-fmt-prompt': 'true' }, [
                        h('span', { 'data-dt-fmt-can': 'true' }, String(ai.canFormatRules.value)),
                        h('span', { 'data-dt-fmt-open': 'true' }, String(open)),
                        h(
                            'button',
                            { type: 'button', 'data-dt-fmt-close': 'true', onClick: close },
                            'Close',
                        ),
                    ]),
                'ai-formatting-preview': ({ ai, editInModal }) =>
                    h('div', { 'data-dt-fmt-preview': 'true' }, [
                        h('span', { 'data-dt-fmt-status': 'true' }, ai.formattingStatus.value),
                        h(
                            'button',
                            {
                                type: 'button',
                                'data-dt-fmt-edit': 'true',
                                onClick: editInModal,
                            },
                            'Edit',
                        ),
                    ]),
                'formatting-modal': ({ open, close, table }) =>
                    open
                        ? h('div', { 'data-dt-formatting-modal': 'true' }, [
                              h(
                                  'span',
                                  { 'data-dt-modal-table': 'true' },
                                  table.schema.value.name,
                              ),
                              h(
                                  'button',
                                  { type: 'button', 'data-dt-modal-close': 'true', onClick: close },
                                  'Close',
                              ),
                          ])
                        : null,
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(dtSlotted.find('[data-dt-fmt-prompt="true"]').exists()).toBe(true)
        expect(dtSlotted.find('[data-dt-fmt-can="true"]').text()).toBe('true')
        expect(dtSlotted.find('[data-dt-fmt-open="true"]').text()).toBe('false')
        expect(dtSlotted.find('[data-dt-fmt-preview="true"]').exists()).toBe(true)
        expect(dtSlotted.find('[data-dt-fmt-status="true"]').text()).toBe('idle')
        expect(dtSlotted.find('[data-dt-formatting-modal="true"]').exists()).toBe(false)

        // Open prompt via command palette and close via forwarded close callback
        await dtSlotted.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await dtSlotted.find('[data-tabula-command-item="ai:conditional-formatting"]').trigger('click')
        await flushPromises()
        expect(dtSlotted.find('[data-dt-fmt-open="true"]').text()).toBe('true')
        await dtSlotted.find('[data-dt-fmt-close="true"]').trigger('click')
        expect(dtSlotted.find('[data-dt-fmt-open="true"]').text()).toBe('false')

        // Open modal via forwarded editInModal callback and close via forwarded close callback
        await dtSlotted.find('[data-dt-fmt-edit="true"]').trigger('click')
        await flushPromises()
        expect(dtSlotted.find('[data-dt-formatting-modal="true"]').exists()).toBe(true)
        expect(dtSlotted.find('[data-dt-modal-table="true"]').text()).toBe('orders_formatting')
        await dtSlotted.find('[data-dt-modal-close="true"]').trigger('click')
        expect(dtSlotted.find('[data-dt-formatting-modal="true"]').exists()).toBe(false)
        dtSlotted.unmount()

        // 2. #formatting-modal on <DataTable> integrates with TableAiAssistantBar formatting mode & preview banner
        const dtModalOnlyPayload = createFormattingAiPayload({
            schema: {
                capabilities: { ai_query: true },
                ai: { query: true },
            },
            endpoints: { ai_query: '/tabula/test-table/ai/query' },
        })
        const dtModalOnly = mount(DataTable, {
            props: {
                initial: dtModalOnlyPayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            slots: {
                'formatting-modal': ({ open, close, table }) =>
                    open
                        ? h('div', { 'data-dt-only-modal': 'true' }, [
                              h(
                                  'span',
                                  { 'data-dt-only-count': 'true' },
                                  String(table.effectiveFormattingRules.value.length),
                              ),
                              h(
                                  'button',
                                  { type: 'button', 'data-dt-only-close': 'true', onClick: close },
                                  'Close',
                              ),
                          ])
                        : null,
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await dtModalOnly.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await dtModalOnly.find('[data-tabula-ai-mode-option="formatting"]').trigger('click')
        await nextTick()
        await dtModalOnly.find('[data-tabula-ai-prompt-input]').setValue('Highlight pending')
        await dtModalOnly.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        await dtModalOnly.find('[data-tabula-ai-formatting-edit]').trigger('click')
        await flushPromises()
        expect(dtModalOnly.find('[data-dt-only-modal="true"]').exists()).toBe(true)
        expect(dtModalOnly.find('[data-dt-only-count="true"]').text()).toBe('1')
        await dtModalOnly.find('[data-dt-only-close="true"]').trigger('click')
        expect(dtModalOnly.find('[data-dt-only-modal="true"]').exists()).toBe(false)
        dtModalOnly.unmount()
    })

    it('resets AI formatting state and aborts in-flight requests on editable view switches and initialSource updates', async () => {
        const ruleA = createSampleRule({ id: 'view_a_rule', name: 'View A rule', priority: 0 })
        const ruleB = createSecondSampleRule({ id: 'view_b_rule', name: 'View B rule', priority: 0 })
        const proposedRule = createSampleRule({ id: 'ai_proposed_1', name: 'AI Rule', priority: 0 })

        const viewA: SavedViewSchema = {
            id: 'view_a',
            name: 'View A',
            group: null,
            is_preset: false,
            is_shared: false,
            is_locked: false,
            is_pinned: false,
            is_default: false,
            can_edit: true,
            state: { formatting_rules: [ruleA] },
        }
        const viewB: SavedViewSchema = {
            id: 'view_b',
            name: 'View B',
            group: null,
            is_preset: false,
            is_shared: false,
            is_locked: false,
            is_pinned: false,
            is_default: false,
            can_edit: true,
            state: { formatting_rules: [ruleB] },
        }

        const transport = createMockTransport()
        const signals: AbortSignal[] = []
        const deferreds: Array<ReturnType<typeof createAbortablePromise<TableHttpResponse>>> = []
        let ignoreAborts = false

        const { client } = createStubHttpClient((req) => {
            if (req.signal) {
                signals.push(req.signal)
            }
            const d = createAbortablePromise<TableHttpResponse>(
                ignoreAborts ? undefined : req.signal,
            )
            deferreds.push(d)
            return d.promise
        })

        const payload = createFormattingAiPayload({
            dynamic: {
                views: [viewA, viewB],
                preferences: { formatting_rules: [] },
            },
            state: { view: 'view_a' },
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        // 1. In-flight formatting request on View A is aborted & ignored when switching to editable View B
        ignoreAborts = true
        const reqA = table.ai.submitAiFormatting('Highlight pending')
        expect(signals).toHaveLength(1)
        expect(signals[0]?.aborted).toBe(false)
        expect(table.ai.formattingStatus.value).toBe('loading')

        table.applyView('view_b')
        expect(table.ai.canFormatRules.value).toBe(true)
        expect(signals[0]?.aborted).toBe(true)
        expect(table.ai.formattingStatus.value).toBe('idle')
        expect(table.ai.formattingProposal.value).toBeNull()
        expect(table.ai.previousFormattingRulesSnapshot.value).toBeNull()
        expect(table.draftFormattingRules.value).toBeNull()

        // Even if transport resolves the stale response ignoring AbortSignal, View B stays idle
        deferreds[0]?.resolve({
            status: 200,
            headers: {},
            data: {
                proposal_id: 'p_stale_a',
                schema_hash: 'mock-schema-hash',
                merge_mode: 'merge',
                proposed_rules: [proposedRule],
                explanation: 'Stale View A proposal',
                confidence: 0.9,
                ambiguities: [],
                dropped_rules: [],
                cached: false,
            } satisfies AiFormattingProposalResponse,
        })
        expect(await reqA).toBeNull()
        expect(table.ai.formattingStatus.value).toBe('idle')
        expect(table.ai.formattingProposal.value).toBeNull()
        expect(table.draftFormattingRules.value).toBeNull()
        ignoreAborts = false

        // 2. Preview state on View B resets when switching to Default (null), and Saved/Undo resets when switching to View A
        const reqB = table.ai.submitAiFormatting('Highlight pending on B')
        deferreds[1]?.resolve({
            status: 200,
            headers: {},
            data: {
                proposal_id: 'p_view_b',
                schema_hash: 'mock-schema-hash',
                merge_mode: 'merge',
                proposed_rules: [proposedRule],
                explanation: 'View B proposal',
                confidence: 0.91,
                ambiguities: [],
                dropped_rules: [],
                cached: false,
            } satisfies AiFormattingProposalResponse,
        })
        await reqB
        expect(table.ai.formattingStatus.value).toBe('preview')
        expect(table.draftFormattingRules.value?.map((r) => r.id)).toEqual([
            'view_b_rule',
            'ai_proposed_1',
        ])

        // Switch View B -> Default (null): canFormatRules stays true, preview/proposal clears completely
        table.applyView(null)
        expect(table.ai.canFormatRules.value).toBe(true)
        expect(table.ai.formattingStatus.value).toBe('idle')
        expect(table.ai.formattingProposal.value).toBeNull()
        expect(table.ai.previousFormattingRulesSnapshot.value).toBeNull()
        expect(table.draftFormattingRules.value).toBeNull()

        // Switch Default -> View A, save rules ('saved' with undo snapshot), then switch to View B
        table.applyView('view_a')
        const reqA2 = table.ai.submitAiFormatting('Highlight pending on A')
        deferreds[2]?.resolve({
            status: 200,
            headers: {},
            data: {
                proposal_id: 'p_view_a_save',
                schema_hash: 'mock-schema-hash',
                merge_mode: 'replace',
                proposed_rules: [proposedRule],
                explanation: 'View A saved proposal',
                confidence: 0.95,
                ambiguities: [],
                dropped_rules: [],
                cached: false,
            } satisfies AiFormattingProposalResponse,
        })
        await reqA2
        expect(await table.ai.saveAiFormattingProposal()).toBe(true)
        expect(table.ai.formattingStatus.value).toBe('saved')
        expect(table.ai.previousFormattingRulesSnapshot.value?.map((r) => r.id)).toEqual([
            'view_a_rule',
        ])

        const setCountBeforeSwitch = transport.setCalls.length
        table.applyView('view_b')
        expect(table.ai.canFormatRules.value).toBe(true)
        expect(table.ai.formattingStatus.value).toBe('idle')
        expect(table.ai.formattingProposal.value).toBeNull()
        expect(table.ai.previousFormattingRulesSnapshot.value).toBeNull()
        expect(table.ai.lastFormattingExplanation.value).toBeNull()
        expect(await table.ai.undoLastAiFormatting()).toBe(false)
        expect(transport.setCalls).toHaveLength(setCountBeforeSwitch)

        // 3. Slow in-flight save racing with view switch must not resurrect 'saved' state on new view
        const slowTransport = createMockTransport()
        const slowSave = createAbortablePromise<unknown>()
        let firstSet = true
        const originalMutateSet = slowTransport.mutateSet.bind(slowTransport)
        slowTransport.mutateSet = async (url, opPayload, opts) => {
            if (firstSet) {
                firstSet = false
                await slowSave.promise
                return {
                    view: {
                        ...viewB,
                        state: (opPayload as { state: SavedViewSchema['state'] }).state,
                    },
                } as never
            }
            return originalMutateSet(url, opPayload, opts)
        }
        const { table: raceTable } = createScopedTable(payload, {
            transport: slowTransport,
            httpClient: client,
            syncUrl: false,
        })
        raceTable.applyView('view_b')
        const reqRace = raceTable.ai.submitAiFormatting('Highlight pending')
        deferreds[3]?.resolve({
            status: 200,
            headers: {},
            data: {
                proposal_id: 'p_race',
                schema_hash: 'mock-schema-hash',
                merge_mode: 'merge',
                proposed_rules: [proposedRule],
                explanation: 'Race proposal',
                confidence: 0.9,
                ambiguities: [],
                dropped_rules: [],
                cached: false,
            } satisfies AiFormattingProposalResponse,
        })
        await reqRace
        const pendingSave = raceTable.ai.saveAiFormattingProposal()
        expect(raceTable.ai.formattingStatus.value).toBe('saving')
        raceTable.applyView('view_a')
        expect(raceTable.ai.formattingStatus.value).toBe('idle')
        slowSave.resolve(undefined)
        expect(await pendingSave).toBe(false)
        expect(raceTable.ai.formattingStatus.value).toBe('idle')
        expect(raceTable.ai.previousFormattingRulesSnapshot.value).toBeNull()

        // 4. Component-level check: banner unmounts on editable view switch AND on initialSource reload
        const initialRef = ref(
            createFormattingAiPayload({
                dynamic: {
                    views: [viewA, viewB],
                    preferences: { formatting_rules: [] },
                },
                state: { view: null },
            }),
        )
        const { client: syncClient } = createStubHttpClient((req) => {
            if (req.signal) {
                signals.push(req.signal)
            }
            return {
                status: 200,
                headers: {},
                data: {
                    proposal_id: 'p_comp_reset',
                    schema_hash: 'mock-schema-hash',
                    merge_mode: 'merge',
                    proposed_rules: [proposedRule],
                    explanation: 'Component reset proposal',
                    confidence: 0.93,
                    ambiguities: [],
                    dropped_rules: [],
                    cached: false,
                } satisfies AiFormattingProposalResponse,
            }
        })

        const Host = defineComponent({
            setup() {
                return () =>
                    h(DataTable, {
                        initial: initialRef.value,
                        transport,
                        options: { syncUrl: false, httpClient: syncClient },
                    })
            },
        })
        const hostWrapper = mount(Host)
        await vi.dynamicImportSettled()
        await flushPromises()

        await hostWrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await hostWrapper
            .find('[data-tabula-command-item="ai:conditional-formatting"]')
            .trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await hostWrapper.find('[data-tabula-ai-formatting-input]').setValue('Highlight pending')
        await hostWrapper.find('[data-tabula-ai-formatting-prompt] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(hostWrapper.find('[data-tabula-ai-formatting-preview]').exists()).toBe(true)

        // Reload initialSource with same null view (canFormatRules stays true)
        initialRef.value = createFormattingAiPayload({
            dynamic: {
                views: [viewA, viewB],
                preferences: { formatting_rules: [ruleA] },
            },
            state: { view: null },
        })
        await nextTick()
        await flushPromises()

        expect(hostWrapper.find('[data-tabula-ai-formatting-preview]').exists()).toBe(false)
        hostWrapper.unmount()

        // Also test in-flight request aborted when initialSource updates in composable
        const sourceRef = ref(
            createFormattingAiPayload({
                state: { view: null },
            }),
        )
        const { table: reloadTable } = createScopedTable(sourceRef, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        const inflightSignalCountBefore = signals.length
        const reqReload = reloadTable.ai.submitAiFormatting('Highlight during reload')
        const reloadSignal = signals[inflightSignalCountBefore]
        expect(reloadSignal?.aborted).toBe(false)
        sourceRef.value = createFormattingAiPayload({
            state: { view: null },
        })
        await nextTick()
        expect(reloadSignal?.aborted).toBe(true)
        expect(reloadTable.ai.formattingStatus.value).toBe('idle')
        expect(reloadTable.ai.formattingProposal.value).toBeNull()
        expect(reloadTable.ai.previousFormattingRulesSnapshot.value).toBeNull()
        expect(reloadTable.draftFormattingRules.value).toBeNull()
        await reqReload
    })

    it('bridges Edit in Rule Builder with the default TableFormattingRulesModal across preview, cancel, dispose, and save', async () => {
        const transport = createMockTransport()
        const evaluator = createFormattingEvaluator()
        const existingRule = createSampleRule({
            id: 'existing_rule_1',
            name: 'Existing low priority',
            priority: 0,
            scope: 'cell',
            target_column: 'total',
            condition: {
                combinator: 'and',
                rules: [{ field: 'total', operator: 'gt', value_type: 'literal', value: 99999 }],
            },
            style: {
                tone: 'info',
                palette: null,
                emphasis: 'tinted',
            },
        })
        const aiRule1 = createSampleRule({ id: 'ai_default_1', name: 'Pending High Value', priority: 0 })
        const aiRule2 = createSecondSampleRule({ id: 'ai_default_2', name: 'Review Rose', priority: 1 })

        let nextProposalIdx = 0
        const proposals: AiFormattingProposalResponse[] = [
            {
                proposal_id: 'p_default_1',
                schema_hash: 'mock-schema-hash',
                merge_mode: 'merge',
                proposed_rules: [aiRule1, aiRule2],
                explanation: 'Proposed 2 rules.',
                confidence: 0.94,
                ambiguities: [],
                dropped_rules: [],
                cached: false,
            },
            {
                proposal_id: 'p_modal_replace',
                schema_hash: 'mock-schema-hash',
                merge_mode: 'replace',
                proposed_rules: [aiRule1],
                explanation: 'Modal replace proposal.',
                confidence: 0.93,
                ambiguities: [],
                dropped_rules: [],
                cached: false,
            },
            {
                proposal_id: 'p_default_2',
                schema_hash: 'mock-schema-hash',
                merge_mode: 'replace',
                proposed_rules: [aiRule1],
                explanation: 'First dispose proposal.',
                confidence: 0.92,
                ambiguities: [],
                dropped_rules: [],
                cached: false,
            },
            {
                proposal_id: 'p_default_3',
                schema_hash: 'mock-schema-hash',
                merge_mode: 'replace',
                proposed_rules: [aiRule1, aiRule2],
                explanation: 'Second dispose proposal.',
                confidence: 0.91,
                ambiguities: [],
                dropped_rules: [],
                cached: false,
            },
        ]

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposals[nextProposalIdx++] ?? proposals[0]!,
        }))

        const payload = createFormattingAiPayload({
            schema: {
                capabilities: { ai_query: true },
                ai: { query: true },
            },
            endpoints: { ai_query: '/tabula/test-table/ai/query' },
            dynamic: {
                preferences: {
                    formatting_rules: [existingRule],
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: {
                    syncUrl: false,
                    httpClient: client,
                    formattingEvaluator: evaluator,
                },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // 1. Trigger AI formatting via Assistant Bar formatting mode & generate proposal
        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-mode-option="formatting"]').trigger('click')
        await nextTick()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Highlight pending and review')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        const previewBanner = wrapper.find('[data-tabula-ai-formatting-preview]')
        expect(previewBanner.exists()).toBe(true)
        expect(wrapper.find('[data-tabula-row="1"]').attributes('data-tabula-row-format-rules')).toBe(
            'ai_default_1',
        )
        expect(wrapper.find('[data-tabula-row="1"]').classes()).toContain('bg-rose-100/75')

        // Toggle off ai_default_2 so only [existing_rule_1, ai_default_1] remain in effective preview
        await previewBanner.find('[data-tabula-ai-formatting-rule-chip="ai_default_2"]').trigger('click')
        await nextTick()

        // 2. Click 'Edit in Rule Builder' -> mounts default TableFormattingRulesModal with effective preview rules
        await previewBanner.find('[data-tabula-ai-formatting-edit]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-formatting-modal]')
        expect(modal.exists()).toBe(true)
        const ruleCards = modal.findAll('[data-tabula-formatting-rule]')
        expect(ruleCards.map((el) => el.attributes('data-tabula-formatting-rule'))).toEqual([
            'existing_rule_1',
            'ai_default_1',
        ])
        // Active AI preview draft remains on the grid immediately upon opening
        expect(wrapper.find('[data-tabula-row="1"]').attributes('data-tabula-row-format-rules')).toBe(
            'ai_default_1',
        )
        expect(wrapper.find('[data-tabula-row="1"]').classes()).toContain('bg-rose-100/75')

        // Expand ai_default_1 and change its palette to indigo -> grid previews modal edit live
        const aiCard = modal.find('[data-tabula-formatting-rule="ai_default_1"]')
        await aiCard.find('button[aria-label="Toggle rule details"]').trigger('click')
        await nextTick()
        await aiCard.find('[data-tabula-formatting-palette="indigo"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-row="1"]').classes()).toContain('bg-indigo-100/75')

        // 3. Cancel modal -> discards AI proposal, clears draft & resets preview banner without saving (FEAT-44 §6.4)
        await modal.find('[data-tabula-formatting-cancel]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-formatting-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-formatting-preview]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-row="1"]').attributes('data-tabula-row-format-rules')).toBeUndefined()
        expect(wrapper.find('[data-tabula-row="1"]').classes()).not.toContain('bg-indigo-100/75')
        expect(transport.setCalls).toHaveLength(0)

        // 4. Open Rule Builder via Command Palette ai:conditional-formatting (initialShowAiPrompt=true),
        // generate inside modal, mirror into draft list, edit palette to emerald, and Save
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-command-item="ai:conditional-formatting"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal2 = wrapper.find('[data-tabula-formatting-modal]')
        expect(modal2.find('[data-tabula-ai-formatting-prompt]').exists()).toBe(true)
        await modal2.find('[data-tabula-ai-formatting-input]').setValue('Replace with AI rules')
        await modal2.find('[data-tabula-ai-formatting-prompt] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(
            modal2
                .findAll('[data-tabula-formatting-rule]')
                .map((el) => el.attributes('data-tabula-formatting-rule')),
        ).toEqual(['ai_default_1'])
        const aiCard2 = modal2.find('[data-tabula-formatting-rule="ai_default_1"]')
        await aiCard2.find('button[aria-label="Toggle rule details"]').trigger('click')
        await nextTick()
        await aiCard2.find('[data-tabula-formatting-palette="emerald"]').trigger('click')
        await flushPromises()

        await modal2.find('[data-tabula-formatting-save]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-formatting-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-formatting-preview]').exists()).toBe(false)
        expect(transport.setCalls).toHaveLength(1)
        expect(transport.setCalls[0]?.payload).toMatchObject({
            operation: 'save_preferences',
            formatting_rules: [
                { id: 'ai_default_1', priority: 0, style: { palette: 'emerald', tone: null } },
            ],
        })
        expect(wrapper.find('[data-tabula-row="1"]').attributes('data-tabula-row-format-rules')).toBe(
            'ai_default_1',
        )
        expect(wrapper.find('[data-tabula-row="1"]').classes()).toContain('bg-emerald-100/75')

        wrapper.unmount()

        // 5. Verify second AI preview after an earlier AI save + onScopeDispose restoration when modal unmounts
        const { table: disposeTable } = createScopedTable(
            createFormattingAiPayload(),
            {
                transport: createMockTransport(),
                httpClient: client,
                syncUrl: false,
                formattingEvaluator: evaluator,
            },
        )
        await disposeTable.ai.submitAiFormatting('First proposal')
        expect(await disposeTable.ai.saveAiFormattingProposal()).toBe(true)
        expect(disposeTable.ai.formattingStatus.value).toBe('saved')

        // Second AI preview while previousFormattingRulesSnapshot is non-null
        await disposeTable.ai.submitAiFormatting('Second proposal', { mergeMode: 'replace' })
        expect(disposeTable.ai.formattingStatus.value).toBe('preview')
        expect(disposeTable.draftFormattingRules.value?.map((r) => r.id)).toEqual([
            'ai_default_1',
            'ai_default_2',
        ])

        const directModal = mount(TableFormattingRulesModal, {
            props: {
                table: disposeTable,
                open: true,
            },
        })
        await flushPromises()
        expect(
            directModal
                .findAll('[data-tabula-formatting-rule]')
                .map((el) => el.attributes('data-tabula-formatting-rule')),
        ).toEqual(['ai_default_1', 'ai_default_2'])

        // Modify draft in modal, then unmount (onScopeDispose) -> restores AI preview rules instead of clearing to null
        await directModal
            .find('[data-tabula-formatting-rule="ai_default_1"] [data-tabula-formatting-palette="indigo"]')
            .trigger('click')
        await flushPromises()
        expect(disposeTable.draftFormattingRules.value?.[0]?.style.palette).toBe('indigo')

        directModal.unmount()
        expect(disposeTable.ai.formattingStatus.value).toBe('preview')
        expect(disposeTable.draftFormattingRules.value?.map((r) => r.id)).toEqual([
            'ai_default_1',
            'ai_default_2',
        ])
        expect(disposeTable.draftFormattingRules.value?.[0]?.style.palette).toBeNull()

        // Re-mount and Save -> clears active preview cleanly even when previousFormattingRulesSnapshot existed
        const directModal2 = mount(TableFormattingRulesModal, {
            props: {
                table: disposeTable,
                open: true,
            },
        })
        await flushPromises()
        await directModal2.find('[data-tabula-formatting-save]').trigger('click')
        await flushPromises()
        expect(disposeTable.ai.formattingStatus.value).toBe('idle')
        expect(disposeTable.ai.formattingProposal.value).toBeNull()
        expect(disposeTable.draftFormattingRules.value).toBeNull()
        directModal2.unmount()
    })

    it('FEAT-44: mounts lazy AI prompt inside TableFormattingRulesModal, mirrors proposals (merge & replace), and discards on close', async () => {
        const transport = createMockTransport()
        const existingRule = createSampleRule({ id: 'saved_rule_1', name: 'Saved rule', priority: 0 })
        const mergedAiRule = createSecondSampleRule({ id: 'ai_merged_1', name: 'Merged AI rule', priority: 0 })
        const replacedAiRule = createSampleRule({ id: 'ai_replaced_1', name: 'Replaced AI rule', priority: 0 })

        let reqIdx = 0
        const responses: AiFormattingProposalResponse[] = [
            {
                proposal_id: 'p_merge_1',
                schema_hash: 'mock-schema-hash',
                merge_mode: 'merge',
                proposed_rules: [mergedAiRule],
                explanation: 'Merged 1 AI rule.',
                confidence: 0.91,
                ambiguities: [],
                dropped_rules: [],
                cached: false,
            },
            {
                proposal_id: 'p_replace_2',
                schema_hash: 'mock-schema-hash',
                merge_mode: 'replace',
                proposed_rules: [replacedAiRule],
                explanation: 'Replaced with 1 AI rule.',
                confidence: 0.95,
                ambiguities: [],
                dropped_rules: [],
                cached: false,
            },
        ]
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: responses[reqIdx++] ?? responses[0]!,
        }))

        const payload = createFormattingAiPayload({
            dynamic: {
                preferences: {
                    formatting_rules: [existingRule],
                },
            },
        })

        // 1. DataTableContent does not mount standalone prompt by default, and opening modal without initialShowAiPrompt does not mount prompt
        const wrapper = mount(DataTableContent, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-formatting-prompt]').exists()).toBe(false)

        await wrapper.find('[data-tabula-formatting-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-formatting-modal]')
        expect(modal.exists()).toBe(true)
        expect(modal.find('[data-tabula-ai-formatting-prompt]').exists()).toBe(false)

        // Header toggle mounts lazy AI prompt on demand with accessible disclosure semantics
        const toggleBtn = modal.find('[data-tabula-formatting-ai-toggle]')
        expect(toggleBtn.exists()).toBe(true)
        expect(toggleBtn.attributes('aria-label')).toBeUndefined()
        expect(toggleBtn.attributes('aria-expanded')).toBe('false')
        expect(toggleBtn.classes()).toContain('border-tabula-border')
        expect(toggleBtn.classes()).not.toContain('border-tabula-accent')

        await toggleBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(toggleBtn.attributes('aria-expanded')).toBe('true')
        expect(toggleBtn.classes()).toContain('border-tabula-accent')
        expect(toggleBtn.classes()).not.toContain('border-tabula-border')
        const promptEl = modal.find('[data-tabula-ai-formatting-prompt]')
        expect(promptEl.exists()).toBe(true)
        expect(toggleBtn.attributes('aria-controls')).toBe(promptEl.attributes('id'))

        // Closing prompt via close button restores focus to the AI toggle button
        await promptEl.find('[data-tabula-ai-formatting-close]').trigger('click')
        await flushPromises()
        expect(modal.find('[data-tabula-ai-formatting-prompt]').exists()).toBe(false)
        expect(document.activeElement).toBe(toggleBtn.element)

        // Re-open prompt for merge/replace checks
        await toggleBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Delete saved_rule_1 before submitting merge proposal -> deleted rule must NOT be re-injected
        await modal.find('[data-tabula-formatting-rule="saved_rule_1"] button[aria-label="Delete rule"]').trigger('click')
        await nextTick()
        expect(modal.find('[data-tabula-formatting-rule="saved_rule_1"]').exists()).toBe(false)

        // 2a. Merge proposal appends new AI rule without re-injecting deleted saved_rule_1
        await modal.find('[data-tabula-ai-formatting-input]').setValue('Highlight review rows')
        await modal.find('[data-tabula-ai-formatting-prompt] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(
            modal
                .findAll('[data-tabula-formatting-rule]')
                .map((el) => el.attributes('data-tabula-formatting-rule')),
        ).toEqual(['ai_merged_1'])

        // 2b. Replace proposal resets the modal's draft list
        await modal.find('[data-tabula-ai-formatting-merge-mode]').trigger('click')
        await modal.find('[data-tabula-ai-formatting-input]').setValue('Replace with pending rule')
        await modal.find('[data-tabula-ai-formatting-prompt] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(
            modal
                .findAll('[data-tabula-formatting-rule]')
                .map((el) => el.attributes('data-tabula-formatting-rule')),
        ).toEqual(['ai_replaced_1'])

        // 3. Closing modal discards the AI proposal and clears draftFormattingRules (setDraftFormattingRules(null))
        await modal.find('[data-tabula-formatting-close]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-formatting-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-formatting-preview]').exists()).toBe(false)
        wrapper.unmount()

        // 4. Direct modal with initialShowAiPrompt=true renders lazy prompt immediately and clears setDraftFormattingRules(null) on close
        const { table: directTable } = createScopedTable(payload, {
            transport: createMockTransport(),
            httpClient: client,
            syncUrl: false,
        })
        const directModal = mount(TableFormattingRulesModal, {
            props: {
                table: directTable,
                open: true,
                initialShowAiPrompt: true,
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(directModal.find('[data-tabula-ai-formatting-prompt]').exists()).toBe(true)
        await directModal.find('[data-tabula-ai-formatting-input]').setValue('Highlight pending')
        await directModal.find('[data-tabula-ai-formatting-prompt] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(directTable.ai.formattingProposal.value).not.toBeNull()
        expect(directTable.draftFormattingRules.value).not.toBeNull()

        await directModal.find('[data-tabula-formatting-cancel]').trigger('click')
        await flushPromises()
        expect(directTable.ai.formattingProposal.value).toBeNull()
        expect(directTable.draftFormattingRules.value).toBeNull()
        directModal.unmount()

        // 5. #ai-formatting-prompt slot still renders on DataTableContent when supplied
        const slotted = mount(DataTableContent, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            slots: {
                'ai-formatting-prompt': ({ ai }) =>
                    h('div', { 'data-custom-slot-prompt': 'true' }, String(ai.canFormatRules.value)),
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(slotted.find('[data-custom-slot-prompt="true"]').text()).toBe('true')
        slotted.unmount()
    })
})
