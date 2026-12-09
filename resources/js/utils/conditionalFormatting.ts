import type {
    ConditionalFormattingConfigSchema,
    CuratedPaletteToken,
    FormattingEmphasis,
    FormattingFieldSchema,
    FormattingFontWeight,
    FormattingMergeStrategy,
    FormattingOperator,
    FormattingPrecedence,
    FormattingTextDecoration,
    SemanticTone,
} from '../types/schema'
import type {
    ConditionalFormattingConditionGroup,
    ConditionalFormattingConditionLeaf,
    ConditionalFormattingIndicator,
    ConditionalFormattingRule,
    ConditionalFormattingStyle,
    TableRow,
} from '../types/wire'

export interface FormattingEvalContext {
    nowIso: string
    timezone: string
    fieldsByKey: ReadonlyMap<string, FormattingFieldSchema>
    precedence: FormattingPrecedence
    mergeStrategy: FormattingMergeStrategy
}

export interface ResolvedFormattingStyle {
    tone: SemanticTone | null
    palette: CuratedPaletteToken | null
    emphasis: FormattingEmphasis
    fontWeight: FormattingFontWeight | null
    textDecoration: FormattingTextDecoration | null
    indicator: ConditionalFormattingIndicator | null
    tooltip: string | null
    matchedRuleIds: readonly string[]
}

export interface EvaluatedRowFormatting {
    row: ResolvedFormattingStyle | null
    cells: ReadonlyMap<string, ResolvedFormattingStyle>
}

export const UNARY_FORMATTING_OPERATORS: ReadonlySet<FormattingOperator> = new Set<FormattingOperator>([
    'is_null',
    'is_not_null',
    'is_empty',
    'is_not_empty',
    'is_true',
    'is_false',
    'is_today',
    'is_past',
    'is_future',
])

const MS_PER_DAY = 86_400_000
const MAX_EVAL_DEPTH = 10

interface ParsedFormattingDate {
    instantMs: number
    ymd: string
}

interface CompiledEvalContext {
    nowMs: number
    todayYmd: string
    timezone: string
    fieldsByKey: ReadonlyMap<string, FormattingFieldSchema>
    precedence: FormattingPrecedence
    mergeStrategy: FormattingMergeStrategy
}

const ymdFormatterCache = new Map<string, Intl.DateTimeFormat>()
const wallClockFormatterCache = new Map<string, Intl.DateTimeFormat>()

function getYmdFormatter(timezone: string): Intl.DateTimeFormat {
    const key = timezone || 'UTC'
    const existing = ymdFormatterCache.get(key)
    if (existing) {
        return existing
    }
    let created: Intl.DateTimeFormat
    try {
        created = new Intl.DateTimeFormat('en-CA', {
            timeZone: key,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
        })
    } catch {
        created = new Intl.DateTimeFormat('en-CA', {
            timeZone: 'UTC',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
        })
    }
    ymdFormatterCache.set(key, created)
    return created
}

function getWallClockFormatter(timezone: string): Intl.DateTimeFormat {
    const key = timezone || 'UTC'
    const existing = wallClockFormatterCache.get(key)
    if (existing) {
        return existing
    }
    let created: Intl.DateTimeFormat
    try {
        created = new Intl.DateTimeFormat('en-CA', {
            timeZone: key,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23',
        })
    } catch {
        created = new Intl.DateTimeFormat('en-CA', {
            timeZone: 'UTC',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23',
        })
    }
    wallClockFormatterCache.set(key, created)
    return created
}

function formatYmdInTimezone(instantMs: number, timezone: string): string {
    const formatter = getYmdFormatter(timezone)
    const formatted = formatter.format(new Date(instantMs))
    if (/^\d{4}-\d{2}-\d{2}$/.test(formatted)) {
        return formatted
    }
    const parts = formatter.formatToParts(new Date(instantMs))
    const year = parts.find((p) => p.type === 'year')?.value ?? '1970'
    const month = parts.find((p) => p.type === 'month')?.value ?? '01'
    const day = parts.find((p) => p.type === 'day')?.value ?? '01'
    return `${year.padStart(4, '0')}-${month.padStart(2, '0')}-${day.padStart(2, '0')}`
}

