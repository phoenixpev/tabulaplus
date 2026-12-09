import { formatDateWindowLabel, translate } from '../formatters'
import type {
    AiBriefScopeChip,
    AiBriefSnapshot,
    FormattedAiBrief,
    TabulaTranslator,
} from '../types/components'
import type { FilterOption, TableSchema } from '../types/schema'
import type { NonPaginatedTableQueryState } from '../types/state'
import type { AiBriefFormat, AiSummaryAnomaly, AiSummaryResponse } from '../types/wire'
import { copyTextToClipboard } from './clipboard'
import { formatFilterChipValue } from './filterChips'
import { isEmptyFilterValue } from './queryState'
import { isSameOriginSafeUrl, sanitizeSafeUrl } from './url'

export interface AiExecutiveBriefInput {
    summary: AiSummaryResponse
    queryState: NonPaginatedTableQueryState
    schema: TableSchema
    snapshot?: AiBriefSnapshot | null | undefined
    cachedFilterOptions?: Record<string, readonly FilterOption[]> | undefined
    translator?: TabulaTranslator | undefined
}

export interface CopyAiBriefResult {
    ok: boolean
    usedRichHtml: boolean
    brief: FormattedAiBrief
    reason?: 'clipboard_blocked' | 'snapshot_failed' | undefined
}

const ASCII_CONTROL_AND_BIDI =
    /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F\u202A-\u202E\u2066-\u2069]/g

