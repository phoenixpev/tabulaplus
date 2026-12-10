import { translate } from '../formatters'
import type { TableIconName, TabulaTranslator } from '../types/components'
import type { AttachmentCellSchemaProps, TableSchema } from '../types/schema'
import type { AttachmentCellValue, AttachmentItem, AttachmentPreviewKind } from '../types/wire'

const IMAGE_EXTENSIONS = new Set([
    'png',
    'jpg',
    'jpeg',
    'gif',
    'webp',
    'avif',
    'bmp',
    'ico',
    'tif',
    'tiff',
])

const VIDEO_EXTENSIONS = new Set(['mp4', 'webm', 'mov', 'ogg', 'ogv', 'mkv', 'm4v'])
const AUDIO_EXTENSIONS = new Set(['mp3', 'wav', 'oga', 'm4a', 'flac', 'aac', 'opus'])
const ARCHIVE_EXTENSIONS = new Set(['zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar'])
const OFFICE_EXTENSIONS = new Set([
    'doc',
    'docx',
    'xls',
    'xlsx',
    'ppt',
    'pptx',
    'odt',
    'ods',
    'odp',
    'rtf',
    'pages',
    'numbers',
    'key',
])
const TEXT_EXTENSIONS = new Set([
    'txt',
    'md',
    'markdown',
    'csv',
    'tsv',
    'log',
    'json',
    'xml',
    'yaml',
    'yml',
    'ini',
    'conf',
    'sql',
])

const EXTENSION_MIME_HINTS: Record<string, string> = {
    pdf: 'application/pdf',
    png: 'image/png',
    jpg: 'image/jpeg',
    jpeg: 'image/jpeg',
    gif: 'image/gif',
    webp: 'image/webp',
    avif: 'image/avif',
    bmp: 'image/bmp',
    svg: 'image/svg+xml',
    mp4: 'video/mp4',
    webm: 'video/webm',
    mov: 'video/quicktime',
    mp3: 'audio/mpeg',
    wav: 'audio/wav',
    ogg: 'audio/ogg',
    m4a: 'audio/mp4',
    txt: 'text/plain',
    md: 'text/markdown',
    csv: 'text/csv',
    json: 'application/json',
    xml: 'application/xml',
    zip: 'application/zip',
    doc: 'application/msword',
    docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    xls: 'application/vnd.ms-excel',
    xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ppt: 'application/vnd.ms-powerpoint',
    pptx: 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
}

const ACTIVE_CONTENT_MIMES = new Set([
    'image/svg+xml',
    'text/html',
    'application/xhtml+xml',
    'application/xml',
    'text/xml',
    'application/javascript',
    'text/javascript',
])

export function formatFileSize(bytes: number | null | undefined): string {
    if (typeof bytes !== 'number' || !Number.isFinite(bytes) || bytes < 0) {
        return '0 B'
    }
    if (bytes < 1024) {
        return `${Math.round(bytes)} B`
    }
    const units = ['KB', 'MB', 'GB', 'TB'] as const
    let value = bytes / 1024
    let unitIndex = 0
    while (value >= 1024 && unitIndex < units.length - 1) {
        value /= 1024
        unitIndex++
    }
    const decimals = value >= 100 ? 0 : value >= 10 ? 1 : 2
    const formatted = Number(value.toFixed(decimals)).toString()
    return `${formatted} ${units[unitIndex] ?? 'KB'}`
}

export function isAttachmentCellValue(value: unknown): value is AttachmentCellValue {
    if (value === null || typeof value !== 'object' || Array.isArray(value)) {
        return false
    }
    const obj = value as Record<string, unknown>
    return (
        typeof obj['count'] === 'number' &&
        typeof obj['can_upload'] === 'boolean' &&
        typeof obj['can_delete'] === 'boolean' &&
        Array.isArray(obj['items'])
    )
}

function isAttachmentItemLike(value: unknown): value is AttachmentItem {
    if (value === null || typeof value !== 'object' || Array.isArray(value)) {
        return false
    }
    const obj = value as Record<string, unknown>
    return typeof obj['id'] === 'string' && typeof obj['name'] === 'string'
}