function readWallClockUtcMs(instantMs: number, timezone: string): number {
    const parts = getWallClockFormatter(timezone).formatToParts(new Date(instantMs))
    const getPart = (type: Intl.DateTimeFormatPartTypes): number => {
        const val = parts.find((p) => p.type === type)?.value
        return val ? Number(val) : 0
    }
    const year = getPart('year')
    const month = getPart('month')
    const day = getPart('day')
    const rawHour = getPart('hour')
    const hour = rawHour === 24 ? 0 : rawHour
    const minute = getPart('minute')
    const second = getPart('second')
    return Date.UTC(year, month - 1, day, hour, minute, second, 0)
}

function zonedWallClockToEpochMs(
    year: number,
    month: number,
    day: number,
    hour: number,
    minute: number,
    second: number,
    ms: number,
    timezone: string,
): number {
    const utcGuess = Date.UTC(year, month - 1, day, hour, minute, second, ms)
    const wallAtGuess = readWallClockUtcMs(utcGuess, timezone)
    const offset1 = wallAtGuess - Math.floor(utcGuess / 1000) * 1000
    const candidate = utcGuess - offset1
    const wallAtCandidate = readWallClockUtcMs(candidate, timezone)
    const offset2 = wallAtCandidate - Math.floor(candidate / 1000) * 1000
    return offset1 === offset2 ? candidate : utcGuess - offset2
}

function parseCalendarParts(raw: string): { year: number; month: number; day: number } | null {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(raw)
    if (!match) {
        return null
    }
    const year = Number(match[1])
    const month = Number(match[2])
    const day = Number(match[3])
    const check = new Date(Date.UTC(year, month - 1, day))
    if (
        check.getUTCFullYear() !== year ||
        check.getUTCMonth() !== month - 1 ||
        check.getUTCDate() !== day
    ) {
        return null
    }
    return { year, month, day }
}

function addCalendarDays(ymd: string, deltaDays: number): string {
    const parts = parseCalendarParts(ymd)
    if (!parts) {
        return ymd
    }
    const dt = new Date(Date.UTC(parts.year, parts.month - 1, parts.day + deltaDays))
    const y = String(dt.getUTCFullYear()).padStart(4, '0')
    const m = String(dt.getUTCMonth() + 1).padStart(2, '0')
    const d = String(dt.getUTCDate()).padStart(2, '0')
    return `${y}-${m}-${d}`
}

function parseFormattingDate(raw: unknown, timezone: string): ParsedFormattingDate | null {
    if (raw === null || raw === undefined || raw === '' || typeof raw === 'boolean') {
        return null
    }
    if (raw instanceof Date) {
        const ms = raw.getTime()
        if (!Number.isFinite(ms)) {
            return null
        }
        return { instantMs: ms, ymd: formatYmdInTimezone(ms, timezone) }
    }
    if (typeof raw === 'number') {
        if (!Number.isFinite(raw)) {
            return null
        }
        return { instantMs: raw, ymd: formatYmdInTimezone(raw, timezone) }
    }
    if (typeof raw !== 'string') {
        return null
    }

    const trimmed = raw.trim()
    if (trimmed === '') {
        return null
    }

    const dateOnly = parseCalendarParts(trimmed)
    if (dateOnly !== null) {
        const instantMs = zonedWallClockToEpochMs(
            dateOnly.year,
            dateOnly.month,
            dateOnly.day,
            0,
            0,
            0,
            0,
            timezone,
        )
        return { instantMs, ymd: trimmed }
    }

    const naiveMatch =
        /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,3})\d*)?)?$/.exec(
            trimmed,
        )
    if (naiveMatch) {
        const year = Number(naiveMatch[1])
        const month = Number(naiveMatch[2])
        const day = Number(naiveMatch[3])
        const hour = Number(naiveMatch[4])
        const minute = Number(naiveMatch[5])
        const second = Number(naiveMatch[6] ?? '0')
        const ms = Number((naiveMatch[7] ?? '0').padEnd(3, '0'))
        const instantMs = zonedWallClockToEpochMs(
            year,
            month,
            day,
            hour,
            minute,
            second,
            ms,
            timezone,
        )
        return { instantMs, ymd: formatYmdInTimezone(instantMs, timezone) }
    }

    const parsedMs = Date.parse(trimmed)
    if (!Number.isFinite(parsedMs)) {
        return null
    }
    return {
        instantMs: parsedMs,
        ymd: formatYmdInTimezone(parsedMs, timezone),
    }
}

