<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, defineComponent, h, onScopeDispose, ref, shallowRef } from 'vue'
import {
    DataTable,
    getCurrencyExponent,
    type DataTableUiClasses,
    type PaginationMeta,
    type TableIconName,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
    type TabulaFormatters,
    type TabulaIconEntry,
    type TabulaTranslator,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import BrandedOrderCell from '@/components/tabula/BrandedOrderCell.vue'
import ComposedTableShell from '@/components/tabula/ComposedTableShell.vue'
import ScopedPluginThemeProvider from '@/components/tabula/ScopedPluginThemeProvider.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import {
    DEMO_THEME_PRESETS,
    type DemoEjectionReference,
    type DemoThemeKey,
    type TabulaCellRecord,
} from '@/types/demo'
import type { ThemingShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ThemingCells = TabulaCellRecord<ThemingShowcaseTableCells>

interface TokenState {
    surface: string
    surfaceSubtle: string
    border: string
    text: string
    muted: string
    accent: string
    danger: string
    radius: string
}

type ColorTokenKey = Exclude<keyof TokenState, 'radius'>

interface TokenFieldMeta {
    key: ColorTokenKey
    cssVar: string
    label: string
}

interface TokenPresetDefinition {
    key: string
    label: string
    isDark: boolean
    themePreset: DemoThemeKey
    tokens: TokenState
}

type MoneyFormatterPreset = 'standard' | 'iso-suffix' | 'compact'
type I18nPackKey = 'standard' | 'ops' | 'fr'

interface ExportGroupCard {
    key: string
    title: string
    importPath: string
    description: string
    exports: readonly string[]
}

const DEFAULT_EJECTION_REFERENCE: DemoEjectionReference = {
    publishCommand: 'php artisan vendor:publish --tag=tabula-components',
    diffCommand: 'php artisan tabula:diff-components --stat',
    diffComponentExample: 'php artisan tabula:diff-components --component=TableToolbar.vue',
    defaultEjectedDir: 'resources/js/vendor/tabula/components',
    packageComponentsAlias: '@tabula/components/*',
    viteConfigSnippet: `import { defineConfig } from 'vite'
import tabula from './vendor/resurgencebird/tabulaplus/resources/js/vite-plugin.mjs'

export default defineConfig({
    plugins: [
        tabula({
            ejectedDir: 'resources/js/vendor/tabula/components',
        }),
    ],
})`,
    steps: [
        {
            step: 1,
            title: 'Publish package Vue components',
            command: 'php artisan vendor:publish --tag=tabula-components',
            description:
                'Copies upstream styled Vue components into resources/js/vendor/tabula/components so you can customize markup or Tailwind classes locally.',
        },
        {
            step: 2,
            title: 'Resolve ejected overrides in Vite',
            command: "tabula({ ejectedDir: 'resources/js/vendor/tabula/components' })",
            description:
                'The Vite plugin intercepts @tabula/components/* imports and resolves matching files from ejectedDir before falling back to vendor/resurgencebird/tabulaplus/resources/js/components.',
        },
        {
            step: 3,
            title: 'Audit upstream diffs before upgrading',
            command: 'php artisan tabula:diff-components --stat',
            description:
                'Compares locally ejected components against upstream package sources (--stat for summary or --component=TableToolbar.vue for line-by-line diff).',
        },
    ],
}

const COLOR_TOKEN_FIELDS: readonly TokenFieldMeta[] = [
    { key: 'surface', cssVar: '--color-tabula-surface', label: 'Surface' },
    { key: 'surfaceSubtle', cssVar: '--color-tabula-surface-subtle', label: 'Subtle Surface' },
    { key: 'border', cssVar: '--color-tabula-border', label: 'Border' },
    { key: 'text', cssVar: '--color-tabula-text', label: 'Text' },
    { key: 'muted', cssVar: '--color-tabula-muted', label: 'Muted Text' },
    { key: 'accent', cssVar: '--color-tabula-accent', label: 'Accent' },
    { key: 'danger', cssVar: '--color-tabula-danger', label: 'Danger' },
]

const RADIUS_OPTIONS: readonly { value: string; label: string }[] = [
    { value: '0px', label: '0px (Sharp)' },
    { value: '0.25rem', label: '0.25rem (Subtle)' },
    { value: '0.375rem', label: '0.375rem (Compact)' },
    { value: '0.5rem', label: '0.5rem (Default)' },
    { value: '0.75rem', label: '0.75rem (Rounded)' },
    { value: '1rem', label: '1rem (Pill Card)' },
]

const TOKEN_PRESETS: readonly TokenPresetDefinition[] = [
    {
        key: 'default-indigo',
        label: 'Default Indigo',
        isDark: false,
        themePreset: 'default',
        tokens: {
            surface: '#ffffff',
            surfaceSubtle: '#f8fafc',
            border: '#e2e8f0',
            text: '#0f172a',
            muted: '#475569',
            accent: '#4f46e5',
            danger: '#e11d48',
            radius: '0.5rem',
        },
    },
    {
        key: 'emerald-fintech',
        label: 'Emerald Fintech',
        isDark: false,
        themePreset: 'bordered',
        tokens: {
            surface: '#ffffff',
            surfaceSubtle: '#ecfdf5',
            border: '#a7f3d0',
            text: '#064e3b',
            muted: '#047857',
            accent: '#059669',
            danger: '#dc2626',
            radius: '0.75rem',
        },
    },
    {
        key: 'warm-paper',
        label: 'Warm Paper',
        isDark: false,
        themePreset: 'striped',
        tokens: {
            surface: '#fffbf5',
            surfaceSubtle: '#fef3c7',
            border: '#e7d5b8',
            text: '#292524',
            muted: '#78716c',
            accent: '#b45309',
            danger: '#be123c',
            radius: '0.375rem',
        },
    },
    {
        key: 'midnight-slate',
        label: 'Midnight Slate',
        isDark: true,
        themePreset: 'default',
        tokens: {
            surface: '#0f172a',
            surfaceSubtle: '#1e293b',
            border: '#334155',
            text: '#f8fafc',
            muted: '#94a3b8',
            accent: '#818cf8',
            danger: '#fb7185',
            radius: '0.5rem',
        },
    },
    {
        key: 'minimal-borderless',
        label: 'Minimal Borderless',
        isDark: false,
        themePreset: 'minimal',
        tokens: {
            surface: '#ffffff',
            surfaceSubtle: '#f9fafb',
            border: '#e5e7eb',
            text: '#111827',
            muted: '#6b7280',
            accent: '#2563eb',
            danger: '#e11d48',
            radius: '0px',
        },
    },
]

const DARK_SURFACE_BASE = {
    surface: '#0f172a',
    surfaceSubtle: '#1e293b',
    border: '#334155',
    text: '#f8fafc',
    muted: '#94a3b8',
    accent: '#818cf8',
    danger: '#fb7185',
} as const

const LIGHT_SURFACE_BASE = {
    surface: '#ffffff',
    surfaceSubtle: '#f8fafc',
    border: '#e2e8f0',
    text: '#0f172a',
    muted: '#475569',
    accent: '#4f46e5',
    danger: '#e11d48',
} as const

const THEME_PRESET_LABELS: Record<DemoThemeKey, string> = {
    default: 'Default',
    minimal: 'Minimal',
    bordered: 'Bordered',
    striped: 'Striped',
    'compact-ops': 'Compact Ops',
}

const THEME_PRESET_OPTIONS: ReadonlyArray<{ key: DemoThemeKey; label: string }> = (
    Object.keys(DEMO_THEME_PRESETS) as DemoThemeKey[]
).map((key) => ({
    key,
    label: THEME_PRESET_LABELS[key],
}))

const CUSTOM_UI_CLASSES: DataTableUiClasses = {
    root: 'ring-2 ring-tabula-accent/30 shadow-md',
    thead: 'bg-tabula-accent/10',
    th: 'tracking-wider text-tabula-accent',
    tr: 'transition-colors hover:bg-tabula-accent/5',
}

const I18N_DICTIONARIES: Record<Exclude<I18nPackKey, 'standard'>, Record<string, string>> = {
    ops: {
        'search.placeholder': 'Find orders by #, customer, or category...',
        'pagination.showing': 'Showing :from–:to of :total records',
        'pagination.showing_simple': 'Showing :from–:to records',
        'pagination.page_of': 'Sheet :page / :last_page',
        'pagination.rows_per_page': 'Batch size',
        'pagination.previous': 'Prev',
        'pagination.next': 'Next',
        'pagination.first': 'Start',
        'pagination.last': 'End',
        'pagination.no_results': '0 matching records',
        'filters.all': 'All values',
        'filters.any': 'Any value',
        'filters.yes': 'VIP only',
        'filters.no': 'Standard only',
        'columns.label': 'Fields',
        'empty.clear_filters': 'Reset filters',
    },
    fr: {
        'search.placeholder': 'Rechercher commandes, clients...',
        'pagination.showing': 'Affichage :from–:to sur :total résultats',
        'pagination.showing_simple': 'Affichage :from–:to résultats',
        'pagination.page_of': 'Page :page sur :last_page',
        'pagination.rows_per_page': 'Lignes / page',
        'pagination.previous': 'Précédent',
        'pagination.next': 'Suivant',
        'pagination.first': 'Premier',
        'pagination.last': 'Dernier',
        'pagination.no_results': '0 résultat',
        'filters.all': 'Tous',
        'filters.any': 'Tous',
        'filters.yes': 'Oui',
        'filters.no': 'Non',
        'columns.label': 'Colonnes',
        'empty.clear_filters': 'Réinitialiser',
    },
}

function interpolateTemplate(
    template: string,
    params?: Record<string, string | number>,
): string {
    if (!params) {
        return template
    }
    return template.replace(/:([A-Za-z0-9_]+)/g, (match, key: string) => {
        if (!Object.hasOwn(params, key)) {
            return match
        }
        const value = params[key]
        return value !== undefined ? String(value) : match
    })
}

function createPackTranslator(pack: Exclude<I18nPackKey, 'standard'>): TabulaTranslator {
    const dictionary = I18N_DICTIONARIES[pack]
    return (key, params) => {
        const template = dictionary[key]
        if (template === undefined) {
            return key
        }
        return interpolateTemplate(template, params)
    }
}

function makeCustomIcon(name: TableIconName, pathD: string) {
    return defineComponent({
        name: `CustomDemoIcon_${String(name)}`,
        setup() {
            return () =>
                h(
                    'svg',
                    {
                        viewBox: '0 0 20 20',
                        fill: 'none',
                        stroke: 'currentColor',
                        'stroke-width': '2',
                        'stroke-linecap': 'round',
                        'stroke-linejoin': 'round',
                        'aria-hidden': 'true',
                        'data-tabula-custom-icon': String(name),
                        class: 'h-4 w-4 shrink-0 text-indigo-600',
                    },
                    [h('path', { d: pathD })],
                )
        },
    })
}

const CUSTOM_PLUGIN_ICONS: Partial<Record<TableIconName, TabulaIconEntry>> = {
    search: makeCustomIcon('search', 'M4 4h7v7H4zM12 12l4 4'),
    sortAsc: makeCustomIcon('sortAsc', 'M10 4l5 6H5l5-6zM10 10v6'),
    sortDesc: makeCustomIcon('sortDesc', 'M10 16l5-6H5l5 6zM10 4v6'),
    sortNeutral: makeCustomIcon('sortNeutral', 'M10 4l4 4H6l4-4zM10 16l4-4H6l4 4z'),
    chevronLeft: makeCustomIcon('chevronLeft', 'M13 4l-6 6 6 6M9 4v12'),
    chevronRight: makeCustomIcon('chevronRight', 'M7 4l6 6-6 6M11 4v12'),
    chevronsLeft: makeCustomIcon('chevronsLeft', 'M10 4l-5 6 5 6M15 4l-5 6 5 6'),
    chevronsRight: makeCustomIcon('chevronsRight', 'M5 4l5 6-5 6M10 4l5 6-5 6'),
    columns: makeCustomIcon('columns', 'M3 4h14v12H3zM8 4v12M12 4v12'),
    filter: makeCustomIcon('filter', 'M3 5h14M6 10h8M8 15h4'),
    copy: makeCustomIcon('copy', 'M6 6h9v10H6zM4 4h9v2'),
    check: makeCustomIcon('check', 'M4 10l4 4 8-8'),
}

const EXPORT_GROUP_CARDS: readonly ExportGroupCard[] = [
    {
        key: 'core-layout',
        title: 'Core Layout',
        importPath: '@tabula',
        description:
            'Assemble full or partial tables with built-in toolbar, filter bars, data grid, skeletons, error banners, and pagination.',
        exports: [
            'DataTable',
            'DataTableContent',
            'TableToolbar',
            'TableFilterChips',
            'TableFilters',
            'TableGrid',
            'TablePagination',
            'TableErrorBanner',
            'TableSkeleton',
            'TableMobileCards',
            'TableExpandableRow',
            'TableTabsBar',
            'TableViewsBar',
            'TableBulkBar',
            'TableQuickCreateRow',
            'TableDebugFooter',
        ],
    },
    {
        key: 'overlays-modals',
        title: 'Overlays & Modals',
        importPath: '@tabula',
        description:
            'Action dialogs, slide-over detail drawers, CSV/XLSX export/import modals, command palette, batch bar, and realtime banners.',
        exports: [
            'TableActionModal',
            'TableManagedModal',
            'TableSlideOverDrawer',
            'TableExportModal',
            'TableImportModal',
            'TableColumnCustomizer',
            'TableUndoToast',
            'TableCommandPalette',
            'TableRowContextMenu',
            'TableCompareRowsModal',
            'TableBatchEditBar',
            'TableChartStrip',
            'TableQueryBuilder',
            'TableGlobalSearch',
            'TableRealtimeBanner',
        ],
    },
    {
        key: 'built-in-cells',
        title: 'Built-in Cells',
        importPath: '@tabula',
        description:
            'All 23 read-only and inline-editable cell components exported directly so custom cells can compose them without duplicating formatting.',
        exports: [
            'TextCell',
            'TruncatedTextCell',
            'StackCell',
            'AvatarCell',
            'CodeCell',
            'LinkCell',
            'NumberCell',
            'MoneyCell',
            'ProgressCell',
            'DateCell',
            'BooleanCell',
            'BadgeCell',
            'StatusDotCell',
            'TagListCell',
            'MaskedTextCell',
            'EditableTextCell',
            'EditableNumberCell',
            'EditableMoneyCell',
            'EditableDateCell',
            'ToggleCell',
            'CheckboxCell',
            'SelectCell',
            'ActionButtonCell',
        ],
    },
    {
        key: 'lazy-views',
        title: 'Lazy View Modes',
        importPath: '@tabula',
        description:
            'Code-split async view mode components ready for standalone reuse or ViewModeComponentProps customization.',
        exports: [
            'TableListView',
            'TableSplitInboxView',
            'TableGridView',
            'TableKanbanView',
            'TableCalendarView',
            'TableTimelineView',
            'TableMapView',
        ],
    },
    {
        key: 'headless-composables',
        title: 'Headless Composables',
        importPath: '@tabula / @tabula/headless',
        description:
            'Zero-markup reactive engine, dependency-injection context providers, formatters, URL sync, and multi-table coordination.',
        exports: [
            'useServerTable',
            'TabulaPlugin',
            'TABULA_INJECTION_KEY',
            'useTabulaContext',
            'provideTabulaCellEnv',
            'useTabulaCellEnv',
            'useTableLinkBus',
            'useFederatedTableSearch',
            'useTableActions',
            'useTableExport',
            'useTableImport',
            'useBatchCellEditing',
            'useRowLocking',
            'useEchoBroadcast',
            'builtInCellComponents',
            'builtInViewModes',
            'formatMoney',
            'formatDate',
            'formatNumber',
            'translate',
            'resolveIcon',
        ],
    },
]

const props = defineProps<{
    themingTable: TableInitialPayload<ThemingCells>
    composedTable: TableInitialPayload<ThemingCells>
    ejectionReference?: DemoEjectionReference | undefined
    transport?: TableTransport<TableRow<ThemingCells>> | undefined
    composedTransport?: TableTransport<TableRow<ThemingCells>> | undefined
}>()

const resolvedEjectionReference = computed<DemoEjectionReference>(
    () => props.ejectionReference ?? DEFAULT_EJECTION_REFERENCE,
)

// Section 1: Theme Lab state
const activePresetKey = shallowRef<string>('default-indigo')
const isDarkMode = shallowRef(false)
const selectedThemePreset = shallowRef<DemoThemeKey>('default')
const useCustomUiOverride = shallowRef(false)
const useBrandedOrderCell = shallowRef(false)
const isPreviewingEmptySlot = shallowRef(false)

const tokens = ref<TokenState>({ ...TOKEN_PRESETS[0]!.tokens })
const savedLightTokens = ref<TokenState>({ ...TOKEN_PRESETS[0]!.tokens })

const copiedId = shallowRef<string | null>(null)
let copyResetTimer: ReturnType<typeof setTimeout> | undefined

onScopeDispose(() => {
    if (copyResetTimer !== undefined) {
        clearTimeout(copyResetTimer)
        copyResetTimer = undefined
    }
})

const tokenCssVars = computed<Record<string, string>>(() => ({
    '--color-tabula-surface': tokens.value.surface,
    '--color-tabula-surface-subtle': tokens.value.surfaceSubtle,
    '--color-tabula-border': tokens.value.border,
    '--color-tabula-text': tokens.value.text,
    '--color-tabula-muted': tokens.value.muted,
    '--color-tabula-accent': tokens.value.accent,
    '--color-tabula-danger': tokens.value.danger,
    '--radius-tabula': tokens.value.radius,
}))

const generatedThemeCss = computed(
    () => `@theme {
    --color-tabula-surface: ${tokens.value.surface};
    --color-tabula-surface-subtle: ${tokens.value.surfaceSubtle};
    --color-tabula-border: ${tokens.value.border};
    --color-tabula-text: ${tokens.value.text};
    --color-tabula-muted: ${tokens.value.muted};
    --color-tabula-accent: ${tokens.value.accent};
    --color-tabula-danger: ${tokens.value.danger};
    --radius-tabula: ${tokens.value.radius};
}`,
)

function buildEmptyPreviewMeta(meta: PaginationMeta): PaginationMeta {
    if (meta.mode === 'offset') {
        return {
            ...meta,
            total: 0,
            from: null,
            to: null,
            has_more: false,
            has_previous: false,
        }
    }
    if (meta.mode === 'simple') {
        return {
            ...meta,
            from: null,
            to: null,
            has_more: false,
            has_previous: false,
        }
    }
    return {
        ...meta,
        total: 0,
        from: null,
        to: null,
        has_more: false,
        has_previous: false,
    }
}

const themedInitial = computed<TableInitialPayload<ThemingCells>>(() => ({
    ...props.themingTable,
    schema: {
        ...props.themingTable.schema,
        theme: selectedThemePreset.value,
    },
    ...(isPreviewingEmptySlot.value
        ? {
              data: [],
              meta: buildEmptyPreviewMeta(props.themingTable.meta),
              state: {
                  ...props.themingTable.state,
                  search: 'no-matching-order-preview',
              },
          }
        : {}),
}))

const activeUiOverride = computed<DataTableUiClasses | undefined>(() =>
    useCustomUiOverride.value ? CUSTOM_UI_CLASSES : undefined,
)

const localComponentsOverride = computed(() =>
    useBrandedOrderCell.value ? { 'tabula:status-dot': BrandedOrderCell } : undefined,
)

const themeLabTableKey = computed(
    () =>
        `${useBrandedOrderCell.value ? 'branded' : 'builtin'}:${isPreviewingEmptySlot.value ? 'empty' : 'live'}`,
)

function applyTokenPreset(preset: TokenPresetDefinition): void {
    activePresetKey.value = preset.key
    isDarkMode.value = preset.isDark
    selectedThemePreset.value = preset.themePreset
    tokens.value = { ...preset.tokens }
    if (!preset.isDark) {
        savedLightTokens.value = { ...preset.tokens }
    }
}

function toggleDarkMode(): void {
    const nextDark = !isDarkMode.value
    isDarkMode.value = nextDark
    activePresetKey.value = 'custom'

    if (nextDark) {
        savedLightTokens.value = { ...tokens.value }
        tokens.value = {
            ...DARK_SURFACE_BASE,
            accent: tokens.value.accent === LIGHT_SURFACE_BASE.accent ? DARK_SURFACE_BASE.accent : tokens.value.accent,
            radius: tokens.value.radius,
        }
    } else {
        tokens.value = {
            ...savedLightTokens.value,
            radius: tokens.value.radius,
        }
    }
}

function updateColorToken(key: ColorTokenKey, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    activePresetKey.value = 'custom'
    tokens.value = {
        ...tokens.value,
        [key]: target.value,
    }
}

function updateRadiusToken(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    activePresetKey.value = 'custom'
    tokens.value = {
        ...tokens.value,
        radius: target.value,
    }
}

// Section 2: ScopedPluginThemeProvider state
const useCustomIcons = shallowRef(false)
const moneyPreset = shallowRef<MoneyFormatterPreset>('standard')
const i18nPack = shallowRef<I18nPackKey>('standard')

const activePluginIcons = computed<Partial<Record<TableIconName, TabulaIconEntry>> | undefined>(
    () => (useCustomIcons.value ? CUSTOM_PLUGIN_ICONS : undefined),
)

const activePluginFormatters = computed<TabulaFormatters | undefined>(() => {
    if (moneyPreset.value === 'standard') {
        return undefined
    }

    if (moneyPreset.value === 'iso-suffix') {
        return {
            money(amount, currency, ctx) {
                if (amount === null || amount === undefined || amount === '') {
                    return '—'
                }
                const numeric = typeof amount === 'number' ? amount : Number(amount)
                if (!Number.isFinite(numeric)) {
                    return String(amount)
                }
                const exp = getCurrencyExponent(currency)
                const major = (ctx.inCents ?? true) ? numeric / 10 ** exp : numeric
                const formatted = new Intl.NumberFormat(ctx.locale || 'en', {
                    minimumFractionDigits: exp,
                    maximumFractionDigits: exp,
                }).format(major)
                return `${formatted} ${currency}`
            },
        }
    }

    return {
        money(amount, currency, ctx) {
            if (amount === null || amount === undefined || amount === '') {
                return '—'
            }
            const numeric = typeof amount === 'number' ? amount : Number(amount)
            if (!Number.isFinite(numeric)) {
                return String(amount)
            }
            const exp = getCurrencyExponent(currency)
            const major = (ctx.inCents ?? true) ? numeric / 10 ** exp : numeric
            return new Intl.NumberFormat(ctx.locale || 'en', {
                style: 'currency',
                currency,
                notation: 'compact',
                maximumFractionDigits: 1,
            }).format(major)
        },
    }
})

const activePluginTranslator = computed<TabulaTranslator | undefined>(() => {
    if (i18nPack.value === 'standard') {
        return undefined
    }
    return createPackTranslator(i18nPack.value)
})

const pluginProviderKey = computed(
    () => `${useCustomIcons.value ? 'custom-icons' : 'default-icons'}:${moneyPreset.value}:${i18nPack.value}`,
)

const pluginPreviewInitial = computed<TableInitialPayload<ThemingCells>>(() => {
    const baseSearch = props.themingTable.schema.search
    const translatedSearchPlaceholder =
        activePluginTranslator.value !== undefined
            ? activePluginTranslator.value('search.placeholder')
            : undefined

    return {
        ...props.themingTable,
        schema: {
            ...props.themingTable.schema,
            name: 'theming_plugin_preview',
            search:
                baseSearch !== null
                    ? {
                          ...baseSearch,
                          placeholder:
                              translatedSearchPlaceholder &&
                              translatedSearchPlaceholder !== 'search.placeholder'
                                  ? translatedSearchPlaceholder
                                  : baseSearch.placeholder,
                      }
                    : null,
        },
    }
})

const pluginConfigSnippet = computed(() => {
    const iconsLine = useCustomIcons.value
        ? `    icons: { search: CustomSearchIcon, sortAsc: CustomSortAscIcon, chevronRight: CustomNextIcon },`
        : `    // icons: { search: CustomSearchIcon, ... },`
    const formatterLine =
        moneyPreset.value === 'standard'
            ? `    // formatters: { money: (amount, currency, ctx) => ... },`
            : moneyPreset.value === 'iso-suffix'
              ? `    formatters: {\n        money: (amount, currency, ctx) => \`\${formatMajor(amount, currency, ctx)} \${currency}\`,\n    },`
              : `    formatters: {\n        money: (amount, currency, ctx) => compactCurrency(amount, currency, ctx),\n    },`
    const translatorLine =
        i18nPack.value === 'standard'
            ? `    // t: (key, params) => translateMessage(key, params),`
            : `    t: (key, params) => translatePack('${i18nPack.value}', key, params),`

    return `import { TabulaPlugin } from '@tabula'
import { DEMO_THEME_PRESETS } from '@/types/demo'

app.use(TabulaPlugin, {
${iconsLine}
${formatterLine}
${translatorLine}
    themes: DEMO_THEME_PRESETS,
})`
})

// Section 3: ComposedTableShell initial payload with unique DOM ID namespace
const composedInitial = computed<TableInitialPayload<ThemingCells>>(() => ({
    ...props.composedTable,
    schema: {
        ...props.composedTable.schema,
        name: 'theming_composed',
    },
}))

async function copyText(id: string, text: string): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }
    try {
        await navigator.clipboard.writeText(text)
        copiedId.value = id
        if (copyResetTimer !== undefined) {
            clearTimeout(copyResetTimer)
        }
        copyResetTimer = setTimeout(() => {
            copiedId.value = null
            copyResetTimer = undefined
        }, 1800)
    } catch {
        // Ignore clipboard errors in restricted contexts.
    }
}

function getSwitcherButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors'
    if (active) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }
    return `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="Components & Theming — Tabula Showcase" />

    <section class="space-y-8">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    M10 Components &amp; Theming
                </span>
                <span class="text-xs font-medium text-slate-600">
                    CSS Design Tokens · TabulaPlugin · Scoped Slots · :ui &amp; :components · @tabula Primitives · Ejection
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Frontend Components, Design Tokens &amp; Theming
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Customize Tabula across every layer: live CSS custom properties and <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">.dark</code> overrides, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">DEMO_THEME_PRESETS</code> and <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">:ui</code> classes, scoped slots and local <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">:components</code> registration, scoped <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">TabulaPlugin</code> overrides, custom shells composed from <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">@tabula</code> primitives, and component ejection.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.theming" />

        <!-- Section 1: Interactive CSS Design Token Theme Lab + Live DataTable -->
        <section
            data-testid="theme-lab-section"
            aria-label="Interactive CSS Design Token Theme Lab"
            class="space-y-5 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200/80">
                            Section 1
                        </span>
                        <h2 class="text-base font-semibold text-slate-900">
                            Interactive CSS Design Token Theme Lab
                        </h2>
                    </div>
                    <p class="text-xs text-slate-600">
                        Tune all 8 <code class="font-mono text-slate-800">--color-tabula-*</code> / <code class="font-mono text-slate-800">--radius-tabula</code> tokens, switch <code class="font-mono text-slate-800">DEMO_THEME_PRESETS</code>, layer <code class="font-mono text-slate-800">:ui</code> classes, toggle <code class="font-mono text-slate-800">BrandedOrderCell</code> via <code class="font-mono text-slate-800">:components</code>, and inspect typed scoped slots live.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        data-testid="theme-lab-dark-toggle"
                        :aria-pressed="isDarkMode"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors"
                        :class="
                            isDarkMode
                                ? 'border-indigo-500 bg-indigo-600 text-white'
                                : 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100'
                        "
                        @click="toggleDarkMode"
                    >
                        {{ isDarkMode ? 'Dark Mode: On' : 'Dark Mode: Off' }}
                    </button>

                    <button
                        type="button"
                        data-testid="toggle-ui-override"
                        :aria-pressed="useCustomUiOverride"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors"
                        :class="
                            useCustomUiOverride
                                ? 'border-indigo-500 bg-indigo-600 text-white'
                                : 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100'
                        "
                        @click="useCustomUiOverride = !useCustomUiOverride"
                    >
                        {{ useCustomUiOverride ? ':ui Override: On' : ':ui Override: Off' }}
                    </button>

                    <button
                        type="button"
                        data-testid="toggle-branded-cell-btn"
                        :aria-pressed="useBrandedOrderCell"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors"
                        :class="
                            useBrandedOrderCell
                                ? 'border-emerald-600 bg-emerald-600 text-white'
                                : 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100'
                        "
                        @click="useBrandedOrderCell = !useBrandedOrderCell"
                    >
                        {{
                            useBrandedOrderCell
                                ? ':components BrandedOrderCell: On'
                                : ':components BrandedOrderCell: Off'
                        }}
                    </button>
                </div>
            </div>

            <!-- Presets & DataTable Theme Presets -->
            <div class="grid grid-cols-1 gap-4 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5 lg:grid-cols-2">
                <div class="space-y-1.5">
                    <span class="block text-xs font-medium text-slate-600">
                        1-Click Token Presets
                    </span>
                    <div
                        role="group"
                        aria-label="Design token presets"
                        class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                    >
                        <button
                            v-for="preset in TOKEN_PRESETS"
                            :key="preset.key"
                            type="button"
                            :data-token-preset="preset.key"
                            :aria-pressed="activePresetKey === preset.key"
                            :class="getSwitcherButtonClasses(activePresetKey === preset.key)"
                            @click="applyTokenPreset(preset)"
                        >
                            {{ preset.label }}
                        </button>
                    </div>
                </div>

                <div class="space-y-1.5">
                    <span class="block text-xs font-medium text-slate-600">
                        <code class="font-mono text-slate-800">DEMO_THEME_PRESETS</code> (<code class="font-mono text-slate-800">schema.theme</code>)
                    </span>
                    <div
                        role="group"
                        aria-label="DataTable structural theme presets"
                        class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                    >
                        <button
                            v-for="themeOpt in THEME_PRESET_OPTIONS"
                            :key="themeOpt.key"
                            type="button"
                            :data-theme-preset="themeOpt.key"
                            :aria-pressed="selectedThemePreset === themeOpt.key"
                            :class="getSwitcherButtonClasses(selectedThemePreset === themeOpt.key)"
                            @click="selectedThemePreset = themeOpt.key"
                        >
                            {{ themeOpt.label }}
                        </button>
                    </div>
                </div>
            </div>

            <!-- Token Inputs + Live @theme CSS Snippet -->
            <div class="grid grid-cols-1 gap-4 xl:grid-cols-3">
                <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-4 xl:col-span-2">
                    <div
                        v-for="field in COLOR_TOKEN_FIELDS"
                        :key="field.key"
                        class="space-y-1 rounded-lg border border-slate-200 bg-slate-50/60 p-2.5"
                    >
                        <label
                            :for="`token-${field.key}`"
                            class="block text-[11px] font-medium text-slate-700"
                        >
                            {{ field.label }}
                        </label>
                        <div class="flex items-center gap-2">
                            <input
                                :id="`token-${field.key}`"
                                :data-token-input="field.cssVar"
                                type="color"
                                :value="tokens[field.key]"
                                :aria-label="`${field.label} (${field.cssVar})`"
                                class="h-8 w-10 cursor-pointer rounded border border-slate-300 bg-white p-0.5"
                                @input="updateColorToken(field.key, $event)"
                            />
                            <span class="font-mono text-[11px] font-semibold text-slate-800">
                                {{ tokens[field.key] }}
                            </span>
                        </div>
                        <code class="block truncate font-mono text-[10px] text-slate-500">
                            {{ field.cssVar }}
                        </code>
                    </div>

                    <div class="space-y-1 rounded-lg border border-slate-200 bg-slate-50/60 p-2.5">
                        <label
                            for="token-radius"
                            class="block text-[11px] font-medium text-slate-700"
                        >
                            Radius
                        </label>
                        <select
                            id="token-radius"
                            data-token-input="--radius-tabula"
                            :value="tokens.radius"
                            aria-label="Border radius (--radius-tabula)"
                            class="min-h-8 w-full rounded border border-slate-300 bg-white px-2 py-1 font-mono text-xs text-slate-900"
                            @change="updateRadiusToken"
                        >
                            <option
                                v-for="opt in RADIUS_OPTIONS"
                                :key="opt.value"
                                :value="opt.value"
                            >
                                {{ opt.label }}
                            </option>
                        </select>
                        <code class="block truncate font-mono text-[10px] text-slate-500">
                            --radius-tabula
                        </code>
                    </div>
                </div>

                <div class="flex flex-col overflow-hidden rounded-lg border border-slate-800 bg-slate-950 text-slate-100">
                    <div class="flex items-center justify-between gap-2 border-b border-slate-800 px-3 py-2">
                        <span class="font-mono text-[11px] font-semibold text-indigo-300">
                            resources/css/app.css (@theme)
                        </span>
                        <button
                            type="button"
                            data-testid="copy-theme-css-btn"
                            class="inline-flex min-h-7 items-center rounded border border-slate-700 bg-slate-900 px-2.5 py-0.5 text-[11px] font-medium text-slate-200 transition-colors hover:bg-slate-800"
                            @click="copyText('theme-css', generatedThemeCss)"
                        >
                            {{ copiedId === 'theme-css' ? 'Copied CSS' : 'Copy CSS' }}
                        </button>
                    </div>
                    <pre
                        data-testid="theme-css-snippet"
                        class="flex-1 overflow-x-auto p-3 font-mono text-[11px] leading-relaxed text-slate-100"
                    ><code>{{ generatedThemeCss }}</code></pre>
                </div>
            </div>

            <!-- Live Theme Lab DataTable Preview -->
            <div
                data-testid="theme-lab-preview"
                :class="[
                    'rounded-xl border p-3 transition-colors sm:p-4',
                    isDarkMode
                        ? 'dark border-slate-800 bg-slate-950'
                        : 'border-slate-200 bg-slate-50/60',
                ]"
                :style="tokenCssVars"
            >
                <DataTable
                    :key="themeLabTableKey"
                    :initial="themedInitial"
                    :transport="props.transport"
                    :ui="activeUiOverride"
                    :components="localComponentsOverride"
                >
                    <template #toolbar-actions="{ table, headerActions }">
                        <div
                            data-testid="theming-slot-toolbar-actions"
                            class="flex flex-wrap items-center gap-2"
                        >
                            <span
                                class="inline-flex items-center rounded-md bg-tabula-surface-subtle px-2 py-1 font-mono text-[11px] font-medium text-tabula-muted ring-1 ring-inset ring-tabula-border"
                            >
                                #toolbar-actions · {{ table.rows.value.length }} rows · {{ headerActions.length }} actions
                            </span>
                            <button
                                type="button"
                                data-testid="preview-empty-slot-btn"
                                :aria-pressed="isPreviewingEmptySlot"
                                class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text transition-colors hover:bg-tabula-surface-subtle"
                                @click="isPreviewingEmptySlot = !isPreviewingEmptySlot"
                            >
                                {{ isPreviewingEmptySlot ? 'Restore Rows' : 'Preview #empty' }}
                            </button>
                        </div>
                    </template>

                    <template #header-amount_cents="{ column, table }">
                        <button
                            type="button"
                            data-testid="theming-slot-header-amount"
                            class="inline-flex min-h-6 items-center gap-1.5 rounded px-1 text-tabula-text transition-colors hover:text-tabula-accent"
                            @click="column.sortable ? table.toggleSort(column.key, $event.shiftKey) : undefined"
                        >
                            <span>{{ column.label }}</span>
                            <span
                                class="rounded bg-tabula-accent/15 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-tabula-accent"
                            >
                                #header
                            </span>
                        </button>
                    </template>

                    <template #cell-order_number="{ row, value }">
                        <div
                            data-testid="theming-slot-cell-order-number"
                            class="flex flex-col gap-0.5"
                        >
                            <span class="font-mono text-xs font-semibold text-tabula-accent">
                                {{ value ?? '—' }}
                            </span>
                            <span
                                v-if="typeof row.meta['customer_email'] === 'string'"
                                class="truncate text-[11px] text-tabula-muted"
                            >
                                {{ row.meta['customer_email'] }}
                            </span>
                        </div>
                    </template>

                    <template #empty="{ hasActiveFilters, emptyState, clearFilters }">
                        <div
                            data-testid="theming-slot-empty"
                            class="mx-auto max-w-md space-y-2 text-center"
                        >
                            <span
                                class="inline-block rounded-full bg-tabula-accent/15 px-2.5 py-0.5 font-mono text-[11px] font-semibold text-tabula-accent"
                            >
                                #empty scoped slot
                            </span>
                            <p class="text-sm font-semibold text-tabula-text">
                                {{ hasActiveFilters ? emptyState.filtered_heading : emptyState.heading }}
                            </p>
                            <p class="text-xs text-tabula-muted">
                                {{ hasActiveFilters ? emptyState.filtered_description : emptyState.description }}
                            </p>
                            <div class="pt-1">
                                <button
                                    type="button"
                                    data-testid="theming-slot-empty-reset"
                                    class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text shadow-2xs hover:bg-tabula-surface-subtle"
                                    @click="isPreviewingEmptySlot ? (isPreviewingEmptySlot = false) : clearFilters()"
                                >
                                    Reset View
                                </button>
                            </div>
                        </div>
                    </template>
                </DataTable>
            </div>
        </section>

        <!-- Section 2: TabulaPlugin Global Customization -->
        <section
            data-testid="plugin-customization-section"
            aria-label="TabulaPlugin Global Customization"
            class="space-y-5 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200/80">
                        Section 2
                    </span>
                    <h2 class="text-base font-semibold text-slate-900">
                        <code class="font-mono text-indigo-900">TabulaPlugin</code> Customization (<code class="font-mono text-slate-800">icons</code>, <code class="font-mono text-slate-800">formatters</code>, <code class="font-mono text-slate-800">t</code>, <code class="font-mono text-slate-800">themes</code>)
                    </h2>
                </div>
                <p class="text-xs text-slate-600">
                    Wrapped in <code class="font-mono text-slate-800">ScopedPluginThemeProvider</code> using <code class="font-mono text-slate-800">TABULA_INJECTION_KEY</code> to override icons, currency formatters, and translation strings locally without mutating the global <code class="font-mono text-slate-800">TabulaPlugin</code> registration.
                </p>
            </div>

            <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div class="space-y-3 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5 lg:col-span-2">
                    <div class="flex flex-wrap items-start gap-6">
                        <div class="space-y-1.5">
                            <span class="block text-xs font-medium text-slate-600">
                                Icons Pack (<code class="font-mono">icons</code>)
                            </span>
                            <div
                                role="group"
                                aria-label="TabulaPlugin icon pack"
                                class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                            >
                                <button
                                    type="button"
                                    data-plugin-icons="default"
                                    :aria-pressed="!useCustomIcons"
                                    :class="getSwitcherButtonClasses(!useCustomIcons)"
                                    @click="useCustomIcons = false"
                                >
                                    Default SVG
                                </button>
                                <button
                                    type="button"
                                    data-plugin-icons="custom"
                                    :aria-pressed="useCustomIcons"
                                    :class="getSwitcherButtonClasses(useCustomIcons)"
                                    @click="useCustomIcons = true"
                                >
                                    Custom Geometric
                                </button>
                            </div>
                        </div>

                        <div class="space-y-1.5">
                            <span class="block text-xs font-medium text-slate-600">
                                Money Formatter (<code class="font-mono">formatters.money</code>)
                            </span>
                            <div
                                role="group"
                                aria-label="TabulaPlugin money formatter"
                                class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                            >
                                <button
                                    type="button"
                                    data-plugin-money="standard"
                                    :aria-pressed="moneyPreset === 'standard'"
                                    :class="getSwitcherButtonClasses(moneyPreset === 'standard')"
                                    @click="moneyPreset = 'standard'"
                                >
                                    Standard Intl
                                </button>
                                <button
                                    type="button"
                                    data-plugin-money="iso-suffix"
                                    :aria-pressed="moneyPreset === 'iso-suffix'"
                                    :class="getSwitcherButtonClasses(moneyPreset === 'iso-suffix')"
                                    @click="moneyPreset = 'iso-suffix'"
                                >
                                    ISO Suffix
                                </button>
                                <button
                                    type="button"
                                    data-plugin-money="compact"
                                    :aria-pressed="moneyPreset === 'compact'"
                                    :class="getSwitcherButtonClasses(moneyPreset === 'compact')"
                                    @click="moneyPreset = 'compact'"
                                >
                                    Compact
                                </button>
                            </div>
                        </div>

                        <div class="space-y-1.5">
                            <span class="block text-xs font-medium text-slate-600">
                                Translator (<code class="font-mono">t</code>)
                            </span>
                            <div
                                role="group"
                                aria-label="TabulaPlugin i18n translator"
                                class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                            >
                                <button
                                    type="button"
                                    data-plugin-i18n="standard"
                                    :aria-pressed="i18nPack === 'standard'"
                                    :class="getSwitcherButtonClasses(i18nPack === 'standard')"
                                    @click="i18nPack = 'standard'"
                                >
                                    Standard
                                </button>
                                <button
                                    type="button"
                                    data-plugin-i18n="ops"
                                    :aria-pressed="i18nPack === 'ops'"
                                    :class="getSwitcherButtonClasses(i18nPack === 'ops')"
                                    @click="i18nPack = 'ops'"
                                >
                                    Operations Console
                                </button>
                                <button
                                    type="button"
                                    data-plugin-i18n="fr"
                                    :aria-pressed="i18nPack === 'fr'"
                                    :class="getSwitcherButtonClasses(i18nPack === 'fr')"
                                    @click="i18nPack = 'fr'"
                                >
                                    French-inspired
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="flex flex-col overflow-hidden rounded-lg border border-slate-800 bg-slate-950 text-slate-100">
                    <div class="flex items-center justify-between gap-2 border-b border-slate-800 px-3 py-2">
                        <span class="font-mono text-[11px] font-semibold text-indigo-300">
                            resources/js/app.ts (TabulaPlugin)
                        </span>
                        <button
                            type="button"
                            data-testid="copy-plugin-snippet-btn"
                            class="inline-flex min-h-7 items-center rounded border border-slate-700 bg-slate-900 px-2.5 py-0.5 text-[11px] font-medium text-slate-200 transition-colors hover:bg-slate-800"
                            @click="copyText('plugin-snippet', pluginConfigSnippet)"
                        >
                            {{ copiedId === 'plugin-snippet' ? 'Copied' : 'Copy' }}
                        </button>
                    </div>
                    <pre
                        data-testid="plugin-config-snippet"
                        class="flex-1 overflow-x-auto p-3 font-mono text-[11px] leading-relaxed text-slate-100"
                    ><code>{{ pluginConfigSnippet }}</code></pre>
                </div>
            </div>

            <div data-testid="plugin-preview-container">
                <ScopedPluginThemeProvider
                    :key="pluginProviderKey"
                    :icons="activePluginIcons"
                    :formatters="activePluginFormatters"
                    :t="activePluginTranslator"
                >
                    <DataTable
                        :initial="pluginPreviewInitial"
                        :transport="props.transport"
                        :options="{ syncUrl: false }"
                    />
                </ScopedPluginThemeProvider>
            </div>
        </section>

        <!-- Section 3: Composing Exported @tabula Primitives -->
        <section
            data-testid="composed-primitives-section"
            aria-label="Composing Exported @tabula Primitives"
            class="space-y-5 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200/80">
                        Section 3
                    </span>
                    <h2 class="text-base font-semibold text-slate-900">
                        Composing Exported <code class="font-mono text-indigo-900">@tabula</code> Primitives
                    </h2>
                </div>
                <p class="text-xs text-slate-600">
                    Instead of ejecting or rebuilding from scratch, <code class="font-mono text-slate-800">ComposedTableShell.vue</code> imports <code class="font-mono text-slate-800">useServerTable</code>, <code class="font-mono text-slate-800">provideTabulaCellEnv</code>, <code class="font-mono text-slate-800">TableToolbar</code>, <code class="font-mono text-slate-800">TableFilterChips</code>, <code class="font-mono text-slate-800">TableFilters</code>, <code class="font-mono text-slate-800">TableGrid</code>, <code class="font-mono text-slate-800">TablePagination</code>, <code class="font-mono text-slate-800">TableErrorBanner</code>, <code class="font-mono text-slate-800">TableSkeleton</code>, and built-in cells directly from <code class="font-mono text-slate-800">@tabula</code>.
                </p>
            </div>

            <ComposedTableShell
                :initial="composedInitial"
                :transport="props.composedTransport"
            />

            <div
                data-testid="tabula-exports-catalog"
                class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3"
            >
                <article
                    v-for="group in EXPORT_GROUP_CARDS"
                    :key="group.key"
                    :data-export-group="group.key"
                    class="flex flex-col gap-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5 text-xs"
                >
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-sm font-semibold text-slate-900">
                            {{ group.title }}
                        </h3>
                        <code class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[10px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200/80">
                            {{ group.importPath }}
                        </code>
                    </div>
                    <p class="text-slate-600">
                        {{ group.description }}
                    </p>
                    <div class="flex flex-wrap gap-1 pt-1">
                        <code
                            v-for="symbol in group.exports"
                            :key="symbol"
                            class="rounded bg-white px-1.5 py-0.5 font-mono text-[10px] text-slate-800 ring-1 ring-inset ring-slate-200"
                        >
                            {{ symbol }}
                        </code>
                    </div>
                </article>
            </div>
        </section>

        <!-- Section 4: Component Ejection & Upgrade Diffing Reference -->
        <section
            data-testid="ejection-reference-panel"
            aria-label="Component Ejection and Upgrade Diffing Reference"
            class="space-y-5 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200/80">
                            Section 4
                        </span>
                        <h2 class="text-base font-semibold text-slate-900">
                            Component Ejection &amp; Upgrade Diffing
                        </h2>
                    </div>
                    <p class="text-xs text-slate-600">
                        Eject only the components you need to fully own, resolve them ahead of <code class="font-mono text-slate-800">{{ resolvedEjectionReference.packageComponentsAlias }}</code> in Vite, and audit upstream diffs before package upgrades.
                    </p>
                </div>

                <span class="rounded-full bg-slate-100 px-2.5 py-1 font-mono text-[11px] font-medium text-slate-700">
                    {{ resolvedEjectionReference.defaultEjectedDir }}
                </span>
            </div>

            <!-- Resolution Precedence Flow -->
            <div class="rounded-lg border border-indigo-200/80 bg-indigo-50/50 p-3.5 text-xs">
                <span class="block font-semibold text-indigo-950">
                    Vite Import Resolution Precedence
                </span>
                <div class="mt-2 flex flex-wrap items-center gap-2 font-mono text-[11px]">
                    <span class="rounded bg-white px-2.5 py-1 font-semibold text-indigo-900 ring-1 ring-inset ring-indigo-200">
                        {{ resolvedEjectionReference.packageComponentsAlias }}
                    </span>
                    <span aria-hidden="true" class="text-indigo-500">→</span>
                    <span class="rounded bg-emerald-50 px-2.5 py-1 font-semibold text-emerald-900 ring-1 ring-inset ring-emerald-200">
                        1. {{ resolvedEjectionReference.defaultEjectedDir }}/*
                    </span>
                    <span aria-hidden="true" class="text-indigo-500">→</span>
                    <span class="rounded bg-slate-100 px-2.5 py-1 text-slate-700 ring-1 ring-inset ring-slate-200">
                        2. vendor/resurgencebird/tabulaplus/resources/js/components/*
                    </span>
                </div>
            </div>

            <!-- 3 Workflow Steps -->
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <article
                    v-for="item in resolvedEjectionReference.steps"
                    :key="item.step"
                    :data-ejection-step="item.step"
                    class="flex flex-col justify-between gap-3 rounded-lg border border-slate-200 bg-slate-50/70 p-4 text-xs"
                >
                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between gap-2">
                            <span class="inline-flex items-center rounded-full bg-indigo-600 px-2 py-0.5 font-mono text-[10px] font-semibold text-white">
                                Step {{ item.step }}
                            </span>
                            <button
                                type="button"
                                :aria-label="`Copy step ${item.step} command`"
                                class="inline-flex min-h-7 items-center rounded border border-slate-300 bg-white px-2 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-50"
                                @click="copyText(`step-${item.step}`, item.command)"
                            >
                                {{ copiedId === `step-${item.step}` ? 'Copied' : 'Copy' }}
                            </button>
                        </div>
                        <h3 class="text-sm font-semibold text-slate-900">
                            {{ item.title }}
                        </h3>
                        <p class="text-slate-600">
                            {{ item.description }}
                        </p>
                    </div>

                    <code class="block overflow-x-auto rounded bg-slate-950 px-3 py-2 font-mono text-[11px] text-slate-100">
                        {{ item.command }}
                    </code>
                </article>
            </div>

            <!-- Vite Config & Single-Component Diff -->
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                <div class="flex flex-col overflow-hidden rounded-lg border border-slate-800 bg-slate-950 text-slate-100">
                    <div class="flex items-center justify-between gap-2 border-b border-slate-800 px-3.5 py-2">
                        <span class="font-mono text-[11px] font-semibold text-indigo-300">
                            vite.config.ts
                        </span>
                        <button
                            type="button"
                            data-testid="copy-vite-config-btn"
                            class="inline-flex min-h-7 items-center rounded border border-slate-700 bg-slate-900 px-2.5 py-0.5 text-[11px] font-medium text-slate-200 transition-colors hover:bg-slate-800"
                            @click="copyText('vite-config', resolvedEjectionReference.viteConfigSnippet)"
                        >
                            {{ copiedId === 'vite-config' ? 'Copied' : 'Copy' }}
                        </button>
                    </div>
                    <pre class="overflow-x-auto p-3.5 font-mono text-[11px] leading-relaxed text-slate-100"><code>{{ resolvedEjectionReference.viteConfigSnippet }}</code></pre>
                </div>

                <div class="flex flex-col justify-between gap-3 rounded-lg border border-slate-200 bg-slate-50/70 p-4 text-xs">
                    <div class="space-y-2">
                        <h3 class="text-sm font-semibold text-slate-900">
                            Targeted Component Diffing
                        </h3>
                        <p class="text-slate-600">
                            Pass <code class="font-mono text-slate-800">--component</code> to inspect unified diffs for a single ejected file, or run <code class="font-mono text-slate-800">--stat</code> after composer updates to review every diverged file.
                        </p>
                    </div>
                    <div class="space-y-2">
                        <code class="block overflow-x-auto rounded bg-slate-950 px-3 py-2 font-mono text-[11px] text-slate-100">
                            {{ resolvedEjectionReference.publishCommand }}
                        </code>
                        <code class="block overflow-x-auto rounded bg-slate-950 px-3 py-2 font-mono text-[11px] text-slate-100">
                            {{ resolvedEjectionReference.diffCommand }}
                        </code>
                        <code class="block overflow-x-auto rounded bg-slate-950 px-3 py-2 font-mono text-[11px] text-slate-100">
                            {{ resolvedEjectionReference.diffComponentExample }}
                        </code>
                    </div>
                </div>
            </div>
        </section>
    </section>
</template>