export function coerceAttachmentCellValue(
    value: unknown,
    componentProps?: Partial<AttachmentCellSchemaProps> | Record<string, unknown> | undefined,
): AttachmentCellValue | null {
    if (value === null || value === undefined || value === '') {
        return null
    }
    if (isAttachmentCellValue(value)) {
        return value
    }
    if (Array.isArray(value)) {
        const items = value.filter(isAttachmentItemLike)
        return {
            count: items.length,
            can_upload: componentProps?.['allow_upload'] === true,
            can_delete: componentProps?.['allow_delete'] === true,
            items,
        }
    }
    return null
}

function normalizeExtension(extension?: string | null, filename?: string | null): string {
    const rawExt =
        typeof extension === 'string' && extension.trim() !== ''
            ? extension.trim()
            : typeof filename === 'string' && filename.includes('.')
              ? (filename.split('.').pop() ?? '')
              : ''
    return rawExt.replace(/^\./, '').toLowerCase()
}

export function isActiveContentMime(mimeType: string | null | undefined): boolean {
    if (typeof mimeType !== 'string') {
        return false
    }
    const baseMime = (mimeType.split(';')[0] ?? '').trim().toLowerCase()
    return ACTIVE_CONTENT_MIMES.has(baseMime)
}

export function resolvePreviewKind(
    mimeType: string | null | undefined,
    extension?: string | null | undefined,
): AttachmentPreviewKind {
    const baseMime =
        typeof mimeType === 'string' ? (mimeType.split(';')[0] ?? '').trim().toLowerCase() : ''
    const ext = normalizeExtension(extension)

    if (baseMime === 'application/pdf' || ext === 'pdf') {
        return 'pdf'
    }
    if (baseMime.startsWith('image/') || IMAGE_EXTENSIONS.has(ext)) {
        return 'image'
    }
    if (baseMime.startsWith('video/') || VIDEO_EXTENSIONS.has(ext)) {
        return 'video'
    }
    if (baseMime.startsWith('audio/') || AUDIO_EXTENSIONS.has(ext)) {
        return 'audio'
    }
    if (
        baseMime.startsWith('application/vnd.openxmlformats-officedocument') ||
        baseMime.startsWith('application/vnd.ms-') ||
        baseMime.startsWith('application/vnd.oasis.opendocument') ||
        baseMime === 'application/msword' ||
        baseMime === 'application/rtf' ||
        OFFICE_EXTENSIONS.has(ext)
    ) {
        return 'office'
    }
    if (
        baseMime === 'application/zip' ||
        baseMime === 'application/x-zip-compressed' ||
        baseMime === 'application/x-tar' ||
        baseMime === 'application/gzip' ||
        baseMime === 'application/x-7z-compressed' ||
        baseMime === 'application/x-rar-compressed' ||
        baseMime === 'application/vnd.rar' ||
        ARCHIVE_EXTENSIONS.has(ext)
    ) {
        return 'archive'
    }
    if (
        baseMime.startsWith('text/') ||
        baseMime === 'application/json' ||
        baseMime === 'application/xml' ||
        baseMime === 'application/javascript' ||
        TEXT_EXTENSIONS.has(ext)
    ) {
        return 'text'
    }
    return 'generic'
}

export function resolveAttachmentIconName(previewKind: AttachmentPreviewKind): TableIconName {
    switch (previewKind) {
        case 'image':
            return 'image'
        case 'pdf':
        case 'text':
            return 'fileText'
        case 'video':
            return 'film'
        case 'audio':
            return 'music'
        case 'archive':
            return 'fileArchive'
        case 'office':
        case 'generic':
        default:
            return 'file'
    }
}

export function buildAttachmentAcceptAttribute(
    acceptedMimes: readonly string[] | undefined,
): string | undefined {
    if (!acceptedMimes || acceptedMimes.length === 0) {
        return undefined
    }
    const cleaned = acceptedMimes.map((entry) => entry.trim()).filter((entry) => entry !== '')
    return cleaned.length > 0 ? cleaned.join(',') : undefined
}

