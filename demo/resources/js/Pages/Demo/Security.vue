<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { computed, inject, shallowRef } from 'vue'
import {
    DataTable,
    createDefaultHttpClient,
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
    DemoEnterpriseEncoderMode,
    DemoGuardrailsConfig,
    DemoHookTelemetry,
    DemoPersonaRole,
    DemoSharedPageProps,
    TabulaCellRecord,
} from '@/types/demo'
import type { PolicyOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type PolicyCells = TabulaCellRecord<PolicyOrdersTableCells>

const PERSONA_CALLOUTS: Record<DemoPersonaRole, string> = {
    admin: 'Admin: full OrderPolicy create, update, bulk_approve, delete, restore, forceDelete & CSV/XLSX export permissions.',
    manager: 'Manager: team-scoped update, bulk_approve, soft-delete, restore & export permissions.',
    viewer: 'Viewer: read-only scope — edits, destructive actions, and privileged exports are server-rejected (403).',
    guest: 'Guest: public read-only showcase — mutations require switching to Manager or Admin above.',
}

const KEYBOARD_SHORTCUTS = [
    { keys: '↑ / ↓', action: 'Move row highlight up or down' },
    { keys: 'Enter / Space', action: 'Open details drawer or toggle row selection' },
    { keys: 'Cmd / Ctrl + K', action: 'Open table Command Palette' },
    { keys: 'Esc', action: 'Close open modal, drawer, or inline edit' },
] as const

const props = defineProps<{
    policyTable: TableInitialPayload<PolicyCells>
    encoderMode?: DemoEnterpriseEncoderMode | undefined
    guardrailsConfig?: DemoGuardrailsConfig | undefined
    hookTelemetry?: DemoHookTelemetry | undefined
    transport?: TableTransport<TableRow<PolicyCells>> | undefined
}>()

const page = usePage<DemoSharedPageProps>()
const isSwitchingEncoder = shallowRef(false)

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const defaultHttpClient = createDefaultHttpClient()

function appendEncoderQueryParam(url: string, encoder: DemoEnterpriseEncoderMode): string {
    if (encoder !== 'plain') {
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
    return `${path}?${params.toString().replace(/%5B/gi, '[').replace(/%5D/gi, ']')}${hash}`
}

const policyTableOptions: UseServerTableOptions<(typeof props.policyTable)['data'][number]['cells']> =
    {
        httpClient: {
            async request<TResponse = unknown>(input: TableHttpRequest) {
                if (input.method !== 'GET') {
                    return defaultHttpClient.request<TResponse>(input)
                }
                return defaultHttpClient.request<TResponse>({
                    ...input,
                    url: appendEncoderQueryParam(input.url, currentEncoderMode.value),
                })
            },
        },
    }
const isRunningIdempotency = shallowRef(false)
const idempotencyStatus = shallowRef<string | null>(null)
const idempotencyDetails = shallowRef<string | null>(null)

const activeRole = computed<DemoPersonaRole>(() => {
    const role = page.props?.demoPersona?.role
    if (role === 'admin' || role === 'manager' || role === 'viewer' || role === 'guest') {
        return role
    }
    return 'guest'
})

const currentEncoderMode = computed<DemoEnterpriseEncoderMode>(
    () => props.encoderMode ?? 'encrypted',
)

const sampleRowKey = computed<string>(() => {
    const first = props.policyTable.data[0]
    return first?._key ?? 'none'
})

function extractXsrfToken(): string | null {
    if (typeof document === 'undefined') {
        return null
    }
    const rawCookie = document.cookie
        .split('; ')
        .find((entry) => entry.startsWith('XSRF-TOKEN='))
    if (!rawCookie) {
        return null
    }
    try {
        return decodeURIComponent(rawCookie.slice('XSRF-TOKEN='.length))
    } catch {
        return null
    }
}

function toggleEncoderMode(): void {
    if (isSwitchingEncoder.value) {
        return
    }
    const nextEncoder: DemoEnterpriseEncoderMode =
        currentEncoderMode.value === 'plain' ? 'encrypted' : 'plain'
    queryClient?.removeQueries({
        queryKey: [props.policyTable.endpoints.get],
    })
    isSwitchingEncoder.value = true
    router.get(
        '/demo/security',
        { encoder: nextEncoder },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingEncoder.value = false
            },
        },
    )
}