const UNSAFE_SNAPSHOT_URL_CHARS =
    /[\u0000-\u001F\u007F\u202A-\u202E\u2066-\u2069\s\\<>"'`|]/

const SAFE_SNAPSHOT_ID_RE = /^[A-Za-z0-9_-]{8,64}$/

const EMAIL_SEVERITY_STYLES: Record<
    AiSummaryAnomaly['severity'],
    { border: string; bg: string; color: string }
> = {
    info: { border: '#bae6fd', bg: '#f0f9ff', color: '#0c4a6e' },
    warning: { border: '#fcd34d', bg: '#fffbeb', color: '#78350f' },
    critical: { border: '#fda4af', bg: '#fff1f2', color: '#881337' },
}

function sanitizeBriefText(
    raw: string | null | undefined,
    options?: { singleLine?: boolean | undefined; maxLength?: number | undefined },
): string {
    if (typeof raw !== 'string') {
        return ''
    }

    let cleaned = raw.replace(ASCII_CONTROL_AND_BIDI, '').replace(/\r\n|\r/g, '\n')
    if (options?.singleLine) {
        cleaned = cleaned.replace(/[\t\n ]+/g, ' ').trim()
    } else {
        cleaned = cleaned.replace(/\t/g, ' ').trim()
    }

    if (options?.maxLength !== undefined && options.maxLength > 0) {
        const chars = Array.from(cleaned)
        if (chars.length > options.maxLength) {
            cleaned = chars.slice(0, options.maxLength).join('').trimEnd()
        }
    }

    return cleaned
}

function humanizeTableName(name: string): string {
    const clean = sanitizeBriefText(name, { singleLine: true })
    if (clean === '') {
        return ''
    }
    return clean
        .replace(/[_-]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim()
        .split(' ')
        .map((word) => (word.length > 0 ? word.charAt(0).toUpperCase() + word.slice(1) : ''))
        .join(' ')
}

/**
 * Resolves and sanitizes the executive brief heading title from schema configuration.
 */
export function resolveBriefTitle(schema: TableSchema): string {
    const fromAi = sanitizeBriefText(schema.ai?.brief_title, {
        singleLine: true,
        maxLength: 120,
    })
    if (fromAi !== '') {
        return fromAi
    }

    const fromPrintable = sanitizeBriefText(schema.printable_config?.title, {
        singleLine: true,
        maxLength: 120,
    })
    if (fromPrintable !== '') {
        return fromPrintable
    }

    const fromName = sanitizeBriefText(humanizeTableName(schema.name), {
        singleLine: true,
        maxLength: 120,
    })
    return fromName !== '' ? fromName : 'Table Summary'
}

function formatDateWindowChipValue(
    state: NonPaginatedTableQueryState,
    locale: string,
): string {
    if (state.date_period && state.date_start) {
        return formatDateWindowLabel(
            state.date_start,
            state.date_end ?? state.date_start,
            state.date_period,
            locale || 'en',
        )
    }
    if (state.date_start || state.date_end) {
        return `${state.date_start ?? '…'} → ${state.date_end ?? '…'}`
    }
    return state.date_period ?? ''
}

/**
 * Extracts active scope summary chips from a frozen non-paginated query state in deterministic order.
 */
export function extractBriefScopeChips(
    state: NonPaginatedTableQueryState,
    schema: TableSchema,
    cachedFilterOptions?: Record<string, readonly FilterOption[]>,
): AiBriefScopeChip[] {
    const chips: AiBriefScopeChip[] = []

    const defaultTab = schema.tabs[0]?.key ?? null
    if (state.tab !== null && state.tab !== '' && state.tab !== defaultTab) {
        const matchedTab = schema.tabs.find((t) => t.key === state.tab)
        const tabValue = sanitizeBriefText(matchedTab?.label ?? state.tab, { singleLine: true })
        if (tabValue !== '') {
            chips.push({ kind: 'tab', label: 'Tab', value: tabValue })
        }
    }

    const searchValue = sanitizeBriefText(state.search, { singleLine: true })
    if (searchValue !== '') {
        chips.push({ kind: 'search', label: 'Search', value: searchValue })
    }

    for (const presetKey of state.filter_presets) {
        if (presetKey === '') {
            continue
        }
        const matchedPreset = schema.filter_presets?.find((p) => p.key === presetKey)
        const presetValue = sanitizeBriefText(matchedPreset?.label ?? presetKey, {
            singleLine: true,
        })
        if (presetValue !== '') {
            chips.push({ kind: 'preset', label: 'Preset', value: presetValue })
        }
    }

    for (const filter of schema.filters) {
        const rawVal = state.filters[filter.key]
        if (rawVal === undefined || isEmptyFilterValue(rawVal)) {
            continue
        }
        const label = sanitizeBriefText(filter.label, { singleLine: true })
        const value = sanitizeBriefText(
            formatFilterChipValue(filter, rawVal, schema, cachedFilterOptions?.[filter.key]),
            { singleLine: true },
        )
        if (label !== '' && value !== '') {
            chips.push({ kind: 'filter', label, value })
        }
    }

    if (state.date_start || state.date_end || state.date_period) {
        const windowValue = sanitizeBriefText(formatDateWindowChipValue(state, schema.locale), {
            singleLine: true,
        })
        if (windowValue !== '') {
            chips.push({ kind: 'date_window', label: 'Date window', value: windowValue })
        }
    }

    if (state.group_by !== null && state.group_by !== '') {
        const matchedGroup = schema.group_by_options.find((opt) => opt.key === state.group_by)
        const groupValue = sanitizeBriefText(matchedGroup?.label ?? state.group_by, {
            singleLine: true,
        })
        if (groupValue !== '') {
            chips.push({ kind: 'group_by', label: 'Grouped by', value: groupValue })
        }
    }

    if (state.sort.length > 0) {
        const sortParts = state.sort
            .map((clause) => {
                const col = schema.columns.find((c) => c.key === clause.column)
                const colLabel = sanitizeBriefText(col?.label ?? clause.column, {
                    singleLine: true,
                })
                const dirLabel = clause.direction === 'desc' ? 'Desc' : 'Asc'
                return colLabel !== '' ? `${colLabel} (${dirLabel})` : ''
            })
            .filter((part) => part !== '')
        if (sortParts.length > 0) {
            chips.push({ kind: 'sort', label: 'Sorted by', value: sortParts.join(', ') })
        }
    }

    if (state.mode !== '' && state.mode !== 'table') {
        const matchedMode = schema.view_modes.find((m) => m.key === state.mode)
        if (matchedMode) {
            const modeValue = sanitizeBriefText(matchedMode.label, { singleLine: true })
            if (modeValue !== '') {
                chips.push({ kind: 'mode', label: 'View', value: modeValue })
            }
        }
    }

    return chips
}

function formatUtcTimestamp(date: Date): string {
    const year = date.getUTCFullYear()
    const month = String(date.getUTCMonth() + 1).padStart(2, '0')
    const day = String(date.getUTCDate()).padStart(2, '0')
    const hours = String(date.getUTCHours()).padStart(2, '0')
    const minutes = String(date.getUTCMinutes()).padStart(2, '0')
    return `${year}-${month}-${day} ${hours}:${minutes} UTC`
}

function formatLocalizedTimestamp(
    date: Date,
    locale: string,
    timezone: string,
): { formatted: string; effectiveTimezone: string } {
    const cleanLocale = sanitizeBriefText(locale, { singleLine: true }) || 'en'
    const cleanTimezone = sanitizeBriefText(timezone, { singleLine: true }) || 'UTC'

    const formatWith = (loc: string, tz: string): string =>
        new Intl.DateTimeFormat(loc, {
            month: 'short',
            day: 'numeric',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            hourCycle: 'h23',
            timeZone: tz,
            timeZoneName: 'short',
        }).format(date)

    try {
        return {
            formatted: formatWith(cleanLocale, cleanTimezone),
            effectiveTimezone: cleanTimezone,
        }
    } catch {
        try {
            return {
                formatted: formatWith('en', cleanTimezone),
                effectiveTimezone: cleanTimezone,
            }
        } catch {
            try {
                return {
                    formatted: formatWith(cleanLocale, 'UTC'),
                    effectiveTimezone: 'UTC',
                }
            } catch {
                return {
                    formatted: formatWith('en', 'UTC'),
                    effectiveTimezone: 'UTC',
                }
            }
        }
    }
}

/**
 * Formats an ISO-8601 summary timestamp for display alongside an unambiguous UTC reference.
 */
export function formatBriefTimestamp(
    isoString: string,
    locale: string,
    timezone: string,
): { display: string; utc: string } {
    const parsed = new Date(isoString)
    if (Number.isNaN(parsed.getTime())) {
        const fallback = sanitizeBriefText(isoString, { singleLine: true }) || 'UTC'
        return { display: fallback, utc: fallback }
    }

    const utc = formatUtcTimestamp(parsed)
    const { formatted } = formatLocalizedTimestamp(parsed, locale, timezone)
    return {
        display: sanitizeBriefText(formatted, { singleLine: true }),
        utc,
    }
}

function resolveFooterTimestamp(isoString: string, locale: string, timezone: string): string {
    const ts = formatBriefTimestamp(isoString, locale, timezone)
    const cleanTz = sanitizeBriefText(timezone, { singleLine: true }).toUpperCase()
    if (cleanTz === 'UTC' || ts.display === ts.utc || ts.display.endsWith(' UTC')) {
        return ts.display
    }
    return `${ts.display} (${ts.utc})`
}

/**
 * Validates and normalizes a snapshot URL against unsafe schemes, BiDi/control bytes,
 * delimiters, cross-origin targets, and malformed snapshot query parameters.
 */
export function sanitizeBriefSnapshotUrl(
    rawUrl: string | null | undefined,
    options?: { urlParamPrefix?: string | null | undefined; origin?: string | undefined },
): string | null {
    if (typeof rawUrl !== 'string' || rawUrl === '' || UNSAFE_SNAPSHOT_URL_CHARS.test(rawUrl)) {
        return null
    }

    if (rawUrl.startsWith('//') || rawUrl.startsWith('/\\')) {
        return null
    }

    const safe = sanitizeSafeUrl(rawUrl)
    if (safe === '' || safe !== rawUrl) {
        return null
    }

    let resolved: URL
    let hasKnownOrigin = false

    const explicitOrigin = options?.origin?.trim()
    if (explicitOrigin) {
        try {
            const originUrl = new URL(explicitOrigin)
            if (
                (originUrl.protocol !== 'http:' && originUrl.protocol !== 'https:') ||
                originUrl.origin === 'null'
            ) {
                return null
            }
            resolved = new URL(safe, originUrl.origin)
            if (
                (resolved.protocol !== 'http:' && resolved.protocol !== 'https:') ||
                resolved.origin !== originUrl.origin
            ) {
                return null
            }
            hasKnownOrigin = true
        } catch {
            return null
        }
    } else if (
        typeof window !== 'undefined' &&
        window.location &&
        window.location.origin &&
        window.location.origin !== 'null'
    ) {
        if (!isSameOriginSafeUrl(safe)) {
            return null
        }
        try {
            resolved = new URL(safe, window.location.href)
            if (
                (resolved.protocol !== 'http:' && resolved.protocol !== 'https:') ||
                resolved.origin !== window.location.origin
            ) {
                return null
            }
            hasKnownOrigin = true
        } catch {
            return null
        }
    } else {
        if (/^[a-z][a-z0-9+.-]*:/i.test(safe)) {
            return null
        }
        try {
            resolved = new URL(safe, 'https://placeholder.local/')
        } catch {
            return null
        }
    }

    if (resolved.username !== '' || resolved.password !== '') {
        return null
    }

    const prefix = options?.urlParamPrefix?.trim()
    const snapshotParam =
        (prefix ? resolved.searchParams.get(`${prefix}[snapshot]`) : null) ??
        resolved.searchParams.get('snapshot')

    if (!snapshotParam || !SAFE_SNAPSHOT_ID_RE.test(snapshotParam)) {
        return null
    }

    return hasKnownOrigin ? resolved.toString() : safe
}

function escapeSlackMrkdwn(text: string): string {
    return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
}

function escapeSlackWrappedSpan(text: string): string {
    return escapeSlackMrkdwn(text).replace(/[*_~`]/g, (ch) => {
        if (ch === '*') {
            return '∗'
        }
        if (ch === '_') {
            return ' '
        }
        if (ch === '~') {
            return '∼'
        }
        return "'"
    })
}

function escapeMarkdownText(text: string): string {
    return text
        .replace(/([\\`[\]<>])/g, '\\$1')
        .replace(/^([ \t]*)(#{1,6})(?=[ \t]|$)/gm, '$1\\$2')
        .replace(/^([ \t]*)([-*+])(?=[ \t])/gm, '$1\\$2')
        .replace(/^([ \t]*\d+)([.)])(?=[ \t])/gm, '$1\\$2')
}

function escapeMarkdownWrappedSpan(text: string, delimiter: '*' | '_'): string {
    const escaped = escapeMarkdownText(text)
    return delimiter === '*' ? escaped.replace(/\*/g, '\\*') : escaped.replace(/_/g, '\\_')
}

function formatMarkdownCodeSpan(text: string): string {
    let maxRun = 0
    let currentRun = 0
    for (let i = 0; i < text.length; i++) {
        if (text.charAt(i) === '`') {
            currentRun++
            if (currentRun > maxRun) {
                maxRun = currentRun
            }
        } else {
            currentRun = 0
        }
    }
    const fence = '`'.repeat(maxRun + 1)
    const pad = text.startsWith('`') || text.endsWith('`') ? ' ' : ''
    return `${fence}${pad}${text}${pad}${fence}`
}

function encodeMarkdownUrl(url: string): string {
    return url
        .replace(/\(/g, '%28')
        .replace(/\)/g, '%29')
        .replace(/\[/g, '%5B')
        .replace(/\]/g, '%5D')
        .replace(/ /g, '%20')
}

function escapeHtml(text: string): string {
    return text
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;')
}

interface BriefViewModel {
    title: string
    scopeLabel: string
    rowsCountLabel: string | null
    chips: AiBriefScopeChip[]
    headlineHeading: string
    headline: string
    takeawaysHeading: string
    bullets: string[]
    calloutsHeading: string
    anomalies: Array<{
        severity: AiSummaryAnomaly['severity']
        severityLabel: string
        title: string
        metric: string
        detail: string
    }>
    snapshotUrl: string | null
    linkLabel: string
    expiresNote: string | null
    footerText: string
    dir: 'ltr' | 'rtl'
}

function buildBriefViewModel(input: AiExecutiveBriefInput): BriefViewModel {
    const { summary, queryState, schema, snapshot, cachedFilterOptions, translator } = input
    const t = (key: string, params?: Record<string, string | number>): string =>
        sanitizeBriefText(translate(schema, translator, key, params), { singleLine: true })

    const title = resolveBriefTitle(schema)
    const scopeLabel = t('ai.brief_scope_label')
    const rowsCountLabel =
        summary.based_on_row_count !== null
            ? t('ai.brief_rows_count', { count: summary.based_on_row_count })
            : null
    const chips = extractBriefScopeChips(queryState, schema, cachedFilterOptions)

    const headlineHeading = t('ai.brief_section_headline')
    const headline = sanitizeBriefText(summary.headline, { singleLine: true })
    const takeawaysHeading = t('ai.brief_section_takeaways')
    const bullets = summary.bullets
        .map((bullet) => sanitizeBriefText(bullet))
        .filter((bullet) => bullet !== '')

    const calloutsHeading = t('ai.brief_section_callouts')
    const anomalies = summary.anomalies.map((anomaly) => ({
        severity: anomaly.severity,
        severityLabel: anomaly.severity.toUpperCase(),
        title: sanitizeBriefText(anomaly.title, { singleLine: true }),
        metric: sanitizeBriefText(anomaly.metric, { singleLine: true }),
        detail: sanitizeBriefText(anomaly.detail),
    }))

    const snapshotUrl = sanitizeBriefSnapshotUrl(snapshot?.url, {
        urlParamPrefix: schema.url_param_prefix,
    })
    const linkLabel = t('ai.brief_snapshot_link_label')
    const ttlDays = snapshot?.ttlDays ?? schema.ai?.snapshot_ttl_days ?? null
    const expiresNote =
        snapshotUrl !== null && ttlDays !== null && ttlDays > 0
            ? t('ai.brief_snapshot_expires_note', { days: ttlDays })
            : null

    const generatedPrefix = t('ai.brief_generated_prefix')
    const timestamp = resolveFooterTimestamp(summary.generated_at, schema.locale, schema.timezone)
    const privacyBadge = summary.included_row_sample
        ? t('ai.row_sample_badge')
        : t('ai.aggregates_only_badge')

    return {
        title,
        scopeLabel,
        rowsCountLabel,
        chips,
        headlineHeading,
        headline,
        takeawaysHeading,
        bullets,
        calloutsHeading,
        anomalies,
        snapshotUrl,
        linkLabel,
        expiresNote,
        footerText: `${generatedPrefix} ${timestamp} · ${privacyBadge}`,
        dir: schema.dir === 'rtl' ? 'rtl' : 'ltr',
    }
}

function formatSlackBrief(vm: BriefViewModel): FormattedAiBrief {
    const blocks: string[] = []
    const headerLines = [`*${escapeSlackWrappedSpan(`${vm.title} — AI Executive Brief`)}*`]

    const scopeParts: string[] = []
    if (vm.rowsCountLabel !== null) {
        scopeParts.push(escapeSlackMrkdwn(vm.rowsCountLabel))
    }
    for (const chip of vm.chips) {
        scopeParts.push(`${escapeSlackMrkdwn(chip.label)}: ${escapeSlackMrkdwn(chip.value)}`)
    }
    if (scopeParts.length > 0) {
        headerLines.push(
            `_${escapeSlackWrappedSpan(`${vm.scopeLabel}:`)}_ ${scopeParts.join(' · ')}`,
        )
    }
    blocks.push(headerLines.join('\n'))

    blocks.push(`*${escapeSlackWrappedSpan(vm.headlineHeading)}*\n${escapeSlackMrkdwn(vm.headline)}`)

    if (vm.bullets.length > 0) {
        const bulletLines = vm.bullets.map((bullet) => `• ${escapeSlackMrkdwn(bullet)}`)
        blocks.push(`*${escapeSlackWrappedSpan(vm.takeawaysHeading)}*\n${bulletLines.join('\n')}`)
    }

    if (vm.anomalies.length > 0) {
        const anomalyLines = vm.anomalies.map((anomaly) => {
            const metric = anomaly.metric !== '' ? ` (${escapeSlackMrkdwn(anomaly.metric)})` : ''
            const detail = anomaly.detail !== '' ? `: ${escapeSlackMrkdwn(anomaly.detail)}` : ''
            return `• *[${anomaly.severityLabel}]* ${escapeSlackMrkdwn(anomaly.title)}${metric}${detail}`
        })
        blocks.push(`*${escapeSlackWrappedSpan(vm.calloutsHeading)}*\n${anomalyLines.join('\n')}`)
    }

    const footerLines: string[] = []
    if (vm.snapshotUrl !== null) {
        const safeLabel = escapeSlackWrappedSpan(vm.linkLabel).replace(/\|/g, ' - ')
        const expiry = vm.expiresNote !== null ? ` (${escapeSlackMrkdwn(vm.expiresNote)})` : ''
        footerLines.push(`<${vm.snapshotUrl}|${safeLabel}>${expiry}`)
    }
    footerLines.push(`_${escapeSlackWrappedSpan(vm.footerText)}_`)
    blocks.push(footerLines.join('\n'))

    return {
        format: 'slack',
        plainText: blocks.join('\n\n'),
        snapshotUrl: vm.snapshotUrl,
    }
}

function formatMarkdownBrief(vm: BriefViewModel): FormattedAiBrief {
    const blocks: string[] = []
    blocks.push(`## ${escapeMarkdownText(`${vm.title} — AI Executive Brief`)}`)

    const scopeParts: string[] = []
    if (vm.rowsCountLabel !== null) {
        scopeParts.push(escapeMarkdownText(vm.rowsCountLabel))
    }
    for (const chip of vm.chips) {
        scopeParts.push(formatMarkdownCodeSpan(`${chip.label}: ${chip.value}`))
    }
    if (scopeParts.length > 0) {
        blocks.push(
            `**${escapeMarkdownWrappedSpan(`${vm.scopeLabel}:`, '*')}** ${scopeParts.join(' · ')}`,
        )
    }

    blocks.push(`> ${escapeMarkdownText(vm.headline)}`)

    if (vm.bullets.length > 0) {
        const bulletLines = vm.bullets.map((bullet) => `- ${escapeMarkdownText(bullet)}`)
        blocks.push(`### ${escapeMarkdownText(vm.takeawaysHeading)}\n${bulletLines.join('\n')}`)
    }

    if (vm.anomalies.length > 0) {
        const anomalyLines = vm.anomalies.map((anomaly) => {
            const metric =
                anomaly.metric !== '' ? ` (${formatMarkdownCodeSpan(anomaly.metric)})` : ''
            const detail = anomaly.detail !== '' ? ` — ${escapeMarkdownText(anomaly.detail)}` : ''
            return `- **[${anomaly.severityLabel}]** **${escapeMarkdownWrappedSpan(anomaly.title, '*')}**${metric}${detail}`
        })
        blocks.push(`### ${escapeMarkdownText(vm.calloutsHeading)}\n${anomalyLines.join('\n')}`)
    }

    if (vm.snapshotUrl !== null) {
        const encodedUrl = encodeMarkdownUrl(vm.snapshotUrl)
        const expiry =
            vm.expiresNote !== null
                ? ` _(${escapeMarkdownWrappedSpan(vm.expiresNote, '_')})_`
                : ''
        blocks.push(`[${escapeMarkdownText(vm.linkLabel)}](${encodedUrl})${expiry}`)
    }

    blocks.push(`_${escapeMarkdownWrappedSpan(vm.footerText, '_')}_`)

    return {
        format: 'markdown',
        plainText: blocks.join('\n\n'),
        snapshotUrl: vm.snapshotUrl,
    }
}

function formatEmailBrief(vm: BriefViewModel): FormattedAiBrief {
    const headingLine = `${vm.title} — AI Executive Brief`
    const plainBlocks: string[] = []

    const headerLines = [headingLine, '='.repeat(Math.min(80, headingLine.length))]
    const scopeParts: string[] = []
    if (vm.rowsCountLabel !== null) {
        scopeParts.push(vm.rowsCountLabel)
    }
    for (const chip of vm.chips) {
        scopeParts.push(`${chip.label}: ${chip.value}`)
    }
    if (scopeParts.length > 0) {
        headerLines.push(`${vm.scopeLabel}: ${scopeParts.join(' | ')}`)
    }
    plainBlocks.push(headerLines.join('\n'))

    plainBlocks.push(`${vm.headlineHeading}:\n${vm.headline}`)

    if (vm.bullets.length > 0) {
        plainBlocks.push(
            `${vm.takeawaysHeading}:\n${vm.bullets.map((bullet) => `- ${bullet}`).join('\n')}`,
        )
    }

    if (vm.anomalies.length > 0) {
        const anomalyLines = vm.anomalies.map((anomaly) => {
            const metric = anomaly.metric !== '' ? ` (${anomaly.metric})` : ''
            const detail = anomaly.detail !== '' ? `: ${anomaly.detail}` : ''
            return `- [${anomaly.severityLabel}] ${anomaly.title}${metric}${detail}`
        })
        plainBlocks.push(`${vm.calloutsHeading}:\n${anomalyLines.join('\n')}`)
    }

    if (vm.snapshotUrl !== null) {
        const expiry = vm.expiresNote !== null ? ` (${vm.expiresNote})` : ''
        plainBlocks.push(`${vm.linkLabel}${expiry}:\n${vm.snapshotUrl}`)
    }

    plainBlocks.push(vm.footerText.replace(' · ', ' | '))

    const htmlParts: string[] = []
    const dirAttr = vm.dir === 'rtl' ? ' dir="rtl"' : ''
    htmlParts.push(
        `<div${dirAttr} style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; color: #0f172a; line-height: 1.5; max-width: 680px;">`,
    )
    htmlParts.push(
        `<h2 style="margin: 0 0 8px 0; font-size: 18px; font-weight: 600; color: #0f172a;">${escapeHtml(headingLine)}</h2>`,
    )

    if (scopeParts.length > 0) {
        htmlParts.push(
            `<p style="margin: 0 0 14px 0; font-size: 13px; color: #475569;"><strong>${escapeHtml(vm.scopeLabel)}:</strong> ${escapeHtml(scopeParts.join(' · '))}</p>`,
        )
    }

    htmlParts.push(
        `<div style="margin: 0 0 16px 0; padding: 12px 14px; border-left: 3px solid #2563eb; background-color: #f8fafc; border-radius: 4px;">` +
            `<div style="font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: #475569; margin-bottom: 4px;">${escapeHtml(vm.headlineHeading)}</div>` +
            `<div style="font-size: 14px; font-weight: 600; color: #0f172a;">${escapeHtml(vm.headline)}</div>` +
            `</div>`,
    )

    if (vm.bullets.length > 0) {
        const itemsHtml = vm.bullets
            .map(
                (bullet) =>
                    `<li style="margin: 0 0 6px 0;">${escapeHtml(bullet).replace(/\n/g, '<br>')}</li>`,
            )
            .join('')
        htmlParts.push(
            `<h3 style="margin: 0 0 8px 0; font-size: 13px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: #475569;">${escapeHtml(vm.takeawaysHeading)}</h3>` +
                `<ul style="margin: 0 0 16px 0; padding-left: 20px; font-size: 13px; color: #1e293b;">${itemsHtml}</ul>`,
        )
    }

    if (vm.anomalies.length > 0) {
        const cardsHtml = vm.anomalies
            .map((anomaly) => {
                const palette = EMAIL_SEVERITY_STYLES[anomaly.severity]
                const metricHtml =
                    anomaly.metric !== ''
                        ? ` <span style="font-weight: 500;">(${escapeHtml(anomaly.metric)})</span>`
                        : ''
                const detailHtml =
                    anomaly.detail !== ''
                        ? `<div style="margin-top: 4px;">${escapeHtml(anomaly.detail).replace(/\n/g, '<br>')}</div>`
                        : ''
                return (
                    `<div style="margin: 0 0 8px 0; padding: 10px 12px; border: 1px solid ${palette.border}; background-color: ${palette.bg}; color: ${palette.color}; border-radius: 6px; font-size: 13px;">` +
                    `<div><strong>[${escapeHtml(anomaly.severityLabel)}] ${escapeHtml(anomaly.title)}</strong>${metricHtml}</div>` +
                    detailHtml +
                    `</div>`
                )
            })
            .join('')
        htmlParts.push(
            `<h3 style="margin: 0 0 8px 0; font-size: 13px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: #475569;">${escapeHtml(vm.calloutsHeading)}</h3>` +
                cardsHtml,
        )
    }

    if (vm.snapshotUrl !== null) {
        const expiryHtml =
            vm.expiresNote !== null
                ? ` <span style="color: #64748b;">(${escapeHtml(vm.expiresNote)})</span>`
                : ''
        htmlParts.push(
            `<p style="margin: 14px 0 10px 0; font-size: 13px;"><a href="${escapeHtml(vm.snapshotUrl)}" style="color: #2563eb; font-weight: 600; text-decoration: underline;">${escapeHtml(vm.linkLabel)}</a>${expiryHtml}</p>`,
        )
    }

    htmlParts.push(
        `<p style="margin: 12px 0 0 0; font-size: 12px; color: #64748b;">${escapeHtml(vm.footerText)}</p>`,
    )
    htmlParts.push('</div>')

    return {
        format: 'email',
        plainText: plainBlocks.join('\n\n'),
        html: htmlParts.join(''),
        snapshotUrl: vm.snapshotUrl,
    }
}

/**
 * Deterministically formats an AI summary and frozen table state for Slack, Email, or Markdown.
 */
export function formatAiExecutiveBrief(
    format: AiBriefFormat,
    input: AiExecutiveBriefInput,
): FormattedAiBrief {
    const viewModel = buildBriefViewModel(input)
    if (format === 'slack') {
        return formatSlackBrief(viewModel)
    }
    if (format === 'email') {
        return formatEmailBrief(viewModel)
    }
    return formatMarkdownBrief(viewModel)
}

function isPromiseLike<T>(value: unknown): value is PromiseLike<T> {
    return (
        value !== null &&
        (typeof value === 'object' || typeof value === 'function') &&
        typeof (value as PromiseLike<T>).then === 'function'
    )
}

function hasClipboardItemSupport(): boolean {
    return (
        typeof navigator !== 'undefined' &&
        Boolean(navigator.clipboard) &&
        typeof navigator.clipboard.write === 'function' &&
        typeof ClipboardItem !== 'undefined'
    )
}

/**
 * Formats and copies an AI executive brief to the clipboard while preserving user-gesture activation,
 * supporting dual-MIME Email HTML, deferred `ClipboardItem` snapshot resolution, and safe fallback.
 */
export async function copyAiExecutiveBrief(
    format: AiBriefFormat,
    input: Omit<AiExecutiveBriefInput, 'snapshot'>,
    snapshotOrPromise?: AiBriefSnapshot | Promise<AiBriefSnapshot | null> | null,
): Promise<CopyAiBriefResult> {
    if (isPromiseLike<AiBriefSnapshot | null>(snapshotOrPromise)) {
        const resolvedBriefPromise = Promise.resolve(snapshotOrPromise).then(
            (snapshot) => formatAiExecutiveBrief(format, { ...input, snapshot }),
            () => formatAiExecutiveBrief(format, { ...input, snapshot: null }),
        )

        if (hasClipboardItemSupport()) {
            try {
                const itemData: Record<string, Promise<Blob>> = {
                    'text/plain': resolvedBriefPromise.then(
                        (brief) => new Blob([brief.plainText], { type: 'text/plain' }),
                    ),
                }
                if (format === 'email') {
                    itemData['text/html'] = resolvedBriefPromise.then(
                        (brief) => new Blob([brief.html ?? brief.plainText], { type: 'text/html' }),
                    )
                }
                await navigator.clipboard.write([new ClipboardItem(itemData)])
                const brief = await resolvedBriefPromise
                return {
                    ok: true,
                    usedRichHtml: format === 'email' && Boolean(brief.html),
                    brief,
                }
            } catch {
                // Fall back to plain text below after resolving the brief promise.
            }
        }

        const brief = await resolvedBriefPromise
        const copied = await copyTextToClipboard(brief.plainText)
        return copied
            ? { ok: true, usedRichHtml: false, brief }
            : { ok: false, usedRichHtml: false, brief, reason: 'clipboard_blocked' }
    }

    const brief = formatAiExecutiveBrief(format, {
        ...input,
        snapshot: snapshotOrPromise ?? null,
    })

    if (format === 'email' && brief.html && hasClipboardItemSupport()) {
        try {
            const item = new ClipboardItem({
                'text/plain': new Blob([brief.plainText], { type: 'text/plain' }),
                'text/html': new Blob([brief.html], { type: 'text/html' }),
            })
            await navigator.clipboard.write([item])
            return {
                ok: true,
                usedRichHtml: true,
                brief,
            }
        } catch {
            // Fall through to plain-text copy fallback when ClipboardItem write is denied.
        }
    }

    const copied = await copyTextToClipboard(brief.plainText)
    return copied
        ? { ok: true, usedRichHtml: false, brief }
        : { ok: false, usedRichHtml: false, brief, reason: 'clipboard_blocked' }
}
