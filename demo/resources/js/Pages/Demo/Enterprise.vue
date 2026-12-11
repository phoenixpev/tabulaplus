<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { computed, inject, onScopeDispose, shallowRef, watch } from 'vue'
import {
    DataTable,
    createDefaultHttpClient,
    formatDate,
    type TabulaEchoChannel,
    type TabulaEchoClient,
    type TableHttpRequest,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
    type UseServerTableOptions,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type {
    DemoCliCommandRef,
    DemoEnterpriseEncoderMode,
    DemoGeneratorExample,
    DemoGuardrailsConfig,
    DemoHookTelemetry,
    DemoObservabilityEvent,
    DemoPersonaRole,
    DemoPolicyMatrixRow,
    DemoPolicyPermissionKey,
    DemoSharedPageProps,
    TabulaCellRecord,
} from '@/types/demo'
import type { AutoColumnsOrdersTableCells, PolicyOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type PolicyCells = TabulaCellRecord<PolicyOrdersTableCells>
type AutoColumnsCells = TabulaCellRecord<AutoColumnsOrdersTableCells>

interface IdempotencyAttemptResult {
    id: string
    kind: 'initial' | 'replay' | 'mismatch'
    status: number
    replayedHeader: string | null
    key: string
    reference: string
    executionId: string | null
    payloadDigest: string | null
    code: string | null
    message: string | null
}

interface EnterpriseBlueprintCard {
    id: string
    badge: string
    title: string
    path: string
    summary: string
    code: string
}

const POLICY_PERMISSION_KEYS: readonly DemoPolicyPermissionKey[] = [
    'viewAny',
    'view',
    'create',
    'update',
    'delete',
    'restore',
    'forceDelete',
    'export',
    'import',
]

const KEYBOARD_SHORTCUTS: readonly { keys: readonly string[]; action: string; scope: string }[] = [
    { keys: ['j', 'ArrowDown'], action: 'Focus next row', scope: 'Grid' },
    { keys: ['k', 'ArrowUp'], action: 'Focus previous row', scope: 'Grid' },
    { keys: ['Space', 'x'], action: 'Toggle focused row selection', scope: 'Selection' },
    { keys: ['Enter'], action: 'Expand or open row details', scope: 'Detail' },
    { keys: ['/'], action: 'Focus table search input', scope: 'Search' },
    { keys: ['Esc'], action: 'Clear active row focus', scope: 'Grid' },
    { keys: ['Cmd/Ctrl', 'K'], action: 'Open command palette', scope: 'Palette' },
]

const DEFAULT_POLICY_MATRIX: readonly DemoPolicyMatrixRow[] = [
    {
        role: 'admin',
        label: 'Admin',
        permissions: {
            viewAny: true,
            view: true,
            create: true,
            update: true,
            delete: true,
            restore: true,
            forceDelete: true,
            export: true,
            import: true,
        },
    },
    {
        role: 'manager',
        label: 'Manager',
        permissions: {
            viewAny: true,
            view: true,
            create: true,
            update: true,
            delete: true,
            restore: true,
            forceDelete: false,
            export: true,
            import: true,
        },
    },
    {
        role: 'viewer',
        label: 'Viewer',
        permissions: {
            viewAny: true,
            view: true,
            create: false,
            update: false,
            delete: false,
            restore: false,
            forceDelete: false,
            export: true,
            import: false,
        },
    },
    {
        role: 'guest',
        label: 'Guest',
        permissions: {
            viewAny: true,
            view: true,
            create: false,
            update: false,
            delete: false,
            restore: false,
            forceDelete: false,
            export: false,
            import: false,
        },
    },
]

const ENTERPRISE_BLUEPRINTS: readonly EnterpriseBlueprintCard[] = [
    {
        id: 'scout-datasource',
        badge: 'DataSource',
        title: 'ScoutDataSource + Bounded Eloquent Hydration',
        path: 'app/Tables/ScoutOrdersTable.php',
        summary:
            'Query Meilisearch/Algolia via Laravel Scout with strict engineFilterable()/engineSortable() allowlists and ordered Eloquent hydration up to 1,000 IDs.',
        code: `public function dataSource(): DataSource
{
    return ScoutDataSource::make(Order::class)
        ->engineFilterable(['status', 'category'])
        ->engineSortable(['ordered_at', 'amount_cents'])
        ->hydrateEloquentUpTo(1000, static fn (): Builder => Order::query()->with(['customer', 'team']));
}`,
    },
    {
        id: 'read-replica',
        badge: 'Database',
        title: 'Read-Replica Connection & X-Tabula-Fresh Fallback',
        path: 'app/Tables/EnterpriseOrdersTable.php',
        summary:
            'Route read queries to a replica connection while forcing write-primary reads immediately after mutations via X-Tabula-Fresh: 1.',
        code: `public function configure(TableConfig $config): void
{
    $config
        ->connection(readConnection: 'pgsql::read', forceWriteAfterMutation: true)
        ->guardrails(static function (TableGuardrails $g): void {
            $g->maxExecutionMs(5000)->maxFilterCount(12)->maxSearchTerms(6)->throttle('120,1');
        });
}`,
    },
    {
        id: 'tabula-plugin',
        badge: 'Frontend',
        title: 'TabulaPlugin Global Registration Options',
        path: 'resources/js/app.ts',
        summary:
            'Register global transports, HTTP clients, custom cells/views, UI themes, map adapters, Echo client, and i18n translators once.',
        code: `app.use(TabulaPlugin, {
    transport: 'tanstack-query',
    httpClient: createDefaultHttpClient(),
    components: { 'demo:priority-rating': PriorityRatingCell },
    views: { 'demo:compact-ledger': CompactLedgerView },
    themes: DEMO_THEME_PRESETS,
    echo: window.Echo,
    t: (key, params) => translateMessage(key, params),
})`,
    },
]

const DEFAULT_GENERATOR_EXAMPLES: readonly DemoGeneratorExample[] = [
    {
        title: 'Generate OrdersTable from live SQLite schema',
        command: 'php artisan tabula:generate orders --with-relations --with-filters --with-actions --dry-run',
        summary:
            'Introspects columns, foreign keys (BelongsTo Team/Customer), enum casts, searchable indexes, and starter filters.',
        generated_snippet: `TextColumn::make('order_number', 'Order Number')->sortable()->searchable(),
TextColumn::make('team.name', 'Team')->sortable(),
TextColumn::make('customer.name', 'Customer')->sortable(),
EnumColumn::make('status', 'Status')->sortable()->component(EnumCell::make()),
MoneyColumn::make('amount_cents', 'Amount')->inCents()->currency('USD')->sortable(),`,
    },
    {
        title: 'Scaffold PlanningTasks table with make:table --table=',
        command: 'php artisan make:table PlanningTasksTable --table=demo_planning_tasks --with-relations --route --page=Planning/Index --dry-run',
        summary:
            'Produces the Table class, Route::table() registration, and Vue 3 <DataTable> Inertia component stub.',
        generated_snippet: `Route::table('/planning-tasks', PlanningTasksTable::class)
    ->name('planning-tasks')
    ->withPage('Planning/Index');`,
    },
]

const props = withDefaults(
    defineProps<{
        policyTable: TableInitialPayload<PolicyCells>
        autoColumnsTable: TableInitialPayload<AutoColumnsCells>
        encoderMode?: DemoEnterpriseEncoderMode | undefined
        guardrailsConfig?: DemoGuardrailsConfig | undefined
        hookTelemetry?: DemoHookTelemetry | undefined
        policyMatrix?: DemoPolicyMatrixRow[] | undefined
        recentEvents?: DemoObservabilityEvent[] | undefined
        cliCommands?: DemoCliCommandRef[] | undefined
        generatorExamples?: DemoGeneratorExample[] | undefined
        transport?: TableTransport<TableRow<PolicyCells>> | undefined
        autoColumnsTransport?: TableTransport<TableRow<AutoColumnsCells>> | undefined
    }>(),
    {
        encoderMode: 'encrypted',
        guardrailsConfig: () => ({
            max_execution_ms: 5000,
            max_filter_count: 12,
            max_search_terms: 6,
            throttle: '120,1',
        }),
        hookTelemetry: () => ({
            hooks_executed: [],
            last_run_at: null,
            last_endpoint: null,
            before_query_filters: 0,
            page_row_count: 0,
            page_total_cents: 0,
            updatable_rows_in_page: 0,
            request_hooks: [],
        }),
        policyMatrix: () => [],
        recentEvents: () => [],
        cliCommands: () => [],
        generatorExamples: () => [],
    },
)

const page = typeof usePage === 'function' ? usePage<DemoSharedPageProps>() : undefined
const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const isSwitchingEncoder = shallowRef(false)
const liveEvents = shallowRef<readonly DemoObservabilityEvent[]>(props.recentEvents)
const isRefreshingEvents = shallowRef(false)
const eventsError = shallowRef<string | null>(null)

const broadcastCount = shallowRef(0)

const idempotencyKey = shallowRef(createIdempotencyKey())
const idempotencyReference = shallowRef('ENT-PING')
const idempotencyNote = shallowRef('Enterprise idempotency check')
const isTestingIdempotency = shallowRef(false)
const idempotencyResults = shallowRef<readonly IdempotencyAttemptResult[]>([])
const idempotencyError = shallowRef<string | null>(null)

const resolvedGeneratorExamples = computed<readonly DemoGeneratorExample[]>(() =>
    props.generatorExamples.length > 0 ? props.generatorExamples : DEFAULT_GENERATOR_EXAMPLES,
)

const copiedBlueprintId = shallowRef<string | null>(null)
const copiedGeneratorKey = shallowRef<string | null>(null)
let copyTimer: ReturnType<typeof setTimeout> | undefined

watch(
    () => props.recentEvents,
    (nextEvents) => {
        liveEvents.value = nextEvents
    },
)

onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
        copyTimer = undefined
    }
})

