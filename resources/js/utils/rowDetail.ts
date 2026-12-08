import type { RowDetailSection } from '../types/wire'
import { isPlainRecord } from './guards'

export interface KeyValuePair {
    label: string
    value: string
}

export interface StatItem {
    label: string
    value: string
    helper?: string | undefined
}

/** Resolves the sub-table key referenced by a `sub_table` row detail section. */
export function resolveSubTableKey(section: RowDetailSection): string {
    const subTableKey = section.data['sub_table_key']
    if (typeof subTableKey === 'string' && subTableKey !== '') {
        return subTableKey
    }
    const subTable = section.data['sub_table']
    if (typeof subTable === 'string' && subTable !== '') {
        return subTable
    }
    return section.key
}

/** Formats arbitrary section field or stat values for row detail display. */
export function formatDetailValue(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—'
    }
    if (typeof value === 'boolean') {
        return value ? 'Yes' : 'No'
    }
    if (typeof value === 'object') {
        return JSON.stringify(value)
    }
    return String(value)
}

/** Normalizes `fields` or `key_value` detail section payloads into KeyValuePair entries. */
export function extractKeyValuePairs(data: Record<string, unknown>): KeyValuePair[] {
    const items = data['items'] ?? data['fields']
    if (Array.isArray(items)) {
        return items
            .filter(isPlainRecord)
            .map((entry) => ({
                label: String(entry['label'] ?? entry['key'] ?? ''),
                value: formatDetailValue(entry['value']),
            }))
    }
    const entriesObj = data['entries']
    const source = isPlainRecord(entriesObj) ? entriesObj : data
    return Object.entries(source).map(([label, val]) => ({
        label,
        value: formatDetailValue(val),
    }))
}

/** Normalizes `stats` detail section payloads into StatItem entries. */
export function extractStats(data: Record<string, unknown>): StatItem[] {
    const items = data['items'] ?? data['stats']
    if (Array.isArray(items)) {
        return items
            .filter(isPlainRecord)
            .map((entry) => ({
                label: String(entry['label'] ?? ''),
                value: formatDetailValue(entry['value']),
                helper: typeof entry['helper'] === 'string' ? entry['helper'] : undefined,
            }))
    }
    return Object.entries(data).map(([label, val]) => ({
        label,
        value: formatDetailValue(val),
    }))
}

/** Safely extracts plain component props from a custom row detail section. */
export function resolveSectionComponentProps(section: RowDetailSection): Record<string, unknown> {
    const raw = section.data['props']
    return isPlainRecord(raw) ? raw : {}
}
