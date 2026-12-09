import type { AiPromptParameterSchema, AiPromptTemplateSchema } from '../types/wire'

export const PROMPT_PLACEHOLDER_REGEX = /\{([a-z][a-z0-9_]{0,39})\}/g
export const PROMPT_PARAM_KEY_REGEX = /^[a-z][a-z0-9_]{0,39}$/
export const MAX_PROMPT_PARAMETERS = 10
export const MAX_PARAM_STRING_LENGTH = 200

const DANGEROUS_KEYS = new Set(['__proto__', 'constructor', 'prototype'])
const NUMERIC_LITERAL_REGEX = /^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?$/
const ISO_DATE_REGEX = /^(\d{4})-(\d{2})-(\d{2})$/

export type PromptTemplateToken =
    | { kind: 'text'; text: string }
    | { kind: 'param'; key: string; param: AiPromptParameterSchema }

export interface PromptParamValidationResult {
    valid: boolean
    errors: Record<string, string>
    rendered: string
}

export function isDangerousPromptKey(key: string): boolean {
    return DANGEROUS_KEYS.has(key)
}

export function sanitizePromptParamText(raw: string): string {
    return raw
        .replace(/[\r\n\t]+/g, ' ')
        .replace(/[\x00-\x1F\x7F]/g, '')
        .trim()
}

export function humanizePromptParamKey(key: string): string {
    return key
        .replace(/[_-]+/g, ' ')
        .replace(/\b\w/g, (ch) => ch.toUpperCase())
}

export function extractPromptPlaceholders(template: string): string[] {
    const seen = new Set<string>()
    const ordered: string[] = []
    const regex = new RegExp(PROMPT_PLACEHOLDER_REGEX.source, 'g')
    let match: RegExpExecArray | null
    while ((match = regex.exec(template)) !== null) {
        const key = match[1]
        if (key && !seen.has(key)) {
            seen.add(key)
            ordered.push(key)
        }
    }
    return ordered
}

export function validatePromptTemplateSyntax(template: string): string | null {
    if (template.trim() === '') {
        return 'Template body is required.'
    }
    const withoutValid = template.replace(new RegExp(PROMPT_PLACEHOLDER_REGEX.source, 'g'), '')
    if (withoutValid.includes('{') || withoutValid.includes('}')) {
        return 'Placeholders must use lowercase {param_key} syntax without stray or nested braces.'
    }
    const placeholders = extractPromptPlaceholders(template)
    if (placeholders.length > MAX_PROMPT_PARAMETERS) {
        return `Templates support at most ${MAX_PROMPT_PARAMETERS} parameters.`
    }
    if (placeholders.some((key) => isDangerousPromptKey(key))) {
        return 'Template contains a reserved parameter key.'
    }
    return null
}

export function buildDefaultParamValues(
    template: Pick<AiPromptTemplateSchema, 'parameters'>,
): Record<string, string | number | null> {
    const defaults: Record<string, string | number | null> = {}
    for (const param of template.parameters) {
        if (isDangerousPromptKey(param.key) || !PROMPT_PARAM_KEY_REGEX.test(param.key)) {
            continue
        }
        if (param.default !== undefined && param.default !== null) {
            defaults[param.key] = param.default
        } else {
            defaults[param.key] = ''
        }
    }
    return defaults
}

export function tokenizePromptTemplate(
    template: string,
    parameters: readonly AiPromptParameterSchema[],
): PromptTemplateToken[] {
    const paramMap = new Map<string, AiPromptParameterSchema>()
    for (const param of parameters) {
        if (!isDangerousPromptKey(param.key)) {
            paramMap.set(param.key, param)
        }
    }

    const tokens: PromptTemplateToken[] = []
    const regex = new RegExp(PROMPT_PLACEHOLDER_REGEX.source, 'g')
    let cursor = 0
    let match: RegExpExecArray | null

    while ((match = regex.exec(template)) !== null) {
        if (match.index > cursor) {
            tokens.push({ kind: 'text', text: template.slice(cursor, match.index) })
        }
        const key = match[1]
        const param = key ? paramMap.get(key) : undefined
        if (key && param !== undefined) {
            tokens.push({ kind: 'param', key, param })
        } else {
            tokens.push({ kind: 'text', text: match[0] })
        }
        cursor = match.index + match[0].length
    }

    if (cursor < template.length) {
        tokens.push({ kind: 'text', text: template.slice(cursor) })
    }

    return tokens
}

