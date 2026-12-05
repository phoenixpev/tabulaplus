<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, useTemplateRef } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { unwrapComponentEntry } from '../registry/componentRegistry'
import type {
    DataTableUiClasses,
    TableComponentEntry,
    UseServerTableReturn,
} from '../types/components'
import type { TableInitialPayload } from '../types/wire'

const EmbeddedDataTable = defineAsyncComponent(() => import('./DataTable.vue'))

const {
    table: tableState,
    components,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    components?: Record<string, TableComponentEntry> | undefined
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const managedDialogRef = useTemplateRef<HTMLElement>('managedDialogEl')

useDialogFocusTrap(
    computed(() => tableState.managedModal.value !== null),
    managedDialogRef,
    () => tableState.closeManagedModal(),
)

const WIDTH_CLASSES: Record<string, string> = {
    md: 'max-w-md',
    lg: 'max-w-lg',
    xl: 'max-w-2xl',
    '2xl': 'max-w-4xl',
}

const widthClass = computed(() => {
    const width = tableState.managedModal.value?.drawerWidth ?? 'lg'
    return WIDTH_CLASSES[width] ?? 'max-w-lg'
})

const customComponent = computed(() => {
    const compName = tableState.managedModal.value?.component
    if (!compName || compName === 'tabula:table-modal') {
        return null
    }
    const entry = components?.[compName] ?? plugin.components[compName]
    return entry ? unwrapComponentEntry(entry) : null
})

function embeddedInitialPayload(): TableInitialPayload | undefined {
    const raw = tableState.managedModal.value?.props['tableInitial']
    if (raw !== null && typeof raw === 'object' && 'contract_version' in raw) {
        return raw as TableInitialPayload
    }
    return undefined
}
</script>

<template>
    <div
        v-if="tableState.managedModal.value !== null"
        data-tabula-managed-modal
        class="fixed inset-0 z-50 flex bg-slate-950/50"
        :class="
            tableState.managedModal.value.presentation === 'slide_over'
                ? 'justify-end'
                : 'items-center justify-center p-4'
        "
        @keydown.escape.prevent.stop="tableState.closeManagedModal()"
    >
        <div
            ref="managedDialogEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-managed-modal-title"
            class="flex w-full flex-col bg-tabula-surface text-tabula-text shadow-xl"
            :class="[
                widthClass,
                tableState.managedModal.value.presentation === 'slide_over'
                    ? 'h-full border-s border-tabula-border'
                    : 'max-h-[90vh] rounded-tabula border border-tabula-border',
                ui?.modal,
            ]"
        >
            <div class="flex items-center justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <h3 id="tabula-managed-modal-title" class="text-base font-semibold">
                    {{ tableState.managedModal.value.action.label }}
                </h3>
                <button
                    type="button"
                    :aria-label="
                        tableState.managedModal.value.presentation === 'slide_over'
                            ? translate(tableState.schema.value, plugin.t, 'accessibility.close_drawer')
                            : translate(tableState.schema.value, plugin.t, 'accessibility.close_modal')
                    "
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="tableState.closeManagedModal()"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <div class="flex-1 overflow-y-auto p-5">
                <div
                    v-if="tableState.managedModal.value.isLoading"
                    role="status"
                    class="py-8 text-center text-xs text-tabula-muted"
                >
                    Loading…
                </div>

                <div
                    v-else-if="tableState.managedModal.value.error !== null"
                    role="alert"
                    class="rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-tabula-danger dark:border-rose-800/60 dark:bg-rose-950/40"
                >
                    {{ tableState.managedModal.value.error }}
                </div>

                <EmbeddedDataTable
                    v-else-if="tableState.managedModal.value.component === 'tabula:table-modal'"
                    :initial="embeddedInitialPayload()"
                    variant="embedded"
                />

                <component
                    :is="customComponent"
                    v-else-if="customComponent !== null"
                    v-bind="tableState.managedModal.value.props"
                    :row="tableState.managedModal.value.row"
                    @close="tableState.closeManagedModal()"
                />

                <div v-else class="text-xs text-tabula-muted">
                    Component "{{ tableState.managedModal.value.component }}" is not registered.
                </div>
            </div>
        </div>
    </div>
</template>