const activePersonaRole = computed<DemoPersonaRole>(() => {
    const role = page?.props?.demoPersona?.role
    if (role === 'admin' || role === 'manager' || role === 'viewer' || role === 'guest') {
        return role
    }
    return 'guest'
})

const resolvedPolicyMatrix = computed<readonly DemoPolicyMatrixRow[]>(() =>
    props.policyMatrix.length > 0 ? props.policyMatrix : DEFAULT_POLICY_MATRIX,
)

const sampleRowKey = computed(() => props.policyTable.data[0]?._key ?? '—')

const sampleRowLifecycleMeta = computed(() => {
    const rawMeta = props.policyTable.data[0]?.meta?.['lifecycle_hooks']
    if (rawMeta === null || typeof rawMeta !== 'object' || Array.isArray(rawMeta)) {
        return null
    }
    return rawMeta as Record<string, unknown>
})

const formattedPageTotal = computed(() =>
    `$${(props.hookTelemetry.page_total_cents / 100).toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}`,
)

function createIdempotencyKey(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return `ent-${crypto.randomUUID()}`
    }
    return `ent-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 8)}`
}

function rotateIdempotencyKey(): void {
    idempotencyKey.value = createIdempotencyKey()
    idempotencyResults.value = []
    idempotencyError.value = null
}

function extractXsrfToken(): string | null {
    if (typeof document === 'undefined' || typeof document.cookie !== 'string') {
        return null
    }
    for (const cookie of document.cookie.split(';')) {
        const idx = cookie.indexOf('=')
        if (idx === -1) {
            continue
        }
        if (cookie.slice(0, idx).trim() !== 'XSRF-TOKEN') {
            continue
        }
        const value = cookie.slice(idx + 1).trim()
        if (!value) {
            return null
        }
        try {
            return decodeURIComponent(value)
        } catch {
            return value
        }
    }
    return null
}

function appendEncoderQueryParam(url: string, mode: DemoEnterpriseEncoderMode): string {
    if (mode !== 'plain') {
        return url
    }
    const hashIndex = url.indexOf('#')
    const base = hashIndex !== -1 ? url.slice(0, hashIndex) : url
    const hash = hashIndex !== -1 ? url.slice(hashIndex) : ''
    const queryIndex = base.indexOf('?')
    const path = queryIndex !== -1 ? base.slice(0, queryIndex) : base
    const rawQuery = queryIndex !== -1 ? base.slice(queryIndex + 1) : ''

    const params = new URLSearchParams(rawQuery)
    params.set('encoder', 'plain')

    const formatted = params.toString().replace(/%5B/gi, '[').replace(/%5D/gi, ']')
    return `${path}?${formatted}${hash}`
}

const defaultHttpClient = createDefaultHttpClient()

const policyTableOptions: UseServerTableOptions<PolicyCells> = {
    httpClient: {
        async request<TResponse = unknown>(input: TableHttpRequest) {
            const targetUrl = appendEncoderQueryParam(input.url, props.encoderMode)
            const response = await defaultHttpClient.request<TResponse>(
                targetUrl === input.url ? input : { ...input, url: targetUrl },
            )
            void refreshObservability({ silent: true })
            return response
        },
    },
}