function isValidCalendarDate(isoDate: string): boolean {
    const m = ISO_DATE_REGEX.exec(isoDate)
    if (!m) {
        return false
    }
    const year = Number(m[1])
    const month = Number(m[2])
    const day = Number(m[3])
    const dt = new Date(Date.UTC(year, month - 1, day))
    return (
        dt.getUTCFullYear() === year &&
        dt.getUTCMonth() === month - 1 &&
        dt.getUTCDate() === day
    )
}

function validateSingleParam(
    param: AiPromptParameterSchema,
    rawProvided: string | number | null | undefined,
): { value: string; error: string | null } {
    const label = param.label || param.key
    const effective =
        rawProvided === undefined || rawProvided === null ? (param.default ?? null) : rawProvided

    if (
        effective === null ||
        (typeof effective === 'string' && sanitizePromptParamText(effective) === '')
    ) {
        if (param.required) {
            return { value: '', error: `${label} is required.` }
        }
        return { value: '', error: null }
    }

    if (param.type === 'string') {
        if (typeof effective !== 'string' && typeof effective !== 'number') {
            return { value: '', error: `${label} must be text.` }
        }
        const cleaned = sanitizePromptParamText(String(effective))
        if (cleaned === '') {
            return param.required
                ? { value: '', error: `${label} is required.` }
                : { value: '', error: null }
        }
        const minLen = Math.max(0, param.min_length ?? (param.required ? 1 : 0))
        if (cleaned.length < minLen) {
            return { value: cleaned, error: `${label} must be at least ${minLen} characters.` }
        }
        const maxLen = Math.max(
            1,
            Math.min(param.max_length ?? MAX_PARAM_STRING_LENGTH, MAX_PARAM_STRING_LENGTH),
        )
        if (cleaned.length > maxLen) {
            return { value: cleaned, error: `${label} must not exceed ${maxLen} characters.` }
        }
        return { value: cleaned, error: null }
    }

    if (param.type === 'number') {
        let numeric: number
        if (typeof effective === 'number') {
            numeric = effective
        } else if (typeof effective === 'string') {
            const trimmed = sanitizePromptParamText(effective)
            if (!NUMERIC_LITERAL_REGEX.test(trimmed)) {
                return { value: '', error: `${label} must be a valid number.` }
            }
            numeric = Number(trimmed)
        } else {
            return { value: '', error: `${label} must be a valid number.` }
        }

        if (!Number.isFinite(numeric)) {
            return { value: '', error: `${label} must be a finite number.` }
        }
        if (param.min !== undefined && param.min !== null && param.min !== '') {
            const minVal = Number(param.min)
            if (Number.isFinite(minVal) && numeric < minVal) {
                return { value: String(numeric), error: `${label} must be at least ${minVal}.` }
            }
        }
        if (param.max !== undefined && param.max !== null && param.max !== '') {
            const maxVal = Number(param.max)
            if (Number.isFinite(maxVal) && numeric > maxVal) {
                return { value: String(numeric), error: `${label} must not exceed ${maxVal}.` }
            }
        }
        return { value: String(numeric), error: null }
    }

    if (param.type === 'date') {
        if (typeof effective !== 'string') {
            return { value: '', error: `${label} must be a valid YYYY-MM-DD date.` }
        }
        const dateStr = sanitizePromptParamText(effective)
        if (!isValidCalendarDate(dateStr)) {
            return { value: dateStr, error: `${label} must be a valid YYYY-MM-DD date.` }
        }
        if (typeof param.min === 'string' && param.min !== '' && dateStr < param.min) {
            return { value: dateStr, error: `${label} must be on or after ${param.min}.` }
        }
        if (typeof param.max === 'string' && param.max !== '' && dateStr > param.max) {
            return { value: dateStr, error: `${label} must be on or before ${param.max}.` }
        }
        return { value: dateStr, error: null }
    }

    // enum
    if (typeof effective !== 'string' && typeof effective !== 'number') {
        return { value: '', error: `Please select a valid ${label}.` }
    }
    const rawKey = sanitizePromptParamText(String(effective))
    const matched = (param.options ?? []).find((opt) => opt.value === rawKey)
    if (!matched) {
        return { value: '', error: `The selected ${label} is invalid.` }
    }
    return {
        value: sanitizePromptParamText(matched.label || matched.value),
        error: null,
    }
}

