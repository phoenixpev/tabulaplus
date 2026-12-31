import {
    h,
    mergeProps,
    type Component,
    type FunctionalComponent,
    type SVGAttributes,
} from 'vue'
import type { TableIconName, TabulaIconEntry } from './types/components'

interface SvgPrimitiveSpec {
    tag: 'path' | 'circle' | 'line' | 'polyline' | 'rect'
    attrs: Record<string, string>
}

const BASE_SVG_ATTRS: SVGAttributes & Record<string, unknown> = {
    viewBox: '0 0 20 20',
    fill: 'none',
    stroke: 'currentColor',
    'stroke-width': '1.75',
    'stroke-linecap': 'round',
    'stroke-linejoin': 'round',
    'aria-hidden': 'true',
    class: 'h-4 w-4 shrink-0',
}

function createSvgIcon(
    name: string,
    specs: readonly SvgPrimitiveSpec[],
): FunctionalComponent<SVGAttributes> {
    const icon: FunctionalComponent<SVGAttributes> = (_props, { attrs }) =>
        h(
            'svg',
            mergeProps(BASE_SVG_ATTRS, attrs),
            specs.map((spec) => h(spec.tag, spec.attrs)),
        )
    icon.inheritAttrs = false
    icon.displayName = `TabulaIcon${name}`
    Object.defineProperty(icon, 'name', { value: `TabulaIcon${name}` })
    return icon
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
    | 'info'
    | 'copy'
    | 'eye'
    | 'eyeOff'
    | 'pencil'
    | 'plus'
    | 'chevronDown'
    | 'trash'
    | 'inbox'
    | 'arrowDownTray'
    | 'arrowUturnLeft'
    | 'moreVertical'
    | 'moreHorizontal'
    | 'columns'
    | 'lock'
    | 'printer'
    | 'upload'
    | 'sliders'
    | 'externalLink'
    | 'arrowUp'
    | 'arrowDown'
    | 'pin'
    | 'grip'
    | 'calendar'
    | 'kanban'
    | 'gantt'
    | 'list'
    | 'layoutGrid'
    | 'clock'
    | 'mapPin'
    | 'sparkles'
    | 'barChart'
    | 'command'
    | 'bell'
    | 'scale'
    | 'microphone'
    | 'stop'
    | 'archive'
    | 'shieldCheck'
    | 'messageSquare'
    | 'checkCircle'
    | 'paperclip'
    | 'fileText'
    | 'image'
    | 'film'
    | 'music'
    | 'fileArchive'
    | 'file'
    | 'gitMerge'
    | 'pivot'
    | 'table'
    | 'paperAirplane'
    | 'checkBadge'
    | 'coins',
    Component
> = {
    sortAsc: /*#__PURE__*/ createSvgIcon('SortAsc', [{ tag: 'path', attrs: { d: 'M10 15V5m0 0l-4 4m4-4l4 4' } }]),
    sortDesc: /*#__PURE__*/ createSvgIcon('SortDesc', [{ tag: 'path', attrs: { d: 'M10 5v10m0 0l-4-4m4 4l4-4' } }]),
    sortNeutral: /*#__PURE__*/ createSvgIcon('SortNeutral', [
        { tag: 'path', attrs: { d: 'M7 8l3-3 3 3' } },
        { tag: 'path', attrs: { d: 'M7 12l3 3 3-3' } },
    ]),
    search: /*#__PURE__*/ createSvgIcon('Search', [
        { tag: 'circle', attrs: { cx: '9', cy: '9', r: '5.5' } },
        { tag: 'path', attrs: { d: 'M13.5 13.5L17 17' } },
    ]),
    clear: /*#__PURE__*/ createSvgIcon('Clear', [
        { tag: 'path', attrs: { d: 'M6 6l8 8M14 6l-8 8' } },
    ]),
    filter: /*#__PURE__*/ createSvgIcon('Filter', [
        { tag: 'path', attrs: { d: 'M3 5h14l-5.5 6v4.5l-3 1.5V11L3 5z' } },
    ]),
    chevronLeft: /*#__PURE__*/ createSvgIcon('ChevronLeft', [
        { tag: 'path', attrs: { d: 'M12.5 5L7.5 10l5 5' } },
    ]),
    chevronRight: /*#__PURE__*/ createSvgIcon('ChevronRight', [
        { tag: 'path', attrs: { d: 'M7.5 5l5 5-5 5' } },
    ]),
    chevronsLeft: /*#__PURE__*/ createSvgIcon('ChevronsLeft', [
        { tag: 'path', attrs: { d: 'M11 5l-5 5 5 5' } },
        { tag: 'path', attrs: { d: 'M16 5l-5 5 5 5' } },
    ]),
    chevronsRight: /*#__PURE__*/ createSvgIcon('ChevronsRight', [
        { tag: 'path', attrs: { d: 'M4 5l5 5-5 5' } },
        { tag: 'path', attrs: { d: 'M9 5l5 5-5 5' } },
    ]),
    alertCircle: /*#__PURE__*/ createSvgIcon('AlertCircle', [
        { tag: 'circle', attrs: { cx: '10', cy: '10', r: '7.5' } },
        { tag: 'path', attrs: { d: 'M10 6.5v4' } },
        { tag: 'circle', attrs: { cx: '10', cy: '13.5', r: '0.5', fill: 'currentColor' } },
    ]),
    refresh: /*#__PURE__*/ createSvgIcon('Refresh', [
        { tag: 'path', attrs: { d: 'M4 10a6 6 0 0110.5-4M16 4v3h-3' } },
        { tag: 'path', attrs: { d: 'M16 10a6 6 0 01-10.5 4M4 16v-3h3' } },
    ]),
    check: /*#__PURE__*/ createSvgIcon('Check', [{ tag: 'path', attrs: { d: 'M4.5 10.5l3.5 3.5 7.5-7.5' } }]),
    x: /*#__PURE__*/ createSvgIcon('X', [{ tag: 'path', attrs: { d: 'M5 5l10 10M15 5L5 15' } }]),
    info: /*#__PURE__*/ createSvgIcon('Info', [
        { tag: 'circle', attrs: { cx: '10', cy: '10', r: '7.5' } },
        { tag: 'path', attrs: { d: 'M10 9v4.5' } },
        { tag: 'circle', attrs: { cx: '10', cy: '6.5', r: '0.5', fill: 'currentColor' } },
    ]),
    copy: /*#__PURE__*/ createSvgIcon('Copy', [
        { tag: 'rect', attrs: { x: '7', y: '7', width: '9', height: '9', rx: '1.5' } },
        { tag: 'path', attrs: { d: 'M5 13H4.5A1.5 1.5 0 013 11.5v-7A1.5 1.5 0 014.5 3h7A1.5 1.5 0 0113 4.5V5' } },
    ]),
    eye: /*#__PURE__*/ createSvgIcon('Eye', [
        { tag: 'path', attrs: { d: 'M2.5 10s3-5 7.5-5 7.5 5 7.5 5-3 5-7.5 5-7.5-5-7.5-5z' } },
        { tag: 'circle', attrs: { cx: '10', cy: '10', r: '2.25' } },
    ]),
    eyeOff: /*#__PURE__*/ createSvgIcon('EyeOff', [
        { tag: 'path', attrs: { d: 'M3 3l14 14' } },
        { tag: 'path', attrs: { d: 'M8.5 5.2A7.8 7.8 0 0110 5c4.5 0 7.5 5 7.5 5a13.2 13.2 0 01-2.2 2.8' } },
        { tag: 'path', attrs: { d: 'M5.2 6.8A13.2 13.2 0 002.5 10s3 5 7.5 5a7.5 7.5 0 003-.6' } },
    ]),
    pencil: /*#__PURE__*/ createSvgIcon('Pencil', [
        { tag: 'path', attrs: { d: 'M13.5 3.5l3 3L7 16H4v-3l9.5-9.5z' } },
    ]),
    plus: /*#__PURE__*/ createSvgIcon('Plus', [
        { tag: 'path', attrs: { d: 'M10 4.5v11M4.5 10h11' } },
    ]),
    chevronDown: /*#__PURE__*/ createSvgIcon('ChevronDown', [
        { tag: 'path', attrs: { d: 'M5 7.5l5 5 5-5' } },
    ]),
    trash: /*#__PURE__*/ createSvgIcon('Trash', [
        { tag: 'path', attrs: { d: 'M4 6h12M8 6V4.5h4V6M6 6l.8 10h6.4L14 6' } },
    ]),
    inbox: /*#__PURE__*/ createSvgIcon('Inbox', [
        { tag: 'path', attrs: { d: 'M3 11l2-6h10l2 6v4.5A1.5 1.5 0 0115.5 17h-11A1.5 1.5 0 013 15.5V11z' } },
        { tag: 'path', attrs: { d: 'M3 11h4l1.2 2h3.6L13 11h4' } },
    ]),
    arrowDownTray: /*#__PURE__*/ createSvgIcon('ArrowDownTray', [
        { tag: 'path', attrs: { d: 'M10 3.5v8.5m0 0l-3.5-3.5M10 12l3.5-3.5' } },
        { tag: 'path', attrs: { d: 'M4 13.5V15a1.5 1.5 0 001.5 1.5h9A1.5 1.5 0 0016 15v-1.5' } },
    ]),
    arrowUturnLeft: /*#__PURE__*/ createSvgIcon('ArrowUturnLeft', [
        { tag: 'path', attrs: { d: 'M7.5 6L4 9.5 7.5 13' } },
        { tag: 'path', attrs: { d: 'M4 9.5h8.5a3.5 3.5 0 010 7H10' } },
    ]),
    moreVertical: /*#__PURE__*/ createSvgIcon('MoreVertical', [
        { tag: 'circle', attrs: { cx: '10', cy: '5', r: '1', fill: 'currentColor' } },
        { tag: 'circle', attrs: { cx: '10', cy: '10', r: '1', fill: 'currentColor' } },
        { tag: 'circle', attrs: { cx: '10', cy: '15', r: '1', fill: 'currentColor' } },
    ]),
    moreHorizontal: /*#__PURE__*/ createSvgIcon('MoreHorizontal', [
        { tag: 'circle', attrs: { cx: '5', cy: '10', r: '1', fill: 'currentColor' } },
        { tag: 'circle', attrs: { cx: '10', cy: '10', r: '1', fill: 'currentColor' } },
        { tag: 'circle', attrs: { cx: '15', cy: '10', r: '1', fill: 'currentColor' } },
    ]),
    columns: /*#__PURE__*/ createSvgIcon('Columns', [
        { tag: 'rect', attrs: { x: '3', y: '4', width: '14', height: '12', rx: '1.5' } },
        { tag: 'path', attrs: { d: 'M8 4v12M12.5 4v12' } },
    ]),
    lock: /*#__PURE__*/ createSvgIcon('Lock', [
        { tag: 'rect', attrs: { x: '4.5', y: '9', width: '11', height: '8', rx: '1.5' } },
        { tag: 'path', attrs: { d: 'M7 9V6.5a3 3 0 016 0V9' } },
    ]),
    printer: /*#__PURE__*/ createSvgIcon('Printer', [
        { tag: 'path', attrs: { d: 'M6 7V3.5h8V7' } },
        { tag: 'rect', attrs: { x: '3.5', y: '7', width: '13', height: '6.5', rx: '1.5' } },
        { tag: 'path', attrs: { d: 'M6 12.5h8v4H6z' } },
    ]),
    upload: /*#__PURE__*/ createSvgIcon('Upload', [
        { tag: 'path', attrs: { d: 'M10 12.5V4m0 0L6.5 7.5M10 4l3.5 3.5' } },
        { tag: 'path', attrs: { d: 'M4 13.5V15a1.5 1.5 0 001.5 1.5h9A1.5 1.5 0 0016 15v-1.5' } },
    ]),
    sliders: /*#__PURE__*/ createSvgIcon('Sliders', [
        { tag: 'path', attrs: { d: 'M4 6h12M4 10h12M4 14h12' } },
        { tag: 'circle', attrs: { cx: '7', cy: '6', r: '1.25', fill: 'currentColor' } },
        { tag: 'circle', attrs: { cx: '13', cy: '10', r: '1.25', fill: 'currentColor' } },
        { tag: 'circle', attrs: { cx: '8.5', cy: '14', r: '1.25', fill: 'currentColor' } },
    ]),
    externalLink: /*#__PURE__*/ createSvgIcon('ExternalLink', [
        { tag: 'path', attrs: { d: 'M11 4h5v5M16 4l-7 7' } },
        { tag: 'path', attrs: { d: 'M14 11.5V15a1.5 1.5 0 01-1.5 1.5h-7A1.5 1.5 0 014 15V7.5A1.5 1.5 0 015.5 6H9' } },
    ]),
    arrowUp: /*#__PURE__*/ createSvgIcon('ArrowUp', [
        { tag: 'path', attrs: { d: 'M10 15V5m0 0l-4 4m4-4l4 4' } },
    ]),
    arrowDown: /*#__PURE__*/ createSvgIcon('ArrowDown', [
        { tag: 'path', attrs: { d: 'M10 5v10m0 0l-4-4m4 4l4-4' } },
    ]),
    pin: /*#__PURE__*/ createSvgIcon('Pin', [
        { tag: 'path', attrs: { d: 'M7 4h6l-1 4.5 2.5 2.5v1.5H5.5V11L8 8.5 7 4z' } },
        { tag: 'path', attrs: { d: 'M10 12.5V17' } },
    ]),
    grip: /*#__PURE__*/ createSvgIcon('Grip', [
        { tag: 'circle', attrs: { cx: '7.5', cy: '5.5', r: '1', fill: 'currentColor' } },
        { tag: 'circle', attrs: { cx: '12.5', cy: '5.5', r: '1', fill: 'currentColor' } },
        { tag: 'circle', attrs: { cx: '7.5', cy: '10', r: '1', fill: 'currentColor' } },
        { tag: 'circle', attrs: { cx: '12.5', cy: '10', r: '1', fill: 'currentColor' } },
        { tag: 'circle', attrs: { cx: '7.5', cy: '14.5', r: '1', fill: 'currentColor' } },
        { tag: 'circle', attrs: { cx: '12.5', cy: '14.5', r: '1', fill: 'currentColor' } },
    ]),
    calendar: /*#__PURE__*/ createSvgIcon('Calendar', [
        { tag: 'rect', attrs: { x: '3.5', y: '4.5', width: '13', height: '12', rx: '1.5' } },
        { tag: 'path', attrs: { d: 'M6.5 3v3M13.5 3v3M3.5 8.5h13' } },
    ]),
    kanban: /*#__PURE__*/ createSvgIcon('Kanban', [
        { tag: 'rect', attrs: { x: '3', y: '4', width: '4', height: '12', rx: '1' } },
        { tag: 'rect', attrs: { x: '8', y: '4', width: '4', height: '8', rx: '1' } },
        { tag: 'rect', attrs: { x: '13', y: '4', width: '4', height: '10', rx: '1' } },
    ]),
    gantt: /*#__PURE__*/ createSvgIcon('Gantt', [
        { tag: 'path', attrs: { d: 'M3.5 5.5h7M6.5 10h8M9 14.5h7.5' } },
    ]),
    list: /*#__PURE__*/ createSvgIcon('List', [
        { tag: 'path', attrs: { d: 'M7 6h9M7 10h9M7 14h9' } },
        { tag: 'circle', attrs: { cx: '4.5', cy: '6', r: '0.75', fill: 'currentColor' } },
        { tag: 'circle', attrs: { cx: '4.5', cy: '10', r: '0.75', fill: 'currentColor' } },
        { tag: 'circle', attrs: { cx: '4.5', cy: '14', r: '0.75', fill: 'currentColor' } },
    ]),
    layoutGrid: /*#__PURE__*/ createSvgIcon('LayoutGrid', [
        { tag: 'rect', attrs: { x: '3.5', y: '3.5', width: '5.5', height: '5.5', rx: '1' } },
        { tag: 'rect', attrs: { x: '11', y: '3.5', width: '5.5', height: '5.5', rx: '1' } },
        { tag: 'rect', attrs: { x: '3.5', y: '11', width: '5.5', height: '5.5', rx: '1' } },
        { tag: 'rect', attrs: { x: '11', y: '11', width: '5.5', height: '5.5', rx: '1' } },
    ]),
    clock: /*#__PURE__*/ createSvgIcon('Clock', [
        { tag: 'circle', attrs: { cx: '10', cy: '10', r: '7' } },
        { tag: 'path', attrs: { d: 'M10 6v4l2.5 1.5' } },
    ]),
    mapPin: /*#__PURE__*/ createSvgIcon('MapPin', [
        { tag: 'path', attrs: { d: 'M10 17s5-4.5 5-8.5a5 5 0 10-10 0c0 4 5 8.5 5 8.5z' } },
        { tag: 'circle', attrs: { cx: '10', cy: '8.5', r: '1.75' } },
    ]),
    sparkles: /*#__PURE__*/ createSvgIcon('Sparkles', [
        { tag: 'path', attrs: { d: 'M10 3l1.5 4.5L16 9l-4.5 1.5L10 15l-1.5-4.5L4 9l4.5-1.5L10 3z' } },
    ]),
    barChart: /*#__PURE__*/ createSvgIcon('BarChart', [
        { tag: 'path', attrs: { d: 'M4 16V9M10 16V5M16 16v-4' } },
    ]),
    command: /*#__PURE__*/ createSvgIcon('Command', [
        { tag: 'path', attrs: { d: 'M7 7V5a2 2 0 10-2 2h2zm6 0V5a2 2 0 112 2h-2zM7 13v2a2 2 0 11-2-2h2zm6 0v2a2 2 0 102-2h-2zM7 7h6v6H7V7z' } },
    ]),
    bell: /*#__PURE__*/ createSvgIcon('Bell', [
        { tag: 'path', attrs: { d: 'M15 13.5H5l1.2-1.8V8.5a3.8 3.8 0 017.6 0v3.2l1.2 1.8z' } },
        { tag: 'path', attrs: { d: 'M8.5 13.5a1.5 1.5 0 003 0' } },
    ]),
    scale: /*#__PURE__*/ createSvgIcon('Scale', [
        { tag: 'path', attrs: { d: 'M10 3.5v13M6.5 16.5h7M4.5 6.5h11' } },
        { tag: 'path', attrs: { d: 'M4.5 6.5L2.5 11a2 2 0 004 0l-2-4.5z' } },
        { tag: 'path', attrs: { d: 'M15.5 6.5L13.5 11a2 2 0 004 0l-2-4.5z' } },
    ]),
    microphone: /*#__PURE__*/ createSvgIcon('Microphone', [
        { tag: 'rect', attrs: { x: '7.5', y: '3', width: '5', height: '8.5', rx: '2.5' } },
        { tag: 'path', attrs: { d: 'M5 10a5 5 0 0010 0M10 15v2.5M7.5 17.5h5' } },
    ]),
    stop: /*#__PURE__*/ createSvgIcon('Stop', [
        { tag: 'rect', attrs: { x: '5.5', y: '5.5', width: '9', height: '9', rx: '1.5' } },
    ]),
    archive: /*#__PURE__*/ createSvgIcon('Archive', [
        { tag: 'rect', attrs: { x: '3', y: '4', width: '14', height: '3.5', rx: '1' } },
        { tag: 'path', attrs: { d: 'M4.5 7.5v8A1.5 1.5 0 006 17h8a1.5 1.5 0 001.5-1.5v-8' } },
        { tag: 'path', attrs: { d: 'M8 11h4' } },
    ]),
    shieldCheck: /*#__PURE__*/ createSvgIcon('ShieldCheck', [
        {
            tag: 'path',
            attrs: { d: 'M10 3l6 2.5V10c0 3.7-2.6 6.5-6 7.5-3.4-1-6-3.8-6-7.5V5.5L10 3z' },
        },
        { tag: 'path', attrs: { d: 'M7.5 10.2l1.8 1.8 3.5-3.8' } },
    ]),
    messageSquare: /*#__PURE__*/ createSvgIcon('MessageSquare', [
        {
            tag: 'path',
            attrs: {
                d: 'M16.5 12.5a1.5 1.5 0 01-1.5 1.5H7l-3.5 3V5A1.5 1.5 0 015 3.5h10A1.5 1.5 0 0116.5 5v7.5z',
            },
        },
    ]),
    checkCircle: /*#__PURE__*/ createSvgIcon('CheckCircle', [
        { tag: 'circle', attrs: { cx: '10', cy: '10', r: '7.5' } },
        { tag: 'path', attrs: { d: 'M7 10.25l2 2 4-4.25' } },
    ]),
    paperclip: /*#__PURE__*/ createSvgIcon('Paperclip', [
        {
            tag: 'path',
            attrs: {
                d: 'M14.5 9.25l-5.8 5.8a3.25 3.25 0 01-4.6-4.6l6.5-6.5a2.1 2.1 0 013 3l-6.5 6.5a1 1 0 01-1.4-1.4l5.8-5.8',
            },
        },
    ]),
    file: /*#__PURE__*/ createSvgIcon('File', [
        {
            tag: 'path',
            attrs: {
                d: 'M5.5 3.5h6l3.5 3.5V16a1.5 1.5 0 01-1.5 1.5h-8A1.5 1.5 0 014 16V5a1.5 1.5 0 011.5-1.5z',
            },
        },
        { tag: 'path', attrs: { d: 'M11.5 3.5V7H15' } },
    ]),
    fileText: /*#__PURE__*/ createSvgIcon('FileText', [
        {
            tag: 'path',
            attrs: {
                d: 'M5.5 3.5h6l3.5 3.5V16a1.5 1.5 0 01-1.5 1.5h-8A1.5 1.5 0 014 16V5a1.5 1.5 0 011.5-1.5z',
            },
        },
        { tag: 'path', attrs: { d: 'M11.5 3.5V7H15M7 10.5h6M7 13.5h4.5' } },
    ]),
    image: /*#__PURE__*/ createSvgIcon('Image', [
        { tag: 'rect', attrs: { x: '3.5', y: '4', width: '13', height: '12', rx: '1.5' } },
        { tag: 'circle', attrs: { cx: '7.5', cy: '8', r: '1', fill: 'currentColor' } },
        { tag: 'path', attrs: { d: 'M4 14l4-4 3 3 2-2 3 3' } },
    ]),
    film: /*#__PURE__*/ createSvgIcon('Film', [
        { tag: 'rect', attrs: { x: '3.5', y: '4.5', width: '13', height: '11', rx: '1.5' } },
        { tag: 'path', attrs: { d: 'M6.5 4.5v11M13.5 4.5v11M3.5 8h3M3.5 12h3M13.5 8h3M13.5 12h3' } },
    ]),
    music: /*#__PURE__*/ createSvgIcon('Music', [
        { tag: 'path', attrs: { d: 'M8 14.5V5.5l8-1.5v9' } },
        { tag: 'circle', attrs: { cx: '6', cy: '14.5', r: '2' } },
        { tag: 'circle', attrs: { cx: '14', cy: '13', r: '2' } },
    ]),
    fileArchive: /*#__PURE__*/ createSvgIcon('FileArchive', [
        {
            tag: 'path',
            attrs: {
                d: 'M5.5 3.5h6l3.5 3.5V16a1.5 1.5 0 01-1.5 1.5h-8A1.5 1.5 0 014 16V5a1.5 1.5 0 011.5-1.5z',
            },
        },
        { tag: 'path', attrs: { d: 'M9 3.5v2M9 7.5v2M9 11.5v2' } },
    ]),
    gitMerge: /*#__PURE__*/ createSvgIcon('GitMerge', [
        { tag: 'circle', attrs: { cx: '6', cy: '5.5', r: '1.75' } },
        { tag: 'circle', attrs: { cx: '6', cy: '14.5', r: '1.75' } },
        { tag: 'circle', attrs: { cx: '14.5', cy: '10', r: '1.75' } },
        { tag: 'path', attrs: { d: 'M6 7.25v5.5' } },
        { tag: 'path', attrs: { d: 'M6 7.25c0 2 2 2.75 6.75 2.75' } },
    ]),
    pivot: /*#__PURE__*/ createSvgIcon('Pivot', [
        { tag: 'rect', attrs: { x: '3', y: '3.5', width: '14', height: '13', rx: '1.5' } },
        { tag: 'path', attrs: { d: 'M3 8h14M8 3.5v13M12.5 8v8.5M8 12.25h9' } },
    ]),
    table: /*#__PURE__*/ createSvgIcon('Table', [
        { tag: 'rect', attrs: { x: '3', y: '4', width: '14', height: '12', rx: '1.5' } },
        { tag: 'path', attrs: { d: 'M3 8h14M3 12h14M8 8v8' } },
    ]),
    paperAirplane: /*#__PURE__*/ createSvgIcon('PaperAirplane', [
        { tag: 'path', attrs: { d: 'M17 3L3 9l6 2.5L11.5 17 17 3z' } },
        { tag: 'path', attrs: { d: 'M9 11.5L17 3' } },
    ]),
    checkBadge: /*#__PURE__*/ createSvgIcon('CheckBadge', [
        {
            tag: 'path',
            attrs: {
                d: 'M10 2.5l2.1 1.6 2.6-.3.9 2.5 2.3 1.3-.6 2.6.6 2.6-2.3 1.3-.9 2.5-2.6-.3L10 17.5l-2.1-1.6-2.6.3-.9-2.5-2.3-1.3.6-2.6-.6-2.6 2.3-1.3.9-2.5 2.6.3L10 2.5z',
            },
        },
        { tag: 'path', attrs: { d: 'M7.25 10l2 2 3.75-4' } },
    ]),
    coins: /*#__PURE__*/ createSvgIcon('Coins', [
        { tag: 'circle', attrs: { cx: '8', cy: '11', r: '4.5' } },
        { tag: 'path', attrs: { d: 'M11.6 7.6A4.5 4.5 0 1112 13.4' } },
        { tag: 'path', attrs: { d: 'M8 9v4M6.75 10.25h2.5' } },
    ]),
}

const ICON_ALIASES: Record<string, keyof typeof defaultIcons> = {
    'arrow-uturn-left': 'arrowUturnLeft',
    'git-merge': 'gitMerge',
    'table-2': 'pivot',
    'paper-airplane': 'paperAirplane',
    'check-badge': 'checkBadge',
}

export function resolveIcon(
    name: TableIconName,
    overrides?: Partial<Record<TableIconName, TabulaIconEntry>>,
): Component {
    const overridden = overrides?.[name]
    if (overridden) {
        return overridden
    }

    const mappedName = ICON_ALIASES[name] ?? name
    const aliasedOverride = mappedName !== name ? overrides?.[mappedName] : undefined
    if (aliasedOverride) {
        return aliasedOverride
    }

    if (mappedName in defaultIcons) {
        return defaultIcons[mappedName as keyof typeof defaultIcons]
    }

    return defaultIcons.info
}