type EchoListener = (payload: Record<string, unknown>) => void
const echoListeners = new Map<string, Map<string, Set<EchoListener>>>()

function getChannelListeners(channelName: string, eventName: string): Set<EchoListener> {
    let channelMap = echoListeners.get(channelName)
    if (!channelMap) {
        channelMap = new Map<string, Set<EchoListener>>()
        echoListeners.set(channelName, channelMap)
    }
    let listeners = channelMap.get(eventName)
    if (!listeners) {
        listeners = new Set<EchoListener>()
        channelMap.set(eventName, listeners)
    }
    return listeners
}

function createEchoChannel(channelName: string): TabulaEchoChannel {
    const channel: TabulaEchoChannel = {
        listen(eventName, callback) {
            getChannelListeners(channelName, eventName).add(callback)
            return channel
        },
        stopListening(eventName, callback) {
            const channelMap = echoListeners.get(channelName)
            if (!channelMap) {
                return
            }
            if (callback) {
                channelMap.get(eventName)?.delete(callback)
            } else {
                channelMap.delete(eventName)
            }
        },
    }
    return channel
}

const simulatedEcho: TabulaEchoClient = {
    channel: createEchoChannel,
    private: createEchoChannel,
    leave(channelName) {
        echoListeners.delete(channelName)
    },
}

const autoColumnsTableOptions: UseServerTableOptions<AutoColumnsCells> = {
    echo: simulatedEcho,
    httpClient: {
        async request<TResponse = unknown>(input: TableHttpRequest) {
            const response = await defaultHttpClient.request<TResponse>(input)
            void refreshObservability({ silent: true })
            return response
        },
    },
}

function switchEncoderMode(mode: DemoEnterpriseEncoderMode): void {
    if (isSwitchingEncoder.value || mode === props.encoderMode) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.policyTable.endpoints.get],
    })

    isSwitchingEncoder.value = true
    router.get(
        '/demo/enterprise',
        mode === 'plain' ? { encoder: 'plain' } : {},
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingEncoder.value = false
            },
        },
    )
}

function simulateRealtimeBroadcast(): void {
    const broadcast = props.autoColumnsTable.schema.broadcast
    const channelName = broadcast?.channel ?? 'orders.demo'
    const eventName = broadcast?.events[0] ?? 'OrderUpdated'
    const listeners = echoListeners.get(channelName)?.get(eventName)

    if (!listeners || listeners.size === 0) {
        return
    }

    broadcastCount.value += 1
    const payload: Record<string, unknown> = {
        order_number: props.autoColumnsTable.data[0]?.cells.order_number ?? 'ORD-DEMO',
        sequence: broadcastCount.value,
        simulated_at: new Date().toISOString(),
    }

    for (const listener of listeners) {
        listener(payload)
    }
}

