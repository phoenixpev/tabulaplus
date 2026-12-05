<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, onMounted, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { ACTION_VARIANT_CLASSES, buildRowCellProps } from '../components/rowHelpers'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type {
    MapPinItem,
    TabulaMapAdapterInstance,
    ViewModeComponentProps,
} from '../types/components'
import type { ActionSchema, ColumnSchema } from '../types/schema'
import type { TableRow } from '../types/wire'

interface MapViewProps {
    lat_column?: string | undefined
    lng_column?: string | undefined
    title_column?: string | undefined
    popup_columns?: readonly string[] | undefined
}

const props = defineProps<ViewModeComponentProps<TCells, MapViewProps>>()

const plugin = useTabulaContext()
const mapEl = useTemplateRef<HTMLElement>('mapEl')
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const pinIcon = computed(() => resolveIcon('mapPin', plugin.icons))

const selectedRowKey = shallowRef<string | null>(null)
let adapterInstance: TabulaMapAdapterInstance | null = null

function findCol(key: string | undefined): ColumnSchema | null {
    if (!key) {
        return null
    }
    return props.schema.columns.find((col) => col.key === key) ?? null
}

const latKey = computed(() => props.viewProps?.lat_column ?? 'lat')
const lngKey = computed(() => props.viewProps?.lng_column ?? 'lng')

const titleColumn = computed<ColumnSchema | null>(() => {
    const explicit = findCol(props.viewProps?.title_column)
    if (explicit) {
        return explicit
    }
    return (
        props.schema.columns.find(
            (col) => col.key !== latKey.value && col.key !== lngKey.value && col.mobile_primary,
        ) ??
        props.schema.columns.find((col) => col.key !== latKey.value && col.key !== lngKey.value) ??
        null
    )
})

const popupColumns = computed<readonly ColumnSchema[]>(() => {
    if (Array.isArray(props.viewProps?.popup_columns) && props.viewProps.popup_columns.length > 0) {
        return props.viewProps.popup_columns
            .map((key) => findCol(key))
            .filter((col): col is ColumnSchema => col !== null)
    }
    return props.schema.columns
        .filter(
            (col) =>
                col.key !== latKey.value &&
                col.key !== lngKey.value &&
                col.key !== titleColumn.value?.key,
        )
        .slice(0, 4)
})

const pins = computed<readonly MapPinItem<TCells>[]>(() => {
    const list: MapPinItem<TCells>[] = []
    for (const row of props.rows) {
        const rawLat = row.cells[latKey.value]
        const rawLng = row.cells[lngKey.value]
        const lat = typeof rawLat === 'number' ? rawLat : Number(rawLat)
        const lng = typeof rawLng === 'number' ? rawLng : Number(rawLng)
        if (
            rawLat === null ||
            rawLat === undefined ||
            rawLat === '' ||
            rawLng === null ||
            rawLng === undefined ||
            rawLng === '' ||
            !Number.isFinite(lat) ||
            !Number.isFinite(lng)
        ) {
            continue
        }
        const titleVal = titleColumn.value ? row.cells[titleColumn.value.key] : row._key
        list.push({
            rowKey: row._key,
            lat,
            lng,
            title: titleVal !== null && titleVal !== undefined && titleVal !== '' ? String(titleVal) : row._key,
            row,
        })
    }
    return list
})

const bounds = computed(() => {
    if (pins.value.length === 0) {
        return { minLat: -60, maxLat: 60, minLng: -150, maxLng: 150 }
    }
    let minLat = Number.POSITIVE_INFINITY
    let maxLat = Number.NEGATIVE_INFINITY
    let minLng = Number.POSITIVE_INFINITY
    let maxLng = Number.NEGATIVE_INFINITY
    for (const pin of pins.value) {
        minLat = Math.min(minLat, pin.lat)
        maxLat = Math.max(maxLat, pin.lat)
        minLng = Math.min(minLng, pin.lng)
        maxLng = Math.max(maxLng, pin.lng)
    }
    const latPad = Math.max(0.05, (maxLat - minLat) * 0.15)
    const lngPad = Math.max(0.05, (maxLng - minLng) * 0.15)
    return {
        minLat: minLat - latPad,
        maxLat: maxLat + latPad,
        minLng: minLng - lngPad,
        maxLng: maxLng + lngPad,
    }
})

interface ProjectedPin {
    pin: MapPinItem<TCells>
    xPct: number
    yPct: number
    svgX: number
    svgY: number
}

const projectedPins = computed<readonly ProjectedPin[]>(() => {
    const b = bounds.value
    const lngSpan = Math.max(0.0001, b.maxLng - b.minLng)
    const latSpan = Math.max(0.0001, b.maxLat - b.minLat)

    return pins.value.map((pin) => {
        const xPct = Math.min(95, Math.max(5, ((pin.lng - b.minLng) / lngSpan) * 100))
        const yPct = Math.min(92, Math.max(8, (1 - (pin.lat - b.minLat) / latSpan) * 100))
        return {
            pin,
            xPct,
            yPct,
            svgX: (xPct / 100) * 600,
            svgY: (yPct / 100) * 340,
        }
    })
})

const selectedPin = computed<MapPinItem<TCells> | null>(() => {
    if (!selectedRowKey.value) {
        return null
    }
    return pins.value.find((pin) => pin.rowKey === selectedRowKey.value) ?? null
})

function selectPin(rowKey: string): void {
    selectedRowKey.value = selectedRowKey.value === rowKey ? null : rowKey
    props.table.setFocusedRow(rowKey)
}

onMounted(() => {
    if (plugin.mapAdapter && mapEl.value) {
        adapterInstance = plugin.mapAdapter.mount(mapEl.value, {
            pins: pins.value,
            selectedRowKey: selectedRowKey.value,
            onSelectPin: (rowKey) => {
                selectedRowKey.value = rowKey
                props.table.setFocusedRow(rowKey)
            },
        })
    }
})

