import type { SemanticTone } from '../types/schema'
import { isSemanticTone } from './styles'

export interface SelectCellOption {
    value: string
    label: string
    tone?: SemanticTone | undefined
}

export interface SelectedDisplayItem {
    value: string
    label: string
    toneClass: string
}

/**
 * Normalizes array (`string | number | { value, label, tone }`) or record option maps
 * into a uniform `SelectCellOption[]` list.
 */
export function normalizeSelectOptions(raw: unknown): SelectCellOption[] {
    if (raw === null || raw === undefined) {
        return []
    }

    if (Array.isArray(raw)) {
        const items: SelectCellOption[] = []
        for (const entry of raw) {
            if (typeof entry === 'string' || typeof entry === 'number') {
                const str = String(entry)
                items.push({ value: str, label: str })
                continue
            }
            if (entry !== null && typeof entry === 'object' && !Array.isArray(entry)) {
                const record = entry as Record<string, unknown>
                const rawValue = record['value']
                if (typeof rawValue !== 'string' && typeof rawValue !== 'number') {
                    continue
                }
                const value = String(rawValue)
                const rawLabel = record['label']
                const label =
                    typeof rawLabel === 'string' || typeof rawLabel === 'number'
                        ? String(rawLabel)
                        : value
                const rawTone = record['tone']
                items.push(
                    isSemanticTone(rawTone)
                        ? { value, label, tone: rawTone }
                        : { value, label },
                )
            }
        }
        return items
    }

    if (typeof raw === 'object') {
        const items: SelectCellOption[] = []
        for (const [key, val] of Object.entries(raw as Record<string, unknown>)) {
            if (typeof val === 'string' || typeof val === 'number') {
                items.push({ value: key, label: String(val) })
            }
        }
        return items
    }

    return []
}

/**
 * Resolves display label for a cell option value with precedence determined by row vs schema source.
 */
export function resolveOptionLabel(
    value: string,
    optionMap: ReadonlyMap<string, SelectCellOption>,
    hasRowOptions: boolean,
    labels?: Record<string, string>,
): string {
    const option = optionMap.get(value)
    if (hasRowOptions) {
        return option?.label ?? labels?.[value] ?? value
    }
    return labels?.[value] ?? option?.label ?? value
}

/**
 * Resolves semantic tone for a cell option value with row-option precedence and fallback tone.
 */
export function resolveOptionTone(
    value: string,
    optionMap: ReadonlyMap<string, SelectCellOption>,
    hasRowOptions: boolean,
    colors?: Record<string, SemanticTone>,
    defaultTone: SemanticTone = 'neutral',
): SemanticTone {
    const option = optionMap.get(value)
    if (hasRowOptions) {
        return option?.tone ?? colors?.[value] ?? defaultTone
    }
    return colors?.[value] ?? option?.tone ?? defaultTone
}
