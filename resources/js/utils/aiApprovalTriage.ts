import { formatMoney, formatNumber } from '../formatters'
import type {
    AiApprovalCurrencyTotal,
    AiApprovalFilterChip,
    AiApprovalPriorityCallout,
} from '../types/wire'

const TRIAGE_CALLOUT_CLASSES: Record<AiApprovalPriorityCallout['severity'], string> = {
    critical:
        'border-rose-300 bg-rose-50/70 text-rose-900 dark:border-rose-700/70 dark:bg-rose-950/30 dark:text-rose-200',
    warning:
        'border-amber-300 bg-amber-50/70 text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/30 dark:text-amber-200',
    info:
        'border-sky-200 bg-sky-50/70 text-sky-900 dark:border-sky-800/70 dark:bg-sky-950/30 dark:text-sky-200',
}

const TRIAGE_CHIP_TONE_CLASSES: Record<AiApprovalFilterChip['tone'], string> = {
    danger:
        'border-rose-300 bg-rose-50/80 text-rose-900 hover:bg-rose-100/80 dark:border-rose-700/70 dark:bg-rose-950/30 dark:text-rose-200 dark:hover:bg-rose-950/50',
    warning:
        'border-amber-300 bg-amber-50/80 text-amber-900 hover:bg-amber-100/80 dark:border-amber-700/70 dark:bg-amber-950/30 dark:text-amber-200 dark:hover:bg-amber-950/50',
    info:
        'border-sky-300 bg-sky-50/80 text-sky-900 hover:bg-sky-100/80 dark:border-sky-700/70 dark:bg-sky-950/30 dark:text-sky-200 dark:hover:bg-sky-950/50',
    neutral:
        'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
}

/**
 * Format a single major-unit currency amount for approval triage metrics.
 */
export function formatTriageAmount(
    amount: number,
    currency: string,
    locale = 'en',
): string {
    const normalizedCurrency = currency.trim().toUpperCase() || 'USD'
    if (!/^[A-Z]{3}$/.test(normalizedCurrency)) {
        return `${normalizedCurrency} ${formatNumber(amount, { locale })}`
    }
    try {
        return formatMoney(amount, normalizedCurrency, { locale, inCents: false })
    } catch {
        return `${normalizedCurrency} ${formatNumber(amount, { locale })}`
    }
}

/**
 * Format multi-currency approval triage exposure totals into a readable summary string.
 */
export function formatTriageCurrencyTotals(
    totals: readonly AiApprovalCurrencyTotal[],
    locale = 'en',
): string {
    if (totals.length === 0) {
        return '—'
    }

    return totals
        .map((entry) => formatTriageAmount(entry.sum, entry.currency, locale))
        .join(' · ')
}

/**
 * Format an SLA duration in hours into a compact human-readable label.
 */
export function formatTriageHours(hours: number | null | undefined): string {
    if (hours === null || hours === undefined || !Number.isFinite(hours) || hours < 0) {
        return '—'
    }
    if (hours === 0) {
        return '0h'
    }
    if (hours < 1) {
        return `${Math.max(1, Math.round(hours * 60))}m`
    }
    if (hours < 48) {
        const rounded = Number(hours.toFixed(1))
        return `${rounded}h`
    }

    const totalHours = Math.round(hours)
    const days = Math.floor(totalHours / 24)
    const remainingHours = totalHours % 24
    return remainingHours > 0 ? `${days}d ${remainingHours}h` : `${days}d`
}

/**
 * Resolve semantic border/surface/text classes for a triage priority callout severity.
 */
export function resolveTriageCalloutClasses(
    severity: AiApprovalPriorityCallout['severity'],
): string {
    return TRIAGE_CALLOUT_CLASSES[severity] ?? TRIAGE_CALLOUT_CLASSES.info
}

/**
 * Resolve semantic Tailwind classes for a validated triage filter chip button.
 */
export function resolveTriageChipClasses(
    tone: AiApprovalFilterChip['tone'],
    isActive = false,
): string {
    const base = TRIAGE_CHIP_TONE_CLASSES[tone] ?? TRIAGE_CHIP_TONE_CLASSES.neutral
    return isActive ? `${base} ring-2 ring-tabula-accent ring-offset-1` : base
}