async function refreshObservability(options: { silent?: boolean } = {}): Promise<void> {
    if (typeof fetch !== 'function' || (!options.silent && isRefreshingEvents.value)) {
        return
    }

    if (!options.silent) {
        isRefreshingEvents.value = true
        eventsError.value = null
    }

    try {
        const response = await fetch('/demo/enterprise/observability', {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        })

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`)
        }

        const json = (await response.json()) as { events?: unknown }
        if (Array.isArray(json.events)) {
            liveEvents.value = json.events as DemoObservabilityEvent[]
        }
    } catch (error) {
        if (!options.silent) {
            eventsError.value = error instanceof Error ? error.message : 'Unable to refresh observability feed.'
        }
    } finally {
        if (!options.silent) {
            isRefreshingEvents.value = false
        }
    }
}

async function sendIdempotencyRequest(
    kind: IdempotencyAttemptResult['kind'],
    key: string,
    payload: { reference: string; note: string },
): Promise<IdempotencyAttemptResult> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'Idempotency-Key': key,
    }
    const xsrfToken = extractXsrfToken()
    if (xsrfToken !== null) {
        headers['X-XSRF-TOKEN'] = xsrfToken
    }

    const response = await fetch('/demo/enterprise/idempotency-test', {
        method: 'POST',
        credentials: 'same-origin',
        headers,
        body: JSON.stringify(payload),
    })

    const replayedHeader =
        response.headers.get('Idempotent-Replayed') ??
        response.headers.get('idempotent-replayed') ??
        null

    let body: Record<string, unknown> = {}
    try {
        const parsed = (await response.json()) as unknown
        if (parsed !== null && typeof parsed === 'object' && !Array.isArray(parsed)) {
            body = parsed as Record<string, unknown>
        }
    } catch {
        // Leave body empty if non-JSON response.
    }

    return {
        id: `${kind}-${Date.now()}-${Math.random().toString(36).slice(2, 7)}`,
        kind,
        status: response.status,
        replayedHeader,
        key,
        reference: typeof body['reference'] === 'string' ? body['reference'] : payload.reference,
        executionId: typeof body['execution_id'] === 'string' ? body['execution_id'] : null,
        payloadDigest: typeof body['payload_digest'] === 'string' ? body['payload_digest'] : null,
        code: typeof body['code'] === 'string' ? body['code'] : null,
        message: typeof body['message'] === 'string' ? body['message'] : null,
    }
}

async function runIdempotencyReplayTest(): Promise<void> {
    if (isTestingIdempotency.value) {
        return
    }

    const key = idempotencyKey.value.trim() || createIdempotencyKey()
    idempotencyKey.value = key
    const payload = {
        reference: idempotencyReference.value.trim() || 'ENT-PING',
        note: idempotencyNote.value.trim() || 'Enterprise idempotency check',
    }

    isTestingIdempotency.value = true
    idempotencyError.value = null

    try {
        const first = await sendIdempotencyRequest('initial', key, payload)
        const second = await sendIdempotencyRequest('replay', key, payload)
        idempotencyResults.value = [first, second, ...idempotencyResults.value].slice(0, 6)
    } catch (error) {
        idempotencyError.value =
            error instanceof Error ? error.message : 'Idempotency replay request failed.'
    } finally {
        isTestingIdempotency.value = false
    }
}

async function runIdempotencyMismatchTest(): Promise<void> {
    if (isTestingIdempotency.value) {
        return
    }

    const key = idempotencyKey.value.trim() || createIdempotencyKey()
    idempotencyKey.value = key
    const baseRef = idempotencyReference.value.trim() || 'ENT-PING'
    const baseNote = idempotencyNote.value.trim() || 'Enterprise idempotency check'
    const mutatedPayload = {
        reference: `${baseRef}-MODIFIED`,
        note: `${baseNote} (mismatched payload)`,
    }

    isTestingIdempotency.value = true
    idempotencyError.value = null

    try {
        const mismatch = await sendIdempotencyRequest('mismatch', key, mutatedPayload)
        idempotencyResults.value = [mismatch, ...idempotencyResults.value].slice(0, 6)
    } catch (error) {
        idempotencyError.value =
            error instanceof Error ? error.message : 'Idempotency mismatch request failed.'
    } finally {
        isTestingIdempotency.value = false
    }
}

async function copyBlueprint(card: EnterpriseBlueprintCard): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }
    try {
        await navigator.clipboard.writeText(card.code)
        copiedBlueprintId.value = card.id
        copiedGeneratorKey.value = null
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copiedBlueprintId.value = null
            copyTimer = undefined
        }, 1800)
    } catch {
        // Ignore clipboard denial gracefully.
    }
}

async function copyGeneratorText(key: string, text: string): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }
    try {
        await navigator.clipboard.writeText(text)
        copiedGeneratorKey.value = key
        copiedBlueprintId.value = null
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copiedGeneratorKey.value = null
            copyTimer = undefined
        }, 1800)
    } catch {
        // Ignore clipboard denial gracefully.
    }
}

function getEventBadgeClass(eventType: DemoObservabilityEvent['event_type']): string {
    switch (eventType) {
        case 'TableActionExecuted':
            return 'bg-amber-50 text-amber-800 ring-amber-200/80'
        case 'TableComponentInteracted':
            return 'bg-emerald-50 text-emerald-800 ring-emerald-200/80'
        case 'TableQueryExecuted':
        default:
            return 'bg-indigo-50 text-indigo-800 ring-indigo-200/80'
    }
}

function getSwitchButtonClass(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors disabled:cursor-wait disabled:opacity-60'
    if (active) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }
    return `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="Enterprise & Policy — Tabula Showcase" />

    <section class="space-y-8">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    M9 Enterprise &amp; Security
                </span>
                <span class="text-xs font-medium text-slate-600">
                    OrderPolicy · TableGuardrails · Keyboard Navigation · AutoColumns · Observability · IdempotencyStore · CLI
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Enterprise Security, Policy &amp; Observability
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Role-driven <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">OrderPolicy</code> authorization, encrypted <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">tb1_</code> vs plain row keys, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">TableGuardrails</code>, lifecycle hooks, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">AutoColumns</code> embedded slots, realtime banner simulation, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">IdempotencyStore</code>, live observability events, and Artisan CLI coverage.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.enterprise" />

        <!-- Section 1: PolicyOrdersTable + Matrix + Encoder + Guardrails + Hooks + Keyboard Legend -->
        <section aria-label="Policy-driven orders table and security controls" class="space-y-5">
            <div class="grid grid-cols-1 gap-4 xl:grid-cols-3">
                <!-- Policy Matrix -->
                <div
                    data-testid="policy-matrix"
                    class="xl:col-span-2 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-3">
                        <div>
                            <h2 class="text-sm font-semibold text-slate-900">
                                OrderPolicy Role Matrix (<code class="font-mono text-xs text-indigo-800">usePolicy(OrderPolicy::class)</code>)
                            </h2>
                            <p class="text-xs text-slate-600">
                                Switch personas in the top bar to watch table actions, <code class="font-mono text-slate-800">ToggleCell</code>, export, and import permissions update live.
                            </p>
                        </div>
                        <span
                            class="inline-flex items-center rounded-full bg-indigo-50 px-2.5 py-0.5 font-mono text-[11px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                        >
                            Active role: {{ activePersonaRole }}
                        </span>
                    </div>

                    <div class="overflow-x-auto rounded-lg border border-slate-200">
                        <table class="w-full border-collapse text-start text-xs">
                            <thead class="border-b border-slate-200 bg-slate-50 text-[11px] font-semibold text-slate-600">
                                <tr>
                                    <th scope="col" class="px-3 py-2 text-start">Role</th>
                                    <th
                                        v-for="ability in POLICY_PERMISSION_KEYS"
                                        :key="ability"
                                        scope="col"
                                        class="px-2 py-2 text-center font-mono"
                                    >
                                        {{ ability }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-200">
                                <tr
                                    v-for="row in resolvedPolicyMatrix"
                                    :key="row.role"
                                    :data-policy-role="row.role"
                                    :data-active-role="row.role === activePersonaRole ? 'true' : undefined"
                                    :aria-current="row.role === activePersonaRole ? 'true' : undefined"
                                    :class="
                                        row.role === activePersonaRole
                                            ? 'bg-indigo-50/70 font-medium text-indigo-950'
                                            : 'bg-white text-slate-700'
                                    "
                                >
                                    <th scope="row" class="whitespace-nowrap px-3 py-2 text-start font-semibold">
                                        <span class="inline-flex items-center gap-1.5">
                                            <span>{{ row.label }}</span>
                                            <span
                                                v-if="row.role === activePersonaRole"
                                                class="rounded bg-indigo-600 px-1.5 py-0.5 text-[10px] font-semibold text-white"
                                            >
                                                Active
                                            </span>
                                        </span>
                                    </th>
                                    <td
                                        v-for="ability in POLICY_PERMISSION_KEYS"
                                        :key="ability"
                                        class="px-2 py-2 text-center"
                                    >
                                        <span
                                            class="inline-flex items-center rounded px-1.5 py-0.5 font-mono text-[10px] font-semibold ring-1 ring-inset"
                                            :class="
                                                row.permissions[ability]
                                                    ? 'bg-emerald-50 text-emerald-800 ring-emerald-200/80'
                                                    : 'bg-slate-100 text-slate-600 ring-slate-200'
                                            "
                                        >
                                            {{ row.permissions[ability] ? 'Allow' : 'Deny' }}
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Encoder Switcher & Guardrails -->
                <div class="space-y-4">
                    <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5">
                        <div class="space-y-3">
                            <div>
                                <h2 class="text-sm font-semibold text-slate-900">
                                    Row Key Encoder
                                </h2>
                                <p class="text-xs text-slate-600">
                                    Compare HMAC-SIV <code class="font-mono text-slate-800">tb1_</code> encrypted keys vs plain DB IDs.
                                </p>
                            </div>

                            <div
                                data-testid="encoder-toggle"
                                role="group"
                                aria-label="Row key encoder mode"
                                class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                            >
                                <button
                                    type="button"
                                    data-encoder-mode="encrypted"
                                    :aria-pressed="props.encoderMode === 'encrypted'"
                                    :disabled="isSwitchingEncoder"
                                    :class="getSwitchButtonClass(props.encoderMode === 'encrypted')"
                                    @click="switchEncoderMode('encrypted')"
                                >
                                    Encrypted (tb1_)
                                </button>
                                <button
                                    type="button"
                                    data-encoder-mode="plain"
                                    :aria-pressed="props.encoderMode === 'plain'"
                                    :disabled="isSwitchingEncoder"
                                    :class="getSwitchButtonClass(props.encoderMode === 'plain')"
                                    @click="switchEncoderMode('plain')"
                                >
                                    Plain (ID)
                                </button>
                            </div>

                            <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                                <span class="block text-[11px] font-medium text-slate-600">
                                    First row <code class="font-mono">_key</code> ({{ props.encoderMode }})
                                </span>
                                <code
                                    data-testid="sample-row-key"
                                    class="mt-0.5 block break-all font-mono text-xs font-semibold text-slate-900"
                                >
                                    {{ sampleRowKey }}
                                </code>
                            </div>
                        </div>
                    </div>

                    <div
                        data-testid="guardrails-summary"
                        class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
                    >
                        <h2 class="text-sm font-semibold text-slate-900">
                            TableGuardrails
                        </h2>
                        <dl class="mt-3 grid grid-cols-2 gap-2 text-xs">
                            <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                                <dt class="text-[11px] text-slate-600">maxExecutionMs</dt>
                                <dd class="font-mono font-semibold text-slate-900">
                                    {{ props.guardrailsConfig.max_execution_ms }} ms
                                </dd>
                            </div>
                            <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                                <dt class="text-[11px] text-slate-600">maxFilterCount</dt>
                                <dd class="font-mono font-semibold text-slate-900">
                                    {{ props.guardrailsConfig.max_filter_count }} filters
                                </dd>
                            </div>
                            <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                                <dt class="text-[11px] text-slate-600">maxSearchTerms</dt>
                                <dd class="font-mono font-semibold text-slate-900">
                                    {{ props.guardrailsConfig.max_search_terms }} terms
                                </dd>
                            </div>
                            <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                                <dt class="text-[11px] text-slate-600">throttle</dt>
                                <dd class="font-mono font-semibold text-slate-900">
                                    {{ props.guardrailsConfig.throttle }} (req/min)
                                </dd>
                            </div>
                        </dl>
                    </div>
                </div>
            </div>

            <!-- Hook Telemetry & Keyboard Navigation Legend -->
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                <div
                    data-testid="hook-telemetry"
                    class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="text-sm font-semibold text-slate-900">
                                AbstractTable Lifecycle Hook Telemetry
                            </h2>
                            <p class="text-xs text-slate-600">
                                Executed via <code class="font-mono text-slate-800">beforeQuery()</code>, <code class="font-mono text-slate-800">afterPaginate()</code>, <code class="font-mono text-slate-800">authorizeMany()</code>, and <code class="font-mono text-slate-800">transformRow()</code>.
                            </p>
                        </div>
                        <span
                            v-if="props.hookTelemetry.last_endpoint"
                            class="rounded bg-slate-100 px-2 py-0.5 font-mono text-[11px] font-medium text-slate-700"
                        >
                            endpoint: {{ props.hookTelemetry.last_endpoint }}
                        </span>
                    </div>

                    <div class="mt-3 flex flex-wrap gap-1.5">
                        <span
                            v-for="hook in props.hookTelemetry.hooks_executed"
                            :key="hook"
                            class="rounded-full bg-emerald-50 px-2.5 py-0.5 font-mono text-[11px] font-medium text-emerald-800 ring-1 ring-inset ring-emerald-200"
                        >
                            {{ hook }}
                        </span>
                        <span
                            v-if="props.hookTelemetry.hooks_executed.length === 0"
                            class="text-xs text-slate-500"
                        >
                            No hook telemetry captured yet.
                        </span>
                    </div>

                    <div class="mt-3 grid grid-cols-3 gap-2 text-xs">
                        <div class="rounded-md bg-slate-50 px-2.5 py-1.5">
                            <span class="block text-[11px] text-slate-600">Page Rows</span>
                            <strong class="font-mono text-slate-900">{{ props.hookTelemetry.page_row_count }}</strong>
                        </div>
                        <div class="rounded-md bg-slate-50 px-2.5 py-1.5">
                            <span class="block text-[11px] text-slate-600">Page Total</span>
                            <strong class="font-mono text-slate-900">{{ formattedPageTotal }}</strong>
                        </div>
                        <div class="rounded-md bg-slate-50 px-2.5 py-1.5">
                            <span class="block text-[11px] text-slate-600">Updatable Rows</span>
                            <strong class="font-mono text-slate-900">{{ props.hookTelemetry.updatable_rows_in_page }}</strong>
                        </div>
                    </div>

                    <ul
                        v-if="props.hookTelemetry.request_hooks.length > 0"
                        class="mt-3 space-y-1 border-t border-slate-100 pt-2.5 text-xs text-slate-600"
                    >
                        <li
                            v-for="entry in props.hookTelemetry.request_hooks"
                            :key="entry.hook"
                            class="flex flex-wrap items-baseline gap-2"
                        >
                            <code class="font-mono font-semibold text-indigo-800">{{ entry.hook }}</code>
                            <span>{{ entry.detail }}</span>
                        </li>
                    </ul>

                    <p
                        v-if="sampleRowLifecycleMeta !== null"
                        class="mt-2.5 text-[11px] text-slate-600"
                    >
                        Row <code class="font-mono text-slate-800">meta.lifecycle_hooks.encoder_mode</code>:
                        <code class="font-mono font-semibold text-slate-900">{{ String(sampleRowLifecycleMeta['encoder_mode'] ?? props.encoderMode) }}</code>
                    </p>
                </div>

                <div
                    data-testid="keyboard-legend"
                    class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
                >
                    <div class="space-y-1">
                        <h2 class="text-sm font-semibold text-slate-900">
                            Keyboard Grid Navigation Legend
                        </h2>
                        <p class="text-xs text-slate-600">
                            Enabled via <code class="font-mono text-slate-800">keyboardNavigation(true)</code> and <code class="font-mono text-slate-800">commandPalette(true)</code>. Click inside the table below and try these keys:
                        </p>
                    </div>

                    <ul class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2">
                        <li
                            v-for="shortcut in KEYBOARD_SHORTCUTS"
                            :key="shortcut.action"
                            class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50/70 px-3 py-2 text-xs"
                        >
                            <div class="flex flex-wrap items-center gap-1">
                                <template v-for="(keycap, idx) in shortcut.keys" :key="keycap">
                                    <span v-if="idx > 0" class="text-slate-400">/</span>
                                    <kbd
                                        class="rounded border border-slate-300 bg-white px-1.5 py-0.5 font-mono text-[11px] font-semibold text-slate-800 shadow-2xs"
                                    >
                                        {{ keycap }}
                                    </kbd>
                                </template>
                            </div>
                            <span class="text-end text-slate-700">{{ shortcut.action }}</span>
                        </li>
                    </ul>
                </div>
            </div>

            <DataTable
                :key="props.encoderMode"
                :initial="props.policyTable"
                :transport="props.transport"
                :options="policyTableOptions"
            />
        </section>

        <!-- Section 2: AutoColumnsOrdersTable (variant="embedded", scoped slots, realtime broadcast banner) -->
        <section
            aria-label="Embedded AutoColumns table with scoped slots and realtime banner"
            class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs"
        >
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 bg-slate-50/70 px-4 py-3.5 sm:px-5">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="text-base font-semibold text-slate-900">
                            AutoColumns Embedded Table &amp; Realtime Banner
                        </h2>
                        <span class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80">
                            variant="embedded"
                        </span>
                        <span class="rounded bg-emerald-50 px-2 py-0.5 font-mono text-[11px] font-medium text-emerald-800 ring-1 ring-inset ring-emerald-200/80">
                            withoutExports() + withoutImports()
                        </span>
                    </div>
                    <p class="text-xs text-slate-600">
                        Derives 12 columns automatically from <code class="font-mono text-slate-800">AutoColumns::from(Order::class)</code>, renders custom <code class="font-mono text-slate-800">#toolbar-actions</code>, <code class="font-mono text-slate-800">#header-order_number</code>, and <code class="font-mono text-slate-800">#empty</code> slots, and listens on <code class="font-mono text-slate-800">orders.demo</code> for <code class="font-mono text-slate-800">OrderUpdated</code>.
                    </p>
                </div>

                <span
                    v-if="broadcastCount > 0"
                    role="status"
                    aria-live="polite"
                    class="rounded-full bg-sky-50 px-2.5 py-0.5 font-mono text-[11px] font-medium text-sky-800 ring-1 ring-inset ring-sky-200"
                >
                    Broadcasts simulated: {{ broadcastCount }}
                </span>
            </div>

            <DataTable
                :initial="props.autoColumnsTable"
                :transport="props.autoColumnsTransport"
                :options="autoColumnsTableOptions"
                variant="embedded"
            >
                <template #toolbar-actions="{ headerActions }">
                    <div
                        data-testid="slot-toolbar-actions"
                        class="flex flex-wrap items-center gap-2"
                    >
                        <span
                            class="inline-flex items-center rounded-md bg-slate-100 px-2 py-1 font-mono text-[11px] font-medium text-slate-700"
                        >
                            #toolbar-actions · {{ headerActions.length }} actions
                        </span>
                        <button
                            type="button"
                            data-testid="simulate-realtime-btn"
                            class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-sky-300 bg-sky-50 px-3 py-1 text-xs font-semibold text-sky-900 shadow-2xs transition-colors hover:bg-sky-100"
                            @click="simulateRealtimeBroadcast"
                        >
                            Simulate Realtime Broadcast
                        </button>
                    </div>
                </template>

                <template #header-order_number="{ column, table }">
                    <button
                        type="button"
                        data-testid="slot-header-order-number"
                        class="inline-flex min-h-6 items-center gap-1.5 rounded px-1 text-tabula-text transition-colors hover:text-tabula-accent"
                        @click="column.sortable ? table.toggleSort(column.key, $event.shiftKey) : undefined"
                    >
                        <span>{{ column.label }}</span>
                        <span
                            class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold uppercase tracking-wide text-indigo-800 ring-1 ring-inset ring-indigo-200"
                        >
                            Auto
                        </span>
                    </button>
                </template>

                <template #empty="{ hasActiveFilters, emptyState, clearFilters }">
                    <div
                        data-testid="slot-empty-state"
                        class="mx-auto max-w-md space-y-2 text-center"
                    >
                        <p class="text-sm font-semibold text-slate-900">
                            {{ hasActiveFilters ? emptyState.filtered_heading : emptyState.heading }}
                        </p>
                        <p class="text-xs text-slate-600">
                            {{ hasActiveFilters ? emptyState.filtered_description : emptyState.description }}
                            (Rendered via <code class="font-mono text-slate-800">#empty</code> scoped slot)
                        </p>
                        <div v-if="hasActiveFilters" class="pt-1">
                            <button
                                type="button"
                                data-testid="slot-empty-clear-filters"
                                class="inline-flex min-h-8 items-center rounded-md border border-slate-300 bg-white px-3 py-1 text-xs font-medium text-slate-800 shadow-2xs transition-colors hover:bg-slate-50"
                                @click="clearFilters()"
                            >
                                Clear Filters
                            </button>
                        </div>
                    </div>
                </template>
            </DataTable>
        </section>

        <!-- Section 3: Observability Feed, Idempotency Tester, CLI Commands, Enterprise Blueprints -->
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <!-- Observability Feed -->
            <section
                data-testid="observability-feed"
                aria-label="Live observability events feed"
                class="flex flex-col rounded-xl border border-slate-200 bg-white shadow-xs"
            >
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-4 py-3.5 sm:px-5">
                    <div>
                        <div class="flex items-center gap-2">
                            <h2 class="text-sm font-semibold text-slate-900">
                                Live Observability Event Feed
                            </h2>
                            <span class="rounded-full bg-slate-100 px-2 py-0.5 font-mono text-[11px] font-medium text-slate-700">
                                {{ liveEvents.length }} / 15
                            </span>
                        </div>
                        <p class="text-xs text-slate-600">
                            Listeners for <code class="font-mono text-slate-800">TableQueryExecuted</code>, <code class="font-mono text-slate-800">TableActionExecuted</code>, and <code class="font-mono text-slate-800">TableComponentInteracted</code>.
                        </p>
                    </div>

                    <button
                        type="button"
                        data-testid="refresh-observability-btn"
                        :disabled="isRefreshingEvents"
                        class="inline-flex min-h-8 items-center rounded-md border border-slate-300 bg-white px-3 py-1 text-xs font-medium text-slate-700 shadow-2xs transition-colors hover:bg-slate-50 hover:text-slate-950 disabled:cursor-wait disabled:opacity-60"
                        @click="refreshObservability()"
                    >
                        {{ isRefreshingEvents ? 'Refreshing…' : 'Refresh Feed' }}
                    </button>
                </div>

                <p
                    v-if="eventsError"
                    role="alert"
                    class="border-b border-rose-200 bg-rose-50 px-4 py-2 text-xs text-rose-800 sm:px-5"
                >
                    {{ eventsError }}
                </p>

                <div
                    v-if="liveEvents.length === 0"
                    class="px-4 py-8 text-center text-xs text-slate-600 sm:px-5"
                >
                    No observability events recorded yet. Sort, filter, toggle VIP, or click Refresh Feed.
                </div>

                <ul v-else class="divide-y divide-slate-200">
                    <li
                        v-for="event in liveEvents"
                        :key="event.id"
                        class="space-y-1 px-4 py-3 text-xs sm:px-5"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span
                                    class="rounded px-1.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                                    :class="getEventBadgeClass(event.event_type)"
                                >
                                    {{ event.event_type }}
                                </span>
                                <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-700">
                                    {{ event.table_name }}
                                </code>
                                <span class="text-slate-600">{{ event.actor }}</span>
                            </div>
                            <time
                                :datetime="event.occurred_at"
                                class="font-mono text-[11px] text-slate-500"
                            >
                                {{ formatDate(event.occurred_at, { format: 'datetime' }) }}
                            </time>
                        </div>
                        <p class="text-slate-800">
                            {{ event.summary }}
                        </p>
                    </li>
                </ul>
            </section>

            <!-- IdempotencyStore Tester -->
            <section
                data-testid="idempotency-panel"
                aria-label="IdempotencyStore replay tester"
                class="flex flex-col justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
            >
                <div class="space-y-4">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h2 class="text-sm font-semibold text-slate-900">
                                Idempotency-Key Replay &amp; Mismatch Tester
                            </h2>
                            <p class="text-xs text-slate-600">
                                Exercises <code class="font-mono text-slate-800">IdempotencyStore::execute()</code> on <code class="font-mono text-slate-800">POST /demo/enterprise/idempotency-test</code>.
                            </p>
                        </div>
                        <button
                            type="button"
                            class="inline-flex min-h-7 items-center rounded border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50"
                            @click="rotateIdempotencyKey"
                        >
                            New Key
                        </button>
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div>
                            <label for="ent-idempotency-key" class="block text-[11px] font-medium text-slate-700">
                                Idempotency-Key
                            </label>
                            <input
                                id="ent-idempotency-key"
                                v-model="idempotencyKey"
                                type="text"
                                class="mt-1 min-h-8 w-full rounded-md border border-slate-300 px-2.5 py-1 font-mono text-xs text-slate-900"
                            />
                        </div>
                        <div>
                            <label for="ent-idempotency-ref" class="block text-[11px] font-medium text-slate-700">
                                Reference
                            </label>
                            <input
                                id="ent-idempotency-ref"
                                v-model="idempotencyReference"
                                type="text"
                                class="mt-1 min-h-8 w-full rounded-md border border-slate-300 px-2.5 py-1 font-mono text-xs text-slate-900"
                            />
                        </div>
                        <div>
                            <label for="ent-idempotency-note" class="block text-[11px] font-medium text-slate-700">
                                Note
                            </label>
                            <input
                                id="ent-idempotency-note"
                                v-model="idempotencyNote"
                                type="text"
                                class="mt-1 min-h-8 w-full rounded-md border border-slate-300 px-2.5 py-1 text-xs text-slate-900"
                            />
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            data-testid="run-idempotency-test-btn"
                            :disabled="isTestingIdempotency"
                            class="inline-flex min-h-9 items-center justify-center rounded-md bg-indigo-600 px-3.5 py-1.5 text-xs font-semibold text-white shadow-2xs transition-colors hover:bg-indigo-700 disabled:cursor-wait disabled:opacity-60"
                            @click="runIdempotencyReplayTest"
                        >
                            Run Duplicate Replay Test (2× POST)
                        </button>
                        <button
                            type="button"
                            data-testid="test-idempotency-mismatch-btn"
                            :disabled="isTestingIdempotency"
                            class="inline-flex min-h-9 items-center justify-center rounded-md border border-amber-300 bg-amber-50 px-3.5 py-1.5 text-xs font-semibold text-amber-900 shadow-2xs transition-colors hover:bg-amber-100 disabled:cursor-wait disabled:opacity-60"
                            @click="runIdempotencyMismatchTest"
                        >
                            Test Key Mismatch (422)
                        </button>
                    </div>

                    <p
                        v-if="idempotencyError"
                        role="alert"
                        class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800"
                    >
                        {{ idempotencyError }}
                    </p>

                    <ul
                        v-if="idempotencyResults.length > 0"
                        class="divide-y divide-slate-200 rounded-lg border border-slate-200 bg-slate-50/50"
                    >
                        <li
                            v-for="item in idempotencyResults"
                            :key="item.id"
                            :data-idempotency-kind="item.kind"
                            class="space-y-1 px-3 py-2.5 text-xs"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-semibold text-slate-900">
                                    {{
                                        item.kind === 'initial'
                                            ? 'Initial Request'
                                            : item.kind === 'replay'
                                              ? 'Replay Request'
                                              : 'Payload Mismatch'
                                    }}
                                </span>
                                <div class="flex flex-wrap items-center gap-1.5 font-mono text-[11px]">
                                    <span
                                        class="rounded px-1.5 py-0.5 font-semibold"
                                        :class="
                                            item.status >= 200 && item.status < 300
                                                ? 'bg-emerald-50 text-emerald-800'
                                                : 'bg-rose-50 text-rose-800'
                                        "
                                    >
                                        HTTP {{ item.status }}
                                    </span>
                                    <span
                                        v-if="item.replayedHeader"
                                        class="rounded bg-indigo-50 px-1.5 py-0.5 font-semibold text-indigo-800"
                                    >
                                        Idempotent-Replayed: {{ item.replayedHeader }}
                                    </span>
                                    <span
                                        v-if="item.code"
                                        class="rounded bg-amber-50 px-1.5 py-0.5 font-semibold text-amber-900"
                                    >
                                        {{ item.code }}
                                    </span>
                                </div>
                            </div>
                            <p v-if="item.executionId" class="font-mono text-[11px] text-slate-600">
                                execution_id: {{ item.executionId }} · ref: {{ item.reference }}
                            </p>
                            <p v-else-if="item.message" class="text-[11px] text-rose-800">
                                {{ item.message }}
                            </p>
                        </li>
                    </ul>
                </div>
            </section>
        </div>

        <!-- 17 Artisan CLI Commands -->
        <section
            data-testid="cli-commands-panel"
            aria-label="Tabula Artisan CLI commands reference"
            class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="flex flex-wrap items-center justify-between gap-2 pb-4">
                <div>
                    <h2 class="text-base font-semibold text-slate-900">
                        Artisan CLI Suite
                    </h2>
                    <p class="text-xs text-slate-600">
                        All commands registered in <code class="font-mono text-slate-800">TabulaServiceProvider</code> for scaffolding, schema-to-table generation, type generation, diagnostics, alerts, approval SLA checks, and maintenance.
                    </p>
                </div>
                <span class="rounded-full bg-indigo-50 px-2.5 py-0.5 font-mono text-xs font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200/80">
                    {{ props.cliCommands.length }} commands
                </span>
            </div>

            <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                <article
                    v-for="cmd in props.cliCommands"
                    :key="cmd.command"
                    data-cli-command
                    class="space-y-1.5 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5 text-xs"
                >
                    <div class="flex items-center justify-between gap-2">
                        <code class="font-mono text-xs font-semibold text-indigo-900">
                            {{ cmd.command }}
                        </code>
                        <span class="rounded bg-white px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-slate-700 ring-1 ring-inset ring-slate-200">
                            {{ cmd.category }}
                        </span>
                    </div>
                    <p class="text-slate-600">
                        {{ cmd.description }}
                    </p>
                    <code class="block overflow-x-auto rounded bg-slate-900 px-2.5 py-1.5 font-mono text-[11px] text-slate-100">
                        {{ cmd.signature }}
                    </code>
                </article>
            </div>
        </section>

        <!-- FEAT-10 Schema-to-Table Generator Live Preview -->
        <section
            data-testid="generator-examples-panel"
            aria-label="Artisan schema-to-table generator examples"
            class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="flex flex-wrap items-center justify-between gap-2 pb-4">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200/80">
                            FEAT-10
                        </span>
                        <h2 class="text-base font-semibold text-slate-900">
                            Artisan Schema-to-Table Generator
                        </h2>
                    </div>
                    <p class="text-xs text-slate-600">
                        Introspect live database tables with <code class="font-mono text-slate-800">php artisan tabula:generate</code> or <code class="font-mono text-slate-800">make:table --table=</code> to emit Pint-clean columns, relations, filters, routes, and Vue pages.
                    </p>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                <article
                    v-for="(example, idx) in resolvedGeneratorExamples"
                    :key="example.title"
                    :data-generator-example="idx"
                    class="flex flex-col overflow-hidden rounded-lg border border-slate-200 bg-slate-50/70"
                >
                    <div class="flex items-start justify-between gap-2 border-b border-slate-200 bg-white px-3.5 py-2.5">
                        <div class="min-w-0 space-y-0.5">
                            <h3 class="text-xs font-semibold text-slate-900">
                                {{ example.title }}
                            </h3>
                            <p class="text-[11px] text-slate-600">
                                {{ example.summary }}
                            </p>
                        </div>
                        <button
                            type="button"
                            :data-copy-generator-cmd="idx"
                            class="inline-flex min-h-7 shrink-0 items-center rounded border border-slate-300 bg-white px-2 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-50"
                            @click="copyGeneratorText(`cmd-${idx}`, example.command)"
                        >
                            {{ copiedGeneratorKey === `cmd-${idx}` ? 'Copied CMD' : 'Copy CMD' }}
                        </button>
                    </div>
                    <div class="border-b border-slate-200 bg-slate-900 px-3.5 py-2">
                        <code class="block overflow-x-auto font-mono text-[11px] text-emerald-300">
                            {{ example.command }}
                        </code>
                    </div>
                    <div class="flex items-center justify-between gap-2 bg-slate-100/80 px-3.5 py-1.5 text-[11px] text-slate-600">
                        <span class="font-medium">Generated output preview</span>
                        <button
                            type="button"
                            :data-copy-generator-snippet="idx"
                            class="inline-flex min-h-6 items-center rounded border border-slate-300 bg-white px-2 py-0.5 text-[10px] font-medium text-slate-700 hover:bg-slate-50"
                            @click="copyGeneratorText(`snippet-${idx}`, example.generated_snippet)"
                        >
                            {{ copiedGeneratorKey === `snippet-${idx}` ? 'Copied' : 'Copy Snippet' }}
                        </button>
                    </div>
                    <pre class="mt-auto overflow-x-auto bg-slate-950 p-3.5 font-mono text-[11px] leading-relaxed text-slate-100"><code>{{ example.generated_snippet }}</code></pre>
                </article>
            </div>
        </section>

        <!-- Enterprise Architecture Blueprints -->
        <section
            data-testid="enterprise-blueprints-panel"
            aria-label="ScoutDataSource, Read-Replica, and TabulaPlugin architecture blueprints"
            class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="space-y-1 pb-4">
                <h2 class="text-base font-semibold text-slate-900">
                    Enterprise Architecture Blueprints
                </h2>
                <p class="text-xs text-slate-600">
                    Production integration patterns for <code class="font-mono text-slate-800">ScoutDataSource</code>, read-replica <code class="font-mono text-slate-800">connection()</code> with <code class="font-mono text-slate-800">X-Tabula-Fresh</code>, and global <code class="font-mono text-slate-800">TabulaPlugin</code> options.
                </p>
            </div>

            <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <article
                    v-for="card in ENTERPRISE_BLUEPRINTS"
                    :key="card.id"
                    :data-blueprint-card="card.id"
                    class="flex flex-col overflow-hidden rounded-lg border border-slate-200 bg-slate-50/70"
                >
                    <div class="flex items-start justify-between gap-2 border-b border-slate-200 bg-white px-3.5 py-2.5">
                        <div class="min-w-0 space-y-0.5">
                            <span class="inline-block rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-indigo-800">
                                {{ card.badge }}
                            </span>
                            <h3 class="text-xs font-semibold text-slate-900">
                                {{ card.title }}
                            </h3>
                            <code class="block truncate font-mono text-[11px] text-slate-600">
                                {{ card.path }}
                            </code>
                        </div>
                        <button
                            type="button"
                            :aria-label="`Copy ${card.title} snippet`"
                            class="inline-flex min-h-7 shrink-0 items-center rounded border border-slate-300 bg-white px-2 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-50"
                            @click="copyBlueprint(card)"
                        >
                            {{ copiedBlueprintId === card.id ? 'Copied' : 'Copy' }}
                        </button>
                    </div>
                    <p class="px-3.5 py-2.5 text-xs text-slate-600">
                        {{ card.summary }}
                    </p>
                    <pre class="mt-auto overflow-x-auto bg-slate-950 p-3.5 font-mono text-[11px] leading-relaxed text-slate-100"><code>{{ card.code }}</code></pre>
                </article>
            </div>
        </section>
    </section>
</template>