function parseTargetYmd(raw: unknown, timezone: string): string | null {
    if (typeof raw !== 'string') {
        return null
    }
    const trimmed = raw.trim()
    if (trimmed === '') {
        return null
    }
    if (parseCalendarParts(trimmed) !== null) {
        return trimmed
    }
    return parseFormattingDate(trimmed, timezone)?.ymd ?? null
}

function toFiniteNumber(val: unknown): number | null {
    if (val === null || val === undefined || typeof val === 'boolean') {
        return null
    }
    if (typeof val === 'number') {
        return Number.isFinite(val) ? val : null
    }
    if (typeof val === 'string') {
        const trimmed = val.trim()
        if (trimmed === '') {
            return null
        }
        const parsed = Number(trimmed)
        return Number.isFinite(parsed) ? parsed : null
    }
    return null
}

function roundTo6(val: number): number {
    return Math.round(val * 1_000_000) / 1_000_000
}

function scaleNumberLiteral(rawVal: number, field: FormattingFieldSchema): number {
    const mult = field.multiplier !== undefined && field.multiplier > 0 ? field.multiplier : 1
    if (mult === 1) {
        return rawVal
    }
    return roundTo6(rawVal * mult)
}

function normalizeBooleanValue(val: unknown): boolean | null {
    if (val === null || val === undefined || val === '') {
        return null
    }
    if (val === true || val === 1 || val === '1') {
        return true
    }
    if (val === false || val === 0 || val === '0') {
        return false
    }
    if (typeof val === 'string') {
        const lower = val.trim().toLowerCase()
        if (lower === 'true') {
            return true
        }
        if (lower === 'false') {
            return false
        }
    }
    return null
}

function extractBetweenPair(value: unknown): [unknown, unknown] | null {
    if (Array.isArray(value)) {
        if (value.length < 2) {
            return null
        }
        return [value[0], value[1]]
    }
    if (value !== null && typeof value === 'object') {
        const rec = value as Record<string, unknown>
        if ('min' in rec || 'max' in rec) {
            return [rec['min'], rec['max']]
        }
        if ('from' in rec || 'to' in rec) {
            return [rec['from'], rec['to']]
        }
    }
    return null
}

function isNullish(val: unknown): boolean {
    return val === null || val === undefined
}

function isEmptyValue(val: unknown): boolean {
    return val === null || val === undefined || val === '' || (Array.isArray(val) && val.length === 0)
}

/** Type guard for a conditional formatting condition group node. */
export function isFormattingConditionGroup(
    node: unknown,
): node is ConditionalFormattingConditionGroup {
    return (
        node !== null &&
        typeof node === 'object' &&
        Array.isArray((node as { rules?: unknown }).rules) &&
        !('field' in node && typeof (node as { field?: unknown }).field === 'string')
    )
}

/** Type guard for a conditional formatting condition leaf node. */
export function isFormattingConditionLeaf(
    node: unknown,
): node is ConditionalFormattingConditionLeaf {
    return (
        node !== null &&
        typeof node === 'object' &&
        !isFormattingConditionGroup(node) &&
        typeof (node as { field?: unknown }).field === 'string' &&
        typeof (node as { operator?: unknown }).operator === 'string'
    )
}

/** Counts leaf predicate nodes recursively inside a condition group. */
export function countFormattingPredicates(group: ConditionalFormattingConditionGroup): number {
    let count = 0
    for (const entry of group.rules) {
        if (isFormattingConditionGroup(entry)) {
            count += countFormattingPredicates(entry)
        } else {
            count += 1
        }
    }
    return count
}

