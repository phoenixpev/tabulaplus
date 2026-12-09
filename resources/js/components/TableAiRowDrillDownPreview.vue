<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, TableIconName } from '../types/components'
import type { TableSchema } from '../types/schema'
import type { AiRowDrillDownProposalPayload } from '../types/wire'

const {
    schema,
    proposal,
    linkedTargetTables = [],
    ui,
} = defineProps<{
    schema: TableSchema
    proposal: AiRowDrillDownProposalPayload<TCells>
    linkedTargetTables?: readonly string[] | undefined
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()

const effectivePresentation = computed<'inline' | 'slide_over'>(() => {
    const resolved =
        proposal.target?.presentation ??
        schema.ai?.row_drill_down?.presentation ??
        schema.row_component?.presentation ??
        'inline'
    return resolved === 'slide_over' ? 'slide_over' : 'inline'
})

const actionMeta = computed<{ icon: TableIconName; label: string }>(() => {
    const action = proposal.rule.action
    if (action === 'focus_link_bus') {
        return {
            icon: 'sliders',
            label: translate(schema, plugin.t, 'ai.drill_down_action_focus_link'),
        }
    }
    if (action === 'both') {
        return {
            icon: 'sparkles',
            label: translate(schema, plugin.t, 'ai.drill_down_action_both'),
        }
    }
    return {
        icon: effectivePresentation.value === 'slide_over' ? 'externalLink' : 'chevronDown',
        label: translate(
            schema,
            plugin.t,
            effectivePresentation.value === 'slide_over'
                ? 'ai.drill_down_action_open_drawer'
                : 'ai.drill_down_action_open_inline',
        ),
    }
})

const actionIcon = computed(() => resolveIcon(actionMeta.value.icon, plugin.icons))

const resolvedLinkedTables = computed<Array<{ key: string; label: string }>>(() => {
    const target = proposal.target
    if (!target) {
        return []
    }
    if (target.linked_tables.length > 0) {
        return target.linked_tables
    }
    if (
        (proposal.rule.action === 'focus_link_bus' || proposal.rule.action === 'both') &&
        linkedTargetTables.length > 0
    ) {
        const schemaLabels = new Map(
            (schema.ai?.row_drill_down?.linked_tables ?? []).map((entry) => [
                entry.key,
                entry.label,
            ]),
        )
        return linkedTargetTables.map((key) => ({
            key,
            label: schemaLabels.get(key) ?? key,
        }))
    }
    return []
})

const hasTargetPills = computed<boolean>(() => {
    const target = proposal.target
    if (!target) {
        return false
    }
    return Boolean(
        target.detail_tab_label ||
            target.sub_table_label ||
            resolvedLinkedTables.value.length > 0,
    )
})
</script>

<template>
    <div
        data-tabula-ai-drill-down-preview
        class="space-y-2 rounded-tabula border border-tabula-border bg-tabula-surface-subtle/60 p-2.5 text-start"
        :class="ui?.aiDrillDownPreview"
    >
        <div
            data-tabula-ai-drill-down-header
            class="flex flex-wrap items-center justify-between gap-2"
        >
            <span
                data-tabula-ai-drill-down-action
                class="inline-flex items-center gap-1.5 rounded-full bg-tabula-accent/15 px-2.5 py-0.5 text-[11px] font-medium text-tabula-accent"
            >
                <component :is="actionIcon" class="h-3.5 w-3.5 shrink-0" />
                <span>{{ actionMeta.label }}</span>
            </span>

            <span
                v-if="proposal.has_more_matches"
                data-tabula-ai-drill-down-more
                class="text-[11px] text-tabula-muted"
            >
                {{ translate(schema, plugin.t, 'ai.drill_down_more_matches') }}
            </span>
        </div>

        <div
            v-if="proposal.rule.rule_chips.length > 0"
            data-tabula-ai-drill-down-rule-chips
            class="flex flex-wrap items-center gap-1.5"
        >
            <span
                v-for="chip in proposal.rule.rule_chips"
                :key="`${chip.type}:${chip.key}:${chip.value_label}`"
                class="inline-flex items-center gap-1 rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] text-tabula-text"
            >
                <span class="font-medium text-tabula-muted">{{ chip.label }}:</span>
                <span>{{ chip.value_label }}</span>
            </span>
        </div>

        <div
            v-if="proposal.matched && proposal.target !== null"
            data-tabula-ai-drill-down-card
            class="space-y-2 rounded-tabula border border-tabula-border bg-tabula-surface p-3"
        >
            <p
                data-tabula-ai-drill-down-primary-label
                class="text-sm font-semibold text-tabula-text"
            >
                {{ proposal.target.primary_label }}
            </p>

            <dl
                v-if="proposal.target.summary_cells.length > 0"
                data-tabula-ai-drill-down-summary
                class="grid grid-cols-1 gap-x-4 gap-y-1 text-xs sm:grid-cols-2"
            >
                <div
                    v-for="cell in proposal.target.summary_cells"
                    :key="cell.key"
                    class="flex items-baseline gap-1.5 truncate"
                >
                    <dt class="shrink-0 font-medium text-tabula-muted">{{ cell.label }}:</dt>
                    <dd class="truncate text-tabula-text">{{ cell.value }}</dd>
                </div>
            </dl>

            <div
                v-if="hasTargetPills"
                data-tabula-ai-drill-down-targets
                class="flex flex-wrap items-center gap-1.5 pt-0.5"
            >
                <span
                    v-if="proposal.target.detail_tab_label"
                    data-tabula-ai-drill-down-tab-pill
                    class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium text-tabula-text"
                >
                    {{
                        translate(schema, plugin.t, 'ai.drill_down_tab_badge', {
                            label: proposal.target.detail_tab_label,
                        })
                    }}
                </span>
                <span
                    v-if="proposal.target.sub_table_label"
                    data-tabula-ai-drill-down-subtable-pill
                    class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium text-tabula-text"
                >
                    {{
                        translate(schema, plugin.t, 'ai.drill_down_sub_table_badge', {
                            label: proposal.target.sub_table_label,
                        })
                    }}
                </span>
                <span
                    v-for="linked in resolvedLinkedTables"
                    :key="linked.key"
                    data-tabula-ai-drill-down-linked-pill
                    class="inline-flex items-center rounded-full border border-tabula-accent/40 bg-tabula-accent/10 px-2 py-0.5 text-[11px] font-medium text-tabula-accent"
                >
                    {{
                        translate(schema, plugin.t, 'ai.drill_down_linked_badge', {
                            label: linked.label,
                        })
                    }}
                </span>
            </div>
        </div>

        <p
            v-else
            data-tabula-ai-drill-down-empty
            class="rounded-tabula border border-tabula-border bg-tabula-surface px-3 py-2 text-xs text-tabula-muted"
        >
            {{ translate(schema, plugin.t, 'ai.drill_down_empty') }}
        </p>
    </div>
</template>
