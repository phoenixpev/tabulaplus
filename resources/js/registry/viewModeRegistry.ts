import { defineAsyncComponent, type Component } from 'vue'
import type { TableComponentEntry } from '../types/components'
import { resolveComponentFromRegistries } from './unwrapComponent'

const warnedMissingViews = new Set<string>()

export const builtInViewModes: Record<string, Component> = {
    'tabula:view-table': defineAsyncComponent(() => import('../components/TableGrid.vue')),
    'tabula:view-list': defineAsyncComponent(() => import('../views/TableListView.vue')),
    'tabula:view-split': defineAsyncComponent(() => import('../views/TableSplitInboxView.vue')),
    'tabula:view-grid': defineAsyncComponent(() => import('../views/TableGridView.vue')),
    'tabula:view-kanban': defineAsyncComponent(() => import('../views/TableKanbanView.vue')),
    'tabula:view-calendar': defineAsyncComponent(() => import('../views/TableCalendarView.vue')),
    'tabula:view-timeline': defineAsyncComponent(() => import('../views/TableTimelineView.vue')),
    'tabula:view-gantt': defineAsyncComponent(() => import('../views/TableGanttView.vue')),
    'tabula:view-map': defineAsyncComponent(() => import('../views/TableMapView.vue')),
    'tabula:view-tree': defineAsyncComponent(() => import('../views/TableTreeGridView.vue')),
    'tabula:view-pivot': defineAsyncComponent(() => import('../views/TablePivotView.vue')),
}

export function resolveRegisteredViewModeComponent(
    componentName: string,
    localViews?: Record<string, TableComponentEntry>,
    globalViews?: Record<string, TableComponentEntry>,
): Component {
    return (
        resolveComponentFromRegistries(componentName, {
            local: localViews,
            global: globalViews,
            builtIn: builtInViewModes,
            fallbackKey: 'tabula:view-table',
            warnedKeys: warnedMissingViews,
            warningMessage: (name) =>
                `[tabula] Unregistered view mode component "${name}", falling back to "tabula:view-table".`,
        }) ?? builtInViewModes['tabula:view-table']!
    )
}