watch(
    () => [pins.value, selectedRowKey.value] as const,
    ([nextPins, nextSelected]) => {
        adapterInstance?.update?.(nextPins, nextSelected)
    },
)

onScopeDispose(() => {
    adapterInstance?.destroy()
    adapterInstance = null
})

function buildCellProps(row: TableRow<TCells>, col: ColumnSchema) {
    return buildRowCellProps(props.table, row, col)
}

function getVisibleRowActions(row: TableRow<TCells>): ActionSchema[] {
    const allowed = row._actions
    const visible: ActionSchema[] = []
    for (const item of props.schema.row_actions) {
        if (item.type === 'group') {
            visible.push(
                ...item.actions.filter(
                    (child) => allowed === undefined || allowed.includes(child.key),
                ),
            )
            continue
        }
        if (allowed === undefined || allowed.includes(item.key)) {
            visible.push(item)
        }
    }
    return visible
}
</script>

<template>
    <div data-tabula-view="map" class="relative bg-tabula-surface p-4 sm:p-5">
        <div
            v-if="plugin.mapAdapter"
            ref="mapEl"
            data-tabula-map-adapter-container
            class="h-80 w-full rounded-tabula border border-tabula-border"
        />

        <div
            v-else
            class="relative h-80 w-full overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface-subtle"
        >
            <svg
                data-tabula-map-svg
                viewBox="0 0 600 340"
                role="img"
                aria-label="Map view"
                class="h-full w-full"
            >
                <g stroke="currentColor" stroke-opacity="0.12" stroke-width="1" class="text-tabula-muted">
                    <line x1="0" y1="85" x2="600" y2="85" />
                    <line x1="0" y1="170" x2="600" y2="170" />
                    <line x1="0" y1="255" x2="600" y2="255" />
                    <line x1="150" y1="0" x2="150" y2="340" />
                    <line x1="300" y1="0" x2="300" y2="340" />
                    <line x1="450" y1="0" x2="450" y2="340" />
                </g>

                <circle
                    v-for="item in projectedPins"
                    :key="`circle-${item.pin.rowKey}`"
                    :cx="item.svgX"
                    :cy="item.svgY"
                    :r="selectedRowKey === item.pin.rowKey ? 9 : 6"
                    class="fill-tabula-accent transition-all"
                    :fill-opacity="selectedRowKey === item.pin.rowKey ? 1 : 0.75"
                />
            </svg>

            <button
                v-for="item in projectedPins"
                :key="item.pin.rowKey"
                type="button"
                :data-tabula-map-pin="item.pin.rowKey"
                :data-tabula-row="item.pin.rowKey"
                :aria-label="`${item.pin.title} (${item.pin.lat}, ${item.pin.lng})`"
                :aria-pressed="selectedRowKey === item.pin.rowKey"
                class="absolute -translate-x-1/2 rtl:translate-x-1/2 -translate-y-1/2 inline-flex min-h-7 min-w-7 items-center justify-center rounded-full border border-tabula-border bg-tabula-surface p-1 text-tabula-accent shadow-sm hover:scale-110 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :style="{
                    insetInlineStart: `${item.xPct}%`,
                    top: `${item.yPct}%`,
                }"
                @click="selectPin(item.pin.rowKey)"
            >
                <component :is="pinIcon" class="h-3.5 w-3.5" />
            </button>

            <div
                v-if="pins.length === 0"
                class="absolute inset-0 flex items-center justify-center text-xs text-tabula-muted"
            >
                No geocoded records available.
            </div>
        </div>

        <div
            v-if="selectedPin !== null"
            :data-tabula-map-popup="selectedPin.rowKey"
            role="region"
            :aria-label="selectedPin.title"
            class="mt-3 rounded-tabula border border-tabula-border bg-tabula-surface p-4 text-start shadow-sm"
        >
            <div class="flex items-start justify-between gap-2 border-b border-tabula-border pb-2">
                <div>
                    <h4 class="text-sm font-semibold text-tabula-text">{{ selectedPin.title }}</h4>
                    <p class="font-mono text-[11px] text-tabula-muted">
                        {{ selectedPin.lat.toFixed(4) }}, {{ selectedPin.lng.toFixed(4) }}
                    </p>
                </div>
                <button
                    type="button"
                    aria-label="Close pin popup"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="selectedRowKey = null"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <dl v-if="popupColumns.length > 0" class="mt-3 grid grid-cols-1 gap-2 text-xs sm:grid-cols-2">
                <div v-for="col in popupColumns" :key="col.key">
                    <dt class="font-medium text-tabula-muted">{{ col.label }}</dt>
                    <dd class="mt-0.5 text-tabula-text">
                        <component
                            :is="resolveCellComponent(col)"
                            v-bind="buildCellProps(selectedPin.row, col)"
                        />
                    </dd>
                </div>
            </dl>

            <div
                v-if="getVisibleRowActions(selectedPin.row).length > 0"
                class="mt-3 flex flex-wrap items-center justify-end gap-1.5 border-t border-tabula-border pt-2.5"
            >
                <button
                    v-for="action in getVisibleRowActions(selectedPin.row)"
                    :key="action.key"
                    type="button"
                    :data-tabula-action="action.key"
                    class="inline-flex min-h-7 items-center rounded border px-2 py-1 text-xs font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="ACTION_VARIANT_CLASSES[action.variant]"
                    @click="triggerRowAction(action, selectedPin.row)"
                >
                    {{ selectedPin.row._action_meta?.[action.key]?.label ?? action.label }}
                </button>
            </div>
        </div>
    </div>
</template>