export function validatePromptParams(
    template: Pick<AiPromptTemplateSchema, 'template' | 'parameters'>,
    values: Record<string, string | number | null | undefined>,
    maxPromptLength: number,
): PromptParamValidationResult {
    const errors: Record<string, string> = {}

    for (const ownKey of Object.getOwnPropertyNames(values)) {
        if (isDangerousPromptKey(ownKey)) {
            Object.defineProperty(errors, ownKey, {
                value: 'Invalid parameter key.',
                enumerable: true,
                writable: true,
                configurable: true,
            })
        }
    }

    const resolvedStrings: Record<string, string> = Object.create(null) as Record<string, string>
    const paramMap = new Map<string, AiPromptParameterSchema>()

    for (const param of template.parameters) {
        if (isDangerousPromptKey(param.key) || !PROMPT_PARAM_KEY_REGEX.test(param.key)) {
            errors[param.key] = 'Invalid parameter key.'
            continue
        }
        paramMap.set(param.key, param)
        const rawProvided = Object.hasOwn(values, param.key) ? values[param.key] : undefined
        const { value, error } = validateSingleParam(param, rawProvided)
        resolvedStrings[param.key] = value
        if (error !== null) {
            errors[param.key] = error
        }
    }

    const rawRendered = template.template.replace(
        new RegExp(PROMPT_PLACEHOLDER_REGEX.source, 'g'),
        (_match: string, key: string) => {
            if (!paramMap.has(key)) {
                return ''
            }
            return resolvedStrings[key] ?? ''
        },
    )
    const rendered = rawRendered.replace(/[ \t]{2,}/g, ' ').trim()

    if (maxPromptLength > 0 && rendered.length > maxPromptLength) {
        if (!Object.hasOwn(errors, 'prompt')) {
            errors['prompt'] = `The rendered prompt must not exceed ${maxPromptLength} characters.`
        }
    }

    return {
        valid:
            Object.keys(errors).length === 0 &&
            (maxPromptLength <= 0 || rendered.length <= maxPromptLength),
        errors,
        rendered,
    }
}

export function coercePromptParamSubmissionValues(
    template: Pick<AiPromptTemplateSchema, 'parameters'>,
    values: Record<string, string | number | null | undefined>,
): Record<string, string | number | null> {
    const out: Record<string, string | number | null> = {}
    for (const param of template.parameters) {
        if (isDangerousPromptKey(param.key) || !PROMPT_PARAM_KEY_REGEX.test(param.key)) {
            continue
        }
        const raw = Object.hasOwn(values, param.key) ? values[param.key] : undefined
        if (raw === undefined || raw === null) {
            out[param.key] = null
            continue
        }
        if (param.type === 'number') {
            if (typeof raw === 'number') {
                out[param.key] = Number.isFinite(raw) ? raw : null
            } else {
                const trimmed = sanitizePromptParamText(String(raw))
                if (trimmed === '') {
                    out[param.key] = null
                } else if (NUMERIC_LITERAL_REGEX.test(trimmed) && Number.isFinite(Number(trimmed))) {
                    out[param.key] = Number(trimmed)
                } else {
                    out[param.key] = trimmed
                }
            }
            continue
        }
        const cleaned = sanitizePromptParamText(String(raw))
        out[param.key] = cleaned === '' ? null : cleaned
    }
    return out
}
