import { formatDate, formatNumber, translate } from '../formatters'
import type { FilterOption, FilterSchema, TableSchema } from '../types/schema'
import type { FilterValue } from '../types/state'

/** Formats an active filter value into a human-readable filter chip label. */
export function formatFilterChipValue(
    filter: FilterSchema,
    value: FilterValue,
    schema: TableSchema,
    cachedOptions?: readonly FilterOption[],
): string {
    const lookupOptions =
        cachedOptions && cachedOptions.length > 0 ? cachedOptions : (filter.options ?? [])

    if (typeof value === 'boolean') {
        return value
            ? translate(schema, undefined, 'filters.yes')
            : translate(schema, undefined, 'filters.no')
    }

    if (typeof value === 'string' || typeof value === 'number') {
        const strVal = String(value)
        if (filter.type === 'boolean') {
            if (strVal === '1' || strVal === 'true') {
                return translate(schema, undefined, 'filters.yes')
            }
            if (strVal === '0' || strVal === 'false') {
                return translate(schema, undefined, 'filters.no')
            }
        }
        if (filter.type === 'trashed') {
            if (strVal === 'with') {
                return translate(schema, undefined, 'filters.with_trashed')
            }
            if (strVal === 'only') {
                return translate(schema, undefined, 'filters.only_trashed')
            }
        }
        if (filter.type === 'has_relation') {
            if (strVal === 'has') {
                return 'Has relation'
            }
            if (strVal === 'doesnt_have') {
                return 'Without relation'
            }
        }
        const matched = lookupOptions.find((opt) => opt.value === strVal)
        return matched ? matched.label : strVal
    }

    if (Array.isArray(value)) {
        return value
            .map((entry) => {
                const matched = lookupOptions.find((opt) => opt.value === entry)
                return matched ? matched.label : String(entry)
            })
            .join(', ')
    }

    if (value !== null && typeof value === 'object') {
        const obj = value as Record<string, unknown>
        if (typeof obj['preset'] === 'string') {
            return translate(schema, undefined, `filters.presets.${obj['preset']}`)
        }
        if ('from' in obj || 'to' in obj) {
            const from =
                typeof obj['from'] === 'string' && obj['from'] !== ''
                    ? formatDate(obj['from'], {
                          locale: schema.locale,
                          timezone: schema.timezone,
                      })
                    : '…'
            const to =
                typeof obj['to'] === 'string' && obj['to'] !== ''
                    ? formatDate(obj['to'], {
                          locale: schema.locale,
                          timezone: schema.timezone,
                      })
                    : '…'
            return `${from} → ${to}`
        }
        if ('min' in obj || 'max' in obj) {
            const min =
                obj['min'] !== undefined && obj['min'] !== ''
                    ? formatNumber(Number(obj['min']), { locale: schema.locale })
                    : '…'
            const max =
                obj['max'] !== undefined && obj['max'] !== ''
                    ? formatNumber(Number(obj['max']), { locale: schema.locale })
                    : '…'
            return `${min} – ${max}`
        }
        if ('op' in obj && 'count' in obj) {
            const opSymbol = obj['op'] === 'gte' ? '>=' : obj['op'] === 'lte' ? '<=' : '='
            return `${opSymbol} ${String(obj['count'])}`
        }
        if ('combinator' in obj && Array.isArray(obj['rules'])) {
            const comb = String(obj['combinator']).toUpperCase()
            const count = obj['rules'].length
            return `${count} ${count === 1 ? 'rule' : 'rules'} (${comb})`
        }
    }

    return String(value)
}
