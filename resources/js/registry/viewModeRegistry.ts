import { defineAsyncComponent, type Component } from 'vue'
import type { TableComponentEntry } from '../types/components'
import { unwrapComponentEntry } from './componentRegistry'

const warnedMissingViews = new Set<string>()

export const builtInViewModes: Record<string, Component> = {
    'tabula:view-table': defineAsyncComponent(() => import('../components/TableGrid.vue')),
    'tabula:view-list': defineAsyncComponent(() => import('../views/TableListView.vue')),
    'tabula:view-split': defineAsyncComponent(() => import('../views/TableSplitInboxView.vue')),
    'tabula:view-grid': defineAsyncComponent(() => import('../views/TableGridView.vue')),
    'tabula:view-kanban': defineAsyncComponent(() => import('../views/TableKanbanView.vue')),
    'tabula:view-calendar': defineAsyncComponent(() => import('../views/TableCalendarView.vue')),
    'tabula:view-timeline': defineAsyncComponent(() => import('../views/TableTimelineView.vue')),
    'tabula:view-map': defineAsyncComponent(() => import('../views/TableMapView.vue')),
}

export function resolveRegisteredViewModeComponent(
    componentName: string,
    localViews?: Record<string, TableComponentEntry>,
    globalViews?: Record<string, TableComponentEntry>,
): Component {
    const localMatch = localViews?.[componentName]
    if (localMatch) {
        return unwrapComponentEntry(localMatch)
    }

    const globalMatch = globalViews?.[componentName]
    if (globalMatch) {
        return unwrapComponentEntry(globalMatch)
    }

    const builtInMatch = builtInViewModes[componentName]
    if (builtInMatch) {
        return builtInMatch
    }

    if (
        typeof console !== 'undefined' &&
        typeof console.warn === 'function' &&
        !warnedMissingViews.has(componentName)
    ) {
        warnedMissingViews.add(componentName)
        console.warn(
            `[tabula] Unregistered view mode component "${componentName}", falling back to "tabula:view-table".`,
        )
    }

    return builtInViewModes['tabula:view-table']!
}
