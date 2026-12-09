import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import tailwindcss from '@tailwindcss/vite'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { TableHttpError } from '../../resources/js/transports/types'
import tabula from '../../resources/js/vite-plugin.mjs'
import type {
    ConditionalFormattingConfigSchema,
    FormattingFieldSchema,
    FormattingOperator,
} from '../../resources/js/types/schema'
import type { ConditionalFormattingRule, SavedViewSchema } from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

vi.mock('@inertiajs/vue3', async () => {
    const vueMod = await import('vue')
    return {
        router: {
            get: vi.fn(),
            reload: vi.fn(),
            prefetch: vi.fn(),
            visit: vi.fn(),
        },
        Link: vueMod.defineComponent({
            name: 'InertiaLinkStub',
            props: { href: { type: String, required: true } },
            setup(props, { attrs, slots }) {
                return () => vueMod.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

function createDataTransferStub() {
    const store = new Map<string, string>()
    return {
        effectAllowed: 'none',
        dropEffect: 'none',
        setData: (type: string, val: string) => {
            store.set(type, val)
        },
        getData: (type: string) => store.get(type) ?? '',
        setDragImage: vi.fn(),
    }
}

const DEFAULT_FIELDS: FormattingFieldSchema[] = [
    {
        key: 'name',
        label: 'Customer',
        type: 'text',
        operators: ['equals', 'not_equals', 'contains', 'starts_with', 'is_empty', 'is_not_empty'],
        column_compare_operators: ['equals', 'not_equals'],
    },
    {
        key: 'status',
        label: 'Status',
        type: 'enum',
        operators: ['equals', 'not_equals', 'in', 'not_in', 'is_null'],
        column_compare_operators: ['equals', 'not_equals'],
        options: [
            { value: 'pending', label: 'Pending' },
            { value: 'paid', label: 'Paid' },
            { value: 'overdue', label: 'Overdue' },
        ],
    },
    {
        key: 'amount',
        label: 'Amount',
        type: 'number',
        operators: ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte', 'between', 'is_null'] as FormattingOperator[],
        column_compare_operators: ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte'],
    },
]

function buildCfConfig(
    overrides: Partial<ConditionalFormattingConfigSchema> = {},
): ConditionalFormattingConfigSchema {
    return {
        can_manage: true,
        max_rules: 20,
        max_condition_depth: 2,
        max_predicates_per_rule: 10,
        max_in_values: 50,
        precedence: 'user_wins',
        merge_strategy: 'first_match',
        allow_row_scope: true,
        allow_cell_scope: true,
        allow_column_comparison: true,
        allow_curated_palette: true,
        allow_export_styling: false,
        fields: DEFAULT_FIELDS,
        ...overrides,
    }
}

function buildRule(overrides: Partial<ConditionalFormattingRule> = {}): ConditionalFormattingRule {
    return {
        id: overrides.id ?? 'r_high',
        name: overrides.name ?? 'High Value',
        enabled: overrides.enabled ?? true,
        priority: overrides.priority ?? 0,
        scope: overrides.scope ?? 'row',
        target_column: overrides.target_column ?? null,
        condition: overrides.condition ?? {
            combinator: 'and',
            rules: [{ field: 'amount', operator: 'gte', value_type: 'literal', value: 5000 }],
        },
        style: overrides.style ?? {
            tone: 'danger',
            palette: null,
            emphasis: 'tinted',
            font_weight: 'bold',
            text_decoration: null,
            indicator: { type: 'icon', icon: 'alertCircle', label: null },
            tooltip: 'High amount',
        },
    }
}

function buildBasePayload(options: {
    enabled?: boolean
    driver?: 'database' | 'session' | 'client' | 'null'
    cfConfig?: ConditionalFormattingConfigSchema | null
    personalRules?: ConditionalFormattingRule[]
    views?: SavedViewSchema[]
    activeViewId?: string | null
    commandPalette?: boolean
    mobileMode?: 'scroll' | 'cards'
    pinAmount?: boolean
} = {}) {
    const enabled = options.enabled ?? true
    return createTablePayload({
        schema: {
            name: 'invoices',
            preference_driver: options.driver ?? 'database',
            command_palette: options.commandPalette ?? false,
            mobile_layout: options.mobileMode
                ? { mode: options.mobileMode, breakpoint: 'md' }
                : { mode: 'scroll', breakpoint: 'md' },
            capabilities: {
                conditional_formatting: enabled,
                saved_views: true,
                shared_views: true,
                column_pinning: Boolean(options.pinAmount),
            },
            conditional_formatting: enabled ? (options.cfConfig ?? buildCfConfig()) : null,
        },
        columns: [
            createColumnSchema({ key: 'name', label: 'Customer', mobile_primary: true }),
            createColumnSchema({ key: 'status', label: 'Status' }),
            createColumnSchema({
                key: 'amount',
                label: 'Amount',
                pinnable: Boolean(options.pinAmount),
            }),
            createColumnSchema({
                key: 'ssn',
                label: 'SSN',
                component: { name: 'tabula:masked-text', props: {} },
            }),
        ],
        rows: [
            createTableRow({
                _key: 'row-1',
                cells: { name: 'Acme Corp', status: 'overdue', amount: 8500, ssn: '123-45-6789' },
            }),
            createTableRow({
                _key: 'row-2',
                cells: { name: 'Beta LLC', status: 'paid', amount: 1200, ssn: '987-65-4321' },
            }),
        ],
        state: {
            view: options.activeViewId ?? null,
        },
        dynamic: {
            preferences: {
                density: 'comfortable',
                per_page: 25,
                columns: { visible: ['name', 'status', 'amount', 'ssn'], order: ['name', 'status', 'amount', 'ssn'], pinned: { left: options.pinAmount ? ['amount'] : [], right: [] } },
                ...(enabled && options.personalRules ? { formatting_rules: options.personalRules } : {}),
            },
            views: options.views ?? [],
        },
    })
}

async function mountTable(
    payload: ReturnType<typeof createTablePayload>,
    transport = createMockTransport(),
) {
    const wrapper = mount(DataTable, {
        props: {
            initial: payload,
            transport,
            options: { syncUrl: false },
        },
        attachTo: document.body,
    })
    await vi.dynamicImportSettled()
    await flushPromises()
    await nextTick()
    return { wrapper, transport }
}

describe('FEAT-06: TableFormattingRulesModal, UI wiring, and bundle isolation', () => {
    const tempDirs: string[] = []

    beforeEach(() => {
        window.localStorage.clear()
        document.body.innerHTML = ''
    })

    afterEach(() => {
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    it('hides formatting UI when disabled and excludes modal + evaluator from entry and headless chunks', async () => {
        const disabledPayload = buildBasePayload({ enabled: false })
        const { wrapper } = await mountTable(disabledPayload)

        expect(wrapper.find('[data-tabula-formatting-trigger]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-formatting-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-col-menu]').exists()).toBe(false)
        wrapper.unmount()

        // Programmatic Rollup build verification for 0 KB overhead when unused
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')

        const buildProject = async (entrySource: string) => {
            const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-cf-bundle-'))
            tempDirs.push(projectRoot)
            const vendorPkgParent = path.join(projectRoot, 'vendor', 'resurgencebird')
            fs.mkdirSync(vendorPkgParent, { recursive: true })
            fs.symlinkSync(packageRoot, path.join(vendorPkgParent, 'tabulaplus'), 'dir')
            fs.symlinkSync(
                path.join(packageRoot, 'node_modules'),
                path.join(projectRoot, 'node_modules'),
                'dir',
            )
            const entryPath = path.join(projectRoot, 'entry.ts')
            fs.writeFileSync(entryPath, entrySource, 'utf8')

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
            const outputs = rawOutputs.flatMap((item) => ('output' in item ? item.output : []))
            return outputs.filter(
                (chunk): chunk is Extract<(typeof outputs)[number], { type: 'chunk' }> =>
                    chunk.type === 'chunk',
            )
        }

        const uiChunks = await buildProject(`import { DataTable } from '@tabula'\nexport { DataTable }\n`)
        const uiEntry = uiChunks.find((c) => c.isEntry)
        expect(uiEntry).toBeDefined()
        const entryModules = uiEntry?.moduleIds ?? []
        expect(entryModules.some((id) => id.endsWith('/TableFormattingRulesModal.vue'))).toBe(false)
        expect(entryModules.some((id) => id.endsWith('/conditionalFormatting.ts'))).toBe(false)

        const asyncUiModules = uiChunks.filter((c) => !c.isEntry).flatMap((c) => c.moduleIds)
        expect(asyncUiModules.some((id) => id.endsWith('/TableFormattingRulesModal.vue'))).toBe(true)
        expect(asyncUiModules.some((id) => id.endsWith('/conditionalFormatting.ts'))).toBe(true)

        const headlessChunks = await buildProject(
            `import { useServerTable } from '@tabula/headless'\nexport { useServerTable }\n`,
        )
        const headlessEntry = headlessChunks.find((c) => c.isEntry)
        expect(headlessEntry).toBeDefined()
        expect(
            headlessEntry?.moduleIds.some((id) => id.endsWith('/conditionalFormatting.ts')),
        ).toBe(false)
    }, 25_000)

    it('supports live preview, match count badges, Cancel revert, and Save persistence', async () => {
        const payload = buildBasePayload({ enabled: true, driver: 'database' })
        const { wrapper, transport } = await mountTable(payload)

        // Initially no formatting matched
        const row1 = wrapper.find('[data-tabula-row="row-1"]')
        expect(row1.attributes('data-tabula-row-format-rules')).toBeUndefined()

        // Open formatting modal
        await wrapper.find('[data-tabula-formatting-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-formatting-modal]')
        expect(modal.exists()).toBe(true)
        expect(modal.attributes('data-tabula-formatting-readonly')).toBeUndefined()

        // Add rule
        await modal.find('[data-tabula-formatting-add-rule]').trigger('click')
        await flushPromises()

        const ruleCard = modal.find('[data-tabula-formatting-rule]')
        const ruleId = ruleCard.attributes('data-tabula-formatting-rule')!
        expect(ruleId).toBeTruthy()

        // Switch scope to Row and select Amount >= 5000
        const rowScopeBtn = ruleCard
            .findAll('button')
            .find((b) => b.text().trim() === 'Row')!
        await rowScopeBtn.trigger('click')

        const fieldSelect = ruleCard.find('select[aria-label="Field"]')
        await fieldSelect.setValue('amount')
        const opSelect = ruleCard.find('select[aria-label="Operator"]')
        await opSelect.setValue('gte')
        const valueInput = ruleCard.find('input[aria-label="Value"]')
        await valueInput.setValue('5000')
        await flushPromises()

        // Live preview shows 1 match out of 2 rows and updates row-1 live!
        expect(
            modal.find('[data-tabula-formatting-match-count]').attributes('data-tabula-formatting-match-count'),
        ).toBe('1')
        expect(wrapper.find('[data-tabula-row="row-1"]').attributes('data-tabula-row-format-rules')).toBe(
            ruleId,
        )
        expect(wrapper.find('[data-tabula-row="row-2"]').attributes('data-tabula-row-format-rules')).toBeUndefined()

        // Click Cancel -> reverts live preview with 0 HTTP calls
        await modal.find('[data-tabula-formatting-cancel]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-formatting-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-row="row-1"]').attributes('data-tabula-row-format-rules')).toBeUndefined()
        expect(transport.setCalls.length).toBe(0)

        // Open again, add rule, set palette 'rose' + badge indicator, and Save
        await wrapper.find('[data-tabula-formatting-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-formatting-add-rule]').trigger('click')
        await flushPromises()
        const modal2 = wrapper.find('[data-tabula-formatting-modal]')
        const card2 = modal2.find('[data-tabula-formatting-rule]')
        const savedId = card2.attributes('data-tabula-formatting-rule')!
        await card2.findAll('button').find((b) => b.text().trim() === 'Row')!.trigger('click')
        await card2.find('select[aria-label="Field"]').setValue('amount')
        await card2.find('select[aria-label="Operator"]').setValue('gte')
        await card2.find('input[aria-label="Value"]').setValue('5000')
        await card2.find('[data-tabula-formatting-palette="rose"]').trigger('click')
        await flushPromises()

        await modal2.find('[data-tabula-formatting-save]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-formatting-modal]').exists()).toBe(false)
        const saveCall = transport.setCalls.find((c) => c.payload.operation === 'save_preferences')
        expect(saveCall).toBeDefined()
        if (saveCall && saveCall.payload.operation === 'save_preferences') {
            expect(saveCall.payload.formatting_rules).toHaveLength(1)
            expect(saveCall.payload.formatting_rules?.[0]?.id).toBe(savedId)
            expect(saveCall.payload.formatting_rules?.[0]?.style.palette).toBe('rose')
            expect(saveCall.payload.formatting_rules?.[0]?.style.tone).toBeNull()
        }
        expect(wrapper.find('[data-tabula-row="row-1"]').attributes('data-tabula-row-format-rules')).toBe(
            savedId,
        )
        expect(wrapper.find('[data-tabula-row="row-1"]').classes().join(' ')).toContain('bg-rose-100/75')

        wrapper.unmount()
    })

    it('reorders rules via keyboard Move Up/Down buttons and drag-and-drop, normalizing priority', async () => {
        const r1 = buildRule({
            id: 'r_first',
            name: 'Rule First',
            priority: 0,
            scope: 'row',
            style: { tone: 'info', palette: null, emphasis: 'tinted' },
        })
        const r2 = buildRule({
            id: 'r_second',
            name: 'Rule Second',
            priority: 1,
            scope: 'row',
            style: { tone: 'danger', palette: null, emphasis: 'tinted' },
        })
        const payload = buildBasePayload({
            enabled: true,
            personalRules: [r1, r2],
        })
        const { wrapper, transport } = await mountTable(payload)

        // Initially r_first wins under first_match
        expect(wrapper.find('[data-tabula-row="row-1"]').attributes('data-tabula-row-format-rules')).toBe(
            'r_first',
        )

        await wrapper.find('[data-tabula-formatting-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Keyboard Move Up on r_second
        await wrapper.find('[data-tabula-formatting-move-up="r_second"]').trigger('click')
        await flushPromises()

        const orderedIdsAfterUp = wrapper
            .findAll('[data-tabula-formatting-rule]')
            .map((el) => el.attributes('data-tabula-formatting-rule'))
        expect(orderedIdsAfterUp).toEqual(['r_second', 'r_first'])
        expect(wrapper.find('[data-tabula-row="row-1"]').attributes('data-tabula-row-format-rules')).toBe(
            'r_second',
        )

        // Drag-and-drop r_first onto r_second (or handle -> card) to swap back?Wait: move r_second onto r_first to move r_second below r_first!
        const dt = createDataTransferStub()
        await wrapper.find('[data-tabula-formatting-drag-handle="r_second"]').trigger('dragstart', {
            dataTransfer: dt,
        })
        await wrapper.find('[data-tabula-formatting-rule="r_first"]').trigger('dragover', {
            dataTransfer: dt,
        })
        await wrapper.find('[data-tabula-formatting-rule="r_first"]').trigger('drop', {
            dataTransfer: dt,
        })
        await flushPromises()

        const orderedIdsAfterDrop = wrapper
            .findAll('[data-tabula-formatting-rule]')
            .map((el) => el.attributes('data-tabula-formatting-rule'))
        expect(orderedIdsAfterDrop).toEqual(['r_first', 'r_second'])

        await wrapper.find('[data-tabula-formatting-save]').trigger('click')
        await flushPromises()
        const saveCall = transport.setCalls.find((c) => c.payload.operation === 'save_preferences')
        if (saveCall && saveCall.payload.operation === 'save_preferences') {
            expect(saveCall.payload.formatting_rules?.map((r) => [r.id, r.priority])).toEqual([
                ['r_first', 0],
                ['r_second', 1],
            ])
        }
        wrapper.unmount()
    })

    it('supports column header quick-add pre-filling cell scope and opens from command palette', async () => {
        const payload = buildBasePayload({ enabled: true, commandPalette: true })
        const { wrapper } = await mountTable(payload)

        // Masked column 'ssn' must NOT show column quick-add menu trigger
        expect(wrapper.find('[data-tabula-col-menu="ssn"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-col-menu="amount"]').exists()).toBe(true)

        await wrapper.find('[data-tabula-col-menu="amount"]').trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-col-add-formatting="amount"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-formatting-modal]')
        expect(modal.exists()).toBe(true)
        const ruleCard = modal.find('[data-tabula-formatting-rule]')
        expect(ruleCard.text()).toContain('Cell: Amount')
        expect((ruleCard.find('select[aria-label="Field"]').element as HTMLSelectElement).value).toBe(
            'amount',
        )

        // Cancel cleanly, then open from Command Palette
        await modal.find('[data-tabula-formatting-cancel]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-formatting-modal]').exists()).toBe(false)

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const cmdBtn = wrapper.find('[data-tabula-command-item="utility:formatting"]')
        expect(cmdBtn.exists()).toBe(true)
        await cmdBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-formatting-modal]').exists()).toBe(true)
        wrapper.unmount()
    })

    it('renders pinned column cells with opaque td background and renders mobile card formatting & indicators', async () => {
        const cellRule = buildRule({
            id: 'r_pin_cell',
            scope: 'cell',
            target_column: 'amount',
            style: {
                tone: 'warning',
                palette: null,
                emphasis: 'border_start',
                font_weight: 'semibold',
                text_decoration: 'underline',
                indicator: { type: 'badge', icon: null, label: 'VIP' },
                tooltip: 'Pinned tip',
            },
        })
        const pinnedPayload = buildBasePayload({
            enabled: true,
            pinAmount: true,
            personalRules: [cellRule],
        })
        const { wrapper: gridWrapper } = await mountTable(pinnedPayload)

        const amountCell = gridWrapper.find('[data-tabula-row="row-1"] [data-tabula-cell="amount"]')
        expect(amountCell.attributes('data-tabula-cell-format-rules')).toBe('r_pin_cell')
        expect(amountCell.attributes('title')).toBe('Pinned tip')
        // Pinned <td> must keep opaque bg-tabula-surface and put translucent border/bg on inner wrapper
        expect(amountCell.classes()).toContain('bg-tabula-surface')
        expect(amountCell.classes()).not.toContain('bg-amber-50/45')
        const innerSurface = amountCell.find('div')
        expect(innerSurface.classes()).toContain('border-s-[3px]')
        expect(amountCell.find('[data-tabula-format-indicator="badge"]').text()).toBe('VIP')
        gridWrapper.unmount()

        // Mobile Cards check
        const rowRule = buildRule({
            id: 'r_mobile_row',
            scope: 'row',
            style: {
                tone: 'danger',
                palette: null,
                emphasis: 'tinted',
                font_weight: null,
                text_decoration: null,
                indicator: { type: 'dot', icon: null, label: null },
                tooltip: 'Row alert',
            },
        })
        const mobilePayload = buildBasePayload({
            enabled: true,
            mobileMode: 'cards',
            personalRules: [rowRule, { ...cellRule, priority: 1 }],
        })
        const { wrapper: mobileWrapper } = await mountTable(mobilePayload)

        const card1 = mobileWrapper.find('[data-tabula-mobile-card="row-1"]')
        expect(card1.attributes('data-tabula-row-format-rules')).toBe('r_mobile_row')
        expect(card1.classes()).toContain('bg-rose-100/75')
        expect(card1.find('[data-tabula-format-indicator="dot"]').exists()).toBe(true)
        const mobileAmountCell = card1.find('[data-tabula-cell="amount"]')
        expect(mobileAmountCell.attributes('data-tabula-cell-format-rules')).toBe('r_pin_cell')
        expect(mobileAmountCell.find('[data-tabula-format-indicator="badge"]').text()).toBe('VIP')

        mobileWrapper.unmount()
    })

    it('enforces read-only mode on locked team views and transitions to editable mode on Duplicate View to Edit', async () => {
        const lockedRule = buildRule({
            id: 'r_locked',
            name: 'Team Locked Rule',
            scope: 'row',
        })
        const lockedView: SavedViewSchema = {
            id: 'view-team-locked',
            name: 'Finance Locked',
            group: 'Finance',
            is_preset: false,
            is_shared: true,
            is_locked: true,
            is_pinned: false,
            is_default: true,
            can_edit: false,
            state: {
                filters: {},
                search: '',
                sort: [],
                per_page: 25,
                formatting_rules: [lockedRule],
            },
        }
        const payload = buildBasePayload({
            enabled: true,
            driver: 'database',
            activeViewId: 'view-team-locked',
            views: [lockedView],
        })
        const { wrapper, transport } = await mountTable(payload)

        // Rules from locked view render on the grid even though non-owner cannot edit
        expect(wrapper.find('[data-tabula-row="row-1"]').attributes('data-tabula-row-format-rules')).toBe(
            'r_locked',
        )
        expect(wrapper.find('[data-tabula-col-menu]').exists()).toBe(false)

        await wrapper.find('[data-tabula-formatting-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-formatting-modal]')
        expect(modal.attributes('data-tabula-formatting-readonly')).toBe('true')
        expect(modal.find('[data-tabula-formatting-save]').exists()).toBe(false)
        expect(modal.find('[data-tabula-formatting-add-rule]').exists()).toBe(false)
        expect(modal.find('[data-tabula-formatting-duplicate-view]').exists()).toBe(true)

        // Click "Duplicate View to Edit" -> duplicates view and switches immediately to editable mode
        await modal.find('[data-tabula-formatting-duplicate-view]').trigger('click')
        await flushPromises()

        expect(transport.setCalls.some((c) => c.payload.operation === 'duplicate_view')).toBe(true)
        expect(modal.attributes('data-tabula-formatting-readonly')).toBeUndefined()
        expect(modal.find('[data-tabula-formatting-save]').exists()).toBe(true)

        // Saving now persists onto the new editable saved view via update_view
        await modal.find('[data-tabula-formatting-save]').trigger('click')
        await flushPromises()
        expect(transport.setCalls.some((c) => c.payload.operation === 'update_view')).toBe(true)

        wrapper.unmount()

        // Permission denied (can_manage: false) shows readonly without Duplicate CTA
        const deniedPayload = buildBasePayload({
            enabled: true,
            cfConfig: buildCfConfig({ can_manage: false }),
            activeViewId: 'view-team-locked',
            views: [lockedView],
        })
        const { wrapper: deniedWrapper } = await mountTable(deniedPayload)
        await deniedWrapper.find('[data-tabula-formatting-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const deniedModal = deniedWrapper.find('[data-tabula-formatting-modal]')
        expect(deniedModal.attributes('data-tabula-formatting-readonly')).toBe('true')
        expect(deniedModal.find('[data-tabula-formatting-duplicate-view]').exists()).toBe(false)
        deniedWrapper.unmount()
    })

    it('surfaces 422 validation errors inline, persists in localStorage on client driver with schema-drift pruning, and escapes XSS strings', async () => {
        // 1) Server 422 error preserves draft inside modal
        const xssRule = buildRule({
            id: 'r_xss',
            name: '<img src=x onerror=alert(1)>',
            scope: 'row',
            style: {
                tone: 'warning',
                palette: null,
                emphasis: 'tinted',
                font_weight: null,
                text_decoration: null,
                indicator: { type: 'badge', icon: null, label: '<script>window.__xss=1</script>' },
                tooltip: '<b onmouseover=alert(1)>Hover</b>',
            },
        })
        const transport422 = createMockTransport()
        vi.spyOn(transport422, 'mutateSet').mockRejectedValueOnce(
            new TableHttpError({
                message: 'Validation failed',
                status: 422,
                errors: {
                    'formatting_rules.0.condition': ['Too many predicates.'],
                },
            }),
        )
        const payloadDb = buildBasePayload({
            enabled: true,
            driver: 'database',
            personalRules: [xssRule],
        })
        const { wrapper: dbWrapper } = await mountTable(payloadDb, transport422)

        // XSS strings rendered in row / badge strictly as plain escaped text (0 injected elements)
        const badgeEl = dbWrapper.find('[data-tabula-row="row-1"] [data-tabula-format-indicator="badge"]')
        expect(badgeEl.text()).toBe('<script>window.__xss=1</script>')
        expect(badgeEl.find('script').exists()).toBe(false)
        expect(dbWrapper.find('[data-tabula-row="row-1"] img').exists()).toBe(false)

        await dbWrapper.find('[data-tabula-formatting-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = dbWrapper.find('[data-tabula-formatting-modal]')
        expect(modal.find('img').exists()).toBe(false)
        expect(modal.find('script').exists()).toBe(false)
        expect(modal.text()).toContain('<img src=x onerror=alert(1)>')

        await modal.find('[data-tabula-formatting-save]').trigger('click')
        await flushPromises()

        // Error banner displayed and modal stays open!
        expect(dbWrapper.find('[data-tabula-formatting-modal]').exists()).toBe(true)
        expect(dbWrapper.find('[data-tabula-formatting-error]').text()).toContain('Too many predicates.')
        dbWrapper.unmount()

        // 2) Client driver localStorage hydration + schema-drift pruning of masked 'ssn' rule
        const staleMaskedRule = buildRule({
            id: 'r_stale_ssn',
            name: 'Oracle Attempt',
            scope: 'cell',
            target_column: 'ssn',
            condition: {
                combinator: 'and',
                rules: [{ field: 'ssn', operator: 'starts_with', value_type: 'literal', value: '411' }],
            },
        })
        const validClientRule = buildRule({
            id: 'r_valid_client',
            name: 'Valid Client Rule',
            scope: 'row',
        })
        window.localStorage.setItem(
            'tabula:invoices:invoices:v1',
            JSON.stringify({
                density: 'comfortable',
                wrap_mode: 'truncate',
                per_page: 25,
                columns: { visible: ['name', 'status', 'amount', 'ssn'], order: ['name', 'status', 'amount', 'ssn'], pinned: { left: [], right: [] } },
                formatting_rules: [staleMaskedRule, validClientRule],
            }),
        )

        const clientPayload = buildBasePayload({ enabled: true, driver: 'client' })
        const { wrapper: clientWrapper } = await mountTable(clientPayload)

        // Stale masked rule must be pruned automatically; valid rule must run
        expect(clientWrapper.find('[data-tabula-row="row-1"]').attributes('data-tabula-row-format-rules')).toBe(
            'r_valid_client',
        )
        await clientWrapper.find('[data-tabula-formatting-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const clientRulesInModal = clientWrapper
            .findAll('[data-tabula-formatting-rule]')
            .map((el) => el.attributes('data-tabula-formatting-rule'))
        expect(clientRulesInModal).toEqual(['r_valid_client'])

        // Save updates localStorage
        await clientWrapper.find('[data-tabula-formatting-save]').trigger('click')
        await flushPromises()
        const storedAfterSave = JSON.parse(
            window.localStorage.getItem('tabula:invoices:invoices:v1') ?? '{}',
        ) as { formatting_rules?: ConditionalFormattingRule[] }
        expect(storedAfterSave.formatting_rules?.map((r) => r.id)).toEqual(['r_valid_client'])

        clientWrapper.unmount()
    })

    it('supports toggle/duplicate/delete, column-compare condition toggle, icon + line_through decoration, and preset view read-only mode', async () => {
        const iconRule = buildRule({
            id: 'r_icon_strike',
            name: 'Overdue Strikethrough',
            scope: 'row',
            style: {
                tone: 'muted',
                palette: null,
                emphasis: 'subtle',
                font_weight: 'medium',
                text_decoration: 'line_through',
                indicator: { type: 'icon', icon: 'clock', label: null },
                tooltip: 'Overdue account',
            },
        })
        const presetView: SavedViewSchema = {
            id: 'preset:overdue',
            name: 'Overdue Preset',
            group: null,
            is_preset: true,
            is_shared: false,
            is_locked: false,
            is_pinned: false,
            is_default: false,
            can_edit: false,
            state: {
                filters: {},
                search: '',
                sort: [],
                per_page: 25,
                formatting_rules: [iconRule],
            },
        }
        const presetPayload = buildBasePayload({
            enabled: true,
            activeViewId: 'preset:overdue',
            views: [presetView],
        })
        const { wrapper, transport } = await mountTable(presetPayload)
        transport.enqueueSetResponse({
            ok: true,
            view: {
                ...presetView,
                id: 'view_dup_preset',
                name: 'Overdue Preset (Copy)',
                is_preset: false,
                can_edit: true,
            },
        })

        const row1 = wrapper.find('[data-tabula-row="row-1"]')
        expect(row1.classes()).toContain('line-through')
        expect(row1.find('[data-tabula-format-indicator="icon"]').exists()).toBe(true)

        await wrapper.find('[data-tabula-formatting-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-formatting-modal]')
        expect(modal.attributes('data-tabula-formatting-readonly')).toBe('true')
        expect(modal.text()).toContain('Preset views are read-only.')
        expect(modal.find('[data-tabula-formatting-duplicate-view]').exists()).toBe(true)

        // Duplicate preset view into editable personal view
        await modal.find('[data-tabula-formatting-duplicate-view]').trigger('click')
        await flushPromises()
        expect(modal.attributes('data-tabula-formatting-readonly')).toBeUndefined()

        // Toggle rule off -> row formatting clears live; toggle back on -> restores
        const toggleBtn = modal.find('[data-tabula-formatting-toggle="r_icon_strike"]')
        await toggleBtn.trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-row="row-1"]').attributes('data-tabula-row-format-rules')).toBeUndefined()
        await toggleBtn.trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-row="row-1"]').attributes('data-tabula-row-format-rules')).toBe('r_icon_strike')

        // Toggle Column compare mode on condition leaf
        const ruleCard = modal.find('[data-tabula-formatting-rule="r_icon_strike"]')
        await ruleCard.findAll('button').find((b) => b.text().trim() === 'Column')!.trigger('click')
        await flushPromises()
        expect(ruleCard.find('select[aria-label="Compare column"]').exists()).toBe(true)

        // Duplicate and Delete rule
        await ruleCard.find('button[aria-label="Duplicate rule"]').trigger('click')
        await flushPromises()
        expect(modal.findAll('[data-tabula-formatting-rule]')).toHaveLength(2)

        await modal.findAll('[data-tabula-formatting-rule]')[1]!.find('button[aria-label="Delete rule"]').trigger('click')
        await flushPromises()
        expect(modal.findAll('[data-tabula-formatting-rule]')).toHaveLength(1)

        wrapper.unmount()
    })

    it('renders row border_start on the first visible cell (never on tr), layers row tint onto pinned columns and sticky top/bottom rows, and propagates cell typography/colors', async () => {
        const rowBorderRule = buildRule({
            id: 'r_row_bar',
            scope: 'row',
            priority: 0,
            style: {
                tone: 'danger',
                palette: null,
                emphasis: 'border_start',
                font_weight: 'bold',
                text_decoration: 'line_through',
                indicator: null,
                tooltip: null,
            },
        })

        // 1) Unpinned grid without utility columns: border_start sits on first data cell <td>, not <tr>
        const unpinnedPayload = buildBasePayload({
            enabled: true,
            personalRules: [rowBorderRule],
        })
        const { wrapper: unpinnedWrapper } = await mountTable(unpinnedPayload)
        const unpinnedTr = unpinnedWrapper.find('[data-tabula-row="row-1"]')
        expect(unpinnedTr.classes()).not.toContain('border-s-[3px]')
        expect(unpinnedTr.classes()).toContain('bg-rose-50/40')

        const firstDataTd = unpinnedTr.find('[data-tabula-cell="name"]')
        expect(firstDataTd.classes()).toContain('border-s-[3px]')
        expect(firstDataTd.classes()).toContain('border-s-rose-600')
        expect(unpinnedTr.find('[data-tabula-cell="status"]').classes()).not.toContain('border-s-[3px]')

        const firstContent = firstDataTd.find('[data-tabula-cell-content]')
        expect(firstContent.attributes('data-tabula-format-weight')).toBe('bold')
        expect(firstContent.attributes('data-tabula-format-decoration')).toBe('line_through')
        expect(firstContent.classes()).toContain('font-bold')
        expect(firstContent.classes()).toContain('line-through')
        unpinnedWrapper.unmount()

        // 2) Unpinned leading selection utility column: border_start moves onto [data-tabula-select-cell]
        const utilPayload = createTablePayload({
            schema: {
                name: 'util_border_table',
                capabilities: {
                    conditional_formatting: true,
                    row_selection: true,
                },
                conditional_formatting: buildCfConfig(),
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Customer' }),
                createColumnSchema({ key: 'amount', label: 'Amount' }),
            ],
            rows: [
                createTableRow({ _key: 'row-1', cells: { name: 'Acme Corp', amount: 8500 } }),
            ],
            dynamic: {
                preferences: {
                    density: 'comfortable',
                    per_page: 25,
                    columns: { visible: ['name', 'amount'], order: ['name', 'amount'], pinned: { left: [], right: [] } },
                    formatting_rules: [rowBorderRule],
                },
            },
        })
        const { wrapper: utilWrapper } = await mountTable(utilPayload)
        const utilRow = utilWrapper.find('[data-tabula-row="row-1"]')
        expect(utilRow.find('[data-tabula-select-cell]').classes()).toContain('border-s-[3px]')
        expect(utilRow.find('[data-tabula-select-cell]').classes()).toContain('border-s-rose-600')
        expect(utilRow.find('[data-tabula-cell="name"]').classes()).not.toContain('border-s-[3px]')
        utilWrapper.unmount()

        // 3) Pinned leading selection, pinned start & end columns, pinned rowActions, and top-pinned row + cell override
        const rowTintedRule = buildRule({
            id: 'r_top_row',
            scope: 'row',
            priority: 0,
            style: {
                tone: 'danger',
                palette: null,
                emphasis: 'border_start',
                font_weight: 'bold',
                text_decoration: 'line_through',
                indicator: null,
                tooltip: null,
            },
        })
        const cellOverrideRule = buildRule({
            id: 'r_cell_override',
            scope: 'cell',
            target_column: 'status',
            priority: 1,
            style: {
                tone: 'info',
                palette: null,
                emphasis: 'tinted',
                font_weight: null,
                text_decoration: 'underline',
                indicator: null,
                tooltip: null,
            },
        })
        const pinnedTopPayload = createTablePayload({
            schema: {
                name: 'pinned_row_layers',
                capabilities: {
                    conditional_formatting: true,
                    row_selection: true,
                    row_pinning: true,
                    column_pinning: true,
                },
                conditional_formatting: buildCfConfig(),
                row_actions: [
                    {
                        key: 'open',
                        label: 'Open',
                        type: 'function',
                        icon: null,
                        variant: 'default',
                        confirm: null,
                        fields: [],
                        route: null,
                        frontend: null,
                    },
                ],
            },
            columns: [
                createColumnSchema({
                    key: 'name',
                    label: 'Customer',
                    pinnable: true,
                    component: { name: 'tabula:link', props: { url: '/customers/1' } },
                }),
                createColumnSchema({
                    key: 'status',
                    label: 'Status',
                    component: { name: 'tabula:badge', props: {} },
                }),
                createColumnSchema({
                    key: 'code',
                    label: 'Code',
                    component: { name: 'tabula:code', props: {} },
                }),
                createColumnSchema({
                    key: 'dot',
                    label: 'Health',
                    component: { name: 'tabula:status-dot', props: {} },
                }),
                createColumnSchema({
                    key: 'notes',
                    label: 'Notes',
                    component: { name: 'tabula:truncated-text', props: { max_length: 12 } },
                }),
                createColumnSchema({
                    key: 'amount',
                    label: 'Amount',
                    pinnable: true,
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'row-1',
                    _pinned: 'top',
                    cells: {
                        name: 'Acme Corp',
                        status: 'overdue',
                        code: 'INV-900',
                        dot: 'alert',
                        notes: 'Very long invoice note',
                        amount: 8500,
                    },
                }),
            ],
            dynamic: {
                preferences: {
                    density: 'comfortable',
                    per_page: 25,
                    columns: {
                        visible: ['name', 'status', 'code', 'dot', 'notes', 'amount'],
                        order: ['name', 'status', 'code', 'dot', 'notes', 'amount'],
                        pinned: { left: ['name'], right: ['amount'] },
                    },
                    formatting_rules: [rowTintedRule, cellOverrideRule],
                },
            },
        })

        const { wrapper: pinnedWrapper } = await mountTable(pinnedTopPayload)
        const pinnedTr = pinnedWrapper.find('[data-tabula-row="row-1"]')

        // Sticky top row keeps opaque bg-tabula-surface on <tr> and moves row tint onto <td>s / pinned layers
        expect(pinnedTr.classes()).toContain('bg-tabula-surface')
        expect(pinnedTr.classes()).not.toContain('bg-rose-50/40')
        expect(pinnedTr.classes()).not.toContain('border-s-[3px]')

        // Pinned row-pinning cell (first visible cell) keeps bg-tabula-surface and renders border_start + tint on layer
        const pinTd = pinnedTr.find('[data-tabula-pin-cell]')
        expect(pinTd.classes()).toContain('bg-tabula-surface')
        const pinLayer = pinTd.find('[data-tabula-row-format-layer]')
        expect(pinLayer.exists()).toBe(true)
        expect(pinLayer.classes()).toContain('bg-rose-50/40')
        expect(pinLayer.classes()).toContain('border-s-[3px]')
        expect(pinLayer.classes()).toContain('border-s-rose-600')

        // Pinned selection cell (second utility cell) keeps bg-tabula-surface and gets row tint layer without border_start
        const selectTd = pinnedTr.find('[data-tabula-select-cell]')
        expect(selectTd.classes()).toContain('bg-tabula-surface')
        const selectLayer = selectTd.find('[data-tabula-row-format-layer]')
        expect(selectLayer.exists()).toBe(true)
        expect(selectLayer.classes()).toContain('bg-rose-50/40')
        expect(selectLayer.classes()).not.toContain('border-s-[3px]')

        // Pinned start data cell (name) keeps opaque bg-tabula-surface and gets row tint layer (without duplicate border_start)
        const pinnedNameTd = pinnedTr.find('[data-tabula-cell="name"]')
        expect(pinnedNameTd.classes()).toContain('bg-tabula-surface')
        const nameLayer = pinnedNameTd.find('[data-tabula-row-format-layer]')
        expect(nameLayer.exists()).toBe(true)
        expect(nameLayer.classes()).toContain('bg-rose-50/40')
        expect(nameLayer.classes()).not.toContain('border-s-[3px]')

        // Pinned end data cell (amount) & pinned trailing row-actions keep bg-tabula-surface and get row tint layer
        expect(pinnedTr.find('[data-tabula-cell="amount"]').classes()).toContain('bg-tabula-surface')
        expect(pinnedTr.find('[data-tabula-cell="amount"] [data-tabula-row-format-layer]').classes()).toContain('bg-rose-50/40')
        expect(pinnedTr.find('[data-tabula-row-actions]').classes()).toContain('bg-tabula-surface')
        expect(pinnedTr.find('[data-tabula-row-actions] [data-tabula-row-format-layer]').classes()).toContain('bg-rose-50/40')

        // Unpinned cell without override (code) gets row tint on <td>; cell with override (status) gets cell color without row tint
        const unpinnedCodeTd = pinnedTr.find('[data-tabula-cell="code"]')
        expect(unpinnedCodeTd.classes()).toContain('bg-rose-50/40')
        const unpinnedStatusTd = pinnedTr.find('[data-tabula-cell="status"]')
        expect(unpinnedStatusTd.classes()).toContain('bg-sky-100/85')
        expect(unpinnedStatusTd.classes()).toContain('text-sky-950')
        expect(unpinnedStatusTd.classes()).not.toContain('bg-rose-50/40')

        // Cell content wrappers propagate weight, decoration, and color flags across LinkCell, BadgeCell, CodeCell, StatusDotCell, TruncatedTextCell
        for (const colKey of ['name', 'code', 'dot', 'notes']) {
            const content = pinnedTr.find(`[data-tabula-cell="${colKey}"] [data-tabula-cell-content]`)
            expect(content.attributes('data-tabula-format-weight')).toBe('bold')
            expect(content.attributes('data-tabula-format-decoration')).toBe('line_through')
            expect(content.classes()).toContain('font-bold')
            expect(content.classes()).toContain('line-through')
        }
        const statusContent = unpinnedStatusTd.find('[data-tabula-cell-content]')
        expect(statusContent.attributes('data-tabula-format-color')).toBe('true')
        expect(statusContent.attributes('data-tabula-format-weight')).toBe('bold')
        expect(statusContent.attributes('data-tabula-format-decoration')).toBe('underline')
        expect(statusContent.classes()).toContain('underline')
        pinnedWrapper.unmount()

        // 4) Muted row color + Mobile cards cell typography & background handling
        const mutedRowRule = buildRule({
            id: 'r_muted_strike',
            scope: 'row',
            priority: 0,
            style: {
                tone: 'muted',
                palette: null,
                emphasis: 'tinted',
                font_weight: 'semibold',
                text_decoration: 'line_through',
                indicator: null,
                tooltip: null,
            },
        })
        const mobileMutedPayload = createTablePayload({
            schema: {
                name: 'mobile_muted',
                mobile_layout: { mode: 'cards', breakpoint: 'md' },
                capabilities: { conditional_formatting: true },
                conditional_formatting: buildCfConfig(),
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Customer', mobile_primary: true }),
                createColumnSchema({ key: 'status', label: 'Status', component: { name: 'tabula:badge', props: {} } }),
                createColumnSchema({ key: 'amount', label: 'Amount' }),
            ],
            rows: [
                createTableRow({ _key: 'row-1', cells: { name: 'Acme Corp', status: 'paid', amount: 8500 } }),
            ],
            dynamic: {
                preferences: {
                    density: 'comfortable',
                    per_page: 25,
                    columns: { visible: ['name', 'status', 'amount'], order: ['name', 'status', 'amount'], pinned: { left: [], right: [] } },
                    formatting_rules: [mutedRowRule],
                },
            },
        })
        const { wrapper: mobileWrapper } = await mountTable(mobileMutedPayload)
        const card = mobileWrapper.find('[data-tabula-mobile-card="row-1"]')
        expect(card.classes()).toContain('bg-slate-200/60')
        expect(card.classes()).not.toContain('bg-tabula-surface')

        const primaryCell = card.find('[data-tabula-cell="name"]')
        expect(primaryCell.classes()).not.toContain('font-medium')
        expect(primaryCell.classes()).not.toContain('text-tabula-text')
        const primaryContent = primaryCell.find('[data-tabula-cell-content]')
        expect(primaryContent.attributes('data-tabula-format-color')).toBe('true')
        expect(primaryContent.attributes('data-tabula-format-weight')).toBe('semibold')
        expect(primaryContent.attributes('data-tabula-format-decoration')).toBe('line_through')
        expect(primaryContent.classes()).toContain('text-slate-800')
        expect(primaryContent.classes()).toContain('font-semibold')
        expect(primaryContent.classes()).toContain('line-through')

        const detailAmountContent = card.find('[data-tabula-cell="amount"] [data-tabula-cell-content]')
        expect(detailAmountContent.attributes('data-tabula-format-color')).toBe('true')
        expect(detailAmountContent.attributes('data-tabula-format-decoration')).toBe('line_through')
        mobileWrapper.unmount()

        // 5) Tailwind v4 CSS compilation check for resources/css/tabula.css
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')
        const cssProject = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-cf-css-'))
        tempDirs.push(cssProject)
        fs.symlinkSync(
            path.join(packageRoot, 'node_modules'),
            path.join(cssProject, 'node_modules'),
            'dir',
        )
        const cssPath = path.join(cssProject, 'app.css')
        const tabulaCssPath = path.join(packageRoot, 'resources', 'css', 'tabula.css')
        fs.writeFileSync(
            cssPath,
            `@import "tailwindcss";\n@import "${tabulaCssPath.replace(/\\/g, '/')}";\n`,
            'utf8',
        )
        const cssBuildResult = await build({
            root: cssProject,
            logLevel: 'silent',
            plugins: [tailwindcss()],
            build: {
                write: false,
                minify: false,
                rollupOptions: { input: cssPath },
            },
        })
        const cssOutputs = (Array.isArray(cssBuildResult) ? cssBuildResult : [cssBuildResult]).flatMap((item) =>
            'output' in item ? item.output : [],
        )
        const cssAsset = cssOutputs.find(
            (asset): asset is Extract<(typeof cssOutputs)[number], { type: 'asset' }> =>
                asset.type === 'asset' && asset.fileName.endsWith('.css'),
        )
        expect(cssAsset).toBeDefined()
        const compiledCss = String(cssAsset?.source ?? '')
        expect(compiledCss).toContain('[data-tabula-format-color="true"]')
        expect(compiledCss).toContain('[data-tabula-format-weight]')
        expect(compiledCss).toContain('[data-tabula-format-decoration="line_through"]')
        expect(compiledCss).toContain('[data-tabula-format-decoration="underline"]')
        expect(compiledCss).toContain('border-s-\\[3px\\]')
        expect(compiledCss).toContain('bg-rose-100\\/75')
    }, 25_000)
})
