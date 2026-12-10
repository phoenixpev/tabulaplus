<script setup lang="ts">
import { computed } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type {
    ImportColumnSchema,
    ImportTransformRule,
    ImportTransformType,
    TableSchema,
} from '../types/schema'

const FORBIDDEN_KEYS = new Set(['__proto__', 'constructor', 'prototype'])

const props = defineProps<{
    schema: TableSchema
    column: ImportColumnSchema
    rules: readonly ImportTransformRule[]
    defaultValue: string | number | boolean | null | undefined
    availableTransforms: readonly ImportTransformType[]
    allowCustomTransforms: boolean
    allowDefaultValues: boolean
    maxTransformsPerColumn?: number | undefined
    uiClass?: string | undefined
}>()

const emit = defineEmits<{
    'update:rules': [rules: ImportTransformRule[]]
    'update:defaultValue': [value: string | number | boolean | null]
}>()

const plugin = useTabulaContext()
const plusIcon = computed(() => resolveIcon('plus', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))
const upIcon = computed(() => resolveIcon('arrowUp', plugin.icons))
const downIcon = computed(() => resolveIcon('arrowDown', plugin.icons))

const maxRules = computed(() => Math.max(1, props.maxTransformsPerColumn ?? 5))
const canAddRule = computed(
    () =>
        props.allowCustomTransforms &&
        props.availableTransforms.length > 0 &&
        props.rules.length < maxRules.value,
)

const defaultValueText = computed<string>(() => {
    if (props.defaultValue === null || props.defaultValue === undefined) {
        return ''
    }
    return String(props.defaultValue)
})

function defaultParamsForType(type: ImportTransformType): Record<string, unknown> | undefined {
    switch (type) {
        case 'regex_replace':
            return { pattern: '', replacement: '' }
        case 'default_if_empty':
            return { value: '' }
        case 'parse_number':
            return { decimal_separator: '.', thousands_separator: ',' }
        case 'parse_boolean':
            return { true_values: ['true', 'yes', '1'], false_values: ['false', 'no', '0'] }
        case 'format_date':
            return { from_format: 'd/m/Y', to_format: 'Y-m-d' }
        case 'map_values':
            return { map: {}, fallback: 'keep' }
        case 'split_delimiter':
            return { delimiter: ',', limit: 100 }
        default:
            return undefined
    }
}

function cloneRules(): ImportTransformRule[] {
    return props.rules.map((rule) => ({
        type: rule.type,
        ...(rule.params !== undefined ? { params: { ...rule.params } } : {}),
    }))
}

function addRule(): void {
    const firstType = props.availableTransforms[0]
    if (!firstType || !canAddRule.value) {
        return
    }
    const params = defaultParamsForType(firstType)
    const next = cloneRules()
    next.push({
        type: firstType,
        ...(params !== undefined ? { params } : {}),
    })
    emit('update:rules', next)
}

function removeRule(index: number): void {
    const next = cloneRules()
    if (index < 0 || index >= next.length) {
        return
    }
    next.splice(index, 1)
    emit('update:rules', next)
}

function moveRule(index: number, delta: -1 | 1): void {
    const targetIndex = index + delta
    const next = cloneRules()
    const current = next[index]
    const target = next[targetIndex]
    if (!current || !target) {
        return
    }
    next[index] = target
    next[targetIndex] = current
    emit('update:rules', next)
}

function onRuleTypeChange(index: number, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    const nextType = target.value as ImportTransformType
    if (!props.availableTransforms.includes(nextType)) {
        return
    }
    const next = cloneRules()
    if (!next[index]) {
        return
    }
    const params = defaultParamsForType(nextType)
    next[index] = {
        type: nextType,
        ...(params !== undefined ? { params } : {}),
    }
    emit('update:rules', next)
}

function updateRuleParam(index: number, paramKey: string, value: unknown): void {
    if (FORBIDDEN_KEYS.has(paramKey)) {
        return
    }
    const next = cloneRules()
    const existing = next[index]
    if (!existing) {
        return
    }
    const nextParams = { ...(existing.params ?? {}) }
    if (value === undefined) {
        delete nextParams[paramKey]
    } else {
        nextParams[paramKey] = value
    }
    next[index] = {
        ...existing,
        params: nextParams,
    }
    emit('update:rules', next)
}

