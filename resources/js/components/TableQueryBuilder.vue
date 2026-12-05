<script setup lang="ts">
import { computed, shallowRef, watch } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses } from '../types/components'
import type {
    FilterSchema,
    QueryBuilderFieldSchema,
    QueryBuilderFieldType,
    TableSchema,
} from '../types/schema'
import type {
    FilterValue,
    QueryBuilderRuleGroup,
    QueryBuilderRuleLeaf,
} from '../types/state'

const OPERATORS_BY_TYPE: Record<QueryBuilderFieldType, readonly string[]> = {
    text: [
        'equals',
        'not_equals',
        'contains',
        'not_contains',
        'starts_with',
        'ends_with',
        'is_empty',
        'is_not_empty',
    ],
    number: [
        'equals',
        'not_equals',
        'gt',
        'gte',
        'lt',
        'lte',
        'between',
        'is_empty',
        'is_not_empty',
    ],
    enum: ['equals', 'not_equals', 'in', 'not_in', 'is_empty', 'is_not_empty'],
    date: ['on', 'before', 'after', 'between', 'in_last_days', 'in_next_days', 'is_empty', 'is_not_empty'],
    boolean: ['is_true', 'is_false'],
}

const UNARY_OPERATORS = new Set(['is_empty', 'is_not_empty', 'is_true', 'is_false'])

const props = defineProps<{
    filter: FilterSchema
    value: FilterValue
    schema: TableSchema
    ui?: DataTableUiClasses | undefined
    compact?: boolean | undefined
    depth?: number | undefined
    totalRuleCount?: number | undefined
}>()

const emit = defineEmits<{
    update: [value: FilterValue]
}>()

const plugin = useTabulaContext()
const plusIcon = computed(() => resolveIcon('plus', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))

const currentDepth = computed(() => props.depth ?? 0)

function isFieldSchemaCandidate(item: unknown): item is QueryBuilderFieldSchema {
    return (
        item !== null &&
        typeof item === 'object' &&
        typeof (item as { key?: unknown }).key === 'string' &&
        typeof (item as { label?: unknown }).label === 'string' &&
        typeof (item as { type?: unknown }).type === 'string'
    )
}

const fields = computed<readonly QueryBuilderFieldSchema[]>(() => {
    if (Array.isArray(props.filter.fields) && props.filter.fields.length > 0) {
        return props.filter.fields
    }
    const metaFields = props.filter.meta['fields']
    if (Array.isArray(metaFields)) {
        return metaFields.filter(isFieldSchemaCandidate)
    }
    return []
})

const maxDepth = computed<number>(() => {
    if (typeof props.filter.max_depth === 'number') {
        return props.filter.max_depth
    }
    if (typeof props.filter.meta['max_depth'] === 'number') {
        return props.filter.meta['max_depth']
    }
    return 2
})

const maxRules = computed<number>(() => {
    if (typeof props.filter.max_rules === 'number') {
        return props.filter.max_rules
    }
    if (typeof props.filter.meta['max_rules'] === 'number') {
        return props.filter.meta['max_rules']
    }
    return 15
})

function isRuleGroup(node: unknown): node is QueryBuilderRuleGroup {
    return (
        node !== null &&
        typeof node === 'object' &&
        ('combinator' in node || 'rules' in node) &&
        Array.isArray((node as { rules?: unknown }).rules)
    )
}

function isRuleLeaf(node: unknown): node is QueryBuilderRuleLeaf {
    return (
        node !== null &&
        typeof node === 'object' &&
        !isRuleGroup(node) &&
        typeof (node as { field?: unknown }).field === 'string' &&
        typeof (node as { operator?: unknown }).operator === 'string'
    )
}

function normalizeGroup(val: FilterValue): QueryBuilderRuleGroup {
    if (isRuleGroup(val)) {
        return {
            combinator: val.combinator === 'or' ? 'or' : 'and',
            rules: [...val.rules],
        }
    }
    return {
        combinator: 'and',
        rules: [],
    }
}

function countLeafRules(group: QueryBuilderRuleGroup): number {
    let total = 0
    for (const item of group.rules) {
        if (isRuleGroup(item)) {
            total += countLeafRules(item)
        } else {
            total += 1
        }
    }
    return total
}

const localGroup = shallowRef<QueryBuilderRuleGroup>(normalizeGroup(props.value))

