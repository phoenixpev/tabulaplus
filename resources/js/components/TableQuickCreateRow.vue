<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import ActionFieldControl from '@tabula/components/ActionFieldControl.vue'
import {
    computed,
    defineAsyncComponent,
    nextTick,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue'
import { countExtractedQuickCreateFields } from '../composables/useTableAi'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { isActionFieldRequired, isActionFieldVisible } from '../utils/actionFields'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { ActionFieldSchema, QuickCreateSchema } from '../types/schema'
import type { AiQuickCreateFieldStatus } from '../types/wire'

const TableAiQuickCreatePopover = defineAsyncComponent(
    () => import('@tabula/components/TableAiQuickCreatePopover.vue'),
)

const {
    table: tableState,
    config,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    config: QuickCreateSchema
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const plusIcon = computed(() => resolveIcon('plus', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

const aiTriggerRef = useTemplateRef<HTMLButtonElement>('aiTriggerEl')
const submitButtonRef = useTemplateRef<HTMLButtonElement>('submitButtonEl')
const controlRefs = new Map<string, { focus: () => void }>()

const isAiPanelOpen = shallowRef(false)
const undoAnnouncement = shallowRef('')

function setControlRef(fieldName: string, el: unknown): void {
    if (el !== null && typeof el === 'object' && 'focus' in el) {
        controlRefs.set(fieldName, el as { focus: () => void })
    } else {
        controlRefs.delete(fieldName)
    }
}

const canAiPrefill = computed<boolean>(() => tableState.ai.canQuickCreatePrefill.value)
const activeProposal = computed(() => tableState.ai.quickCreateProposal.value)
const filledFieldsMap = computed(() => tableState.ai.quickCreateFilledFields.value)
const missingFields = computed(() => tableState.ai.quickCreateMissingFields.value)

const filledOrReviewCount = computed<number>(() =>
    countExtractedQuickCreateFields(activeProposal.value),
)

const liveAnnouncement = computed<string>(() => {
    const s = tableState.schema.value
    if (undoAnnouncement.value !== '') {
        return undoAnnouncement.value
    }
    if (tableState.ai.quickCreateStatus.value === 'loading') {
        return translate(s, plugin.t, 'ai.quick_create_loading')
    }
    if (activeProposal.value !== null) {
        if (missingFields.value.length > 0) {
            return translate(s, plugin.t, 'ai.quick_create_missing_summary', {
                count: missingFields.value.length,
            })
        }
        return translate(s, plugin.t, 'ai.quick_create_ready_summary', {
            count: filledOrReviewCount.value,
        })
    }
    if (tableState.ai.quickCreateStatus.value === 'error' && tableState.ai.quickCreateError.value) {
        return tableState.ai.quickCreateError.value
    }
    return ''
})

const visibleFields = computed<readonly ActionFieldSchema[]>(() =>
    config.fields.filter((field) =>
        isActionFieldVisible(field, tableState.quickCreateValues.value),
    ),
)

const submitLabel = computed(
    () =>
        config.trigger_label ??
        translate(tableState.schema.value, plugin.t, 'quick_create.submit'),
)

function getFieldHighlightClass(status: AiQuickCreateFieldStatus | undefined): string {
    if (status === 'filled') {
        return 'rounded-md bg-tabula-accent/5 p-1.5 ring-1 ring-tabula-accent/40'
    }
    if (status === 'needs_review') {
        return 'rounded-md bg-amber-50/70 p-1.5 ring-1 ring-amber-400 dark:bg-amber-950/30 dark:ring-amber-600/70'
    }
    if (status === 'missing_required') {
        return 'rounded-md bg-amber-50/40 p-1.5 ring-1 ring-amber-300/70 dark:bg-amber-950/20 dark:ring-amber-700/60'
    }
    return ''
}

function focusRecommendedTarget(): void {
    const highlights = filledFieldsMap.value
    const visible = visibleFields.value

    const firstMissing = visible.find(
        (field) => highlights[field.name]?.status === 'missing_required',
    )
    if (firstMissing) {
        controlRefs.get(firstMissing.name)?.focus()
        return
    }

    const firstNeedsReview = visible.find(
        (field) => highlights[field.name]?.status === 'needs_review',
    )
    if (firstNeedsReview) {
        controlRefs.get(firstNeedsReview.name)?.focus()
        return
    }

    submitButtonRef.value?.focus()
}

watch(canAiPrefill, (enabled) => {
    if (!enabled) {
        isAiPanelOpen.value = false
    }
})

watch(
    () => tableState.ai.quickCreateProposal.value,
    async (nextProposal) => {
        if (nextProposal === null) {
            return
        }
        undoAnnouncement.value = ''
        isAiPanelOpen.value = false
        await nextTick()
        focusRecommendedTarget()
    },
)

function toggleAiPanel(): void {
    undoAnnouncement.value = ''
    isAiPanelOpen.value = !isAiPanelOpen.value
}

function closeAiPanel(): void {
    isAiPanelOpen.value = false
    void nextTick(() => {
        aiTriggerRef.value?.focus()
    })
}

function onUndoAiPrefill(): void {
    tableState.ai.undoQuickCreatePrefill()
    undoAnnouncement.value = translate(tableState.schema.value, plugin.t, 'ai.quick_create_undo')
}

function onDismissAiPrefill(): void {
    undoAnnouncement.value = ''
    tableState.ai.dismissQuickCreatePrefill()
}

function updateFieldValue(fieldName: string, value: unknown): void {
    tableState.quickCreateValues.value = {
        ...tableState.quickCreateValues.value,
        [fieldName]: value,
    }
    tableState.ai.clearQuickCreateFieldHighlight(fieldName)
}

async function onBlur(fieldName: string): Promise<void> {
    await tableState.validateQuickCreateField(fieldName)
}

async function onSubmit(): Promise<void> {
    const ok = await tableState.submitQuickCreate()
    if (ok) {
        await nextTick()
        const firstField = visibleFields.value[0]
        if (firstField) {
            controlRefs.get(firstField.name)?.focus()
        }
    }
}

defineExpose({
    focusRecommendedTarget,
})
</script>

<template>
    <form
        data-tabula-quick-create
        novalidate
        class="border-y border-tabula-border bg-tabula-surface-subtle/70 px-4 py-3 sm:px-5"
        :class="ui?.quickCreate"
        @submit.prevent="onSubmit"
    >
        <p
            v-if="canAiPrefill"
            class="sr-only"
            role="status"
            aria-live="polite"
        >
            {{ liveAnnouncement }}
        </p>

        <TableAiQuickCreatePopover
            v-if="canAiPrefill && isAiPanelOpen"
            :table="tableState"
            :ui="ui"
            @close="closeAiPanel"
        />

        <div
            v-if="canAiPrefill && activeProposal !== null"
            data-tabula-quick-create-ai-banner
            data-tabula-no-print
            class="mb-3 rounded-tabula border border-tabula-border bg-tabula-surface px-3 py-2.5 text-start text-xs shadow-2xs"
            :class="ui?.quickCreateAiBanner"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex min-w-0 flex-1 flex-wrap items-center gap-2">
                    <span class="inline-flex items-center gap-1 font-medium text-tabula-text">
                        <component :is="sparklesIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-accent" />
                        <span>{{ activeProposal.explanation }}</span>
                    </span>
                    <span class="inline-flex shrink-0 items-center rounded-full bg-tabula-accent/15 px-2 py-0.5 text-[11px] font-medium text-tabula-accent">
                        {{
                            translate(tableState.schema.value, plugin.t, 'ai.confidence', {
                                percent: Math.round(activeProposal.confidence * 100),
                            })
                        }}
                    </span>
                    <span
                        v-if="missingFields.length > 0"
                        class="inline-flex shrink-0 items-center rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-medium text-amber-900 dark:bg-amber-900/50 dark:text-amber-200"
                    >
                        {{
                            translate(tableState.schema.value, plugin.t, 'ai.quick_create_missing_summary', {
                                count: missingFields.length,
                            })
                        }}
                    </span>
                    <span
                        v-else
                        class="inline-flex shrink-0 items-center rounded-full bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium text-tabula-muted"
                    >
                        {{
                            translate(tableState.schema.value, plugin.t, 'ai.quick_create_ready_summary', {
                                count: filledOrReviewCount,
                            })
                        }}
                    </span>
                </div>

                <div class="flex items-center gap-1.5">
                    <button
                        v-if="tableState.ai.canUndoQuickCreatePrefill.value"
                        type="button"
                        data-tabula-quick-create-ai-undo
                        class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onUndoAiPrefill"
                    >
                        <component :is="undoIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                        <span>{{ translate(tableState.schema.value, plugin.t, 'ai.quick_create_undo') }}</span>
                    </button>
                    <button
                        type="button"
                        data-tabula-quick-create-ai-dismiss
                        class="inline-flex min-h-8 items-center rounded-md px-2 py-1 text-xs font-medium text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onDismissAiPrefill"
                    >
                        {{ translate(tableState.schema.value, plugin.t, 'ai.dismiss') }}
                    </button>
                </div>
            </div>

            <div
                v-if="activeProposal.dropped_fields.length > 0 || activeProposal.warnings.length > 0"
                class="mt-2 space-y-1 rounded-md border border-amber-300 bg-amber-50/80 px-2.5 py-1.5 text-[11px] text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
            >
                <p v-if="activeProposal.dropped_fields.length > 0" class="font-medium">
                    {{
                        translate(tableState.schema.value, plugin.t, 'ai.dropped_fields_notice', {
                            fields: activeProposal.dropped_fields.join(', '),
                        })
                    }}
                </p>
                <ul v-if="activeProposal.warnings.length > 0" class="list-disc space-y-0.5 ps-4">
                    <li v-for="(warning, idx) in activeProposal.warnings" :key="idx">
                        {{ warning }}
                    </li>
                </ul>
            </div>
        </div>

        <p
            v-if="tableState.quickCreateErrors.value['_form']?.[0]"
            role="alert"
            class="mb-2 text-xs text-tabula-danger"
        >
            {{ tableState.quickCreateErrors.value['_form'][0] }}
        </p>

        <div class="flex flex-wrap items-end gap-3">
            <div
                v-for="field in visibleFields"
                :key="field.name"
                :data-tabula-quick-create-field="field.name"
                :data-tabula-quick-create-ai-filled="
                    filledFieldsMap[field.name]?.status === 'filled' ? field.name : undefined
                "
                :data-tabula-quick-create-ai-needs-review="
                    filledFieldsMap[field.name]?.status === 'needs_review' ? field.name : undefined
                "
                class="flex min-w-36 flex-1 flex-col gap-1 sm:max-w-xs"
                :class="getFieldHighlightClass(filledFieldsMap[field.name]?.status)"
            >
                <div class="flex items-center justify-between gap-1.5">
                    <label
                        :for="`tabula-qc-${tableState.schema.value.name}-${field.name}`"
                        class="text-xs font-medium text-tabula-muted"
                    >
                        <span>{{ field.label }}</span>
                        <span
                            v-if="isActionFieldRequired(field, tableState.quickCreateValues.value)"
                            class="ms-0.5 text-tabula-danger"
                            aria-hidden="true"
                        >*</span>
                    </label>

                    <span
                        v-if="filledFieldsMap[field.name]?.status === 'filled'"
                        :data-tabula-quick-create-ai-badge="field.name"
                        :title="`${Math.round((filledFieldsMap[field.name]?.confidence ?? 0) * 100)}%`"
                        class="inline-flex shrink-0 items-center gap-0.5 rounded-full bg-tabula-accent/15 px-1.5 py-0.5 text-[10px] font-medium text-tabula-accent"
                    >
                        <component :is="sparklesIcon" class="h-2.5 w-2.5" />
                        <span>{{ translate(tableState.schema.value, plugin.t, 'ai.quick_create_filled_badge') }}</span>
                    </span>

                    <span
                        v-else-if="filledFieldsMap[field.name]?.status === 'missing_required'"
                        :data-tabula-quick-create-missing-required="field.name"
                        class="inline-flex shrink-0 items-center rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-900 dark:bg-amber-900/50 dark:text-amber-200"
                    >
                        {{ translate(tableState.schema.value, plugin.t, 'ai.quick_create_missing_badge') }}
                    </span>
                </div>

                <ActionFieldControl
                    :ref="(el) => setControlRef(field.name, el)"
                    :control-id="`tabula-qc-${tableState.schema.value.name}-${field.name}`"
                    :field="field"
                    :values="tableState.quickCreateValues.value"
                    :disabled="tableState.isCreatingRow.value"
                    :error="tableState.quickCreateErrors.value[field.name]?.[0]"
                    variant="quick-create"
                    @update:value="updateFieldValue(field.name, $event)"
                    @blur="onBlur(field.name)"
                />

                <p
                    v-if="filledFieldsMap[field.name]?.normalized_note"
                    class="text-[11px] text-tabula-muted"
                >
                    {{ filledFieldsMap[field.name]?.normalized_note }}
                </p>

                <p
                    v-if="
                        filledFieldsMap[field.name]?.status === 'needs_review' &&
                        filledFieldsMap[field.name]?.warnings[0]
                    "
                    class="flex items-start gap-1 text-[11px] text-amber-800 dark:text-amber-300"
                >
                    <component :is="alertIcon" class="mt-0.5 h-3 w-3 shrink-0" />
                    <span>{{ filledFieldsMap[field.name]?.warnings[0] }}</span>
                </p>
            </div>

            <div class="flex items-center gap-2">
                <button
                    v-if="canAiPrefill"
                    ref="aiTriggerEl"
                    type="button"
                    data-tabula-quick-create-ai-trigger
                    :aria-expanded="isAiPanelOpen"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                    @click="toggleAiPanel"
                >
                    <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'ai.quick_create_trigger') }}</span>
                </button>

                <button
                    ref="submitButtonEl"
                    type="submit"
                    :disabled="tableState.isCreatingRow.value"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white shadow-2xs transition-opacity hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:opacity-60"
                >
                    <component :is="plusIcon" class="h-3.5 w-3.5" />
                    <span>{{ submitLabel }}</span>
                </button>
            </div>
        </div>
    </form>
</template>
