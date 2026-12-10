import type { TableSchema } from '../types/schema'
import type { CommentMentionItem } from '../types/wire'

export interface CommentBodySegment {
    type: 'text' | 'mention'
    text: string
    mention?: CommentMentionItem | undefined
}

export interface MentionTriggerMatch {
    start: number
    end: number
    query: string
}

const ASCII_CONTROL_CHARS = /[\u0000-\u001F\u007F]/g

function escapeRegExp(value: string): string {
    return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

function buildMentionRegex(handles: readonly string[]): RegExp | null {
    if (handles.length === 0) {
        return null
    }
    const sorted = [...handles].sort((a, b) => b.length - a.length)
    return new RegExp(`@(${sorted.map(escapeRegExp).join('|')})(?![A-Za-z0-9_-])`, 'gi')
}

/**
 * Splits plain-text comment body into plain text and validated mention segments.
 * Never outputs or interprets HTML; callers must render via escaped interpolation (`{{ }}`).
 */
export function parseCommentSegments(
    body: string,
    mentions: readonly CommentMentionItem[] = [],
): CommentBodySegment[] {
    if (body === '') {
        return []
    }

    const byHandle = new Map<string, CommentMentionItem>()
    for (const item of mentions) {
        const key = item.handle.trim().toLowerCase()
        if (key !== '' && !byHandle.has(key)) {
            byHandle.set(key, item)
        }
    }

    const regex = buildMentionRegex([...byHandle.keys()])
    if (regex === null) {
        return [{ type: 'text', text: body }]
    }

    const segments: CommentBodySegment[] = []
    let cursor = 0
    let match: RegExpExecArray | null

    while ((match = regex.exec(body)) !== null) {
        const matchStart = match.index
        const prevChar = matchStart > 0 ? body.charAt(matchStart - 1) : ''
        if (prevChar !== '' && /[A-Za-z0-9_@]/.test(prevChar)) {
            continue
        }

        const matchedHandle = match[1]?.toLowerCase() ?? ''
        const mention = byHandle.get(matchedHandle)
        if (!mention) {
            continue
        }

        if (matchStart > cursor) {
            segments.push({ type: 'text', text: body.slice(cursor, matchStart) })
        }

        const token = match[0]
        segments.push({
            type: 'mention',
            text: token,
            mention,
        })
        cursor = matchStart + token.length
    }

    if (cursor < body.length) {
        segments.push({ type: 'text', text: body.slice(cursor) })
    }

    return segments
}

/**
 * Detects an active `@query` mention trigger immediately preceding `caretIndex`.
 */
export function extractMentionTrigger(text: string, caretIndex: number): MentionTriggerMatch | null {
    const clamped = Math.max(0, Math.min(text.length, caretIndex))
    const beforeCaret = text.slice(0, clamped)
    const match = /(?:^|\s)@([^\s@]*)$/.exec(beforeCaret)
    if (!match) {
        return null
    }
    const rawQuery = match[1] ?? ''
    const atIndex = beforeCaret.length - rawQuery.length - 1
    if (atIndex < 0) {
        return null
    }
    return {
        start: atIndex,
        end: clamped,
        query: rawQuery.slice(0, 80),
    }
}

/**
 * Inserts `@handle ` at the active trigger span and returns the updated text and caret position.
 */
export function applyMentionSelection(
    text: string,
    trigger: MentionTriggerMatch,
    handle: string,
): { nextText: string; nextCaret: number } {
    const before = text.slice(0, trigger.start)
    const after = text.slice(trigger.end)
    const hasTrailingSpace = after.startsWith(' ')
    const token = `@${handle}`
    const inserted = hasTrailingSpace ? token : `${token} `
    return {
        nextText: `${before}${inserted}${after}`,
        nextCaret: trigger.start + token.length + 1,
    }
}

/**
 * Extracts unique validated actor IDs whose `@handle` tokens remain in `body`.
 */
export function extractActiveMentionIds(
    body: string,
    selectedByHandle: ReadonlyMap<string, { id: string; handle: string }>,
    maxMentions = 10,
): string[] {
    if (body === '' || selectedByHandle.size === 0 || maxMentions <= 0) {
        return []
    }

    const byLower = new Map<string, { id: string; handle: string }>()
    for (const [key, candidate] of selectedByHandle.entries()) {
        const normalized = key.trim().toLowerCase()
        if (normalized !== '' && !byLower.has(normalized)) {
            byLower.set(normalized, candidate)
        }
    }

    const regex = buildMentionRegex([...byLower.keys()])
    if (regex === null) {
        return []
    }

    const ids: string[] = []
    const seenIds = new Set<string>()
    let match: RegExpExecArray | null

    while ((match = regex.exec(body)) !== null) {
        const prevChar = match.index > 0 ? body.charAt(match.index - 1) : ''
        if (prevChar !== '' && /[A-Za-z0-9_@]/.test(prevChar)) {
            continue
        }
        const entry = byLower.get((match[1] ?? '').toLowerCase())
        if (!entry || seenIds.has(entry.id)) {
            continue
        }
        seenIds.add(entry.id)
        ids.push(entry.id)
        if (ids.length >= maxMentions) {
            break
        }
    }

    return ids
}

/**
 * Seeds a handle-keyed mention tracking map from existing server-validated comment mentions.
 */
export function seedMentionCandidateMap(
    mentions: readonly CommentMentionItem[] = [],
): Map<string, { id: string; handle: string }> {
    const map = new Map<string, { id: string; handle: string }>()
    for (const item of mentions) {
        const key = item.handle.trim().toLowerCase()
        if (key !== '') {
            map.set(key, { id: item.actor_id, handle: item.handle })
        }
    }
    return map
}

/**
 * Allows only `https://`, `http://`, or root-relative `/` (non-protocol-relative) avatar URLs.
 */
export function sanitizeCommentAvatarUrl(url: string | null | undefined): string | null {
    if (typeof url !== 'string') {
        return null
    }
    const cleaned = url.replace(ASCII_CONTROL_CHARS, '').trim()
    if (cleaned === '') {
        return null
    }
    if (cleaned.startsWith('/') && !cleaned.startsWith('//') && !cleaned.startsWith('/\\')) {
        return cleaned
    }
    if (/^https?:\/\//i.test(cleaned)) {
        return cleaned
    }
    return null
}

/**
 * Computes up to two uppercase initials for an author avatar fallback.
 */
export function getAuthorInitials(label: string): string {
    const parts = label.trim().split(/\s+/).filter(Boolean)
    if (parts.length === 0) {
        return '?'
    }
    if (parts.length === 1) {
        return parts[0]!.slice(0, 2).toUpperCase()
    }
    return `${parts[0]!.charAt(0)}${parts[parts.length - 1]!.charAt(0)}`.toUpperCase()
}

/**
 * Resolves a human-readable column label from schema metadata or fallback text.
 */
export function resolveCommentColumnLabel(
    schema: Pick<TableSchema, 'columns'>,
    columnKey: string | null | undefined,
    fallbackLabel?: string | null,
): string | null {
    if (!columnKey || columnKey === '__row__') {
        return null
    }
    return (
        schema.columns.find((col) => col.key === columnKey)?.label ??
        fallbackLabel ??
        columnKey
    )
}
