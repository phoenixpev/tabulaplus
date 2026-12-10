<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, shallowRef, useTemplateRef } from 'vue'
import { useOutsideDismiss } from '../composables/useOutsideDismiss'
import { formatDate, formatNumber, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { TableFrozenSnapshotsSchema } from '../types/schema'
import { handleMenuKeydown, handleMenuTriggerKeydown } from '../utils/menuKeyboard'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    'open-sign-off': [snapshotId: string]
    'open-diff': []
}>()

const plugin = useTabulaContext()

const archiveIcon = computed(() => resolveIcon('archive', plugin.icons))
const shieldCheckIcon = computed(() => resolveIcon('shieldCheck', plugin.icons))
const alertCircleIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const exportIcon = computed(() => resolveIcon('arrowDownTray', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const scaleIcon = computed(() => resolveIcon('scale', plugin.icons))
const clearIcon = computed(() => resolveIcon('x', plugin.icons))

const isExportMenuOpen = shallowRef(false)
const exportMenuRootRef = useTemplateRef<HTMLElement>('exportMenuRootEl')

const frozenSnapshots = computed(() => props.table.frozenSnapshots)
const snapshot = computed(() => frozenSnapshots.value?.activeSnapshot.value ?? null)
const integrity = computed(() => frozenSnapshots.value?.activeIntegrity.value ?? null)
const frozenConfig = computed<TableFrozenSnapshotsSchema | null | undefined>(
    () => props.table.schema.value.frozen_snapshots,
)
const isArchiveVisible = computed<boolean>(
    () => frozenSnapshots.value?.isArchiveMode.value === true && snapshot.value !== null,
)

useOutsideDismiss(isExportMenuOpen, {
    isInside: (target) =>
        target instanceof Node && Boolean(exportMenuRootRef.value?.contains(target)),
    onDismiss: () => {
        isExportMenuOpen.value = false
    },
    onActiveChange: (active) => {
        props.table.registerActiveOverlay('frozen-export-menu', active)
    },
})

const formattedFrozenAt = computed<string>(() => {
    const raw = snapshot.value?.frozen_at
    if (!raw) {
        return ''
    }
    const formatted = formatDate(
        raw,
        {
            locale: props.table.schema.value.locale || 'en',
            timezone: 'UTC',
            format: 'datetime',
        },
        plugin.formatters,
    )
    return formatted === raw ? raw : `${formatted} UTC`
})

const formattedRowCount = computed<string>(() => {
    const count = snapshot.value?.row_count
    if (count === undefined) {
        return '0'
    }
    return formatNumber(
        count,
        { locale: props.table.schema.value.locale || 'en', decimals: 0 },
        plugin.formatters,
    )
})

const integrityStatus = computed<'verified' | 'tampered' | 'unverifiable'>(
    () => integrity.value?.status ?? 'unverifiable',
)

const isVerified = computed<boolean>(() => integrityStatus.value === 'verified')

const integrityTooltip = computed<string | undefined>(() => {
    const current = snapshot.value
    if (!current) {
        return undefined
    }
    const parts: string[] = []
    if (current.content_hash) {
        parts.push(`SHA-256: ${current.content_hash.slice(0, 16)}...`)
    }
    if (current.signing_key_id) {
        parts.push(`Key: ${current.signing_key_id}`)
    }
    if (current.signature_fingerprint) {
        parts.push(`Sig: ${current.signature_fingerprint.slice(0, 12)}`)
    }
    return parts.length > 0 ? parts.join(' | ') : undefined
})

const integrityLabel = computed<string>(() =>
    translate(props.table.schema.value, plugin.t, `frozen_snapshots.integrity.${integrityStatus.value}`),
)

const lockLabel = computed<string | null>(() => {
    const current = snapshot.value
    if (!current || !current.is_locked) {
        return null
    }
    if (current.is_permanently_locked) {
        return translate(
            props.table.schema.value,
            plugin.t,
            'frozen_snapshots.permanently_locked',
        )
    }
    if (current.locked_until) {
        const formatted = formatDate(
            current.locked_until,
            { locale: props.table.schema.value.locale || 'en', timezone: 'UTC', format: 'date' },
            plugin.formatters,
        )
        return translate(props.table.schema.value, plugin.t, 'frozen_snapshots.locked_until', {
            date: formatted,
        })
    }
    return translate(props.table.schema.value, plugin.t, 'frozen_snapshots.delete_locked_tooltip')
})

const exportFormats = computed<readonly string[]>(() => {
    const configured = frozenConfig.value?.export_formats
    return configured && configured.length > 0 ? configured : ['csv', 'xlsx']
})

const canExport = computed<boolean>(() => frozenConfig.value?.can_export !== false)
const canDiffLive = computed<boolean>(() => frozenConfig.value?.can_diff_live === true)
const isSignOffDisabled = computed<boolean>(() => {
    const current = snapshot.value
    if (!current) {
        return true
    }
    return (
        !current.can_sign_off ||
        frozenConfig.value?.can_sign_off === false ||
        !isVerified.value
    )
})

function onToggleExportMenu(): void {
    if (!isVerified.value || frozenSnapshots.value?.isExporting.value) {
        return
    }
    if (exportFormats.value.length === 1 && exportFormats.value[0]) {
        void onSelectExportFormat(exportFormats.value[0])
        return
    }
    isExportMenuOpen.value = !isExportMenuOpen.value
}

function onExportTriggerKeydown(event: KeyboardEvent): void {
    if (
        exportFormats.value.length <= 1 ||
        !isVerified.value ||
        frozenSnapshots.value?.isExporting.value
    ) {
        return
    }
    void handleMenuTriggerKeydown(event, {
        isOpen: isExportMenuOpen.value,
        open: () => {
            isExportMenuOpen.value = true
        },
        close: () => {
            isExportMenuOpen.value = false
        },
        waitForRender: nextTick,
        menuSelector: '[data-tabula-frozen-export-menu]',
        stopPropagationOnNav: true,
    })
}

function onExportMenuKeydown(event: KeyboardEvent): void {
    handleMenuKeydown(event, {
        closeMenu: () => {
            isExportMenuOpen.value = false
        },
        triggerSelector: '[data-tabula-frozen-export-btn]',
        rtl: props.table.schema.value.dir === 'rtl',
        stopPropagationOnNav: true,
    })
}

async function onSelectExportFormat(format: string): Promise<void> {
    isExportMenuOpen.value = false
    const currentId = snapshot.value?.id
    if (!currentId || !frozenSnapshots.value) {
        return
    }
    await frozenSnapshots.value.exportSnapshot(currentId, format)
}

async function onCompareWithLive(): Promise<void> {
    const currentId = snapshot.value?.id
    if (!currentId || !frozenSnapshots.value || !isVerified.value) {
        return
    }
    emit('open-diff')
    await frozenSnapshots.value.loadLiveDiff(currentId, 1, 'all')
}

function onOpenSignOff(): void {
    const currentId = snapshot.value?.id
    if (!currentId || isSignOffDisabled.value) {
        return
    }
    emit('open-sign-off', currentId)
}

function onExitArchive(): void {
    isExportMenuOpen.value = false
    frozenSnapshots.value?.exitArchiveMode()
}
</script>

<template>
    <div
        v-if="isArchiveVisible && snapshot"
        data-tabula-frozen-banner
        role="region"
        :aria-label="translate(props.table.schema.value, plugin.t, 'frozen_snapshots.label')"
        class="sticky top-0 z-20 flex flex-col gap-2 border-b border-amber-300 bg-amber-50/90 px-4 py-2.5 text-start text-xs text-tabula-text backdrop-blur-xs dark:border-amber-800 dark:bg-amber-950/50 sm:px-5"
        :class="props.ui?.frozenBanner"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center gap-1.5 rounded-md bg-amber-200/80 px-2 py-0.5 font-semibold text-amber-950 dark:bg-amber-900/70 dark:text-amber-100"
                >
                    <component :is="archiveIcon" class="h-3.5 w-3.5 shrink-0" />
                    <span>{{ snapshot.period_label }}</span>
                </span>

                <span
                    :data-tabula-frozen-integrity="integrityStatus"
                    :role="integrityStatus === 'tampered' ? 'alert' : undefined"
                    :title="integrityTooltip"
                    class="inline-flex items-center gap-1 rounded-md px-2 py-0.5 font-medium"
                    :class="
                        integrityStatus === 'verified'
                            ? 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950/60 dark:text-emerald-200'
                            : integrityStatus === 'tampered'
                              ? 'bg-rose-100 text-rose-900 dark:bg-rose-950/70 dark:text-rose-200'
                              : 'bg-amber-100 text-amber-900 dark:bg-amber-950/70 dark:text-amber-200'
                    "
                >
                    <component
                        :is="integrityStatus === 'verified' ? shieldCheckIcon : alertCircleIcon"
                        class="h-3.5 w-3.5 shrink-0"
                    />
                    <span>{{ integrityLabel }}</span>
                    <span v-if="integrity?.reason && integrityStatus !== 'verified'" class="opacity-85">
                        — {{ integrity.reason }}
                    </span>
                </span>

                <span
                    v-if="lockLabel"
                    data-tabula-frozen-lock-badge
                    class="inline-flex items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2 py-0.5 text-tabula-muted"
                >
                    <component :is="lockIcon" class="h-3 w-3 shrink-0" />
                    <span>{{ lockLabel }}</span>
                </span>

                <span class="text-tabula-muted">
                    {{ formattedRowCount }} rows · {{ formattedFrozenAt }}
                    <template v-if="snapshot.created_by_name">
                        · {{ snapshot.created_by_name }}
                    </template>
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-1.5">
                <button
                    type="button"
                    data-tabula-frozen-signoff-btn
                    :disabled="isSignOffDisabled"
                    class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onOpenSignOff"
                >
                    <component :is="checkIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-accent" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.sign_off') }}</span>
                </button>

                <div
                    v-if="canExport"
                    ref="exportMenuRootEl"
                    class="relative inline-flex"
                >
                    <button
                        type="button"
                        data-tabula-frozen-export-btn
                        :disabled="!isVerified || frozenSnapshots?.isExporting.value"
                        :aria-expanded="exportFormats.length > 1 ? isExportMenuOpen : undefined"
                        :aria-haspopup="exportFormats.length > 1 ? 'menu' : undefined"
                        class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onToggleExportMenu"
                        @keydown="onExportTriggerKeydown"
                    >
                        <component :is="exportIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-muted" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.export_frozen') }}</span>
                        <component
                            v-if="exportFormats.length > 1"
                            :is="chevronDownIcon"
                            class="h-3 w-3 shrink-0 text-tabula-muted"
                        />
                    </button>

                    <div
                        v-if="isExportMenuOpen && exportFormats.length > 1"
                        role="menu"
                        data-tabula-frozen-export-menu
                        class="absolute end-0 top-full z-30 mt-1 min-w-32 rounded-tabula border border-tabula-border bg-tabula-surface p-1 shadow-lg"
                        @keydown="onExportMenuKeydown"
                    >
                        <button
                            v-for="format in exportFormats"
                            :key="format"
                            type="button"
                            role="menuitem"
                            :data-tabula-frozen-export-format="format"
                            class="flex min-h-8 w-full items-center rounded px-2.5 py-1 text-start text-xs font-medium uppercase text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onSelectExportFormat(format)"
                        >
                            {{ format }}
                        </button>
                    </div>
                </div>

                <button
                    v-if="canDiffLive"
                    type="button"
                    data-tabula-frozen-diff-btn
                    :disabled="!isVerified || frozenSnapshots?.isLoadingDiff.value"
                    class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onCompareWithLive"
                >
                    <component :is="scaleIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-muted" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.compare_live') }}</span>
                </button>

                <button
                    type="button"
                    data-tabula-frozen-exit-btn
                    class="inline-flex min-h-8 items-center gap-1 rounded-md border border-amber-400 bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-amber-100/70 dark:border-amber-700 dark:hover:bg-amber-900/50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onExitArchive"
                >
                    <component :is="clearIcon" class="h-3.5 w-3.5 shrink-0" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.exit_archive') }}</span>
                </button>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-tabula-muted">
            <span>{{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.read_only_notice') }}</span>

            <div class="flex flex-wrap items-center gap-1.5">
                <span
                    v-for="item in snapshot.sign_offs"
                    :key="item.id"
                    data-tabula-frozen-signoff-pill
                    class="inline-flex items-center gap-1 rounded-full bg-emerald-100/80 px-2 py-0.5 text-[11px] font-medium text-emerald-900 dark:bg-emerald-950/60 dark:text-emerald-200"
                >
                    <component :is="checkIcon" class="h-3 w-3 shrink-0" />
                    <span>
                        {{
                            translate(props.table.schema.value, plugin.t, 'frozen_snapshots.signed_off_by', {
                                name: item.signer_name,
                            })
                        }}
                    </span>
                    <span v-if="item.sign_off_role" class="opacity-80">({{ item.sign_off_role }})</span>
                </span>

                <span
                    v-if="snapshot.status !== 'signed_off'"
                    data-tabula-frozen-pending-pill
                    class="inline-flex items-center gap-1 rounded-full bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text border border-tabula-border"
                >
                    <component :is="clockIcon" class="h-3 w-3 shrink-0 text-tabula-muted" />
                    <span>
                        {{
                            translate(props.table.schema.value, plugin.t, 'frozen_snapshots.pending_sign_off', {
                                count: snapshot.sign_offs.length,
                                required: snapshot.required_sign_offs,
                            })
                        }}
                    </span>
                </span>
            </div>
        </div>

        <div
            v-if="frozenSnapshots?.error.value"
            role="alert"
            data-tabula-frozen-banner-error
            class="flex items-center justify-between gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs text-tabula-danger dark:border-rose-900 dark:bg-rose-950/40"
        >
            <span>{{ frozenSnapshots.error.value }}</span>
            <button
                type="button"
                :aria-label="translate(props.table.schema.value, plugin.t, 'actions.close')"
                class="inline-flex min-h-6 min-w-6 items-center justify-center rounded hover:bg-rose-100 dark:hover:bg-rose-900/50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="frozenSnapshots.clearError()"
            >
                <component :is="clearIcon" class="h-3.5 w-3.5" />
            </button>
        </div>
    </div>
</template>