function evaluateColumnComparison(
    actualA: unknown,
    actualB: unknown,
    fieldA: FormattingFieldSchema,
    fieldB: FormattingFieldSchema,
    operator: FormattingOperator,
    timezone: string,
): boolean {
    if (fieldA.type === 'number' || fieldB.type === 'number') {
        if (fieldA.type !== 'number' || fieldB.type !== 'number') {
            return false
        }
        const rawA = toFiniteNumber(actualA)
        const rawB = toFiniteNumber(actualB)
        if (rawA === null || rawB === null) {
            return false
        }
        const multA = fieldA.multiplier !== undefined && fieldA.multiplier > 0 ? fieldA.multiplier : 1
        const multB = fieldB.multiplier !== undefined && fieldB.multiplier > 0 ? fieldB.multiplier : 1
        const left = multA === multB ? rawA : rawA / multA
        const right = multA === multB ? rawB : rawB / multB

        switch (operator) {
            case 'equals':
                return left === right
            case 'not_equals':
                return left !== right
            case 'gt':
                return left > right
            case 'gte':
                return left >= right
            case 'lt':
                return left < right
            case 'lte':
                return left <= right
            default:
                return false
        }
    }

    if (fieldA.type === 'date' || fieldB.type === 'date') {
        if (fieldA.type !== 'date' || fieldB.type !== 'date') {
            return false
        }
        const dateA = parseFormattingDate(actualA, timezone)
        const dateB = parseFormattingDate(actualB, timezone)
        if (dateA === null || dateB === null) {
            return false
        }
        switch (operator) {
            case 'equals':
                return dateA.instantMs === dateB.instantMs
            case 'not_equals':
                return dateA.instantMs !== dateB.instantMs
            case 'gt':
                return dateA.instantMs > dateB.instantMs
            case 'gte':
                return dateA.instantMs >= dateB.instantMs
            case 'lt':
                return dateA.instantMs < dateB.instantMs
            case 'lte':
                return dateA.instantMs <= dateB.instantMs
            default:
                return false
        }
    }

    if (fieldA.type === 'boolean' && fieldB.type === 'boolean') {
        const boolA = normalizeBooleanValue(actualA)
        const boolB = normalizeBooleanValue(actualB)
        if (operator === 'equals') {
            return boolA !== null && boolB !== null && boolA === boolB
        }
        if (operator === 'not_equals') {
            if (boolA === null && boolB === null) {
                return false
            }
            if (boolA === null || boolB === null) {
                return true
            }
            return boolA !== boolB
        }
        return false
    }

    const aNull = isNullish(actualA)
    const bNull = isNullish(actualB)

    if (operator === 'equals') {
        return !aNull && !bNull && String(actualA) === String(actualB)
    }
    if (operator === 'not_equals') {
        if (aNull && bNull) {
            return false
        }
        if (aNull !== bNull) {
            return true
        }
        return String(actualA) !== String(actualB)
    }
    return false
}

