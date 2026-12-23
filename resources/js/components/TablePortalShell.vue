<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, shallowRef, useId, useTemplateRef, watch } from 'vue'
import { usePartnerPortal, type PortalTerminationReason } from '../composables/usePartnerPortal'
import { formatDate, translate, translateWithFallback } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type {
    DataTableUiClasses,
    FrontendActionEvent,
    TableComponentEntry,
    UseServerTableOptions,
} from '../types/components'
import type { TransportMode } from '../types/schema'
import type { TableTransport } from '../types/transport'
import type { PortalBootstrapResponse, TableRow } from '../types/wire'
import DataTable from '@tabula/components/DataTable.vue'

const props = withDefaults(
    defineProps<{
        bootstrapUrl: string
        initialBootstrap?: PortalBootstrapResponse<TCells> | null | undefined
        transport?: TableTransport<TableRow<TCells>> | TransportMode | undefined
        components?: Record<string, TableComponentEntry> | undefined
        views?: Record<string, TableComponentEntry> | undefined
        ui?: DataTableUiClasses | undefined
        topScrollbar?: boolean | undefined
        maxHeight?: string | number | null | undefined
    }>(),
    {
        topScrollbar: undefined,
    },
)

const emit = defineEmits<{
    'row-click': [row: TableRow<TCells>, event: MouseEvent]
    action: [event: FrontendActionEvent<TCells>]
    error: [error: Error]
    'session-terminated': [reason: PortalTerminationReason]
}>()

const plugin = useTabulaContext()

const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const shieldIcon = computed(() => resolveIcon('shieldCheck', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))

const portal = usePartnerPortal<TCells>({
    bootstrapUrl: () => props.bootstrapUrl,
    initialBootstrap: props.initialBootstrap,
    pluginTranslator: plugin.t,
    onSessionTerminated: (reason) => emit('session-terminated', reason),
})

const otpCodeId = useId()
const otpErrorId = useId()
const otpCode = shallowRef('')
const otpAnnouncement = shallowRef('')
const awaitingReadyFocus = shallowRef(false)
const otpInputRef = useTemplateRef<HTMLInputElement>('otpInputEl')
const otpSendBtnRef = useTemplateRef<HTMLButtonElement>('otpSendBtnEl')
const otpErrorRef = useTemplateRef<HTMLElement>('otpErrorEl')
const readyHeadingRef = useTemplateRef<HTMLElement>('readyHeadingEl')
const statusHeadingRef = useTemplateRef<HTMLElement>('statusHeadingEl')

const schema = computed(() => portal.tablePayload.value?.schema ?? null)
const tableDir = computed<'ltr' | 'rtl'>(() =>
    schema.value?.dir === 'rtl' ? 'rtl' : 'ltr',
)

const isPortalBusy = computed<boolean>(
    () =>
        portal.status.value === 'loading' ||
        portal.isSendingOtp.value ||
        portal.isVerifyingOtp.value ||
        portal.isSigningOut.value,
)

const portalAriaLabel = computed<string>(
    () =>
        portal.sessionMeta.value?.label ||
        portal.otpMeta.value?.label ||
        translateWithFallback(schema.value, plugin.t, 'portal.region_label', 'Partner portal'),
)

const normalizedOtpCode = computed<string>(() =>
    otpCode.value.replace(/\D+/g, '').slice(0, 6),
)

const canSubmitOtp = computed<boolean>(
    () =>
        !portal.isVerifyingOtp.value &&
        !portal.otpLocked.value &&
        normalizedOtpCode.value.length === 6,
)

const otpSendButtonLabel = computed<string>(() => {
    if (portal.otpCooldownSeconds.value > 0) {
        return translate(schema.value, plugin.t, 'portal.otp_resend_in', {
            seconds: String(portal.otpCooldownSeconds.value),
        })
    }
    if (portal.otpCodeSent.value) {
        return translate(schema.value, plugin.t, 'portal.otp_resend')
    }
    return translate(schema.value, plugin.t, 'portal.otp_send')
})

const dataTableOptions = computed<UseServerTableOptions<TCells>>(() => ({
    httpClient: portal.httpClient,
    syncUrl: false,
}))

const terminalTitleKey = computed<string>(() => {
    switch (portal.status.value) {
        case 'revoked':
            return 'portal.revoked_title'
        case 'expired':
            return 'portal.expired_title'
        case 'not_found':
            return 'portal.not_found_title'
        default:
            return 'errors.generic'
    }
})

const terminalDescription = computed<string>(() => {
    switch (portal.status.value) {
        case 'revoked':
            return translate(schema.value, plugin.t, 'portal.revoked_description')
        case 'expired':
            return translate(schema.value, plugin.t, 'portal.expired_description')
        case 'not_found':
            return translate(schema.value, plugin.t, 'portal.not_found_description')
        default:
            return (
                portal.errorMessage.value ??
                translate(schema.value, plugin.t, 'errors.generic')
            )
    }
})

