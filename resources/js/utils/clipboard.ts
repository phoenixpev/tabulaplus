import { formatDate, formatMoney, formatNumber } from '../formatters'
import type { ClipboardFormat, TabulaFormatters } from '../types/components'
import type { ColumnSchema, TableSchema } from '../types/schema'
import type { TableRow } from '../types/wire'
import { coerceAttachmentCellValue } from './attachments'
import { isTruthyCellValue, resolveMoneyCurrency } from './cellValues'

/**
 * Copies `text` to the system clipboard using the async Clipboard API with a
 * hidden-textarea `document.execCommand('copy')` fallback that restores focus.
 */
export async function copyTextToClipboard(text: string): Promise<boolean> {
    if (
        typeof navigator !== 'undefined' &&
        navigator.clipboard &&
        typeof navigator.clipboard.writeText === 'function'
    ) {
        try {
            await navigator.clipboard.writeText(text)
            return true
        } catch {
            // Fall back to execCommand when Clipboard API is denied or unavailable.
        }
    }

    if (
        typeof document === 'undefined' ||
        !document.body ||
        typeof document.execCommand !== 'function'
    ) {
        return false
    }

    const textarea = document.createElement('textarea')
    textarea.value = text
    textarea.setAttribute('readonly', '')
    textarea.setAttribute('aria-hidden', 'true')
    textarea.style.position = 'fixed'
    textarea.style.top = '0'
    textarea.style.left = '-9999px'
    textarea.style.opacity = '0'

    const previousFocus =
        document.activeElement instanceof HTMLElement ? document.activeElement : null

    document.body.appendChild(textarea)
    try {
        textarea.focus({ preventScroll: true })
        textarea.select()
        textarea.setSelectionRange?.(0, text.length)
        return Boolean(document.execCommand('copy'))
    } catch {
        return false
    } finally {
        textarea.remove()
        if (previousFocus?.isConnected) {
            previousFocus.focus({ preventScroll: true })
        }
    }
}

/**
 * Formats a row cell into its display string for clipboard/diff output,
 * preserving the MaskedTextCell zero-leak invariant (never exposing unmasked plaintext).
 */