function evaluateLeaf(
    cells: Record<string, unknown>,
    leaf: ConditionalFormattingConditionLeaf,
    ctx: CompiledEvalContext,
): boolean {
    const field = ctx.fieldsByKey.get(leaf.field)
    if (!field) {
        return false
    }

    const actual = cells[leaf.field]
    const operator = leaf.operator

    if (leaf.value_type === 'column') {
        const compareKey = leaf.compare_column
        if (typeof compareKey !== 'string' || compareKey === '') {
            return false
        }
        const compareField = ctx.fieldsByKey.get(compareKey)
        if (!compareField) {
            return false
        }
        return evaluateColumnComparison(
            actual,
            cells[compareKey],
            field,
            compareField,
            operator,
            ctx.timezone,
        )
    }

    if (operator === 'is_null') {
        return isNullish(actual)
    }
    if (operator === 'is_not_null') {
        return !isNullish(actual)
    }
    if (operator === 'is_empty') {
        return isEmptyValue(actual)
    }
    if (operator === 'is_not_empty') {
        return !isEmptyValue(actual)
    }
    if (operator === 'is_true') {
        return normalizeBooleanValue(actual) === true
    }
    if (operator === 'is_false') {
        return normalizeBooleanValue(actual) === false
    }

    if (field.type === 'number') {
        const actualNum = toFiniteNumber(actual)
        if (actualNum === null) {
            return false
        }

        if (operator === 'between') {
            const pair = extractBetweenPair(leaf.value)
            if (!pair) {
                return false
            }
            const lowRaw = toFiniteNumber(pair[0])
            const highRaw = toFiniteNumber(pair[1])
            if (lowRaw === null || highRaw === null) {
                return false
            }
            const low = scaleNumberLiteral(lowRaw, field)
            const high = scaleNumberLiteral(highRaw, field)
            return actualNum >= low && actualNum <= high
        }

        const targetRaw = toFiniteNumber(leaf.value)
        if (targetRaw === null) {
            return false
        }
        const target = scaleNumberLiteral(targetRaw, field)

        switch (operator) {
            case 'equals':
                return actualNum === target
            case 'not_equals':
                return actualNum !== target
            case 'gt':
                return actualNum > target
            case 'gte':
                return actualNum >= target
            case 'lt':
                return actualNum < target
            case 'lte':
                return actualNum <= target
            default:
                return false
        }
    }

    if (field.type === 'date') {
        const parsedActual = parseFormattingDate(actual, ctx.timezone)
        if (parsedActual === null) {
            return false
        }

        switch (operator) {
            case 'is_today':
                return parsedActual.ymd === ctx.todayYmd
            case 'is_past':
                return parsedActual.instantMs < ctx.nowMs
            case 'is_future':
                return parsedActual.instantMs > ctx.nowMs
            case 'within_days': {
                const days = toFiniteNumber(leaf.value)
                if (days === null) {
                    return false
                }
                const boundaryMs = ctx.nowMs + days * MS_PER_DAY
                return days >= 0
                    ? parsedActual.instantMs >= ctx.nowMs && parsedActual.instantMs <= boundaryMs
                    : parsedActual.instantMs >= boundaryMs && parsedActual.instantMs <= ctx.nowMs
            }
            case 'in_last_days': {
                const days = toFiniteNumber(leaf.value)
                if (days === null) {
                    return false
                }
                const lookback = Math.max(0, Math.trunc(days) - 1)
                const startYmd = addCalendarDays(ctx.todayYmd, -lookback)
                return parsedActual.ymd >= startYmd && parsedActual.ymd <= ctx.todayYmd
            }
            case 'in_next_days': {
                const days = toFiniteNumber(leaf.value)
                if (days === null) {
                    return false
                }
                const forward = Math.max(0, Math.trunc(days))
                const endYmd = addCalendarDays(ctx.todayYmd, forward)
                return parsedActual.ymd >= ctx.todayYmd && parsedActual.ymd <= endYmd
            }
            case 'between': {
                const pair = extractBetweenPair(leaf.value)
                if (!pair) {
                    return false
                }
                const startYmd = parseTargetYmd(pair[0], ctx.timezone)
                const endYmd = parseTargetYmd(pair[1], ctx.timezone)
                if (startYmd === null || endYmd === null) {
                    return false
                }
                return parsedActual.ymd >= startYmd && parsedActual.ymd <= endYmd
            }
            case 'on':
            case 'before':
            case 'after': {
                const targetYmd = parseTargetYmd(leaf.value, ctx.timezone)
                if (targetYmd === null) {
                    return false
                }
                if (operator === 'on') {
                    return parsedActual.ymd === targetYmd
                }
                if (operator === 'before') {
                    return parsedActual.ymd < targetYmd
                }
                return parsedActual.ymd > targetYmd
            }
            default:
                return false
        }
    }

    // Text & Enum
    const actualIsNull = isNullish(actual)

    if (operator === 'in' || operator === 'not_in') {
        const list = Array.isArray(leaf.value) ? leaf.value : []
        if (actualIsNull) {
            return operator === 'not_in'
        }
        if (list.length === 0) {
            return operator === 'not_in'
        }
        const actualStr = String(actual)
        const found = list.some((item) => item !== null && item !== undefined && String(item) === actualStr)
        return operator === 'in' ? found : !found
    }

    if (operator === 'equals' || operator === 'not_equals') {
        if (actualIsNull) {
            return operator === 'not_equals'
        }
        if (leaf.value === null || leaf.value === undefined) {
            return operator === 'not_equals'
        }
        const matched = String(actual) === String(leaf.value)
        return operator === 'equals' ? matched : !matched
    }

    if (
        operator === 'contains' ||
        operator === 'not_contains' ||
        operator === 'starts_with' ||
        operator === 'ends_with'
    ) {
        if (actualIsNull) {
            return operator === 'not_contains'
        }
        if (leaf.value === null || leaf.value === undefined) {
            return false
        }
        const actualLower = String(actual).toLocaleLowerCase()
        const needleLower = String(leaf.value).toLocaleLowerCase()

        if (operator === 'contains') {
            return actualLower.includes(needleLower)
        }
        if (operator === 'not_contains') {
            return !actualLower.includes(needleLower)
        }
        if (operator === 'starts_with') {
            return actualLower.startsWith(needleLower)
        }
        return actualLower.endsWith(needleLower)
    }

    return false
}