watch(
    () => props.value,
    (nextVal) => {
        if (nextVal === null && localGroup.value.rules.length > 0 && currentDepth.value === 0) {
            localGroup.value = { combinator: 'and', rules: [] }
            return
        }
        if (isRuleGroup(nextVal)) {
            const incoming = normalizeGroup(nextVal)
            if (JSON.stringify(incoming) !== JSON.stringify(localGroup.value)) {
                localGroup.value = incoming
            }
        }
    },
)

const effectiveTotalRules = computed<number>(
    () => props.totalRuleCount ?? countLeafRules(localGroup.value),
)

const canAddRule = computed<boolean>(
    () => fields.value.length > 0 && effectiveTotalRules.value < maxRules.value,
)

const canAddGroup = computed<boolean>(
    () => currentDepth.value < maxDepth.value && canAddRule.value,
)

function resolveField(fieldKey: string): QueryBuilderFieldSchema | undefined {
    return fields.value.find((f) => f.key === fieldKey) ?? fields.value[0]
}

function getOperatorsForField(field: QueryBuilderFieldSchema | undefined): readonly string[] {
    if (!field) {
        return OPERATORS_BY_TYPE.text
    }
    if (Array.isArray(field.operators) && field.operators.length > 0) {
        return field.operators
    }
    return OPERATORS_BY_TYPE[field.type] ?? OPERATORS_BY_TYPE.text
}

function formatOperatorLabel(op: string): string {
    return translate(props.schema, plugin.t, `query_builder.operators.${op}`)
}

function defaultValueForOperator(
    field: QueryBuilderFieldSchema | undefined,
    operator: string,
): QueryBuilderRuleLeaf['value'] {
    if (UNARY_OPERATORS.has(operator)) {
        return null
    }
    if (operator === 'between') {
        return ['', '']
    }
    if (operator === 'in' || operator === 'not_in') {
        return []
    }
    if (field?.type === 'enum' && field.options?.[0]) {
        return field.options[0].value
    }
    return ''
}

function commitGroup(nextGroup: QueryBuilderRuleGroup): void {
    localGroup.value = nextGroup
    if (currentDepth.value === 0 && nextGroup.rules.length === 0) {
        emit('update', null)
        return
    }
    emit('update', nextGroup)
}

function setCombinator(combinator: 'and' | 'or'): void {
    if (localGroup.value.combinator === combinator) {
        return
    }
    commitGroup({
        ...localGroup.value,
        combinator,
    })
}

function addRule(): void {
    const firstField = fields.value[0]
    if (!firstField || !canAddRule.value) {
        return
    }
    const firstOp = getOperatorsForField(firstField)[0] ?? 'equals'
    const newLeaf: QueryBuilderRuleLeaf = {
        field: firstField.key,
        operator: firstOp,
        value: defaultValueForOperator(firstField, firstOp),
    }
    commitGroup({
        ...localGroup.value,
        rules: [...localGroup.value.rules, newLeaf],
    })
}

function addGroup(): void {
    const firstField = fields.value[0]
    if (!firstField || !canAddGroup.value) {
        return
    }
    const firstOp = getOperatorsForField(firstField)[0] ?? 'equals'
    const childGroup: QueryBuilderRuleGroup = {
        combinator: 'and',
        rules: [
            {
                field: firstField.key,
                operator: firstOp,
                value: defaultValueForOperator(firstField, firstOp),
            },
        ],
    }
    commitGroup({
        ...localGroup.value,
        rules: [...localGroup.value.rules, childGroup],
    })
}

function removeEntry(index: number): void {
    const nextRules = localGroup.value.rules.filter((_, idx) => idx !== index)
    commitGroup({
        ...localGroup.value,
        rules: nextRules,
    })
}

function updateChildGroup(index: number, nextChildValue: FilterValue): void {
    if (nextChildValue === null || !isRuleGroup(nextChildValue) || nextChildValue.rules.length === 0) {
        removeEntry(index)
        return
    }
    const nextRules = localGroup.value.rules.map((entry, idx) =>
        idx === index ? nextChildValue : entry,
    )
    commitGroup({
        ...localGroup.value,
        rules: nextRules,
    })
}

function updateLeafField(index: number, fieldKey: string): void {
    const entry = localGroup.value.rules[index]
    if (!isRuleLeaf(entry)) {
        return
    }
    const nextField = resolveField(fieldKey)
    const nextOps = getOperatorsForField(nextField)
    const nextOp = nextOps.includes(entry.operator) ? entry.operator : (nextOps[0] ?? 'equals')
    const updatedLeaf: QueryBuilderRuleLeaf = {
        field: fieldKey,
        operator: nextOp,
        value: defaultValueForOperator(nextField, nextOp),
    }
    const nextRules = localGroup.value.rules.map((item, idx) =>
        idx === index ? updatedLeaf : item,
    )
    commitGroup({
        ...localGroup.value,
        rules: nextRules,
    })
}

