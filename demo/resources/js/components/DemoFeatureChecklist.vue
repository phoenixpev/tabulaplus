<script lang="ts">
export type {
    DemoFeatureChecklistProps,
    DemoFeatureGroup,
    DemoFeatureItem,
} from '@/types/demo'
</script>

<script setup lang="ts">
import { computed, shallowRef, useId } from 'vue'
import type { DemoFeatureChecklistProps } from '@/types/demo'

const props = withDefaults(defineProps<DemoFeatureChecklistProps>(), {
    title: 'Features Demonstrated',
    defaultOpen: false,
})

const panelId = `demo-feature-checklist-panel-${useId()}`
const isOpen = shallowRef(props.defaultOpen)

const totalCount = computed(() =>
    props.groups.reduce((sum, group) => sum + group.items.length, 0),
)

const featureCountLabel = computed(
    () => `${totalCount.value} ${totalCount.value === 1 ? 'feature' : 'features'}`,
)

const hasPreviewPills = computed(() => !isOpen.value && props.groups.length > 0)

function togglePanel(): void {
    isOpen.value = !isOpen.value
}
</script>

<template>
    <section
        :aria-label="props.title"
        data-testid="demo-feature-checklist"
        class="rounded-xl border border-slate-200 bg-white shadow-2xs dark:border-slate-800 dark:bg-slate-900"
    >
        <button
            type="button"
            :aria-expanded="isOpen"
            :aria-controls="panelId"
            data-testid="demo-feature-checklist-toggle"
            class="flex min-h-11 w-full items-center justify-between gap-3 px-4 py-2.5 text-start transition-colors hover:bg-slate-50/80 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-600 dark:hover:bg-slate-800/60 sm:px-5"
            :class="isOpen ? 'rounded-t-xl' : 'rounded-xl'"
            @click="togglePanel"
        >
            <span class="flex min-w-0 flex-wrap items-center gap-2">
                <svg
                    viewBox="0 0 20 20"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.75"
                    class="size-4 shrink-0 text-indigo-600 dark:text-indigo-400"
                    aria-hidden="true"
                >
                    <path
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        d="M7.5 5.5h8.75M7.5 10h8.75M7.5 14.5h8.75M3.75 5.5h.008v.008H3.75V5.5Zm0 4.5h.008v.008H3.75V10Zm0 4.5h.008v.008H3.75v-.008Z"
                    />
                </svg>

                <span class="text-xs font-semibold text-slate-900 dark:text-slate-100 sm:text-sm">
                    {{ props.title }}
                </span>

                <span
                    data-testid="demo-feature-checklist-count"
                    class="inline-flex shrink-0 items-center rounded-full bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-medium tabular-nums text-indigo-800 ring-1 ring-inset ring-indigo-200/80 dark:bg-indigo-950/60 dark:text-indigo-200 dark:ring-indigo-700/60"
                >
                    {{ featureCountLabel }}
                </span>

                <span
                    v-if="hasPreviewPills"
                    class="hidden flex-wrap items-center gap-1.5 sm:inline-flex"
                >
                    <span
                        v-for="group in props.groups"
                        :key="group.category"
                        data-testid="demo-feature-checklist-preview-pill"
                        class="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-700 ring-1 ring-inset ring-slate-200/80 dark:bg-slate-800 dark:text-slate-300 dark:ring-slate-700"
                    >
                        {{ group.category }}
                    </span>
                </span>
            </span>

            <span class="flex shrink-0 items-center gap-1.5 text-xs font-medium text-indigo-700 dark:text-indigo-300">
                <span>{{ isOpen ? 'Hide list' : 'Show list' }}</span>
                <svg
                    viewBox="0 0 20 20"
                    fill="currentColor"
                    class="size-4 shrink-0 text-slate-500 transition-transform duration-200 dark:text-slate-400"
                    :class="{ 'rotate-180': isOpen }"
                    aria-hidden="true"
                >
                    <path
                        fill-rule="evenodd"
                        d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z"
                        clip-rule="evenodd"
                    />
                </svg>
            </span>
        </button>

        <div
            v-if="isOpen"
            :id="panelId"
            data-testid="demo-feature-checklist-panel"
            class="border-t border-slate-200 px-4 py-4 dark:border-slate-800 sm:px-5"
        >
            <p
                v-if="props.groups.length === 0"
                class="text-xs text-slate-600 dark:text-slate-400"
            >
                No features documented.
            </p>

            <div v-else class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div
                    v-for="group in props.groups"
                    :key="group.category"
                    class="rounded-lg border border-slate-200/80 bg-slate-50/60 p-3.5 dark:border-slate-800 dark:bg-slate-950/50"
                >
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-800 dark:text-slate-200">
                        {{ group.category }}
                    </h3>

                    <ul class="mt-2.5 space-y-2.5">
                        <li
                            v-for="item in group.items"
                            :key="item.name"
                            class="flex items-start gap-2 text-xs leading-relaxed"
                        >
                            <span
                                class="mt-1.5 size-1.5 shrink-0 rounded-full bg-indigo-600 dark:bg-indigo-400"
                                aria-hidden="true"
                            />
                            <div class="min-w-0 flex-1 space-y-0.5">
                                <div class="flex flex-wrap items-baseline gap-x-2 gap-y-1">
                                    <strong class="font-semibold text-slate-900 dark:text-slate-100">
                                        {{ item.name }}
                                    </strong>
                                    <code
                                        v-if="item.api"
                                        class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[11px] font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80 dark:bg-indigo-950/70 dark:text-indigo-200 dark:ring-indigo-800/70"
                                    >
                                        {{ item.api }}
                                    </code>
                                </div>
                                <p class="text-slate-600 dark:text-slate-300">
                                    {{ item.description }}
                                </p>
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </section>
</template>
