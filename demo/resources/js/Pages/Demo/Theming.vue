<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { computed, inject, onScopeDispose, shallowRef } from 'vue'
import {
    DataTable,
    type DataTableUiClasses,
    type FilterLayout,
    type PaginationMeta,
    type TableDensity,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import BrandedOrderCell from '@/components/tabula/BrandedOrderCell.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import {
    DEMO_THEME_PRESETS,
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

const TOKEN_FIELDS: ReadonlyArray<{ key: ColorTokenKey; cssVar: string; label: string }> = [
    { key: 'surface', cssVar: '--color-tabula-surface', label: 'Surface' },
    { key: 'surfaceSubtle', cssVar: '--color-tabula-surface-subtle', label: 'Subtle Surface' },
    { key: 'border', cssVar: '--color-tabula-border', label: 'Border' },
    { key: 'text', cssVar: '--color-tabula-text', label: 'Text' },
    { key: 'muted', cssVar: '--color-tabula-muted', label: 'Muted Text' },
    { key: 'accent', cssVar: '--color-tabula-accent', label: 'Accent' },
    { key: 'danger', cssVar: '--color-tabula-danger', label: 'Danger' },
]

const TOKEN_PRESETS: ReadonlyArray<{
    key: 'indigo' | 'emerald' | 'amber' | 'slate'
    label: string
    tokens: TokenState
}> = [
    {
        key: 'indigo',
        label: 'Indigo',
        tokens: {
            surface: '#ffffff',
            surfaceSubtle: '#f8fafc',
            border: '#e2e8f0',
            text: '#0f172a',
            muted: '#64748b',
            accent: '#4f46e5',
            danger: '#dc2626',
            radius: '0.5rem',
        },
    },
    {
        key: 'emerald',
        label: 'Emerald',
        tokens: {
            surface: '#ffffff',
            surfaceSubtle: '#f0fdf4',
            border: '#bbf7d0',
            text: '#064e3b',
            muted: '#047857',
            accent: '#059669',
            danger: '#dc2626',
            radius: '0.75rem',
        },
    },
    {
        key: 'amber',
        label: 'Amber',
        tokens: {
            surface: '#fffbeb',
            surfaceSubtle: '#fef3c7',
            border: '#fde68a',
            text: '#451a03',
            muted: '#92400e',
            accent: '#b45309',
            danger: '#dc2626',
            radius: '0.375rem',
        },
    },
    {
        key: 'slate',
        label: 'Slate',
        tokens: {
            surface: '#0f172a',
            surfaceSubtle: '#1e293b',
            border: '#334155',
            text: '#f8fafc',
            muted: '#94a3b8',
            accent: '#818cf8',
            danger: '#f87171',
            radius: '0.5rem',
        },
    },
]

const RADIUS_OPTIONS = ['0px', '0.25rem', '0.5rem', '0.75rem', '1rem'] as const
const DENSITY_OPTIONS: readonly TableDensity[] = ['compact', 'comfortable', 'spacious']
const FILTER_LAYOUT_OPTIONS: readonly FilterLayout[] = [
    'toolbar',
    'popover',
    'header_row',
    'sidebar',
]

const THEME_PRESET_OPTIONS: ReadonlyArray<{ key: DemoThemeKey; label: string }> = [
    { key: 'default', label: 'Default' },
    { key: 'minimal', label: 'Minimal' },
    { key: 'bordered', label: 'Bordered' },
    { key: 'striped', label: 'Striped' },
    { key: 'compact-ops', label: 'Compact Ops' },
]

const CUSTOM_UI_OVERRIDE: DataTableUiClasses = {
    root: 'ring-2 ring-tabula-accent/30 shadow-md',
    thead: 'bg-tabula-accent/10',
    th: 'tracking-wider text-tabula-accent',
    tr: 'transition-colors hover:bg-tabula-accent/5',
}

const props = defineProps<{
    themingTable: TableInitialPayload<ThemingCells>
    filterLayout: FilterLayout
    transport?: TableTransport<TableRow<ThemingCells>> | undefined
}>()

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const activeTokenPresetKey = shallowRef<string>('indigo')
const tokens = shallowRef<TokenState>({ ...TOKEN_PRESETS[0]!.tokens })
const isDarkSurface = shallowRef(false)
const isRtl = shallowRef(false)
const selectedDensity = shallowRef<TableDensity>(
    props.themingTable.dynamic?.preferences.density ??
        props.themingTable.schema.default_density ??
        'comfortable',
)
const selectedThemePreset = shallowRef<DemoThemeKey>('default')
const useUiOverride = shallowRef(false)
const useBrandedOrderCell = shallowRef(false)
const previewEmptySlot = shallowRef(false)
const isSwitchingLayout = shallowRef(false)
const copiedSnippet = shallowRef(false)

let copyTimer: ReturnType<typeof setTimeout> | undefined
onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
        copyTimer = undefined
    }
})