function readStringParam(rule: ImportTransformRule, key: string, fallback = ''): string {
    const raw = rule.params?.[key]
    return typeof raw === 'string' ? raw : fallback
}

function readListParam(rule: ImportTransformRule, key: string): string {
    const raw = rule.params?.[key]
    return Array.isArray(raw) ? raw.map((item) => String(item)).join(', ') : ''
}

function onListParamInput(index: number, key: string, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const items = target.value
        .split(',')
        .map((part) => part.trim())
        .filter((part) => part !== '')
    updateRuleParam(index, key, items)
}

function formatMapParam(rule: ImportTransformRule): string {
    const raw = rule.params?.['map']
    if (raw === null || raw === undefined || typeof raw !== 'object' || Array.isArray(raw)) {
        return ''
    }
    return Object.entries(raw as Record<string, unknown>)
        .map(([k, v]) => `${k}=${v === null ? '' : String(v)}`)
        .join(', ')
}

function onMapParamInput(index: number, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const map: Record<string, string> = {}
    for (const pair of target.value.split(',')) {
        const eqIdx = pair.indexOf('=')
        if (eqIdx <= 0) {
            continue
        }
        const k = pair.slice(0, eqIdx).trim()
        const v = pair.slice(eqIdx + 1).trim()
        if (k !== '' && !FORBIDDEN_KEYS.has(k)) {
            map[k] = v
        }
    }
    updateRuleParam(index, 'map', map)
}

function onLimitParamInput(index: number, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const raw = target.value.trim()
    if (raw === '') {
        updateRuleParam(index, 'limit', undefined)
        return
    }
    const num = Number(raw)
    if (Number.isFinite(num) && num > 0) {
        updateRuleParam(index, 'limit', Math.floor(num))
    }
}

function onTextParamInput(index: number, key: string, event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement || target instanceof HTMLSelectElement) {
        updateRuleParam(index, key, target.value)
    }
}

function onDefaultValueInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const trimmed = target.value
    emit('update:defaultValue', trimmed === '' ? null : trimmed)
}
</script>