function evaluateGroup(
    cells: Record<string, unknown>,
    group: ConditionalFormattingConditionGroup,
    ctx: CompiledEvalContext,
    depth = 0,
): boolean {
    if (depth > MAX_EVAL_DEPTH || !Array.isArray(group.rules) || group.rules.length === 0) {
        return false
    }

    const isOr = group.combinator === 'or'
    for (const entry of group.rules) {
        const matched = isFormattingConditionGroup(entry)
            ? evaluateGroup(cells, entry, ctx, depth + 1)
            : isFormattingConditionLeaf(entry)
              ? evaluateLeaf(cells, entry, ctx)
              : false

        if (isOr && matched) {
            return true
        }
        if (!isOr && !matched) {
            return false
        }
    }

    return !isOr
}

function normalizeTextDecoration(
    val: FormattingTextDecoration | null | undefined,
): FormattingTextDecoration | null {
    if (!val || val === 'none') {
        return null
    }
    return val
}

function resolveMatchedStyles(
    matchingRules: readonly ConditionalFormattingRule[],
    phpTone: SemanticTone | null,
    phpTooltip: string | null,
    precedence: FormattingPrecedence,
    mergeStrategy: FormattingMergeStrategy,
): ResolvedFormattingStyle | null {
    if (matchingRules.length === 0) {
        return null
    }

    if (mergeStrategy === 'first_match') {
        const winner = matchingRules[0]!
        if (precedence === 'php_wins' && phpTone !== null) {
            return null
        }

        const userTone = winner.style.tone ?? null
        const userPalette = winner.style.palette ?? null
        const resolvedTone = userPalette !== null ? null : (userTone ?? phpTone)
        const resolvedTooltip =
            precedence === 'php_wins'
                ? (phpTooltip ?? winner.style.tooltip ?? null)
                : (winner.style.tooltip ?? phpTooltip ?? null)

        return {
            tone: resolvedTone,
            palette: userPalette,
            emphasis: winner.style.emphasis ?? 'subtle',
            fontWeight: winner.style.font_weight ?? null,
            textDecoration: normalizeTextDecoration(winner.style.text_decoration),
            indicator: winner.style.indicator ?? null,
            tooltip: resolvedTooltip,
            matchedRuleIds: [winner.id],
        }
    }

    // Merge strategy: fold matching rules in priority order (first non-null value wins per channel).
    let tone: SemanticTone | null = null
    let palette: CuratedPaletteToken | null = null
    let emphasis: FormattingEmphasis = 'subtle'
    let hasColorChannel = false
    let fontWeight: FormattingFontWeight | null = null
    let textDecoration: FormattingTextDecoration | null = null
    let indicator: ConditionalFormattingIndicator | null = null
    let mergedTooltip: string | null = null
    const matchedRuleIds: string[] = []

    for (const rule of matchingRules) {
        matchedRuleIds.push(rule.id)
        const st = rule.style

        if (!hasColorChannel) {
            if (st.palette !== undefined && st.palette !== null) {
                palette = st.palette
                tone = null
                emphasis = st.emphasis ?? 'subtle'
                hasColorChannel = true
            } else if (st.tone !== undefined && st.tone !== null) {
                tone = st.tone
                palette = null
                emphasis = st.emphasis ?? 'subtle'
                hasColorChannel = true
            }
        }

        if (fontWeight === null && st.font_weight !== undefined && st.font_weight !== null) {
            fontWeight = st.font_weight
        }

        if (textDecoration === null) {
            textDecoration = normalizeTextDecoration(st.text_decoration)
        }

        if (indicator === null && st.indicator !== undefined && st.indicator !== null) {
            indicator = st.indicator
        }

        if (mergedTooltip === null && st.tooltip !== undefined && st.tooltip !== null && st.tooltip !== '') {
            mergedTooltip = st.tooltip
        }
    }

    if (precedence === 'php_wins' && phpTone !== null) {
        return {
            tone: phpTone,
            palette: null,
            emphasis: 'subtle',
            fontWeight,
            textDecoration,
            indicator,
            tooltip: phpTooltip ?? mergedTooltip,
            matchedRuleIds,
        }
    }

    if (!hasColorChannel && phpTone !== null) {
        tone = phpTone
    }

    return {
        tone,
        palette,
        emphasis,
        fontWeight,
        textDecoration,
        indicator,
        tooltip: precedence === 'php_wins' ? (phpTooltip ?? mergedTooltip) : (mergedTooltip ?? phpTooltip),
        matchedRuleIds,
    }
}