const previewStyle = computed<Record<string, string>>(() => ({
    '--color-tabula-surface': tokens.value.surface,
    '--color-tabula-surface-subtle': tokens.value.surfaceSubtle,
    '--color-tabula-border': tokens.value.border,
    '--color-tabula-text': tokens.value.text,
    '--color-tabula-muted': tokens.value.muted,
    '--color-tabula-accent': tokens.value.accent,
    '--color-tabula-danger': tokens.value.danger,
    '--radius-tabula': tokens.value.radius,
}))

const themeCssSnippet = computed(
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

const activeThemeName = computed<string>(() => selectedThemePreset.value)

const mergedUiClasses = computed<DataTableUiClasses>(() => {
    const preset = DEMO_THEME_PRESETS[selectedThemePreset.value]
    if (!useUiOverride.value) {
        return preset
    }
    return {
        ...preset,
        root: [preset.root, CUSTOM_UI_OVERRIDE.root].filter(Boolean).join(' '),
        thead: [preset.thead, CUSTOM_UI_OVERRIDE.thead].filter(Boolean).join(' '),
        th: [preset.th, CUSTOM_UI_OVERRIDE.th].filter(Boolean).join(' '),
        tr: [preset.tr, CUSTOM_UI_OVERRIDE.tr].filter(Boolean).join(' '),
    }
})

const customCellComponents = computed(() =>
    useBrandedOrderCell.value ? { 'demo:branded-order': BrandedOrderCell } : undefined,
)

function buildEmptyMeta(meta: PaginationMeta): PaginationMeta {
    if (meta.mode === 'simple') {
        return {
            ...meta,
            total: null,
            from: null,
            to: null,
        }
    }
    return {
        ...meta,
        total: 0,
        from: null,
        to: null,
    }
}

const effectiveThemingTable = computed<TableInitialPayload<ThemingCells>>(() => {
    const base = props.themingTable
    const updatedColumns = base.schema.columns.map((column) =>
        column.key === 'order_number' && useBrandedOrderCell.value
            ? {
                  ...column,
                  component: {
                      name: 'demo:branded-order',
                      props: column.component?.props ?? {},
                      interactions: column.component?.interactions ?? [],
                  },
              }
            : column,
    )

    const updatedDynamic = {
        ...base.dynamic,
        preferences: {
            ...base.dynamic.preferences,
            density: selectedDensity.value,
        },
    }

    if (!previewEmptySlot.value) {
        return {
            ...base,
            dynamic: updatedDynamic,
            schema: {
                ...base.schema,
                theme: activeThemeName.value,
                default_density: selectedDensity.value,
                filter_layout: props.filterLayout,
                columns: updatedColumns,
            },
        }
    }

    return {
        ...base,
        dynamic: updatedDynamic,
        data: [],
        meta: buildEmptyMeta(base.meta),
        state: {
            ...base.state,
            search: 'no-matching-order-preview',
        },
        schema: {
            ...base.schema,
            theme: activeThemeName.value,
            default_density: selectedDensity.value,
            filter_layout: props.filterLayout,
            columns: updatedColumns,
        },
    }
})

function selectTokenPreset(key: 'indigo' | 'emerald' | 'amber' | 'slate'): void {
    const found = TOKEN_PRESETS.find((p) => p.key === key)
    if (!found) {
        return
    }
    activeTokenPresetKey.value = key
    isDarkSurface.value = key === 'slate'
    tokens.value = { ...found.tokens }
}

function toggleDarkSurface(): void {
    isDarkSurface.value = !isDarkSurface.value
    if (isDarkSurface.value) {
        tokens.value = {
            ...tokens.value,
            surface: '#0f172a',
            surfaceSubtle: '#1e293b',
            border: '#334155',
            text: '#f8fafc',
            muted: '#94a3b8',
            accent: '#818cf8',
        }
    } else {
        tokens.value = {
            ...tokens.value,
            surface: '#ffffff',
            surfaceSubtle: '#f8fafc',
            border: '#e2e8f0',
            text: '#0f172a',
            muted: '#64748b',
            accent: '#4f46e5',
        }
    }
}

function updateColorToken(key: ColorTokenKey, event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        tokens.value = {
            ...tokens.value,
            [key]: target.value,
        }
    }
}

