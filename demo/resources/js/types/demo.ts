import type { PageProps } from '@inertiajs/core'
import type { CountStrategy, TransportMode } from '@tabula/headless'
import type { OrderCategory, OrderStatus } from '@/types/orders'

export interface DemoOrderCells extends Record<string, unknown> {
    order_number: string
    customer_name: string
    status: OrderStatus
    category: OrderCategory
    amount_cents: number
    items_count: number
    is_priority: boolean
    shipped_at: string | null
    ordered_at: string
}

export interface HeadlessOrderCells extends Record<string, unknown> {
    order_number: string
    customer_name: string
    status: OrderStatus
    category: OrderCategory
    items_count: number
    amount_cents: number
    ordered_at: string
}

export interface DemoOrdersShowcaseState {
    pagination_mode: 'offset' | 'simple' | 'cursor'
    count_strategy: CountStrategy
    transport_mode: TransportMode
}

export type DemoPersonaRole = 'admin' | 'manager' | 'viewer' | 'guest'

export interface DemoPersona {
    role: DemoPersonaRole
    name: string
    email: string | null
}

export interface DemoPersonaOption {
    role: DemoPersonaRole
    label: string
    summary: string
}

export type DemoNavStatus = 'live' | 'upcoming'

export interface DemoNavItem {
    key: string
    label: string
    href: string
    milestone: string
    description: string
    status: DemoNavStatus
    active: boolean
}

export interface DemoSharedPageProps extends PageProps {
    appName?: string
    demoPersona?: DemoPersona
    demoNav?: DemoNavItem[]
}

export const DEMO_PERSONA_OPTIONS: DemoPersonaOption[] = [
    { role: 'admin', label: 'Admin', summary: 'Full access' },
    { role: 'manager', label: 'Manager', summary: 'Team ops' },
    { role: 'viewer', label: 'Viewer', summary: 'Read-only' },
    { role: 'guest', label: 'Guest', summary: 'Signed out' },
]

export const DEFAULT_DEMO_NAV: DemoNavItem[] = [
    {
        key: 'orders',
        label: 'Core Orders',
        href: '/demo/orders',
        milestone: 'M1',
        description: 'Query Engine, Pagination & Transports',
        status: 'live',
        active: false,
    },
    {
        key: 'components',
        label: 'Cell Components',
        href: '/demo/components',
        milestone: 'M2',
        description: '24 Built-in Cells & Custom Stepper',
        status: 'upcoming',
        active: false,
    },
    {
        key: 'actions',
        label: 'Actions & Bulk',
        href: '/demo/actions',
        milestone: 'M2',
        description: 'Action Primitives, Cohorts & Precognition',
        status: 'upcoming',
        active: false,
    },
    {
        key: 'views-and-io',
        label: 'Views & I/O',
        href: '/demo/views-and-io',
        milestone: 'M3',
        description: 'Saved Views, Multi-Table & CSV/XLSX',
        status: 'upcoming',
        active: false,
    },
    {
        key: 'details-and-querying',
        label: 'Details & Sub-Tables',
        href: '/demo/details-and-querying',
        milestone: 'M4',
        description: 'Drawers, Scope Chains & Aggregates',
        status: 'upcoming',
        active: false,
    },
    {
        key: 'view-modes',
        label: 'View Modes & UX',
        href: '/demo/view-modes',
        milestone: 'M5',
        description: 'Kanban, Calendar, Maps & Batch Edit',
        status: 'upcoming',
        active: false,
    },
    {
        key: 'extensions',
        label: 'Extensions (v2)',
        href: '/demo/extensions',
        milestone: 'M6',
        description: 'Public Embeds, Caching & Diff Modal',
        status: 'upcoming',
        active: false,
    },
    {
        key: 'headless',
        label: 'Headless Markup',
        href: '/demo/headless',
        milestone: 'M1',
        description: 'Pure @tabula/headless Custom UI',
        status: 'live',
        active: false,
    },
]