async function runIdempotencyCheck(mode: 'replay' | 'mismatch'): Promise<void> {
    if (isRunningIdempotency.value) {
        return
    }

    isRunningIdempotency.value = true
    idempotencyStatus.value = null
    idempotencyDetails.value = null

    const headers: Record<string, string> = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'Idempotency-Key': `demo-idem-${mode}`,
    }
    const xsrf = extractXsrfToken()
    if (xsrf !== null) {
        headers['X-XSRF-TOKEN'] = xsrf
    }

    try {
        const firstRes = await fetch('/demo/security/idempotency-test', {
            method: 'POST',
            credentials: 'same-origin',
            headers,
            body: JSON.stringify({ reference: 'ORD-IDEMP-01', note: 'first request' }),
        })
        const secondPayload =
            mode === 'mismatch'
                ? { reference: 'ORD-IDEMP-02', note: 'mutated payload' }
                : { reference: 'ORD-IDEMP-01', note: 'first request' }

        const secondRes = await fetch('/demo/security/idempotency-test', {
            method: 'POST',
            credentials: 'same-origin',
            headers,
            body: JSON.stringify(secondPayload),
        })

        const firstBody: unknown = await firstRes.json().catch(() => ({}))
        const secondBody: unknown = await secondRes.json().catch(() => ({}))
        const mismatchCode =
            typeof secondBody === 'object' && secondBody !== null && 'code' in secondBody
                ? secondBody.code
                : undefined

        idempotencyStatus.value =
            mode === 'mismatch' && secondRes.status === 422
                ? `Mismatch blocked (HTTP 422: ${String(mismatchCode ?? 'idempotency_key_reused')})`
                : `Replay check HTTP ${firstRes.status} -> ${secondRes.status}`
        idempotencyDetails.value = JSON.stringify({ first: firstBody, second: secondBody }, null, 2)
    } catch {
        idempotencyStatus.value = 'Network request failed while testing idempotency.'
    } finally {
        isRunningIdempotency.value = false
    }
}
</script>

