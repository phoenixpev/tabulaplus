<script setup lang="ts">
import {
    computed,
    nextTick,
    onScopeDispose,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
    type ComponentPublicInstance,
} from 'vue'
import { formatDate, translate, translateWithFallback } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses } from '../types/components'
import type { DuplicateClusterItem } from '../types/hygiene'
import type { TableSchema } from '../types/schema'

const {
    clusters,
    schema,
    canDismiss = false,
    isLoading = false,
    isScanning = false,
    includeDismissed = false,
    hasError = false,
    mutatingClusterKeys,
    ui,
} = defineProps<{
    clusters: readonly DuplicateClusterItem[]
    schema: TableSchema
    canDismiss?: boolean | undefined
    isLoading?: boolean | undefined
    isScanning?: boolean | undefined
    includeDismissed?: boolean | undefined
    hasError?: boolean | undefined
    mutatingClusterKeys?: ReadonlySet<string> | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    reviewMerge: [
        payload: {
            cluster: DuplicateClusterItem
            rowKeys: string[]
            mergeActionKey: string | null
        },
    ]
    dismiss: [payload: { clusterKey: string; reason?: string | undefined }]
    restore: [clusterKey: string]
    toggleIncludeDismissed: [value: boolean]
}>()

const plugin = useTabulaContext()
const headingIdPrefix = useId()
const panelRef = useTemplateRef<HTMLElement>('panelEl')
const mergeIcon = computed(() => resolveIcon('gitMerge', plugin.icons))
const checkCircleIcon = computed(() => resolveIcon('checkCircle', plugin.icons))
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))

const statusAnnouncement = shallowRef('')
const pendingFilterAnnounce = shallowRef(false)
const pendingMutations = new Map<
    string,
    { action: 'dismiss' | 'restore'; previousDismissed: boolean }
>()
const seenMutatingKeys = new Set<string>()
const clusterCardRefs = new Map<string, HTMLElement>()
const dismissBtnRefs = new Map<string, HTMLButtonElement>()
const restoreBtnRefs = new Map<string, HTMLButtonElement>()
let isDisposed = false

const showDismissedToggle = computed(
    () => canDismiss || includeDismissed || clusters.some((item) => item.dismissed),
)

const clusterCountLabel = computed(() =>
    translateWithFallback(
        schema,
        plugin.t,
        clusters.length === 1 ? 'hygiene.cluster_single' : 'hygiene.cluster_plural',
        clusters.length === 1 ? ':count cluster' : ':count clusters',
        { count: String(clusters.length) },
    ),
)

function clusterHeadingId(index: number): string {
    return `${headingIdPrefix}-cluster-${index}`
}

function clusterSummaryTitle(cluster: DuplicateClusterItem): string {
    const first = cluster.members[0]?.display_label || cluster.members[0]?._key
    const second = cluster.members[1]?.display_label || cluster.members[1]?._key
    if (first && second && cluster.members.length === 2) {
        return `${first} & ${second}`
    }
    if (first && cluster.members.length > 2) {
        return `${first} (+${cluster.members.length - 1})`
    }
    return first || cluster.cluster_key.slice(0, 8)
}

function setClusterCardRef(
    clusterKey: string,
    el: Element | ComponentPublicInstance | null,
): void {
    if (el instanceof HTMLElement) {
        clusterCardRefs.set(clusterKey, el)
    } else {
        clusterCardRefs.delete(clusterKey)
    }
}

function setDismissBtnRef(
    clusterKey: string,
    el: Element | ComponentPublicInstance | null,
): void {
    if (el instanceof HTMLButtonElement) {
        dismissBtnRefs.set(clusterKey, el)
    } else {
        dismissBtnRefs.delete(clusterKey)
    }
}

function setRestoreBtnRef(
    clusterKey: string,
    el: Element | ComponentPublicInstance | null,
): void {
    if (el instanceof HTMLButtonElement) {
        restoreBtnRefs.set(clusterKey, el)
    } else {
        restoreBtnRefs.delete(clusterKey)
    }
}

function isMutating(clusterKey: string): boolean {
    return mutatingClusterKeys?.has(clusterKey) === true
}

function formatScorePercent(score: number): string {
    const bounded = Math.max(0, Math.min(1, Number.isFinite(score) ? score : 0))
    return `${Math.round(bounded * 100)}%`
}