function compileEvalContext(ctx: FormattingEvalContext): CompiledEvalContext {
    const timezone = ctx.timezone || 'UTC'
    const parsedNow = Date.parse(ctx.nowIso)
    const nowMs = Number.isFinite(parsedNow) ? parsedNow : Date.now()
    return {
        nowMs,
        todayYmd: formatYmdInTimezone(nowMs, timezone),
        timezone,
        fieldsByKey: ctx.fieldsByKey,
        precedence: ctx.precedence,
        mergeStrategy: ctx.mergeStrategy,
    }
}

/**
 * Evaluates enabled conditional formatting rules across rows into a map keyed by `row._key`.
 * Rows without any matching row or cell rules are omitted for O(1) lookup overhead.
 */
export function evaluateFormattingForRows<TCells extends Record<string, unknown>>(
    rows: readonly TableRow<TCells>[],
    rules: readonly ConditionalFormattingRule[],
    ctx: FormattingEvalContext,
): ReadonlyMap<string, EvaluatedRowFormatting> {
    if (rows.length === 0 || rules.length === 0) {
        return new Map()
    }

    const enabledWithIndex = rules
        .map((rule, index) => ({ rule, index }))
        .filter(({ rule }) => rule.enabled === true)

    if (enabledWithIndex.length === 0) {
        return new Map()
    }

    enabledWithIndex.sort((a, b) => a.rule.priority - b.rule.priority || a.index - b.index)

    const rowRules: ConditionalFormattingRule[] = []
    const cellRulesByTarget = new Map<string, ConditionalFormattingRule[]>()

    for (const { rule } of enabledWithIndex) {
        if (rule.scope === 'row') {
            rowRules.push(rule)
        } else if (
            rule.scope === 'cell' &&
            typeof rule.target_column === 'string' &&
            rule.target_column !== '' &&
            ctx.fieldsByKey.has(rule.target_column)
        ) {
            const existing = cellRulesByTarget.get(rule.target_column)
            if (existing) {
                existing.push(rule)
            } else {
                cellRulesByTarget.set(rule.target_column, [rule])
            }
        }
    }

    if (rowRules.length === 0 && cellRulesByTarget.size === 0) {
        return new Map()
    }

    const compiledCtx = compileEvalContext(ctx)
    const results = new Map<string, EvaluatedRowFormatting>()

    for (const row of rows) {
        const cells = row.cells as Record<string, unknown>

        let resolvedRow: ResolvedFormattingStyle | null = null
        if (rowRules.length > 0) {
            const matchedRowRules: ConditionalFormattingRule[] = []
            for (const rule of rowRules) {
                if (evaluateGroup(cells, rule.condition, compiledCtx)) {
                    matchedRowRules.push(rule)
                    if (compiledCtx.mergeStrategy === 'first_match') {
                        break
                    }
                }
            }
            if (matchedRowRules.length > 0) {
                resolvedRow = resolveMatchedStyles(
                    matchedRowRules,
                    row._tone ?? null,
                    null,
                    compiledCtx.precedence,
                    compiledCtx.mergeStrategy,
                )
            }
        }

        const resolvedCells = new Map<string, ResolvedFormattingStyle>()
        for (const [targetCol, targetRules] of cellRulesByTarget.entries()) {
            const matchedCellRules: ConditionalFormattingRule[] = []
            for (const rule of targetRules) {
                if (evaluateGroup(cells, rule.condition, compiledCtx)) {
                    matchedCellRules.push(rule)
                    if (compiledCtx.mergeStrategy === 'first_match') {
                        break
                    }
                }
            }
            if (matchedCellRules.length > 0) {
                const cellMeta = row._cell_meta?.[targetCol]
                const resolvedCell = resolveMatchedStyles(
                    matchedCellRules,
                    cellMeta?.tone ?? null,
                    cellMeta?.tooltip ?? null,
                    compiledCtx.precedence,
                    compiledCtx.mergeStrategy,
                )
                if (resolvedCell !== null) {
                    resolvedCells.set(targetCol, resolvedCell)
                }
            }
        }

        if (resolvedRow !== null || resolvedCells.size > 0) {
            results.set(row._key, {
                row: resolvedRow,
                cells: resolvedCells,
            })
        }
    }

    return results
}

