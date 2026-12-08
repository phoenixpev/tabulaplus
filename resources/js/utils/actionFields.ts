import type {
    ActionFieldCondition,
    ActionFieldOption,
    ActionFieldSchema,
    ActionSchema,
} from '../types/schema'

/**
 * Evaluates a declarative action field visibility or required condition against current values.
 * Uses loose equality (`==`) to match PHP `ActionField::evaluateCondition`.
 */
export function evaluateActionFieldCondition(
    condition: ActionFieldCondition | null | undefined,
    values: Record<string, unknown>,
): boolean {
    if (!condition) {
        return true
    }

    const actual = values[condition.field] ?? null
    const expected = condition.value

    switch (condition.operator) {
        case '=':
            // Intentional loose equality to match PHP ActionField::evaluateCondition ($actual == $expected).
            return actual == expected
        case '!=':
            return actual != expected
        case 'in':
            return Array.isArray(expected) && expected.some((item) => item == actual)
        case 'not_in':
            return Array.isArray(expected) && !expected.some((item) => item == actual)
        case 'truthy':
            return Boolean(actual)
        case 'falsy':
            return !Boolean(actual)
        default:
            return false
    }
}

/**
 * Returns true when an action or quick-create field is visible under current values.
 */
export function isActionFieldVisible(
    field: ActionFieldSchema,
    values: Record<string, unknown>,
): boolean {
    return evaluateActionFieldCondition(field.visible_when, values)
}

/**
 * Returns true when an action or quick-create field is required under current values.
 */
export function isActionFieldRequired(
    field: ActionFieldSchema,
    values: Record<string, unknown>,
): boolean {
    if (field.required === true) {
        return true
    }
    return field.required_when
        ? evaluateActionFieldCondition(field.required_when, values)
        : false
}

/**
 * Resolves static or dependent parent-mapped select options for an action/quick-create field.
 */
export function resolveActionFieldOptions(
    field: ActionFieldSchema,
    values: Record<string, unknown>,
): readonly ActionFieldOption[] {
    if (field.options_map) {
        const parentVal = values[field.options_map.field]
        const parentKey =
            parentVal !== null && parentVal !== undefined ? String(parentVal) : ''
        return field.options_map.options[parentKey] ?? []
    }
    return field.options ?? []
}

/**
 * Returns true when an action operates in bulk-edit mode (checkbox-gated per-field updates).
 */
export function isBulkEditAction(action: ActionSchema): boolean {
    return (
        action.bulk_edit === true ||
        action.key === 'bulk_edit' ||
        action.fields.some((field) => field.bulk_edit === true)
    )
}

/**
 * Recursively flattens `ActionSchema` entries, expanding `group` actions into leaf actions.
 */
export function flattenActions(actions: readonly ActionSchema[]): ActionSchema[] {
    const out: ActionSchema[] = []
    for (const action of actions) {
        if (action.type === 'group') {
            out.push(...flattenActions(action.actions))
        } else {
            out.push(action)
        }
    }
    return out
}

/**
 * Builds the initial field value dictionary from action field defaults/types.
 */
export function buildInitialFieldValues(
    fields: readonly ActionFieldSchema[],
): Record<string, unknown> {
    const values: Record<string, unknown> = {}
    for (const field of fields) {
        if (field.default !== undefined) {
            values[field.name] = field.default
        } else if (field.type === 'checkbox') {
            values[field.name] = false
        } else {
            values[field.name] = ''
        }
    }
    return values
}

/**
 * Builds initial quick-create values, layering known `prefillValues` over schema field defaults.
 */
export function buildQuickCreateFieldValues(
    fields: readonly ActionFieldSchema[],
    prefillValues?: Record<string, unknown> | undefined,
): Record<string, unknown> {
    const values = buildInitialFieldValues(fields)
    if (!prefillValues) {
        return values
    }
    for (const field of fields) {
        if (Object.hasOwn(prefillValues, field.name) && prefillValues[field.name] !== undefined) {
            values[field.name] = prefillValues[field.name]
        }
    }
    return values
}

/**
 * Checks whether a row's selection cohort matches every key/value in `activeCohort`.
 */
export function cohortsMatch(
    rowCohort: Record<string, unknown> | undefined,
    activeCohort: Record<string, unknown>,
): boolean {
    const keys = Object.keys(activeCohort)
    if (keys.length === 0) {
        return true
    }
    if (!rowCohort) {
        return false
    }
    for (const key of keys) {
        if (rowCohort[key] !== activeCohort[key]) {
            return false
        }
    }
    return true
}

/**
 * Strips the first matching validation error key prefix (e.g. `'input.'` or `'values.'`).
 */
export function stripErrorKeyPrefix(key: string, prefixes: readonly string[]): string {
    for (const prefix of prefixes) {
        if (key.startsWith(prefix)) {
            return key.slice(prefix.length)
        }
    }
    return key
}