<template>
    <Head title="Policies, Guardrails &amp; Security — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Policies, Guardrails &amp; Security
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Server-enforced <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">OrderPolicy</code> RBAC, HMAC <code class="font-mono text-xs">SignedRowKey</code> encryption, <code class="font-mono text-xs">TableGuardrails</code> budgets, and replay-safe idempotency.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.security" />

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <aside data-testid="security-persona-callout" class="text-xs text-slate-700">
                <span class="mr-1.5 inline-flex items-center rounded-full bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200">
                    {{ activeRole }}
                </span>
                {{ PERSONA_CALLOUTS[activeRole] }}
            </aside>

            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs text-slate-500">
                    Sample <code class="font-mono">_key</code>:
                    <code data-testid="sample-row-key" class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-slate-900">{{ sampleRowKey }}</code>
                </span>
                <button
                    type="button"
                    data-testid="encoder-toggle"
                    :disabled="isSwitchingEncoder"
                    class="inline-flex min-h-8 items-center rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-900 transition-colors hover:bg-indigo-100 disabled:opacity-60"
                    @click="toggleEncoderMode"
                >
                    Key Encoder: {{ currentEncoderMode === 'plain' ? 'Plain ID' : 'Encrypted (HMAC)' }}
                </button>
            </div>
        </div>

        <DataTable
            :key="currentEncoderMode"
            :initial="props.policyTable"
            :options="policyTableOptions"
            :transport="props.transport"
        />

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Guardrails, Idempotency Replay Tester, Keyboard Shortcuts &amp; Hook Telemetry
            </summary>

            <div class="grid grid-cols-1 gap-4 border-t border-slate-200 p-4 sm:p-5 lg:grid-cols-2">
                <section
                    v-if="props.guardrailsConfig"
                    data-testid="guardrails-summary"
                    class="space-y-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5 text-xs"
                >
                    <h2 class="font-semibold text-slate-900">Active TableGuardrails</h2>
                    <dl class="grid grid-cols-2 gap-2">
                        <div>
                            <dt class="text-slate-500">Max Execution</dt>
                            <dd class="font-mono font-semibold text-slate-900">{{ props.guardrailsConfig.max_execution_ms }} ms</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Max Filters</dt>
                            <dd class="font-mono font-semibold text-slate-900">{{ props.guardrailsConfig.max_filter_count }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Max Search Terms</dt>
                            <dd class="font-mono font-semibold text-slate-900">{{ props.guardrailsConfig.max_search_terms }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Throttle</dt>
                            <dd class="font-mono font-semibold text-slate-900">{{ props.guardrailsConfig.throttle }}</dd>
                        </div>
                    </dl>
                </section>

                <section
                    data-testid="keyboard-legend"
                    class="space-y-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5 text-xs"
                >
                    <h2 class="font-semibold text-slate-900">Keyboard Shortcuts &amp; Focus</h2>
                    <ul class="space-y-1.5">
                        <li
                            v-for="item in KEYBOARD_SHORTCUTS"
                            :key="item.keys"
                            class="flex items-center justify-between gap-2"
                        >
                            <span class="text-slate-600">{{ item.action }}</span>
                            <kbd class="rounded border border-slate-300 bg-white px-1.5 py-0.5 font-mono text-[11px] font-medium text-slate-800">{{ item.keys }}</kbd>
                        </li>
                    </ul>
                </section>

                <section
                    data-testid="idempotency-panel"
                    class="space-y-2.5 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5 text-xs"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="font-semibold text-slate-900">IdempotencyStore Verifier</h2>
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                type="button"
                                data-testid="run-idempotency-test-btn"
                                :disabled="isRunningIdempotency"
                                class="rounded border border-indigo-200 bg-indigo-50 px-2.5 py-1 font-medium text-indigo-900 hover:bg-indigo-100 disabled:opacity-60"
                                @click="runIdempotencyCheck('replay')"
                            >
                                Test Safe Replay
                            </button>
                            <button
                                type="button"
                                data-testid="test-idempotency-mismatch-btn"
                                :disabled="isRunningIdempotency"
                                class="rounded border border-amber-200 bg-amber-50 px-2.5 py-1 font-medium text-amber-900 hover:bg-amber-100 disabled:opacity-60"
                                @click="runIdempotencyCheck('mismatch')"
                            >
                                Test Payload Mismatch (422)
                            </button>
                        </div>
                    </div>
                    <p v-if="idempotencyStatus" class="font-semibold text-slate-900">
                        {{ idempotencyStatus }}
                    </p>
                    <pre
                        v-if="idempotencyDetails"
                        class="overflow-x-auto rounded bg-slate-950 p-2.5 font-mono text-[11px] text-slate-100"
                    >{{ idempotencyDetails }}</pre>
                </section>

                <section
                    v-if="props.hookTelemetry"
                    data-testid="hook-telemetry"
                    class="space-y-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5 text-xs"
                >
                    <h2 class="font-semibold text-slate-900">Request Hook Telemetry</h2>
                    <div class="flex flex-wrap gap-1.5">
                        <span
                            v-for="hook in props.hookTelemetry.hooks_executed"
                            :key="hook"
                            class="rounded bg-white px-2 py-0.5 font-mono text-[11px] text-slate-800 ring-1 ring-inset ring-slate-200"
                        >
                            {{ hook }}
                        </span>
                    </div>
                    <p class="font-mono text-[11px] text-slate-600">
                        Page rows: {{ props.hookTelemetry.page_row_count }} · Mutatable: {{ props.hookTelemetry.updatable_rows_in_page }}
                    </p>
                </section>
            </div>
        </details>
    </section>
</template>