/** Counts how many rows in `rows` match a single conditional formatting rule. */
export function countRuleMatches<TCells extends Record<string, unknown>>(
    rows: readonly TableRow<TCells>[],
    rule: ConditionalFormattingRule,
    ctx: FormattingEvalContext,
): number {
    if (!rule.enabled || rows.length === 0) {
        return 0
    }
    if (
        rule.scope === 'cell' &&
        (typeof rule.target_column !== 'string' ||
            rule.target_column === '' ||
            !ctx.fieldsByKey.has(rule.target_column))
    ) {
        return 0
    }

    const compiledCtx = compileEvalContext(ctx)
    let matchedCount = 0
    for (const row of rows) {
        if (evaluateGroup(row.cells as Record<string, unknown>, rule.condition, compiledCtx)) {
            matchedCount += 1
        }
    }
    return matchedCount
}

/** Returns the default literal value for a formatting field + operator pair. */
export function defaultFormattingValueForOperator(
    field: FormattingFieldSchema | undefined,
    operator: FormattingOperator,
): ConditionalFormattingConditionLeaf['value'] {
    if (UNARY_FORMATTING_OPERATORS.has(operator)) {
        return null
    }
    if (operator === 'between') {
        return ['', '']
    }
    if (operator === 'in' || operator === 'not_in') {
        return []
    }
    if (
        operator === 'within_days' ||
        operator === 'in_last_days' ||
        operator === 'in_next_days'
    ) {
        return 3
    }
    if (field?.type === 'enum' && field.options?.[0]) {
        return field.options[0].value
    }
    return ''
}

/** Creates a default condition leaf for a formatting field schema. */
export function createDefaultFormattingConditionLeaf(
    field?: FormattingFieldSchema,
): ConditionalFormattingConditionLeaf {
    const fieldKey = field?.key ?? ''
    const operator: FormattingOperator = field?.operators[0] ?? 'equals'
    return {
        field: fieldKey,
        operator,
        value_type: 'literal',
        value: defaultFormattingValueForOperator(field, operator),
    }
}

function generateRuleId(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return `rule_${crypto.randomUUID().replace(/-/g, '').slice(0, 16)}`
    }
    return `rule_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 8)}`
}

/** Creates a new valid conditional formatting rule with sensible defaults. */
export function createEmptyFormattingRule(options: {
    config?: ConditionalFormattingConfigSchema | null | undefined
    targetColumn?: string | null | undefined
    priority?: number | undefined
    id?: string | undefined
} = {}): ConditionalFormattingRule {
    const fields = options.config?.fields ?? []
    const requestedTarget = options.targetColumn ?? null
    const matchedTargetField =
        requestedTarget !== null
            ? fields.find((f) => f.key === requestedTarget)
            : undefined
    const primaryField = matchedTargetField ?? fields[0]

    const allowCell = options.config?.allow_cell_scope !== false
    const allowRow = options.config?.allow_row_scope !== false
    const scope =
        requestedTarget !== null && allowCell
            ? 'cell'
            : allowCell
              ? 'cell'
              : allowRow
                ? 'row'
                : 'cell'

    const targetColumn =
        scope === 'cell' ? (matchedTargetField?.key ?? primaryField?.key ?? null) : null

    const defaultName =
        matchedTargetField !== undefined
            ? `${matchedTargetField.label} rule`
            : 'New formatting rule'

    const defaultStyle: ConditionalFormattingStyle = {
        tone: 'warning',
        palette: null,
        emphasis: 'tinted',
        font_weight: null,
        text_decoration: null,
        indicator: null,
        tooltip: null,
    }

    return {
        id: options.id ?? generateRuleId(),
        name: defaultName.slice(0, 80),
        enabled: true,
        priority: options.priority ?? 0,
        scope,
        target_column: targetColumn,
        condition: {
            combinator: 'and',
            rules: primaryField ? [createDefaultFormattingConditionLeaf(primaryField)] : [],
        },
        style: defaultStyle,
    }
}

/** Returns the i18n translation key for a formatting operator. */
export function formattingOperatorLabelKey(op: FormattingOperator): string {
    return `formatting.operators.${op}`
}