function matchesAcceptedMime(file: File, acceptedMimes: readonly string[]): boolean {
    if (acceptedMimes.length === 0) {
        return true
    }
    const ext = normalizeExtension(undefined, file.name)
    const rawMime = (file.type || (ext !== '' ? (EXTENSION_MIME_HINTS[ext] ?? '') : ''))
        .split(';')[0]!
        .trim()
        .toLowerCase()

    for (const patternRaw of acceptedMimes) {
        const pattern = patternRaw.trim().toLowerCase()
        if (pattern === '' || pattern === '*/*') {
            return true
        }
        if (pattern.startsWith('.')) {
            if (ext !== '' && pattern === `.${ext}`) {
                return true
            }
            continue
        }
        if (pattern.endsWith('/*')) {
            const prefix = pattern.slice(0, -1)
            if (rawMime !== '' && rawMime.startsWith(prefix)) {
                return true
            }
            continue
        }
        if (rawMime !== '' && rawMime === pattern) {
            return true
        }
    }
    return false
}

export interface AttachmentClientValidationOptions {
    currentCount?: number | undefined
    incomingCount?: number | undefined
    multiple?: boolean | undefined
    maxFiles?: number | undefined
    maxFileSizeKb?: number | undefined
    acceptedMimes?: readonly string[] | undefined
    acceptedLabel?: string | null | undefined
    schema?: TableSchema | undefined
    translator?: TabulaTranslator | undefined
}

export type AttachmentClientValidationResult =
    | { valid: true }
    | {
          valid: false
          code:
              | 'attachment_limit_exceeded'
              | 'attachment_size_exceeded'
              | 'attachment_mime_rejected'
          message: string
      }

export function validateAttachmentFileClient(
    file: File,
    options: AttachmentClientValidationOptions = {},
): AttachmentClientValidationResult {
    const currentCount = options.currentCount ?? 0
    const incomingCount = options.incomingCount ?? 1
    const maxFiles = options.maxFiles ?? 0

    if (maxFiles > 0 && currentCount + incomingCount > maxFiles) {
        return {
            valid: false,
            code: 'attachment_limit_exceeded',
            message: translate(options.schema, options.translator, 'attachments.limit_exceeded', {
                max: maxFiles,
            }),
        }
    }

    const maxKb = options.maxFileSizeKb ?? 0
    if (maxKb > 0 && file.size > maxKb * 1024) {
        return {
            valid: false,
            code: 'attachment_size_exceeded',
            message: translate(options.schema, options.translator, 'attachments.size_exceeded', {
                name: file.name,
                max: formatFileSize(maxKb * 1024),
            }),
        }
    }

    const acceptedMimes = options.acceptedMimes ?? []
    if (acceptedMimes.length > 0 && !matchesAcceptedMime(file, acceptedMimes)) {
        return {
            valid: false,
            code: 'attachment_mime_rejected',
            message: translate(options.schema, options.translator, 'attachments.mime_rejected', {
                name: file.name,
                accepted: options.acceptedLabel || acceptedMimes.join(', '),
            }),
        }
    }

    return { valid: true }
}

export function hasExternalFileDrag(event: DragEvent | null | undefined): boolean {
    const types = event?.dataTransfer?.types
    if (!types) {
        return false
    }
    return Array.from(types).includes('Files')
}

export function formatAttachmentAccessibleLabel(
    item: AttachmentItem,
    schema: TableSchema | undefined,
    translator: TabulaTranslator | undefined,
): string {
    const base = `${item.name} (${formatFileSize(item.size_bytes)})`
    if (item.scan_status === 'quarantined') {
        return `${base} — ${translate(schema, translator, 'attachments.quarantined')}`
    }
    if (item.scan_status === 'pending') {
        return `${base} — ${translate(schema, translator, 'attachments.scan_pending')}`
    }
    if (item.scan_status === 'failed') {
        return `${base} — ${translate(schema, translator, 'attachments.scan_failed')}`
    }
    return base
}