<template>
    <div
        data-tabula-import-transform-editor
        class="space-y-3 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3 text-start text-xs"
        :class="props.uiClass"
    >
        <div v-if="props.allowCustomTransforms" class="space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="font-semibold text-tabula-text">
                    {{ translate(props.schema, plugin.t, 'imports.transforms.label') }} —
                    {{ props.column.label }}
                </p>
                <button
                    type="button"
                    :disabled="!canAddRule"
                    :data-tabula-import-transform-add="props.column.key"
                    class="inline-flex min-h-8 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="addRule"
                >
                    <component :is="plusIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>{{ translate(props.schema, plugin.t, 'imports.transforms.add') }}</span>
                </button>
            </div>

            <p v-if="props.rules.length === 0" class="text-tabula-muted">
                {{ translate(props.schema, plugin.t, 'imports.transforms.empty') }}
            </p>

            <div
                v-for="(rule, index) in props.rules"
                :key="`${props.column.key}-${index}-${rule.type}`"
                data-tabula-import-transform-rule
                class="space-y-2 rounded border border-tabula-border bg-tabula-surface p-2.5"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex min-w-0 flex-1 items-center gap-2">
                        <span class="shrink-0 font-mono text-[11px] text-tabula-muted">
                            #{{ index + 1 }}
                        </span>
                        <label
                            :for="`tabula-transform-type-${props.column.key}-${index}`"
                            class="sr-only"
                        >
                            {{ translate(props.schema, plugin.t, 'imports.transforms.label') }}
                        </label>
                        <select
                            :id="`tabula-transform-type-${props.column.key}-${index}`"
                            :value="rule.type"
                            class="min-h-8 flex-1 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @change="onRuleTypeChange(index, $event)"
                        >
                            <option
                                v-for="transformType in props.availableTransforms"
                                :key="transformType"
                                :value="transformType"
                            >
                                {{
                                    translate(
                                        props.schema,
                                        plugin.t,
                                        `imports.transforms.types.${transformType}`,
                                    )
                                }}
                            </option>
                        </select>
                    </div>

                    <div class="flex items-center gap-1">
                        <button
                            type="button"
                            :disabled="index === 0"
                            :aria-label="translate(props.schema, plugin.t, 'imports.transforms.move_up')"
                            :data-tabula-import-transform-up="`${props.column.key}:${index}`"
                            class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="moveRule(index, -1)"
                        >
                            <component :is="upIcon" class="h-3.5 w-3.5" />
                        </button>
                        <button
                            type="button"
                            :disabled="index === props.rules.length - 1"
                            :aria-label="translate(props.schema, plugin.t, 'imports.transforms.move_down')"
                            :data-tabula-import-transform-down="`${props.column.key}:${index}`"
                            class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="moveRule(index, 1)"
                        >
                            <component :is="downIcon" class="h-3.5 w-3.5" />
                        </button>
                        <button
                            type="button"
                            :aria-label="translate(props.schema, plugin.t, 'imports.transforms.remove')"
                            :data-tabula-import-transform-remove="`${props.column.key}:${index}`"
                            class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-danger hover:bg-rose-50 dark:hover:bg-rose-950/30 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="removeRule(index)"
                        >
                            <component :is="trashIcon" class="h-3.5 w-3.5" />
                        </button>
                    </div>
                </div>

                <!-- Structured per-transform parameters -->
                <div
                    v-if="rule.type === 'regex_replace'"
                    class="grid grid-cols-1 gap-2 sm:grid-cols-2"
                >
                    <label class="flex flex-col gap-1 text-[11px] text-tabula-muted">
                        <span>{{ translate(props.schema, plugin.t, 'imports.transforms.params.pattern') }}</span>
                        <input
                            type="text"
                            :value="readStringParam(rule, 'pattern')"
                            placeholder="/[^0-9.-]/g"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onTextParamInput(index, 'pattern', $event)"
                        />
                    </label>
                    <label class="flex flex-col gap-1 text-[11px] text-tabula-muted">
                        <span>{{ translate(props.schema, plugin.t, 'imports.transforms.params.replacement') }}</span>
                        <input
                            type="text"
                            :value="readStringParam(rule, 'replacement')"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onTextParamInput(index, 'replacement', $event)"
                        />
                    </label>
                </div>

                <div v-else-if="rule.type === 'default_if_empty'" class="flex flex-col gap-1">
                    <label class="flex flex-col gap-1 text-[11px] text-tabula-muted">
                        <span>{{ translate(props.schema, plugin.t, 'imports.transforms.params.value') }}</span>
                        <input
                            type="text"
                            :value="readStringParam(rule, 'value')"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onTextParamInput(index, 'value', $event)"
                        />
                    </label>
                </div>

                <div
                    v-else-if="rule.type === 'parse_number'"
                    class="grid grid-cols-1 gap-2 sm:grid-cols-2"
                >
                    <label class="flex flex-col gap-1 text-[11px] text-tabula-muted">
                        <span>{{ translate(props.schema, plugin.t, 'imports.transforms.params.decimal_separator') }}</span>
                        <input
                            type="text"
                            maxlength="2"
                            :value="readStringParam(rule, 'decimal_separator', '.')"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onTextParamInput(index, 'decimal_separator', $event)"
                        />
                    </label>
                    <label class="flex flex-col gap-1 text-[11px] text-tabula-muted">
                        <span>{{ translate(props.schema, plugin.t, 'imports.transforms.params.thousands_separator') }}</span>
                        <input
                            type="text"
                            maxlength="2"
                            :value="readStringParam(rule, 'thousands_separator', ',')"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onTextParamInput(index, 'thousands_separator', $event)"
                        />
                    </label>
                </div>

                <div
                    v-else-if="rule.type === 'parse_boolean'"
                    class="grid grid-cols-1 gap-2 sm:grid-cols-2"
                >
                    <label class="flex flex-col gap-1 text-[11px] text-tabula-muted">
                        <span>{{ translate(props.schema, plugin.t, 'imports.transforms.params.true_values') }}</span>
                        <input
                            type="text"
                            :value="readListParam(rule, 'true_values')"
                            placeholder="true, yes, 1"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onListParamInput(index, 'true_values', $event)"
                        />
                    </label>
                    <label class="flex flex-col gap-1 text-[11px] text-tabula-muted">
                        <span>{{ translate(props.schema, plugin.t, 'imports.transforms.params.false_values') }}</span>
                        <input
                            type="text"
                            :value="readListParam(rule, 'false_values')"
                            placeholder="false, no, 0"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onListParamInput(index, 'false_values', $event)"
                        />
                    </label>
                </div>

                <div
                    v-else-if="rule.type === 'format_date'"
                    class="grid grid-cols-1 gap-2 sm:grid-cols-2"
                >
                    <label class="flex flex-col gap-1 text-[11px] text-tabula-muted">
                        <span>{{ translate(props.schema, plugin.t, 'imports.transforms.params.from_format') }}</span>
                        <input
                            type="text"
                            :value="readStringParam(rule, 'from_format', 'd/m/Y')"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onTextParamInput(index, 'from_format', $event)"
                        />
                    </label>
                    <label class="flex flex-col gap-1 text-[11px] text-tabula-muted">
                        <span>{{ translate(props.schema, plugin.t, 'imports.transforms.params.to_format') }}</span>
                        <input
                            type="text"
                            :value="readStringParam(rule, 'to_format', 'Y-m-d')"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onTextParamInput(index, 'to_format', $event)"
                        />
                    </label>
                </div>

                <div
                    v-else-if="rule.type === 'map_values'"
                    class="grid grid-cols-1 gap-2 sm:grid-cols-3"
                >
                    <label class="flex flex-col gap-1 text-[11px] text-tabula-muted sm:col-span-2">
                        <span>{{ translate(props.schema, plugin.t, 'imports.transforms.params.map') }}</span>
                        <input
                            type="text"
                            :value="formatMapParam(rule)"
                            placeholder="paid=settled, pending=open"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onMapParamInput(index, $event)"
                        />
                    </label>
                    <label class="flex flex-col gap-1 text-[11px] text-tabula-muted">
                        <span>{{ translate(props.schema, plugin.t, 'imports.transforms.params.fallback') }}</span>
                        <select
                            :value="readStringParam(rule, 'fallback', 'keep')"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @change="onTextParamInput(index, 'fallback', $event)"
                        >
                            <option value="keep">keep</option>
                            <option value="null">null</option>
                            <option value="error">error</option>
                            <option value="default">default</option>
                        </select>
                    </label>
                </div>

                <div
                    v-else-if="rule.type === 'split_delimiter'"
                    class="grid grid-cols-1 gap-2 sm:grid-cols-2"
                >
                    <label class="flex flex-col gap-1 text-[11px] text-tabula-muted">
                        <span>{{ translate(props.schema, plugin.t, 'imports.transforms.params.delimiter') }}</span>
                        <input
                            type="text"
                            maxlength="4"
                            :value="readStringParam(rule, 'delimiter', ',')"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onTextParamInput(index, 'delimiter', $event)"
                        />
                    </label>
                    <label class="flex flex-col gap-1 text-[11px] text-tabula-muted">
                        <span>{{ translate(props.schema, plugin.t, 'imports.transforms.params.limit') }}</span>
                        <input
                            type="number"
                            min="1"
                            max="250"
                            :value="typeof rule.params?.['limit'] === 'number' ? rule.params['limit'] : ''"
                            placeholder="100"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                            @input="onLimitParamInput(index, $event)"
                        />
                    </label>
                </div>
            </div>
        </div>

        <div v-if="props.allowDefaultValues" class="flex flex-col gap-1 border-t border-tabula-border pt-2">
            <label
                :for="`tabula-import-default-${props.column.key}`"
                class="text-[11px] font-medium text-tabula-muted"
            >
                {{ translate(props.schema, plugin.t, 'imports.transforms.default_label') }}
            </label>
            <input
                :id="`tabula-import-default-${props.column.key}`"
                type="text"
                :data-tabula-import-column-default="props.column.key"
                :value="defaultValueText"
                :placeholder="translate(props.schema, plugin.t, 'imports.transforms.default_placeholder')"
                class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @input="onDefaultValueInput"
            />
        </div>
    </div>
</template>