function formatPreviewEntries(preview: Record<string, unknown>): Array<{ key: string; value: string }> {
    return Object.entries(preview).map(([key, raw]) => {
        if (raw === null || raw === undefined || raw === '') {
            return { key, value: '—' }
        }
        if (typeof raw === 'boolean') {
            return { key, value: raw ? 'Yes' : 'No' }
        }
        if (typeof raw === 'object') {
            return { key, value: JSON.stringify(raw) }
        }
        return { key, value: String(raw) }
    })
}

function onReviewMerge(cluster: DuplicateClusterItem): void {
    const rowKeys = cluster.members.map((member) => member._key)
    const mergeActionKey =
        cluster.merge_action_key ?? schema.hygiene?.merge_action_key ?? null
    emit('reviewMerge', { cluster, rowKeys, mergeActionKey })
}

function onDismissCluster(cluster: DuplicateClusterItem): void {
    statusAnnouncement.value = ''
    pendingMutations.set(cluster.cluster_key, {
        action: 'dismiss',
        previousDismissed: cluster.dismissed,
    })
    emit('dismiss', { clusterKey: cluster.cluster_key })
}

function onRestoreCluster(cluster: DuplicateClusterItem): void {
    statusAnnouncement.value = ''
    pendingMutations.set(cluster.cluster_key, {
        action: 'restore',
        previousDismissed: cluster.dismissed,
    })
    emit('restore', cluster.cluster_key)
}

function onToggleIncludeDismissed(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    statusAnnouncement.value = ''
    pendingFilterAnnounce.value = true
    emit('toggleIncludeDismissed', target.checked)
}

watch(
    () => mutatingClusterKeys,
    async (nextSet) => {
        if (nextSet) {
            for (const key of nextSet) {
                seenMutatingKeys.add(key)
            }
        }

        const resolved: Array<{
            key: string
            action: 'dismiss' | 'restore'
            previousDismissed: boolean
        }> = []

        for (const [key, pending] of pendingMutations.entries()) {
            const stillMutating = nextSet?.has(key) === true
            if (seenMutatingKeys.has(key) && !stillMutating) {
                seenMutatingKeys.delete(key)
                pendingMutations.delete(key)
                resolved.push({ key, ...pending })
            }
        }

        if (resolved.length === 0) {
            return
        }

        await nextTick()
        if (isDisposed) {
            return
        }

        const latest = resolved[resolved.length - 1]
        if (!latest) {
            return
        }
        const updated = clusters.find((item) => item.cluster_key === latest.key)
        if (updated) {
            const label = clusterSummaryTitle(updated)
            const changed = updated.dismissed !== latest.previousDismissed
            if (changed) {
                statusAnnouncement.value = updated.dismissed
                    ? translateWithFallback(
                          schema,
                          plugin.t,
                          'hygiene.cluster_dismissed',
                          'Marked :cluster as not a duplicate.',
                          { cluster: label },
                      )
                    : translateWithFallback(
                          schema,
                          plugin.t,
                          'hygiene.cluster_restored',
                          'Restored duplicate cluster :cluster.',
                          { cluster: label },
                      )
            }
            const targetBtn = updated.dismissed
                ? restoreBtnRefs.get(latest.key)
                : dismissBtnRefs.get(latest.key)
            const fallbackTarget = clusterCardRefs.get(latest.key) ?? panelRef.value
            ;(targetBtn ?? fallbackTarget)?.focus()
            return
        }

        if (latest.action === 'dismiss') {
            statusAnnouncement.value = translateWithFallback(
                schema,
                plugin.t,
                'hygiene.cluster_dismissed_generic',
                'Marked duplicate cluster as not a duplicate.',
            )
        } else {
            statusAnnouncement.value = translateWithFallback(
                schema,
                plugin.t,
                'hygiene.cluster_restored_generic',
                'Restored duplicate cluster.',
            )
        }
        panelRef.value?.focus()
    },
)

