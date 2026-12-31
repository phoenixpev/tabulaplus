<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, onScopeDispose, shallowRef, useId, useTemplateRef, watch } from 'vue'
import { isBreakGlassNoteRequired } from '../composables/useBreakGlassReveal'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { formatNumber, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { escapeSelectorAttr, resolveEffectiveDir } from '../utils/dom'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const uid = useId()
const titleId = `${uid}-break-glass-title`
const warningId = `${uid}-break-glass-warning`
const reasonCodeId = `${uid}-break-glass-reason-code`
const reasonCodeErrorId = `${uid}-break-glass-reason-code-error`
const reasonNoteId = `${uid}-break-glass-reason-note`
const reasonNoteHintId = `${uid}-break-glass-reason-note-hint`
const reasonNoteErrorId = `${uid}-break-glass-reason-note-error`

const dialogRef = useTemplateRef<HTMLElement>('dialogEl')
const reasonCode = shallowRef('')
const reasonNote = shallowRef('')

const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const externalLinkIcon = computed(() => resolveIcon('externalLink', plugin.icons))

const breakGlass = computed(() => props.table.breakGlass)
const pending = computed(() => breakGlass.value.pendingRequest.value)
const schema = computed(() => props.table.schema.value)
const isOpen = computed(() => pending.value !== null)

const isNoteRequired = computed<boolean>(() =>
    pending.value ? isBreakGlassNoteRequired(pending.value.config, reasonCode.value) : false,
)

const reasonCodeError = computed<string | null>(
    () => breakGlass.value.validationErrors.value['reason_code']?.[0] ?? null,
)

const reasonNoteError = computed<string | null>(
    () => breakGlass.value.validationErrors.value['reason_note']?.[0] ?? null,
)

const reasonNoteDescribedBy = computed<string | undefined>(() => {
    const ids: string[] = []
    if ((pending.value?.config.reason_min_length ?? 0) > 0) {
        ids.push(reasonNoteHintId)
    }
    if (reasonNoteError.value !== null) {
        ids.push(reasonNoteErrorId)
    }
    return ids.length > 0 ? ids.join(' ') : undefined
})

const formattedQuotaText = computed<string | null>(() => {
    const quota = breakGlass.value.lastQuota.value
    if (!quota || quota.remaining === null || quota.limit === null) {
        return null
    }
    return translate(schema.value, plugin.t, 'break_glass.quota_remaining', {
        remaining: formatNumber(
            quota.remaining,
            { locale: schema.value.locale, decimals: 0 },
            plugin.formatters,
        ),
        limit: formatNumber(
            quota.limit,
            { locale: schema.value.locale, decimals: 0 },
            plugin.formatters,
        ),
    })
})

function resetLocalForm(): void {
    reasonCode.value = ''
    reasonNote.value = ''
}

function onClose(): void {
    resetLocalForm()
    breakGlass.value.cancelRevealPrompt()
}

useDialogFocusTrap(isOpen, dialogRef, onClose)

watch(
    isOpen,
    (open) => {
        props.table.registerActiveOverlay?.('break-glass-reveal-modal', open)
    },
    { immediate: true },
)

interface BreakGlassRevealTargetContext {
    rowKey: string
    columnKey: string
    hadRevealAuditId: string | null
    cellEl: HTMLElement | null
    tableEl: HTMLElement | null
}

let disposed = false
let lastTableEl: HTMLElement | null = null
let activeTargetContext: BreakGlassRevealTargetContext | null = null

function findRevealedHideButton(target: {
    rowKey: string
    columnKey: string
    cellEl: HTMLElement | null
    tableEl: HTMLElement | null
}): HTMLElement | null {
    if (target.cellEl && target.cellEl.isConnected) {
        const direct = target.cellEl.querySelector<HTMLElement>('[data-tabula-break-glass-hide]')
        if (direct) {
            return direct
        }
    }
    const selector = `[data-tabula-break-glass-row="${escapeSelectorAttr(target.rowKey)}"][data-tabula-break-glass-col="${escapeSelectorAttr(target.columnKey)}"] [data-tabula-break-glass-hide]`
    if (target.tableEl && target.tableEl.isConnected) {
        const scoped = target.tableEl.querySelector<HTMLElement>(selector)
        if (scoped) {
            return scoped
        }
    }
    if (typeof document !== 'undefined') {
        return document.querySelector<HTMLElement>(selector)
    }
    return null
}

async function focusRevealedHideButton(target: {
    rowKey: string
    columnKey: string
    cellEl: HTMLElement | null
    tableEl: HTMLElement | null
}): Promise<void> {
    await nextTick()
    if (disposed || isOpen.value) {
        return
    }
    const hideBtn = findRevealedHideButton(target)
    if (hideBtn && hideBtn.isConnected) {
        hideBtn.focus()
    }
}

watch(
    dialogRef,
    (el) => {
        if (el) {
            lastTableEl = el.closest<HTMLElement>('[data-tabula-table]')
        }
    },
    { immediate: true, flush: 'post' },
)

watch(
    () => pending.value,
    (nextPending, prevPending) => {
        resetLocalForm()
        if (nextPending !== null) {
            activeTargetContext = {
                rowKey: nextPending.rowKey,
                columnKey: nextPending.columnKey,
                hadRevealAuditId:
                    breakGlass.value.getReveal(nextPending.rowKey, nextPending.columnKey)?.auditId ??
                    null,
                cellEl:
                    nextPending.triggerEl?.closest<HTMLElement>('[data-tabula-break-glass-cell]') ??
                    null,
                tableEl:
                    nextPending.triggerEl?.closest<HTMLElement>('[data-tabula-table]') ??
                    lastTableEl,
            }
            return
        }

        if (prevPending !== null && prevPending !== undefined) {
            const ctx = activeTargetContext
            activeTargetContext = null
            const currentReveal = breakGlass.value.getReveal(
                prevPending.rowKey,
                prevPending.columnKey,
            )
            if (ctx && currentReveal !== null && currentReveal.auditId !== ctx.hadRevealAuditId) {
                const tableEl =
                    ctx.tableEl ??
                    lastTableEl ??
                    dialogRef.value?.closest<HTMLElement>('[data-tabula-table]') ??
                    null
                void focusRevealedHideButton({
                    rowKey: prevPending.rowKey,
                    columnKey: prevPending.columnKey,
                    cellEl: ctx.cellEl,
                    tableEl,
                })
            }
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    disposed = true
    activeTargetContext = null
    lastTableEl = null
    resetLocalForm()
    props.table.registerActiveOverlay?.('break-glass-reveal-modal', false)
})

function buildSubmitInput() {
    const current = pending.value
    if (!current) {
        return {}
    }
    return {
        reasonCode: reasonCode.value !== '' ? reasonCode.value : null,
        reasonNote: current.config.allow_custom_note
            ? reasonNote.value !== ''
                ? reasonNote.value
                : null
            : null,
    }
}

async function onReasonCodeBlur(): Promise<void> {
    if (!pending.value || schema.value.capabilities.precognition !== true) {
        return
    }
    await breakGlass.value.validateReveal({
        ...buildSubmitInput(),
        validateOnly: ['reason_code'],
    })
}

async function onReasonNoteBlur(): Promise<void> {
    if (!pending.value || schema.value.capabilities.precognition !== true) {
        return
    }
    await breakGlass.value.validateReveal({
        ...buildSubmitInput(),
        validateOnly: ['reason_note'],
    })
}

async function onSubmit(): Promise<void> {
    if (!pending.value || breakGlass.value.isSubmitting.value) {
        return
    }
    const revealed = await breakGlass.value.submitReveal(buildSubmitInput())
    if (revealed !== null) {
        resetLocalForm()
    }
}
</script>

<template>
    <div
        v-if="pending !== null"
        data-tabula-break-glass-modal
        data-tabula-no-print
        :dir="resolveEffectiveDir(schema.dir)"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4 print:hidden"
        @click.self="onClose"
        @keydown.escape.prevent.stop="onClose"
    >
        <div
            ref="dialogEl"
            role="dialog"
            aria-modal="true"
            :aria-labelledby="titleId"
            :aria-describedby="warningId"
            class="max-h-[90vh] w-full max-w-md overflow-y-auto overscroll-contain rounded-tabula border border-tabula-border bg-tabula-surface p-5 text-start text-tabula-text shadow-xl"
            :class="[ui?.modal, ui?.breakGlassModal]"
        >
            <div class="flex items-start justify-between gap-3">
                <div class="flex items-start gap-2.5">
                    <span
                        class="mt-0.5 inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-amber-100 text-amber-800 dark:bg-amber-950/70 dark:text-amber-300"
                    >
                        <component :is="lockIcon" class="h-4 w-4" aria-hidden="true" />
                    </span>
                    <div class="min-w-0">
                        <h3 :id="titleId" class="text-base font-semibold text-tabula-text">
                            {{ translate(schema, plugin.t, 'break_glass.title') }}
                        </h3>
                        <p class="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-tabula-muted">
                            <span class="font-medium text-tabula-text">{{ pending.columnLabel }}</span>
                            <code
                                v-if="pending.maskedValue"
                                class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 font-mono text-[11px] text-tabula-muted"
                            >
                                {{ pending.maskedValue }}
                            </code>
                        </p>
                    </div>
                </div>

                <button
                    type="button"
                    data-tabula-break-glass-close
                    :aria-label="translate(schema, plugin.t, 'accessibility.close_modal')"
                    class="inline-flex min-h-7 min-w-7 shrink-0 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onClose"
                >
                    <component :is="closeIcon" class="h-4 w-4" aria-hidden="true" />
                </button>
            </div>

            <div
                :id="warningId"
                data-tabula-break-glass-warning
                class="mt-4 space-y-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-xs text-amber-950 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-100"
            >
                <div class="flex items-start gap-2">
                    <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                    <div class="space-y-1">
                        <p class="font-medium">
                            {{ translate(schema, plugin.t, 'break_glass.warning_banner') }}
                        </p>
                        <p class="text-[11px] opacity-90">
                            {{
                                translate(schema, plugin.t, 'break_glass.audit_notice', {
                                    column: pending.columnLabel,
                                    seconds: pending.config.ttl_seconds,
                                })
                            }}
                        </p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2 pt-1">
                    <span
                        data-tabula-break-glass-ttl-badge
                        class="inline-flex items-center gap-1 rounded border border-amber-300 bg-white/80 px-2 py-0.5 text-[11px] font-medium text-amber-900 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-100"
                    >
                        <component :is="clockIcon" class="h-3 w-3 shrink-0" aria-hidden="true" />
                        <span>
                            {{
                                translate(schema, plugin.t, 'break_glass.ttl_notice', {
                                    seconds: pending.config.ttl_seconds,
                                })
                            }}
                        </span>
                    </span>

                    <span
                        v-if="formattedQuotaText"
                        data-tabula-break-glass-quota-badge
                        class="inline-flex items-center rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text tabular-nums"
                    >
                        {{ formattedQuotaText }}
                    </span>
                </div>
            </div>

            <div
                v-if="breakGlass.stepUpRequired.value"
                role="alert"
                data-tabula-break-glass-step-up
                class="mt-3 space-y-2 rounded-md border border-amber-400 bg-amber-50 p-3 text-xs text-amber-950 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-100"
            >
                <p class="font-medium">
                    {{
                        breakGlass.submitError.value ??
                        translate(schema, plugin.t, 'break_glass.step_up_notice')
                    }}
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <a
                        v-if="breakGlass.reauthUrl.value !== null"
                        :href="breakGlass.reauthUrl.value"
                        target="_blank"
                        rel="noopener noreferrer"
                        data-tabula-break-glass-reauth-link
                        class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-amber-500 bg-white px-2.5 py-1 text-xs font-medium text-amber-950 hover:bg-amber-100 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-amber-600 dark:bg-amber-900/60 dark:text-amber-50 dark:hover:bg-amber-900"
                    >
                        <component :is="externalLinkIcon" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                        <span>{{ translate(schema, plugin.t, 'break_glass.step_up_cta') }}</span>
                    </a>
                    <button
                        type="button"
                        data-tabula-break-glass-step-up-retry
                        :disabled="breakGlass.isSubmitting.value"
                        class="inline-flex min-h-8 items-center rounded-md bg-tabula-accent px-2.5 py-1 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-60 dark:bg-indigo-600 dark:text-white"
                        @click="onSubmit"
                    >
                        {{ translate(schema, plugin.t, 'break_glass.step_up_retry') }}
                    </button>
                </div>
            </div>

            <p
                v-else-if="breakGlass.submitError.value !== null"
                role="alert"
                data-tabula-break-glass-error
                class="mt-3 rounded-md bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:bg-rose-950/40"
            >
                {{ breakGlass.submitError.value }}
            </p>

            <form novalidate class="mt-4 space-y-3" @submit.prevent="onSubmit">
                <div v-if="pending.config.reason_codes.length > 0" class="flex flex-col gap-1.5">
                    <label :for="reasonCodeId" class="text-xs font-medium text-tabula-text">
                        <span>{{ translate(schema, plugin.t, 'break_glass.reason_code_label') }}</span>
                        <span class="ms-0.5 text-tabula-danger" aria-hidden="true">*</span>
                    </label>
                    <select
                        :id="reasonCodeId"
                        v-model="reasonCode"
                        data-tabula-break-glass-reason-code
                        required
                        aria-required="true"
                        :aria-invalid="reasonCodeError !== null ? 'true' : undefined"
                        :aria-describedby="reasonCodeError !== null ? reasonCodeErrorId : undefined"
                        class="min-h-9 w-full rounded-md border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="reasonCodeError !== null ? 'border-tabula-danger' : 'border-tabula-border'"
                        @blur="onReasonCodeBlur"
                    >
                        <option value="">
                            {{ translate(schema, plugin.t, 'break_glass.reason_code_placeholder') }}
                        </option>
                        <option
                            v-for="preset in pending.config.reason_codes"
                            :key="preset.code"
                            :value="preset.code"
                        >
                            {{ preset.label }}
                        </option>
                    </select>
                    <p
                        v-if="reasonCodeError !== null"
                        :id="reasonCodeErrorId"
                        data-tabula-break-glass-reason-code-error
                        role="alert"
                        class="text-xs text-tabula-danger"
                    >
                        {{ reasonCodeError }}
                    </p>
                </div>

                <div v-if="pending.config.allow_custom_note" class="flex flex-col gap-1.5">
                    <label :for="reasonNoteId" class="text-xs font-medium text-tabula-text">
                        <span>{{ translate(schema, plugin.t, 'break_glass.reason_note_label') }}</span>
                        <span
                            v-if="isNoteRequired"
                            class="ms-0.5 text-tabula-danger"
                            aria-hidden="true"
                        >*</span>
                    </label>
                    <textarea
                        :id="reasonNoteId"
                        v-model="reasonNote"
                        data-tabula-break-glass-reason-note
                        rows="3"
                        :maxlength="pending.config.reason_max_length > 0 ? pending.config.reason_max_length : undefined"
                        :placeholder="translate(schema, plugin.t, 'break_glass.reason_note_placeholder')"
                        :required="isNoteRequired"
                        :aria-required="isNoteRequired ? 'true' : undefined"
                        :aria-invalid="reasonNoteError !== null ? 'true' : undefined"
                        :aria-describedby="reasonNoteDescribedBy"
                        class="w-full rounded-md border bg-tabula-surface px-3 py-2 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="reasonNoteError !== null ? 'border-tabula-danger' : 'border-tabula-border'"
                        @blur="onReasonNoteBlur"
                    />
                    <div class="flex items-center justify-between gap-2 text-[11px] text-tabula-muted">
                        <span v-if="pending.config.reason_min_length > 0" :id="reasonNoteHintId">
                            {{
                                translate(schema, plugin.t, 'break_glass.reason_min_hint', {
                                    min: pending.config.reason_min_length,
                                })
                            }}
                        </span>
                        <span v-else />
                        <span v-if="pending.config.reason_max_length > 0" class="ms-auto tabular-nums">
                            {{ reasonNote.length }} / {{ pending.config.reason_max_length }}
                        </span>
                    </div>
                    <p
                        v-if="reasonNoteError !== null"
                        :id="reasonNoteErrorId"
                        data-tabula-break-glass-reason-note-error
                        role="alert"
                        class="text-xs text-tabula-danger"
                    >
                        {{ reasonNoteError }}
                    </p>
                </div>

                <div class="flex items-center justify-end gap-2 border-t border-tabula-border pt-3">
                    <button
                        type="button"
                        data-tabula-break-glass-cancel
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onClose"
                    >
                        {{ translate(schema, plugin.t, 'break_glass.cancel') }}
                    </button>

                    <button
                        type="submit"
                        data-tabula-break-glass-submit
                        :disabled="breakGlass.isSubmitting.value"
                        class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:opacity-60 dark:bg-indigo-600 dark:text-white"
                    >
                        {{
                            breakGlass.isSubmitting.value
                                ? translate(schema, plugin.t, 'break_glass.submitting')
                                : translate(schema, plugin.t, 'break_glass.submit', {
                                      seconds: pending.config.ttl_seconds,
                                  })
                        }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>