function formatExpiry(iso: string): string {
    return formatDate(
        iso,
        {
            locale: schema.value?.locale ?? 'en',
            timezone: schema.value?.timezone ?? 'UTC',
            format: 'datetime',
        },
        plugin.formatters,
    )
}

function onOtpInput(event: Event): void {
    const target = event.target as HTMLInputElement | null
    if (!target) {
        return
    }
    const digits = target.value.replace(/\D+/g, '').slice(0, 6)
    otpCode.value = digits
    if (target.value !== digits) {
        target.value = digits
    }
}

async function onRequestOtp(): Promise<void> {
    otpAnnouncement.value = ''
    const sent = await portal.requestOtp()
    if (sent) {
        otpCode.value = ''
        otpAnnouncement.value = translateWithFallback(
            schema.value,
            plugin.t,
            'portal.otp_sent_announcement',
            'Verification code sent to :email.',
            { email: portal.otpMeta.value?.masked_email ?? '' },
        )
        await nextTick()
        otpInputRef.value?.focus()
    }
}

async function onVerifyOtp(): Promise<void> {
    if (!canSubmitOtp.value) {
        return
    }
    const ok = await portal.verifyOtp(normalizedOtpCode.value)
    if (!ok) {
        await nextTick()
        if (portal.otpLocked.value) {
            otpCode.value = ''
            if (otpSendBtnRef.value && !otpSendBtnRef.value.disabled) {
                otpSendBtnRef.value.focus()
            } else {
                otpErrorRef.value?.focus()
            }
        } else if (portal.status.value === 'otp_required') {
            otpInputRef.value?.focus()
        }
    }
}

async function onSignOut(): Promise<void> {
    otpCode.value = ''
    await portal.signOut()
}

async function onRetryBootstrap(): Promise<void> {
    otpCode.value = ''
    await portal.bootstrap()
}

function onTableError(error: Error): void {
    portal.handleTableError(error)
    emit('error', error)
}

watch(
    () => portal.status.value,
    async (nextStatus, prevStatus) => {
        if (nextStatus === prevStatus) {
            return
        }
        if (prevStatus === 'otp_required' && nextStatus === 'loading') {
            awaitingReadyFocus.value = true
            return
        }
        await nextTick()
        if (nextStatus === 'ready' && (prevStatus === 'otp_required' || awaitingReadyFocus.value)) {
            awaitingReadyFocus.value = false
            readyHeadingRef.value?.focus()
            return
        }
        if (nextStatus === 'otp_required') {
            awaitingReadyFocus.value = false
            if (portal.otpCodeSent.value && !portal.otpLocked.value) {
                otpInputRef.value?.focus()
            } else if (otpSendBtnRef.value && !otpSendBtnRef.value.disabled) {
                otpSendBtnRef.value.focus()
            } else {
                otpErrorRef.value?.focus()
            }
            return
        }
        if (
            nextStatus === 'session_expired' ||
            nextStatus === 'signed_out' ||
            nextStatus === 'revoked' ||
            nextStatus === 'expired' ||
            nextStatus === 'not_found' ||
            nextStatus === 'error'
        ) {
            awaitingReadyFocus.value = false
            otpCode.value = ''
            otpAnnouncement.value = ''
            statusHeadingRef.value?.focus()
        }
    },
)
</script>