export function formatCellDisplayValue(
    row: TableRow,
    column: ColumnSchema,
    schema: TableSchema,
    formatters?: TabulaFormatters,
): string {
    const raw = row.cells[column.key]
    const componentProps: Record<string, unknown> = {
        ...column.component.props,
        ...(row._component_props?.[column.key] ?? {}),
    }
    const emptyText =
        typeof componentProps['empty_text'] === 'string' ? componentProps['empty_text'] : '—'

    if (column.component.name === 'tabula:masked-text') {
        if (raw === null || raw === undefined || raw === '') {
            return emptyText
        }
        return String(raw)
    }

    if (column.component.name === 'tabula:attachment') {
        const attachmentValue = coerceAttachmentCellValue(raw, componentProps)
        if (!attachmentValue || attachmentValue.items.length === 0) {
            return emptyText
        }
        return attachmentValue.items
            .map((item) => item.name)
            .filter((name) => name !== '')
            .join(', ') || emptyText
    }

    if (column.component.name === 'tabula:money' || column.component.name === 'tabula:editable-money') {
        const currency = resolveMoneyCurrency(row, column, componentProps)
        const inCents =
            typeof componentProps['in_cents'] === 'boolean' ? componentProps['in_cents'] : true
        const locale =
            typeof componentProps['locale'] === 'string' ? componentProps['locale'] : schema.locale
        return formatMoney(
            raw as number | string | null | undefined,
            currency,
            {
                locale,
                timezone: schema.timezone,
                column,
                row,
                inCents,
                emptyText,
            },
            formatters,
        )
    }

    if (
        column.component.name === 'tabula:number' ||
        column.component.name === 'tabula:editable-number'
    ) {
        const locale =
            typeof componentProps['locale'] === 'string' ? componentProps['locale'] : schema.locale
        return formatNumber(
            raw as number | string | null | undefined,
            {
                locale,
                timezone: schema.timezone,
                column,
                row,
                decimals:
                    typeof componentProps['decimals'] === 'number'
                        ? componentProps['decimals']
                        : undefined,
                prefix:
                    typeof componentProps['prefix'] === 'string'
                        ? componentProps['prefix']
                        : undefined,
                suffix:
                    typeof componentProps['suffix'] === 'string'
                        ? componentProps['suffix']
                        : undefined,
                emptyText,
            },
            formatters,
        )
    }

    if (column.component.name === 'tabula:progress') {
        if (raw === null || raw === undefined || raw === '') {
            return emptyText
        }
        const numeric = typeof raw === 'number' ? raw : Number(raw)
        if (!Number.isFinite(numeric)) {
            return String(raw)
        }
        const decimals =
            typeof componentProps['decimals'] === 'number' ? componentProps['decimals'] : 0
        const locale =
            typeof componentProps['locale'] === 'string' ? componentProps['locale'] : schema.locale
        if (componentProps['as_percentage'] !== false) {
            const minBound = typeof componentProps['min'] === 'number' ? componentProps['min'] : 0
            const maxBound =
                typeof componentProps['max'] === 'number' ? componentProps['max'] : 100
            const span = maxBound - minBound
            const pct = span > 0 ? Math.min(100, Math.max(0, ((numeric - minBound) / span) * 100)) : 0
            return `${formatNumber(pct, { locale, timezone: schema.timezone, decimals }, formatters)}%`
        }
        return formatNumber(
            numeric,
            {
                locale,
                timezone: schema.timezone,
                column,
                row,
                decimals,
                prefix:
                    typeof componentProps['prefix'] === 'string'
                        ? componentProps['prefix']
                        : undefined,
                suffix:
                    typeof componentProps['suffix'] === 'string'
                        ? componentProps['suffix']
                        : undefined,
            },
            formatters,
        )
    }

    if (column.component.name === 'tabula:date' || column.component.name === 'tabula:editable-date') {
        const timezone =
            typeof componentProps['timezone'] === 'string'
                ? componentProps['timezone']
                : schema.timezone
        const format =
            typeof componentProps['format'] === 'string'
                ? componentProps['format']
                : componentProps['with_time'] === true
                  ? 'datetime'
                  : 'date'
        return formatDate(
            raw as string | number | null | undefined,
            {
                locale: schema.locale,
                timezone,
                column,
                row,
                format,
                emptyText,
            },
            formatters,
        )
    }

    if (
        column.component.name === 'tabula:boolean' ||
        column.component.name === 'tabula:checkbox' ||
        column.component.name === 'tabula:toggle'
    ) {
        if (raw === null || raw === undefined || raw === '') {
            return emptyText
        }
        const isToggle = column.component.name === 'tabula:toggle'
        const trueLabel = isToggle
            ? String(componentProps['on_label'] ?? componentProps['true_label'] ?? 'On')
            : String(componentProps['true_label'] ?? componentProps['on_label'] ?? 'Yes')
        const falseLabel = isToggle
            ? String(componentProps['off_label'] ?? componentProps['false_label'] ?? 'Off')
            : String(componentProps['false_label'] ?? componentProps['off_label'] ?? 'No')
        return isTruthyCellValue(raw) ? trueLabel : falseLabel
    }

    if (
        column.component.name === 'tabula:badge' ||
        column.component.name === 'tabula:select' ||
        column.component.name === 'tabula:status-dot'
    ) {
        if (raw === null || raw === undefined || raw === '') {
            const placeholder =
                typeof componentProps['placeholder'] === 'string'
                    ? componentProps['placeholder']
                    : emptyText
            return placeholder
        }
        const rawKey = String(raw)
        const labels = componentProps['labels']
        if (labels !== null && typeof labels === 'object' && !Array.isArray(labels)) {
            const mapped = (labels as Record<string, unknown>)[rawKey]
            if (typeof mapped === 'string') {
                return mapped
            }
        }
        const options = componentProps['options']
        if (Array.isArray(options)) {
            const match = options.find(
                (opt): opt is { value: unknown; label: unknown } =>
                    opt !== null &&
                    typeof opt === 'object' &&
                    String((opt as Record<string, unknown>)['value']) === rawKey,
            )
            if (match && typeof match.label === 'string') {
                return match.label
            }
        }
        return rawKey
    }

    if (column.component.name === 'tabula:tag-list') {
        if (!Array.isArray(raw) || raw.length === 0) {
            return emptyText
        }
        return raw
            .map((entry) => {
                if (typeof entry === 'string') {
                    return entry
                }
                if (entry !== null && typeof entry === 'object') {
                    const obj = entry as Record<string, unknown>
                    return String(obj['label'] ?? obj['value'] ?? '')
                }
                return String(entry)
            })
            .filter((part) => part !== '')
            .join(', ')
    }

    if (raw === null || raw === undefined || raw === '') {
        return emptyText
    }

    if (typeof raw === 'object') {
        return JSON.stringify(raw)
    }

    return String(raw)
}

function sanitizeTsvCell(value: string): string {
    return value.replace(/[\t\r\n]+/g, ' ')
}

function sanitizeMarkdownCell(value: string): string {
    return value.replace(/\|/g, '\\|').replace(/[\r\n]+/g, ' ')
}

/**
 * Formats rows across the given visible columns into TSV, Markdown table, or JSON.
 */
export function formatRowsForClipboard(
    rows: readonly TableRow[],
    columns: readonly ColumnSchema[],
    schema: TableSchema,
    format: ClipboardFormat,
    formatters?: TabulaFormatters,
): string {
    if (format === 'json') {
        const records = rows.map((row) => {
            const entry: Record<string, string> = {}
            for (const col of columns) {
                entry[col.key] = formatCellDisplayValue(row, col, schema, formatters)
            }
            return entry
        })
        return JSON.stringify(records, null, 2)
    }

    if (format === 'markdown') {
        const headerLine = `| ${columns.map((col) => sanitizeMarkdownCell(col.label)).join(' | ')} |`
        const separatorLine = `| ${columns.map(() => '---').join(' | ')} |`
        const dataLines = rows.map(
            (row) =>
                `| ${columns
                    .map((col) =>
                        sanitizeMarkdownCell(formatCellDisplayValue(row, col, schema, formatters)),
                    )
                    .join(' | ')} |`,
        )
        return [headerLine, separatorLine, ...dataLines].join('\n')
    }

    const headerLine = columns.map((col) => sanitizeTsvCell(col.label)).join('\t')
    const dataLines = rows.map((row) =>
        columns
            .map((col) => sanitizeTsvCell(formatCellDisplayValue(row, col, schema, formatters)))
            .join('\t'),
    )
    return [headerLine, ...dataLines].join('\n')
}
