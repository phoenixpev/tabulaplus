import { defineComponent, h, type Component, type VNode } from 'vue'
import type { TableIconName, TabulaIconEntry } from './types/components'

interface SvgPrimitiveSpec {
    tag: 'path' | 'circle' | 'line' | 'polyline'
    attrs: Record<string, string>
}

function createSvgIcon(name: string, specs: readonly SvgPrimitiveSpec[]): Component {
    return defineComponent({
        name: `TabulaIcon${name}`,
        setup() {
            return (): VNode =>
                h(
                    'svg',
                    {
                        viewBox: '0 0 20 20',
                        fill: 'none',
                        stroke: 'currentColor',
                        'stroke-width': '1.75',
                        'stroke-linecap': 'round',
                        'stroke-linejoin': 'round',
                        'aria-hidden': 'true',
                        class: 'h-4 w-4 shrink-0',
                    },
                    specs.map((spec) => h(spec.tag, spec.attrs)),
                )
        },
    })
}

export const defaultIcons: Record<
    | 'sortAsc'
    | 'sortDesc'
    | 'sortNeutral'
    | 'search'
    | 'clear'
    | 'filter'
    | 'chevronLeft'
    | 'chevronRight'
    | 'chevronsLeft'
    | 'chevronsRight'
    | 'alertCircle'
    | 'refresh'
    | 'check'
    | 'x'
    | 'info',
    Component
> = {
    sortAsc: createSvgIcon('SortAsc', [{ tag: 'path', attrs: { d: 'M10 15V5m0 0l-4 4m4-4l4 4' } }]),
    sortDesc: createSvgIcon('SortDesc', [{ tag: 'path', attrs: { d: 'M10 5v10m0 0l-4-4m4 4l4-4' } }]),
    sortNeutral: createSvgIcon('SortNeutral', [
        { tag: 'path', attrs: { d: 'M7 8l3-3 3 3' } },
        { tag: 'path', attrs: { d: 'M7 12l3 3 3-3' } },
    ]),
    search: createSvgIcon('Search', [
        { tag: 'circle', attrs: { cx: '9', cy: '9', r: '5.5' } },
        { tag: 'path', attrs: { d: 'M13.5 13.5L17 17' } },
    ]),
    clear: createSvgIcon('Clear', [
        { tag: 'path', attrs: { d: 'M6 6l8 8M14 6l-8 8' } },
    ]),
    filter: createSvgIcon('Filter', [
        { tag: 'path', attrs: { d: 'M3 5h14l-5.5 6v4.5l-3 1.5V11L3 5z' } },
    ]),
    chevronLeft: createSvgIcon('ChevronLeft', [
        { tag: 'path', attrs: { d: 'M12.5 5L7.5 10l5 5' } },
    ]),
    chevronRight: createSvgIcon('ChevronRight', [
        { tag: 'path', attrs: { d: 'M7.5 5l5 5-5 5' } },
    ]),
    chevronsLeft: createSvgIcon('ChevronsLeft', [
        { tag: 'path', attrs: { d: 'M11 5l-5 5 5 5' } },
        { tag: 'path', attrs: { d: 'M16 5l-5 5 5 5' } },
    ]),
    chevronsRight: createSvgIcon('ChevronsRight', [
        { tag: 'path', attrs: { d: 'M4 5l5 5-5 5' } },
        { tag: 'path', attrs: { d: 'M9 5l5 5-5 5' } },
    ]),
    alertCircle: createSvgIcon('AlertCircle', [
        { tag: 'circle', attrs: { cx: '10', cy: '10', r: '7.5' } },
        { tag: 'path', attrs: { d: 'M10 6.5v4' } },
        { tag: 'circle', attrs: { cx: '10', cy: '13.5', r: '0.5', fill: 'currentColor' } },
    ]),
    refresh: createSvgIcon('Refresh', [
        { tag: 'path', attrs: { d: 'M4 10a6 6 0 0110.5-4M16 4v3h-3' } },
        { tag: 'path', attrs: { d: 'M16 10a6 6 0 01-10.5 4M4 16v-3h3' } },
    ]),
    check: createSvgIcon('Check', [{ tag: 'path', attrs: { d: 'M4.5 10.5l3.5 3.5 7.5-7.5' } }]),
    x: createSvgIcon('X', [{ tag: 'path', attrs: { d: 'M5 5l10 10M15 5L5 15' } }]),
    info: createSvgIcon('Info', [
        { tag: 'circle', attrs: { cx: '10', cy: '10', r: '7.5' } },
        { tag: 'path', attrs: { d: 'M10 9v4.5' } },
        { tag: 'circle', attrs: { cx: '10', cy: '6.5', r: '0.5', fill: 'currentColor' } },
    ]),
}

export function resolveIcon(
    name: TableIconName,
    overrides?: Partial<Record<TableIconName, TabulaIconEntry>>,
): Component {
    const overridden = overrides?.[name]
    if (overridden) {
        return overridden
    }

    if (name in defaultIcons) {
        return defaultIcons[name as keyof typeof defaultIcons]
    }

    return defaultIcons.info
}
