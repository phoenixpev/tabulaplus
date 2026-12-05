import { defineAsyncComponent, type Component } from 'vue'
import ActionButtonCell from '../cells/ActionButtonCell.vue'
import AvatarCell from '../cells/AvatarCell.vue'
import BadgeCell from '../cells/BadgeCell.vue'
import BooleanCell from '../cells/BooleanCell.vue'
import CheckboxCell from '../cells/CheckboxCell.vue'
import CodeCell from '../cells/CodeCell.vue'
import DateCell from '../cells/DateCell.vue'
import EditableDateCell from '../cells/EditableDateCell.vue'
import EditableMoneyCell from '../cells/EditableMoneyCell.vue'
import EditableNumberCell from '../cells/EditableNumberCell.vue'
import EditableTextCell from '../cells/EditableTextCell.vue'
import LinkCell from '../cells/LinkCell.vue'
import MaskedTextCell from '../cells/MaskedTextCell.vue'
import MoneyCell from '../cells/MoneyCell.vue'
import NumberCell from '../cells/NumberCell.vue'
import ProgressCell from '../cells/ProgressCell.vue'
import SelectCell from '../cells/SelectCell.vue'
import StackCell from '../cells/StackCell.vue'
import StatusDotCell from '../cells/StatusDotCell.vue'
import TagListCell from '../cells/TagListCell.vue'
import TextCell from '../cells/TextCell.vue'
import ToggleCell from '../cells/ToggleCell.vue'
import TruncatedTextCell from '../cells/TruncatedTextCell.vue'
import type { AsyncComponentLoader, TableComponentEntry } from '../types/components'

const asyncComponentCache = new WeakMap<AsyncComponentLoader, Component>()
const warnedMissingKeys = new Set<string>()

export const builtInCellComponents: Record<string, Component> = {
    'tabula:text': TextCell,
    'tabula:truncated-text': TruncatedTextCell,
    'tabula:stack': StackCell,
    'tabula:avatar': AvatarCell,
    'tabula:code': CodeCell,
    'tabula:link': LinkCell,
    'tabula:number': NumberCell,
    'tabula:money': MoneyCell,
    'tabula:progress': ProgressCell,
    'tabula:date': DateCell,
    'tabula:boolean': BooleanCell,
    'tabula:badge': BadgeCell,
    'tabula:status-dot': StatusDotCell,
    'tabula:tag-list': TagListCell,
    'tabula:editable-text': EditableTextCell,
    'tabula:editable-number': EditableNumberCell,
    'tabula:editable-money': EditableMoneyCell,
    'tabula:editable-date': EditableDateCell,
    'tabula:toggle': ToggleCell,
    'tabula:checkbox': CheckboxCell,
    'tabula:select': SelectCell,
    'tabula:action-button': ActionButtonCell,
    'tabula:masked-text': MaskedTextCell,
}

function isAsyncLoader(entry: TableComponentEntry): entry is AsyncComponentLoader {
    if (typeof entry !== 'function' || entry.length !== 0) {
        return false
    }

    return ['props', 'setup', 'render', 'displayName'].every(
        (key) => Reflect.get(entry, key) === undefined,
    )
}

export function unwrapComponentEntry(entry: TableComponentEntry): Component {
    if (!isAsyncLoader(entry)) {
        return entry
    }

    const cached = asyncComponentCache.get(entry)
    if (cached) {
        return cached
    }

    const wrapped = defineAsyncComponent(async () => {
        const loaded = await entry()
        if (typeof loaded === 'object' && loaded !== null && 'default' in loaded) {
            return loaded.default
        }
        return loaded
    })
    asyncComponentCache.set(entry, wrapped)
    return wrapped
}

export function resolveRegisteredCellComponent(
    componentName: string,
    localComponents?: Record<string, TableComponentEntry>,
    globalComponents?: Record<string, TableComponentEntry>,
): Component {
    const localMatch = localComponents?.[componentName]
    if (localMatch) {
        return unwrapComponentEntry(localMatch)
    }

    const globalMatch = globalComponents?.[componentName]
    if (globalMatch) {
        return unwrapComponentEntry(globalMatch)
    }

    const builtInMatch = builtInCellComponents[componentName]
    if (builtInMatch) {
        return builtInMatch
    }

    if (
        typeof console !== 'undefined' &&
        typeof console.warn === 'function' &&
        !warnedMissingKeys.has(componentName)
    ) {
        warnedMissingKeys.add(componentName)
        console.warn(
            `[tabula] Unregistered cell component "${componentName}", falling back to "tabula:text".`,
        )
    }

    return TextCell
}
