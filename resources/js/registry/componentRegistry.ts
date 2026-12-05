import { defineAsyncComponent, type Component } from 'vue'
import BadgeCell from '../cells/BadgeCell.vue'
import BooleanCell from '../cells/BooleanCell.vue'
import DateCell from '../cells/DateCell.vue'
import MoneyCell from '../cells/MoneyCell.vue'
import NumberCell from '../cells/NumberCell.vue'
import TextCell from '../cells/TextCell.vue'
import type { AsyncComponentLoader, TableComponentEntry } from '../types/components'

const asyncComponentCache = new WeakMap<AsyncComponentLoader, Component>()
const warnedMissingKeys = new Set<string>()

export const builtInCellComponents: Record<string, Component> = {
    'tabula:text': TextCell,
    'tabula:number': NumberCell,
    'tabula:money': MoneyCell,
    'tabula:date': DateCell,
    'tabula:boolean': BooleanCell,
    'tabula:badge': BadgeCell,
}

function isAsyncLoader(entry: TableComponentEntry): entry is AsyncComponentLoader {
    if (typeof entry !== 'function' || entry.length !== 0) {
        return false
    }

    return ['props', 'setup', 'render', 'displayName'].every(
        (key) => Reflect.get(entry, key) === undefined,
    )
}

function unwrapComponentEntry(entry: TableComponentEntry): Component {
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
