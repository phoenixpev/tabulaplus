import type { QueryBuilderFieldSchema, QueryBuilderFieldType } from '../types/schema'
import type { FilterValue, QueryBuilderRuleGroup, QueryBuilderRuleLeaf } from '../types/state'

export const OPERATORS_BY_TYPE: Record<QueryBuilderFieldType, readonly string[]> = {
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
    date: [
        'on',
        'before',
        'after',
        'between',
        'in_last_days',
        'in_next_days',
        'is_empty',
        'is_not_empty',
    ],
    boolean: ['is_true', 'is_false'],
}

export const UNARY_OPERATORS = new Set(['is_empty', 'is_not_empty', 'is_true', 'is_false'])

/** Type guard for a valid QueryBuilderFieldSchema entry in filter metadata. */
export function isFieldSchemaCandidate(item: unknown): item is QueryBuilderFieldSchema {
    return (
        item !== null &&
        typeof item === 'object' &&
        typeof (item as { key?: unknown }).key === 'string' &&
        typeof (item as { label?: unknown }).label === 'string' &&
        typeof (item as { type?: unknown }).type === 'string'
    )
}

/** Type guard for a nested QueryBuilder rule group. */
export function isRuleGroup(node: unknown): node is QueryBuilderRuleGroup {
    return (
        node !== null &&
        typeof node === 'object' &&
        ('combinator' in node || 'rules' in node) &&
        Array.isArray((node as { rules?: unknown }).rules)
    )
}

/** Type guard for a leaf QueryBuilder predicate rule. */
export function isRuleLeaf(node: unknown): node is QueryBuilderRuleLeaf {
    return (
        node !== null &&
        typeof node === 'object' &&
        !isRuleGroup(node) &&
        typeof (node as { field?: unknown }).field === 'string' &&
        typeof (node as { operator?: unknown }).operator === 'string'
    )
}

/** Normalizes any FilterValue into a valid root QueryBuilderRuleGroup structure. */
export function normalizeGroup(val: FilterValue): QueryBuilderRuleGroup {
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

/** Counts total leaf predicate rules recursively inside a QueryBuilder rule group. */
export function countLeafRules(group: QueryBuilderRuleGroup): number {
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

/** Returns the supported operator keys for a field schema, falling back by field type. */
export function getOperatorsForField(
    field: QueryBuilderFieldSchema | undefined,
): readonly string[] {
    if (!field) {
        return OPERATORS_BY_TYPE.text
    }
    if (Array.isArray(field.operators) && field.operators.length > 0) {
        return field.operators
    }
    return OPERATORS_BY_TYPE[field.type] ?? OPERATORS_BY_TYPE.text
}

/** Computes the initial default leaf value for a field and operator combination. */
export function defaultValueForOperator(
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

/** Extracts a [start, end] string pair for `between` operator values across array or object encodings. */
export function getBetweenPair(val: QueryBuilderRuleLeaf['value']): [string, string] {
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

/** Normalizes multi-value `in` / `not_in` leaf values into a string array. */
export function getMultiValues(val: QueryBuilderRuleLeaf['value']): string[] {
    return Array.isArray(val) ? val.map((v) => String(v)) : []
}

/** Extracts a string representation of a scalar leaf value, returning '' for objects or arrays. */
export function getScalarString(val: QueryBuilderRuleLeaf['value']): string {
    if (val === null || val === undefined || Array.isArray(val) || typeof val === 'object') {
        return ''
    }
    return String(val)
}