watch(
    () => isLoading,
    async (loading, wasLoading) => {
        if (!wasLoading || loading || !pendingFilterAnnounce.value) {
            return
        }
        pendingFilterAnnounce.value = false
        await nextTick()
        if (isDisposed) {
            return
        }
        statusAnnouncement.value = translateWithFallback(
            schema,
            plugin.t,
            clusters.length === 1
                ? 'hygiene.clusters_filter_single'
                : 'hygiene.clusters_filter_plural',
            clusters.length === 1
                ? 'Showing 1 duplicate cluster.'
                : 'Showing :count duplicate clusters.',
            { count: String(clusters.length) },
        )
    },
)

onScopeDispose(() => {
    isDisposed = true
    pendingMutations.clear()
    seenMutatingKeys.clear()
    clusterCardRefs.clear()
    dismissBtnRefs.clear()
    restoreBtnRefs.clear()
})
</script>

<template>
    <div
        ref="panelEl"
        tabindex="-1"
        data-tabula-duplicate-clusters-panel
        :aria-busy="isLoading ? 'true' : undefined"
        class="space-y-3 text-start focus-visible:outline-2 focus-visible:outline-tabula-accent"
        :class="ui?.duplicateClustersPanel"
    >
        <p class="sr-only" role="status" aria-live="polite" data-tabula-duplicates-status>
            {{ statusAnnouncement }}
        </p>

        <div
            v-if="showDismissedToggle"
            class="flex items-center justify-between gap-2 border-b border-tabula-border pb-2"
        >
            <label class="inline-flex min-h-7 cursor-pointer items-center gap-2 text-xs text-tabula-muted">
                <input
                    type="checkbox"
                    data-tabula-duplicates-include-dismissed
                    :checked="includeDismissed"
                    class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @change="onToggleIncludeDismissed"
                />
                <span>{{ translateWithFallback(schema, plugin.t, 'hygiene.show_dismissed', 'Show dismissed') }}</span>
            </label>
            <span class="text-[11px] text-tabula-muted">
                {{ clusterCountLabel }}
            </span>
        </div>

        <p
            v-if="isLoading && clusters.length === 0"
            role="status"
            data-tabula-duplicates-loading
            class="py-8 text-center text-xs text-tabula-muted"
        >
            {{ translate(schema, plugin.t, 'actions.processing') }}
        </p>

        <div
            v-else-if="clusters.length === 0 && !hasError"
            data-tabula-duplicates-empty
            class="rounded-md border border-dashed border-tabula-border bg-tabula-surface-subtle/50 p-6 text-center"
        >
            <component
                :is="checkCircleIcon"
                class="mx-auto mb-2 h-5 w-5 text-tabula-muted"
                aria-hidden="true"
            />
            <p class="text-xs text-tabula-muted">
                {{ translate(schema, plugin.t, 'hygiene.empty') }}
            </p>
        </div>

        <ul v-else-if="clusters.length > 0" class="space-y-3">
            <li
                v-for="(cluster, index) in clusters"
                :key="cluster.cluster_key"
                :ref="(el) => setClusterCardRef(cluster.cluster_key, el)"
                tabindex="-1"
                :aria-labelledby="clusterHeadingId(index)"
                :aria-busy="isMutating(cluster.cluster_key) ? 'true' : undefined"
                :data-tabula-duplicate-cluster="cluster.cluster_key"
                class="space-y-3 rounded-md border border-tabula-border p-3.5 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="
                    cluster.dismissed
                        ? 'border-dashed bg-tabula-surface-subtle/60'
                        : 'bg-tabula-surface'
                "
            >
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="space-y-1.5">
                        <h4
                            :id="clusterHeadingId(index)"
                            class="text-xs font-semibold text-tabula-text"
                        >
                            {{ clusterSummaryTitle(cluster) }}
                        </h4>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span
                                class="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-900 dark:border-amber-700/60 dark:bg-amber-950/60 dark:text-amber-100"
                            >
                                {{
                                    translateWithFallback(
                                        schema,
                                        plugin.t,
                                        'hygiene.match_score',
                                        ':score match',
                                        { score: formatScorePercent(cluster.score) },
                                    )
                                }}
                            </span>
                            <span class="text-xs text-tabula-muted">
                                {{
                                    translateWithFallback(
                                        schema,
                                        plugin.t,
                                        'hygiene.records_count',
                                        ':count records',
                                        { count: String(cluster.members.length) },
                                    )
                                }}
                            </span>
                            <span
                                v-if="cluster.dismissed"
                                data-tabula-duplicate-dismissed-badge
                                class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium text-tabula-muted"
                            >
                                {{ translateWithFallback(schema, plugin.t, 'hygiene.dismissed', 'Dismissed') }}
                                <template v-if="cluster.dismissed_at">
                                    ·
                                    {{
                                        formatDate(cluster.dismissed_at, {
                                            locale: schema.locale,
                                            timezone: schema.timezone,
                                            format: 'date',
                                        })
                                    }}
                                </template>
                            </span>
                        </div>

                        <div
                            v-if="cluster.matched_rules.length > 0"
                            class="flex flex-wrap items-center gap-1.5"
                        >
                            <span
                                v-for="rule in cluster.matched_rules"
                                :key="rule.key"
                                class="rounded bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium text-tabula-text"
                            >
                                {{ rule.label }} ({{ formatScorePercent(rule.score) }})
                            </span>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-1.5">
                        <button
                            v-if="cluster.can_merge && !cluster.dismissed && cluster.members.length >= 2"
                            type="button"
                            :data-tabula-duplicate-merge="cluster.cluster_key"
                            :aria-label="`${translate(schema, plugin.t, 'hygiene.review_and_merge')}: ${clusterSummaryTitle(cluster)}`"
                            :disabled="isScanning || isMutating(cluster.cluster_key)"
                            class="inline-flex min-h-8 items-center gap-1.5 rounded-md bg-tabula-accent px-2.5 py-1 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:bg-indigo-600 dark:text-white"
                            @click="onReviewMerge(cluster)"
                        >
                            <component :is="mergeIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                            <span>{{ translate(schema, plugin.t, 'hygiene.review_and_merge') }}</span>
                        </button>

                        <button
                            v-if="canDismiss && !cluster.dismissed"
                            :ref="(el) => setDismissBtnRef(cluster.cluster_key, el)"
                            type="button"
                            :data-tabula-duplicate-dismiss="cluster.cluster_key"
                            :aria-label="`${translate(schema, plugin.t, 'hygiene.dismiss_duplicate')}: ${clusterSummaryTitle(cluster)}`"
                            :disabled="isScanning || isMutating(cluster.cluster_key)"
                            class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onDismissCluster(cluster)"
                        >
                            {{ translate(schema, plugin.t, 'hygiene.dismiss_duplicate') }}
                        </button>

                        <button
                            v-if="canDismiss && cluster.dismissed"
                            :ref="(el) => setRestoreBtnRef(cluster.cluster_key, el)"
                            type="button"
                            :data-tabula-duplicate-restore="cluster.cluster_key"
                            :aria-label="`${translate(schema, plugin.t, 'hygiene.restore_duplicate')}: ${clusterSummaryTitle(cluster)}`"
                            :disabled="isScanning || isMutating(cluster.cluster_key)"
                            class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onRestoreCluster(cluster)"
                        >
                            <component :is="undoIcon" class="h-3.5 w-3.5 rtl:scale-x-[-1]" aria-hidden="true" />
                            <span>{{ translate(schema, plugin.t, 'hygiene.restore_duplicate') }}</span>
                        </button>
                    </div>
                </div>

                <ul class="divide-y divide-tabula-border rounded border border-tabula-border bg-tabula-surface-subtle/40">
                    <li
                        v-for="member in cluster.members"
                        :key="member._key"
                        :data-tabula-duplicate-member="member._key"
                        class="space-y-1 px-3 py-2 text-xs"
                    >
                        <div class="font-medium text-tabula-text">
                            {{ member.display_label || member._key }}
                        </div>
                        <dl
                            v-if="Object.keys(member.preview).length > 0"
                            class="flex flex-wrap gap-x-4 gap-y-1 text-[11px] text-tabula-muted"
                        >
                            <div
                                v-for="entry in formatPreviewEntries(member.preview)"
                                :key="entry.key"
                                class="flex items-center gap-1"
                            >
                                <dt class="font-medium text-tabula-muted">{{ entry.key }}:</dt>
                                <dd class="text-tabula-text">{{ entry.value }}</dd>
                            </div>
                        </dl>
                    </li>
                </ul>
            </li>
        </ul>
    </div>
</template>