function updateRadiusToken(event: Event): void {
    const target = event.target
    if (target instanceof HTMLSelectElement) {
        tokens.value = {
            ...tokens.value,
            radius: target.value,
        }
    }
}

function switchFilterLayout(filterLayout: FilterLayout): void {
    if (isSwitchingLayout.value || props.filterLayout === filterLayout) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.themingTable.endpoints.get],
    })

    isSwitchingLayout.value = true
    router.get(
        '/demo/theming',
        { filter_layout: filterLayout },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingLayout.value = false
            },
        },
    )
}

async function copyThemeSnippet(): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }
    try {
        await navigator.clipboard.writeText(themeCssSnippet.value)
        copiedSnippet.value = true
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copiedSnippet.value = false
            copyTimer = undefined
        }, 1800)
    } catch {
        // Ignore gracefully.
    }
}

function getSwitcherClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors'
    return active
        ? `${base} bg-indigo-600 text-white shadow-2xs`
        : `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="CSS Tokens &amp; Layout Presets — Tabula Showcase" />

    <section data-testid="theme-lab-section" class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                CSS Tokens, Themes &amp; Layout Presets
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Tune CSS <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">--color-tabula-*</code> tokens, <code class="font-mono text-xs">DEMO_THEME_PRESETS</code>, Dark Mode, RTL direction, <code class="font-mono text-xs">TableDensity</code>, <code class="font-mono text-xs">FilterLayout</code>, <code class="font-mono text-xs">:ui</code>, <code class="font-mono text-xs">:components</code>, and scoped slots.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.theming" />

        <div class="flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Theme:</span>
                <div
                    role="group"
                    aria-label="Theme preset"
                    class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="themeOpt in THEME_PRESET_OPTIONS"
                        :key="themeOpt.key"
                        type="button"
                        :data-theme-preset="themeOpt.key"
                        :aria-pressed="selectedThemePreset === themeOpt.key"
                        :class="getSwitcherClasses(selectedThemePreset === themeOpt.key)"
                        @click="selectedThemePreset = themeOpt.key"
                    >
                        {{ themeOpt.label }}
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Density:</span>
                <div
                    role="group"
                    aria-label="Table density"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="density in DENSITY_OPTIONS"
                        :key="density"
                        type="button"
                        :data-density-option="density"
                        :aria-pressed="selectedDensity === density"
                        :class="getSwitcherClasses(selectedDensity === density)"
                        @click="selectedDensity = density"
                    >
                        {{ density }}
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Filter Layout:</span>
                <div
                    role="group"
                    aria-label="Filter layout"
                    class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="layout in FILTER_LAYOUT_OPTIONS"
                        :key="layout"
                        type="button"
                        :data-filter-layout="layout"
                        :aria-pressed="props.filterLayout === layout"
                        :disabled="isSwitchingLayout"
                        :class="getSwitcherClasses(props.filterLayout === layout)"
                        @click="switchFilterLayout(layout)"
                    >
                        {{ layout }}
                    </button>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-1.5">
                <button
                    type="button"
                    data-testid="theme-lab-dark-toggle"
                    :aria-pressed="isDarkSurface"
                    class="inline-flex min-h-8 items-center rounded-md border px-2.5 py-1 text-xs font-medium transition-colors"
                    :class="
                        isDarkSurface
                            ? 'border-slate-700 bg-slate-900 text-white'
                            : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                    "
                    @click="toggleDarkSurface"
                >
                    Dark: {{ isDarkSurface ? 'On' : 'Off' }}
                </button>

                <button
                    type="button"
                    data-testid="theme-lab-rtl-toggle"
                    :aria-pressed="isRtl"
                    class="inline-flex min-h-8 items-center rounded-md border px-2.5 py-1 text-xs font-medium transition-colors"
                    :class="
                        isRtl
                            ? 'border-indigo-300 bg-indigo-50 text-indigo-900'
                            : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                    "
                    @click="isRtl = !isRtl"
                >
                    RTL: {{ isRtl ? 'On' : 'Off' }}
                </button>

                <button
                    type="button"
                    data-testid="toggle-ui-override"
                    :aria-pressed="useUiOverride"
                    class="inline-flex min-h-8 items-center rounded-md border px-2.5 py-1 text-xs font-medium transition-colors"
                    :class="
                        useUiOverride
                            ? 'border-indigo-300 bg-indigo-50 text-indigo-900'
                            : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                    "
                    @click="useUiOverride = !useUiOverride"
                >
                    :ui Ring
                </button>

                <button
                    type="button"
                    data-testid="toggle-branded-cell-btn"
                    :aria-pressed="useBrandedOrderCell"
                    class="inline-flex min-h-8 items-center rounded-md border px-2.5 py-1 text-xs font-medium transition-colors"
                    :class="
                        useBrandedOrderCell
                            ? 'border-indigo-300 bg-indigo-50 text-indigo-900'
                            : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                    "
                    @click="useBrandedOrderCell = !useBrandedOrderCell"
                >
                    :components BrandedCell
                </button>
            </div>
        </div>

        <div
            data-testid="theme-lab-preview"
            :class="{ dark: isDarkSurface }"
            :dir="isRtl ? 'rtl' : 'ltr'"
            :style="previewStyle"
            class="rounded-xl p-1 transition-colors"
        >
            <DataTable
                :key="`${props.filterLayout}:${selectedDensity}:${useBrandedOrderCell ? 1 : 0}`"
                :initial="effectiveThemingTable"
                :transport="props.transport"
                :theme="activeThemeName"
                :ui="mergedUiClasses"
                :components="customCellComponents"
            >
                <template #toolbar-actions>
                    <div data-testid="theming-slot-toolbar-actions" class="flex items-center gap-2">
                        <span class="rounded bg-tabula-accent/15 px-2 py-0.5 font-mono text-[11px] font-medium text-tabula-accent">
                            #toolbar-actions
                        </span>
                        <button
                            type="button"
                            data-testid="preview-empty-slot-btn"
                            class="inline-flex min-h-7 items-center rounded border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface"
                            @click="previewEmptySlot = !previewEmptySlot"
                        >
                            {{ previewEmptySlot ? 'Restore Rows' : 'Preview #empty' }}
                        </button>
                    </div>
                </template>

                <template #header-amount_cents="{ column }">
                    <span data-testid="theming-slot-header-amount" class="inline-flex items-center gap-1.5">
                        <span>{{ column.label }}</span>
                        <span class="rounded bg-tabula-accent/15 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-tabula-accent">
                            #header
                        </span>
                    </span>
                </template>

                <template v-if="!useBrandedOrderCell" #cell-order_number="{ value, row }">
                    <div
                        data-testid="theming-slot-cell-order-number"
                        class="space-y-0.5"
                    >
                        <span class="block font-mono text-xs font-semibold text-tabula-accent">
                            {{ value }}
                        </span>
                        <span
                            v-if="typeof row.meta?.customer_email === 'string'"
                            class="block text-[11px] text-tabula-muted"
                        >
                            {{ row.meta.customer_email }}
                        </span>
                    </div>
                </template>

                <template #empty>
                    <div data-testid="theming-slot-empty" class="space-y-2 py-8 text-center">
                        <span class="inline-block rounded-full bg-tabula-accent/15 px-2.5 py-0.5 font-mono text-[11px] font-semibold text-tabula-accent">
                            #empty scoped slot
                        </span>
                        <p class="text-sm font-medium text-tabula-text">No orders matched the preview query.</p>
                        <button
                            type="button"
                            data-testid="theming-slot-empty-reset"
                            class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface-subtle px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface"
                            @click="previewEmptySlot = false"
                        >
                            Restore Preview Rows
                        </button>
                    </div>
                </template>
            </DataTable>
        </div>

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Live @theme CSS Tokens Editor &amp; Copyable Snippet
            </summary>

            <div class="space-y-4 border-t border-slate-200 p-4 sm:p-5">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-xs font-medium text-slate-600">Palette Presets:</span>
                    <button
                        v-for="preset in TOKEN_PRESETS"
                        :key="preset.key"
                        type="button"
                        :data-token-preset="preset.key"
                        :aria-pressed="activeTokenPresetKey === preset.key"
                        class="inline-flex min-h-7 items-center rounded-md border px-2.5 py-0.5 text-xs font-medium"
                        :class="
                            activeTokenPresetKey === preset.key
                                ? 'border-indigo-600 bg-indigo-600 text-white'
                                : 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100'
                        "
                        @click="selectTokenPreset(preset.key)"
                    >
                        {{ preset.label }}
                    </button>
                </div>

                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <label
                        v-for="field in TOKEN_FIELDS"
                        :key="field.key"
                        class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-2 text-xs"
                    >
                        <span class="font-medium text-slate-700">{{ field.label }}</span>
                        <input
                            type="color"
                            :data-token-input="field.cssVar"
                            :aria-label="field.label"
                            :value="tokens[field.key]"
                            class="h-6 w-8 cursor-pointer rounded border border-slate-300 bg-transparent"
                            @input="updateColorToken(field.key, $event)"
                        />
                    </label>

                    <label
                        for="token-radius"
                        class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-2 text-xs"
                    >
                        <span class="font-medium text-slate-700">Radius</span>
                        <select
                            id="token-radius"
                            data-token-input="--radius-tabula"
                            aria-label="Border radius (--radius-tabula)"
                            :value="tokens.radius"
                            class="rounded border border-slate-300 bg-white px-2 py-1 text-xs"
                            @change="updateRadiusToken"
                        >
                            <option v-for="r in RADIUS_OPTIONS" :key="r" :value="r">{{ r }}</option>
                        </select>
                    </label>
                </div>

                <div class="space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold text-slate-800">Generated Tailwind v4 @theme block</span>
                        <button
                            type="button"
                            data-testid="copy-theme-css-btn"
                            class="rounded border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                            @click="copyThemeSnippet"
                        >
                            {{ copiedSnippet ? 'Copied CSS' : 'Copy CSS' }}
                        </button>
                    </div>
                    <pre
                        data-testid="theme-css-snippet"
                        class="overflow-x-auto rounded-lg bg-slate-950 p-3.5 font-mono text-xs leading-relaxed text-slate-100"
                    ><code>{{ themeCssSnippet }}</code></pre>
                </div>
            </div>
        </details>
    </section>
</template>