<template>
    <section
        data-tabula-portal-shell
        :dir="tableDir"
        :aria-label="portalAriaLabel"
        :aria-busy="isPortalBusy ? 'true' : undefined"
        class="w-full text-start text-tabula-text"
        :class="props.ui?.portalShell"
    >
        <div
            v-if="portal.status.value === 'loading'"
            data-tabula-portal-loading
            role="status"
            aria-live="polite"
            class="space-y-4 rounded-tabula border border-tabula-border bg-tabula-surface p-6"
        >
            <p class="text-xs font-medium text-tabula-muted">
                {{ translate(schema, plugin.t, 'portal.loading') }}
            </p>
            <div class="space-y-2.5" aria-hidden="true">
                <div class="h-6 w-48 animate-pulse rounded bg-tabula-surface-subtle motion-reduce:animate-none" />
                <div class="h-9 w-full animate-pulse rounded bg-tabula-surface-subtle motion-reduce:animate-none" />
                <div class="h-8 w-full animate-pulse rounded bg-tabula-surface-subtle motion-reduce:animate-none" />
                <div class="h-8 w-full animate-pulse rounded bg-tabula-surface-subtle motion-reduce:animate-none" />
                <div class="h-8 w-5/6 animate-pulse rounded bg-tabula-surface-subtle motion-reduce:animate-none" />
            </div>
        </div>

        <div
            v-else-if="portal.status.value === 'otp_required' && portal.otpMeta.value"
            data-tabula-portal-otp
            class="mx-auto w-full max-w-md rounded-tabula border border-tabula-border bg-tabula-surface p-6 shadow-sm"
        >
            <p class="sr-only" role="status" aria-live="polite" data-tabula-portal-otp-status>
                {{ otpAnnouncement }}
            </p>
            <div class="flex items-start gap-3">
                <span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-tabula-accent/10 text-tabula-accent">
                    <component :is="shieldIcon" class="h-5 w-5" aria-hidden="true" />
                </span>
                <div class="min-w-0 space-y-1">
                    <h2 class="text-base font-semibold text-tabula-text">
                        {{ translate(schema, plugin.t, 'portal.otp_title') }}
                    </h2>
                    <p class="text-xs font-medium text-tabula-muted">
                        {{ portal.otpMeta.value.label }}
                    </p>
                    <p class="text-xs text-tabula-muted">
                        {{
                            translate(schema, plugin.t, 'portal.otp_description', {
                                email: portal.otpMeta.value.masked_email,
                            })
                        }}
                    </p>
                </div>
            </div>

            <div class="mt-4">
                <button
                    ref="otpSendBtnEl"
                    type="button"
                    data-tabula-portal-otp-send
                    :disabled="portal.isSendingOtp.value || portal.otpCooldownSeconds.value > 0"
                    class="inline-flex min-h-9 w-full items-center justify-center gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle px-3.5 py-2 text-xs font-medium text-tabula-text hover:bg-tabula-border/40 disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onRequestOtp"
                >
                    <span>{{ otpSendButtonLabel }}</span>
                </button>
            </div>

            <form class="mt-4 space-y-3" @submit.prevent="onVerifyOtp">
                <div class="space-y-1.5">
                    <label
                        :for="otpCodeId"
                        class="block text-xs font-medium text-tabula-muted"
                    >
                        {{ translate(schema, plugin.t, 'portal.otp_code_label') }}
                    </label>
                    <input
                        :id="otpCodeId"
                        ref="otpInputEl"
                        :value="otpCode"
                        type="text"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        spellcheck="false"
                        pattern="[0-9]*"
                        data-tabula-portal-otp-input
                        :disabled="portal.isVerifyingOtp.value || portal.otpLocked.value"
                        :aria-invalid="portal.otpError.value ? 'true' : undefined"
                        :aria-describedby="portal.otpError.value ? otpErrorId : undefined"
                        placeholder="000000"
                        class="min-h-10 w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-center font-mono text-lg tracking-[0.35em] text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-60"
                        @input="onOtpInput"
                    />
                </div>

                <div
                    v-if="portal.otpError.value"
                    :id="otpErrorId"
                    ref="otpErrorEl"
                    tabindex="-1"
                    role="alert"
                    data-tabula-portal-otp-error
                    :data-tabula-portal-otp-locked="portal.otpLocked.value ? 'true' : undefined"
                    class="flex items-start gap-2 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-800 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
                >
                    <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    <span>{{ portal.otpError.value }}</span>
                </div>

                <button
                    type="submit"
                    data-tabula-portal-otp-verify
                    :disabled="!canSubmitOtp"
                    class="inline-flex min-h-9 w-full items-center justify-center rounded-md bg-tabula-accent px-4 py-2 text-xs font-medium text-white hover:opacity-90 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:bg-indigo-600 dark:text-white"
                >
                    {{
                        portal.isVerifyingOtp.value
                            ? translate(schema, plugin.t, 'portal.otp_verifying')
                            : translate(schema, plugin.t, 'portal.otp_verify')
                    }}
                </button>
            </form>

            <p class="mt-4 text-center text-[11px] text-tabula-muted">
                {{
                    translate(schema, plugin.t, 'portal.expires_at', {
                        date: formatExpiry(portal.otpMeta.value.expires_at),
                    })
                }}
            </p>
        </div>

        <div
            v-else-if="portal.status.value === 'ready' && portal.tablePayload.value && portal.sessionMeta.value"
            data-tabula-portal-ready
            class="space-y-3"
        >
            <header class="flex flex-wrap items-center justify-between gap-3 rounded-tabula border border-tabula-border bg-tabula-surface px-4 py-3">
                <div class="min-w-0 space-y-0.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2
                            ref="readyHeadingEl"
                            tabindex="-1"
                            class="truncate text-sm font-semibold text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        >
                            {{ portal.sessionMeta.value.label }}
                        </h2>
                        <span
                            v-if="portal.sessionMeta.value.scope_summary"
                            class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium text-tabula-muted"
                        >
                            {{ portal.sessionMeta.value.scope_summary }}
                        </span>
                    </div>
                    <p class="text-[11px] text-tabula-muted">
                        {{
                            translate(schema, plugin.t, 'portal.expires_at', {
                                date: formatExpiry(portal.sessionMeta.value.expires_at),
                            })
                        }}
                    </p>
                </div>

                <button
                    type="button"
                    data-tabula-portal-sign-out
                    :disabled="portal.isSigningOut.value"
                    class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onSignOut"
                >
                    <component :is="lockIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                    <span>{{ translate(schema, plugin.t, 'portal.sign_out') }}</span>
                </button>
            </header>

            <DataTable
                :initial="portal.tablePayload.value"
                :options="dataTableOptions"
                :transport="props.transport ?? 'fetch'"
                :components="props.components"
                :views="props.views"
                :ui="props.ui"
                :top-scrollbar="props.topScrollbar"
                :max-height="props.maxHeight"
                @row-click="(row, event) => emit('row-click', row, event)"
                @action="(event) => emit('action', event)"
                @error="onTableError"
            />
        </div>

        <div
            v-else-if="portal.status.value === 'signed_out'"
            data-tabula-portal-signed-out
            role="status"
            class="mx-auto w-full max-w-md space-y-3 rounded-tabula border border-tabula-border bg-tabula-surface p-6 text-center"
        >
            <div class="mx-auto inline-flex h-10 w-10 items-center justify-center rounded-full bg-tabula-surface-subtle text-tabula-muted">
                <component :is="lockIcon" class="h-5 w-5" aria-hidden="true" />
            </div>
            <h2
                ref="statusHeadingEl"
                tabindex="-1"
                class="text-base font-semibold text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
            >
                {{ translateWithFallback(schema, plugin.t, 'portal.signed_out_title', 'Signed out') }}
            </h2>
            <p class="text-xs text-tabula-muted">
                {{
                    translateWithFallback(
                        schema,
                        plugin.t,
                        'portal.signed_out_description',
                        'You have signed out of this portal. Verify again to continue.',
                    )
                }}
            </p>
            <div class="pt-1">
                <button
                    type="button"
                    data-tabula-portal-reverify
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-4 py-2 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:bg-indigo-600 dark:text-white"
                    @click="onRetryBootstrap"
                >
                    <component :is="refreshIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                    <span>{{ translateWithFallback(schema, plugin.t, 'portal.verify_again', 'Verify again') }}</span>
                </button>
            </div>
        </div>

        <div
            v-else-if="portal.status.value === 'session_expired'"
            data-tabula-portal-session-expired
            role="status"
            class="mx-auto w-full max-w-md space-y-3 rounded-tabula border border-tabula-border bg-tabula-surface p-6 text-center"
        >
            <div class="mx-auto inline-flex h-10 w-10 items-center justify-center rounded-full bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-200">
                <component :is="lockIcon" class="h-5 w-5" aria-hidden="true" />
            </div>
            <h2
                ref="statusHeadingEl"
                tabindex="-1"
                class="text-base font-semibold text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
            >
                {{ translate(schema, plugin.t, 'portal.session_expired_title') }}
            </h2>
            <p class="text-xs text-tabula-muted">
                {{ translate(schema, plugin.t, 'portal.session_expired_description') }}
            </p>
            <div class="pt-1">
                <button
                    type="button"
                    data-tabula-portal-reverify
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-4 py-2 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:bg-indigo-600 dark:text-white"
                    @click="onRetryBootstrap"
                >
                    <component :is="refreshIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                    <span>{{ translateWithFallback(schema, plugin.t, 'portal.verify_again', 'Verify again') }}</span>
                </button>
            </div>
        </div>

        <div
            v-else
            :data-tabula-portal-terminal="portal.status.value"
            role="alert"
            class="mx-auto w-full max-w-md space-y-3 rounded-tabula border border-tabula-border bg-tabula-surface p-6 text-center"
        >
            <div class="mx-auto inline-flex h-10 w-10 items-center justify-center rounded-full bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-200">
                <component :is="alertIcon" class="h-5 w-5" aria-hidden="true" />
            </div>
            <h2
                ref="statusHeadingEl"
                tabindex="-1"
                class="text-base font-semibold text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
            >
                {{ translate(schema, plugin.t, terminalTitleKey) }}
            </h2>
            <p class="text-xs text-tabula-muted">
                {{ terminalDescription }}
            </p>
            <div v-if="portal.status.value === 'error'" class="pt-1">
                <button
                    type="button"
                    data-tabula-portal-retry
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-4 py-2 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onRetryBootstrap"
                >
                    <component :is="refreshIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                    <span>{{ translate(schema, plugin.t, 'errors.retry') }}</span>
                </button>
            </div>
        </div>
    </section>
</template>