function updateLeafOperator(index: number, operator: string): void {
    const entry = localGroup.value.rules[index]
    if (!isRuleLeaf(entry)) {
        return
    }
    const field = resolveField(entry.field)
    const keepScalar =
        !UNARY_OPERATORS.has(operator) &&
        !UNARY_OPERATORS.has(entry.operator) &&
        operator !== 'between' &&
        entry.operator !== 'between' &&
        operator !== 'in' &&
        operator !== 'not_in' &&
        entry.operator !== 'in' &&
        entry.operator !== 'not_in'

    const updatedLeaf: QueryBuilderRuleLeaf = {
        field: entry.field,
        operator,
        value: keepScalar ? entry.value : defaultValueForOperator(field, operator),
    }
    const nextRules = localGroup.value.rules.map((item, idx) =>
        idx === index ? updatedLeaf : item,
    )
    commitGroup({
        ...localGroup.value,
        rules: nextRules,
    })
}

function updateLeafValue(index: number, value: QueryBuilderRuleLeaf['value']): void {
    const entry = localGroup.value.rules[index]
    if (!isRuleLeaf(entry)) {
        return
    }
    const updatedLeaf: QueryBuilderRuleLeaf = {
        ...entry,
        value,
    }
    const nextRules = localGroup.value.rules.map((item, idx) =>
        idx === index ? updatedLeaf : item,
    )
    commitGroup({
        ...localGroup.value,
        rules: nextRules,
    })
}

function getBetweenPair(val: QueryBuilderRuleLeaf['value']): [string, string] {
    if (Array.isArray(val)) {
        return [String(val[0] ?? ''), String(val[1] ?? '')]
    }
    if (val !== null && typeof val === 'object') {
        const record = val as Record<string, unknown>
        if ('min' in record || 'max' in record) {
            return [String(record['min'] ?? ''), String(record['max'] ?? '')]
        }
        if ('from' in record || 'to' in record) {
            return [String(record['from'] ?? ''), String(record['to'] ?? '')]
        }
    }
    return ['', '']
}

function updateBetweenSide(
    index: number,
    side: 0 | 1,
    raw: string,
    fieldType: QueryBuilderFieldType,
): void {
    const entry = localGroup.value.rules[index]
    if (!isRuleLeaf(entry)) {
        return
    }
    const pair = getBetweenPair(entry.value)
    pair[side] = raw
    if (fieldType === 'number') {
        const a = pair[0] !== '' && Number.isFinite(Number(pair[0])) ? Number(pair[0]) : ''
        const b = pair[1] !== '' && Number.isFinite(Number(pair[1])) ? Number(pair[1]) : ''
        updateLeafValue(index, [a, b])
        return
    }
    updateLeafValue(index, [pair[0], pair[1]])
}

function getMultiValues(val: QueryBuilderRuleLeaf['value']): string[] {
    return Array.isArray(val) ? val.map((v) => String(v)) : []
}

function toggleMultiValue(index: number, optionVal: string): void {
    const entry = localGroup.value.rules[index]
    if (!isRuleLeaf(entry)) {
        return
    }
    const current = getMultiValues(entry.value)
    const next = current.includes(optionVal)
        ? current.filter((item) => item !== optionVal)
        : [...current, optionVal]
    updateLeafValue(index, next)
}

function getScalarString(val: QueryBuilderRuleLeaf['value']): string {
    if (val === null || val === undefined || Array.isArray(val) || typeof val === 'object') {
        return ''
    }
    return String(val)
}

function onNumberScalarInput(index: number, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    if (target.value === '') {
        updateLeafValue(index, '')
        return
    }
    const parsed = Number(target.value)
    updateLeafValue(index, Number.isFinite(parsed) ? parsed : target.value)
}

function onTextScalarInput(index: number, event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement || target instanceof HTMLSelectElement) {
        updateLeafValue(index, target.value)
    }
}

function onCommaMultiInput(index: number, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const parts = target.value
        .split(',')
        .map((s) => s.trim())
        .filter((s) => s !== '')
    updateLeafValue(index, parts)
}
</script>

<template>
    <div
        :data-tabula-query-builder="currentDepth === 0 ? props.filter.key : undefined"
        :data-tabula-qb-depth="currentDepth"
        role="group"
        :aria-label="props.filter.label"
        class="rounded-md border border-tabula-border p-2.5 text-xs"
        :class="
            currentDepth === 0
                ? 'bg-tabula-surface-subtle/30'
                : 'ms-3 border-dashed bg-tabula-surface/80'
        "
    >
        <div class="flex flex-wrap items-center justify-between gap-2 pb-2">
            <div class="inline-flex items-center gap-1 rounded border border-tabula-border bg-tabula-surface p-0.5">
                <button
                    type="button"
                    data-tabula-qb-combinator="and"
                    :aria-pressed="localGroup.combinator === 'and'"
                    class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase"
                    :class="
                        localGroup.combinator === 'and'
                            ? 'bg-tabula-accent text-white'
                            : 'text-tabula-muted hover:text-tabula-text'
                    "
                    @click="setCombinator('and')"
                >
                    {{ translate(props.schema, plugin.t, 'query_builder.and') }}
                </button>
                <button
                    type="button"
                    data-tabula-qb-combinator="or"
                    :aria-pressed="localGroup.combinator === 'or'"
                    class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase"
                    :class="
                        localGroup.combinator === 'or'
                            ? 'bg-tabula-accent text-white'
                            : 'text-tabula-muted hover:text-tabula-text'
                    "
                    @click="setCombinator('or')"
                >
                    {{ translate(props.schema, plugin.t, 'query_builder.or') }}
                </button>
            </div>

            <div class="flex flex-wrap items-center gap-1.5">
                <button
                    type="button"
                    data-tabula-qb-add-rule
                    :disabled="!canAddRule"
                    class="inline-flex min-h-7 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-45"
                    @click="addRule"
                >
                    <component :is="plusIcon" class="h-3 w-3" />
                    <span>{{ translate(props.schema, plugin.t, 'query_builder.add_rule') }}</span>
                </button>

                <button
                    v-if="currentDepth < maxDepth"
                    type="button"
                    data-tabula-qb-add-group
                    :disabled="!canAddGroup"
                    class="inline-flex min-h-7 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-45"
                    @click="addGroup"
                >
                    <component :is="plusIcon" class="h-3 w-3" />
                    <span>{{ translate(props.schema, plugin.t, 'query_builder.add_group') }}</span>
                </button>
            </div>
        </div>

        <div v-if="localGroup.rules.length > 0" class="space-y-2">
            <template v-for="(entry, index) in localGroup.rules" :key="index">
                <div v-if="isRuleGroup(entry)" class="relative">
                    <TableQueryBuilder
                        :filter="props.filter"
                        :value="entry"
                        :schema="props.schema"
                        :ui="props.ui"
                        :depth="currentDepth + 1"
                        :total-rule-count="effectiveTotalRules"
                        @update="updateChildGroup(index, $event)"
                    />
                </div>

                <div
                    v-else-if="isRuleLeaf(entry)"
                    data-tabula-qb-rule
                    class="flex flex-wrap items-center gap-1.5 rounded border border-tabula-border bg-tabula-surface p-1.5"
                >
                    <select
                        :aria-label="translate(props.schema, plugin.t, 'query_builder.field')"
                        data-tabula-qb-field
                        :value="entry.field"
                        class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                        @change="updateLeafField(index, ($event.target as HTMLSelectElement).value)"
                    >
                        <option v-for="field in fields" :key="field.key" :value="field.key">
                            {{ field.label }}
                        </option>
                    </select>

                    <select
                        :aria-label="translate(props.schema, plugin.t, 'query_builder.operator')"
                        data-tabula-qb-operator
                        :value="entry.operator"
                        class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                        @change="updateLeafOperator(index, ($event.target as HTMLSelectElement).value)"
                    >
                        <option
                            v-for="op in getOperatorsForField(resolveField(entry.field))"
                            :key="op"
                            :value="op"
                        >
                            {{ formatOperatorLabel(op) }}
                        </option>
                    </select>

                    <template v-if="!UNARY_OPERATORS.has(entry.operator)">
                        <div
                            v-if="entry.operator === 'between'"
                            class="flex items-center gap-1"
                        >
                            <input
                                :type="resolveField(entry.field)?.type === 'date' ? 'date' : 'number'"
                                step="any"
                                data-tabula-qb-value-start
                                :aria-label="`${resolveField(entry.field)?.label ?? entry.field} start`"
                                :value="getBetweenPair(entry.value)[0]"
                                class="min-h-8 w-24 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                                @input="
                                    updateBetweenSide(
                                        index,
                                        0,
                                        ($event.target as HTMLInputElement).value,
                                        resolveField(entry.field)?.type ?? 'number',
                                    )
                                "
                            />
                            <span class="text-tabula-muted">–</span>
                            <input
                                :type="resolveField(entry.field)?.type === 'date' ? 'date' : 'number'"
                                step="any"
                                data-tabula-qb-value-end
                                :aria-label="`${resolveField(entry.field)?.label ?? entry.field} end`"
                                :value="getBetweenPair(entry.value)[1]"
                                class="min-h-8 w-24 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                                @input="
                                    updateBetweenSide(
                                        index,
                                        1,
                                        ($event.target as HTMLInputElement).value,
                                        resolveField(entry.field)?.type ?? 'number',
                                    )
                                "
                            />
                        </div>

                        <div
                            v-else-if="entry.operator === 'in' || entry.operator === 'not_in'"
                            class="flex flex-wrap items-center gap-1"
                        >
                            <template v-if="resolveField(entry.field)?.options?.length">
                                <button
                                    v-for="opt in resolveField(entry.field)?.options ?? []"
                                    :key="opt.value"
                                    type="button"
                                    :data-tabula-qb-multi-option="opt.value"
                                    :aria-pressed="getMultiValues(entry.value).includes(opt.value)"
                                    class="inline-flex min-h-7 items-center rounded border px-2 py-0.5 text-[11px] font-medium"
                                    :class="
                                        getMultiValues(entry.value).includes(opt.value)
                                            ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                            : 'border-tabula-border bg-tabula-surface text-tabula-text'
                                    "
                                    @click="toggleMultiValue(index, opt.value)"
                                >
                                    {{ opt.label }}
                                </button>
                            </template>
                            <input
                                v-else
                                type="text"
                                data-tabula-qb-value
                                :aria-label="translate(props.schema, plugin.t, 'query_builder.value')"
                                :value="getMultiValues(entry.value).join(', ')"
                                placeholder="a, b, c"
                                class="min-h-8 w-36 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                                @input="onCommaMultiInput(index, $event)"
                            />
                        </div>

                        <select
                            v-else-if="
                                resolveField(entry.field)?.type === 'enum' &&
                                resolveField(entry.field)?.options?.length
                            "
                            data-tabula-qb-value
                            :aria-label="translate(props.schema, plugin.t, 'query_builder.value')"
                            :value="getScalarString(entry.value)"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @change="onTextScalarInput(index, $event)"
                        >
                            <option
                                v-for="opt in resolveField(entry.field)?.options ?? []"
                                :key="opt.value"
                                :value="opt.value"
                            >
                                {{ opt.label }}
                            </option>
                        </select>

                        <input
                            v-else-if="
                                resolveField(entry.field)?.type === 'number' ||
                                entry.operator === 'in_last_days' ||
                                entry.operator === 'in_next_days'
                            "
                            type="number"
                            step="any"
                            data-tabula-qb-value
                            :aria-label="translate(props.schema, plugin.t, 'query_builder.value')"
                            :value="getScalarString(entry.value)"
                            class="min-h-8 w-28 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onNumberScalarInput(index, $event)"
                        />

                        <input
                            v-else-if="resolveField(entry.field)?.type === 'date'"
                            type="date"
                            data-tabula-qb-value
                            :aria-label="translate(props.schema, plugin.t, 'query_builder.value')"
                            :value="getScalarString(entry.value)"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onTextScalarInput(index, $event)"
                            @change="onTextScalarInput(index, $event)"
                        />

                        <input
                            v-else
                            type="text"
                            data-tabula-qb-value
                            :aria-label="translate(props.schema, plugin.t, 'query_builder.value')"
                            :value="getScalarString(entry.value)"
                            class="min-h-8 w-36 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onTextScalarInput(index, $event)"
                        />
                    </template>

                    <button
                        type="button"
                        data-tabula-qb-remove
                        :aria-label="translate(props.schema, plugin.t, 'query_builder.remove')"
                        class="ms-auto inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-danger"
                        @click="removeEntry(index)"
                    >
                        <component :is="trashIcon" class="h-3.5 w-3.5" />
                    </button>
                </div>
            </template>
        </div>
    </div>
</template>
