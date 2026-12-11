import { onScopeDispose, shallowRef, watch, type Ref } from 'vue'
import { resolveHttpErrorMessage, translate } from '../formatters'
import {
    buildAttachmentDeleteUrl,
    buildAttachmentsUrl,
    generateIdempotencyKey,
    TableHttpError,
} from '../transports/types'
import type {
    AttachmentDrawerState,
    UseTableAttachmentsOptions,
    UseTableAttachmentsReturn,
} from '../types/components'
import type { AttachmentCellSchemaProps } from '../types/schema'
import type {
    AttachmentCellValue,
    AttachmentDeleteResponse,
    AttachmentItem,
    AttachmentListResponse,
    AttachmentUploadResponse,
    TableRow,
} from '../types/wire'
import { coerceAttachmentCellValue, validateAttachmentFileClient } from '../utils/attachments'
import { isAbortError } from '../utils/http'

export type {
    AttachmentDrawerState,
    UseTableAttachmentsOptions,
    UseTableAttachmentsReturn,
} from '../types/components'

const SIGNED_URL_EXPIRY_BUFFER_MS = 10_000
const FALLBACK_LIST_CACHE_TTL_MS = 20_000

interface CachedAttachmentList {
    response: AttachmentListResponse
    fetchedAt: number
    expiresAtMs: number
}

function parseSignedUrlExpiresMs(rawUrl: string | null | undefined): number | null {
    if (typeof rawUrl !== 'string' || rawUrl.trim() === '') {
        return null
    }
    try {
        const parsed = new URL(rawUrl, 'http://localhost')
        const rawExpires = parsed.searchParams.get('expires')
        if (rawExpires === null || !/^\d+$/.test(rawExpires.trim())) {
            return null
        }
        const seconds = Number(rawExpires.trim())
        if (!Number.isSafeInteger(seconds) || seconds <= 0) {
            return null
        }
        return seconds * 1000
    } catch {
        return null
    }
}

function resolveListCacheExpiresAtMs(
    response: AttachmentListResponse,
    fetchedAt: number,
): number {
    let minExpiresMs: number | null = null
    for (const item of response.items) {
        for (const candidate of [item.thumbnail_url, item.preview_url, item.download_url]) {
            const expiresMs = parseSignedUrlExpiresMs(candidate)
            if (expiresMs !== null) {
                minExpiresMs = minExpiresMs === null ? expiresMs : Math.min(minExpiresMs, expiresMs)
            }
        }
    }
    if (minExpiresMs !== null) {
        return minExpiresMs - SIGNED_URL_EXPIRY_BUFFER_MS
    }
    return fetchedAt + FALLBACK_LIST_CACHE_TTL_MS
}

function cellIdentity(rowKey: string, columnKey: string): string {
    return `${rowKey}:${columnKey}`
}

function clampIndex(index: number, length: number): number {
    if (length <= 0) {
        return 0
    }
    return Math.min(length - 1, Math.max(0, Math.trunc(index)))
}

function cacheMatchesCellValue(
    cached: AttachmentListResponse,
    cellValue: AttachmentCellValue | null,
): boolean {
    if (!cellValue) {
        return false
    }
    if (
        cached.items.length !== cellValue.items.length ||
        cached.can_upload !== cellValue.can_upload ||
        cached.can_delete !== cellValue.can_delete
    ) {
        return false
    }
    for (let i = 0; i < cached.items.length; i++) {
        const cachedItem = cached.items[i]
        const cellItem = cellValue.items[i]
        if (
            !cachedItem ||
            !cellItem ||
            cachedItem.id !== cellItem.id ||
            cachedItem.scan_status !== cellItem.scan_status ||
            cachedItem.can_preview !== cellItem.can_preview ||
            cachedItem.can_download !== cellItem.can_download ||
            cachedItem.can_delete !== cellItem.can_delete
        ) {
            return false
        }
    }
    return true
}

function firstValidationError(errors: Record<string, string[]> | undefined): string | null {
    if (!errors) {
        return null
    }
    for (const messages of Object.values(errors)) {
        if (Array.isArray(messages)) {
            for (const msg of messages) {
                if (typeof msg === 'string' && msg.trim() !== '') {
                    return msg
                }
            }
        }
    }
    return null
}

function mergeItemSignedUrls(
    targetItems: readonly AttachmentItem[],
    ...sources: ReadonlyArray<readonly AttachmentItem[] | undefined>
): AttachmentItem[] {
    const urlsById = new Map<
        string,
        { preview_url?: string | null | undefined; download_url?: string | null | undefined; thumbnail_url?: string | null | undefined }
    >()
    for (const source of sources) {
        if (!source) {
            continue
        }
        for (const item of source) {
            const existing = urlsById.get(item.id) ?? {}
            urlsById.set(item.id, {
                preview_url: item.preview_url ?? existing.preview_url,
                download_url: item.download_url ?? existing.download_url,
                thumbnail_url: item.thumbnail_url ?? existing.thumbnail_url,
            })
        }
    }
    return targetItems.map((item) => {
        const merged = urlsById.get(item.id)
        if (!merged) {
            return item
        }
        return {
            ...item,
            thumbnail_url: item.thumbnail_url ?? merged.thumbnail_url ?? null,
            preview_url: item.preview_url ?? merged.preview_url,
            download_url: item.download_url ?? merged.download_url,
        }
    })
}

export function useTableAttachments<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    options: UseTableAttachmentsOptions<TCells>,
): UseTableAttachmentsReturn {
    const attachmentDrawer = shallowRef<AttachmentDrawerState | null>(null)
    const uploadingAttachmentKeys = shallowRef<ReadonlySet<string>>(new Set())
    const attachmentErrors = shallowRef<Record<string, string>>({})

    const listCache = new Map<string, CachedAttachmentList>()
    const activeUploadCounts = new Map<string, number>()
    const uploadControllers = new Set<AbortController>()
    let listController: AbortController | null = null
    let listSeq = 0

    function setCachedList(cacheKey: string, response: AttachmentListResponse): void {
        const fetchedAt = Date.now()
        listCache.set(cacheKey, {
            response,
            fetchedAt,
            expiresAtMs: resolveListCacheExpiresAtMs(response, fetchedAt),
        })
    }

    function clearListCache(): void {
        listCache.clear()
    }

    watch(
        [options.schema, options.endpoints],
        () => {
            clearListCache()
        },
        { flush: 'sync' },
    )

    onScopeDispose(() => {
        listSeq++
        if (listController !== null) {
            listController.abort()
            listController = null
        }
        for (const controller of uploadControllers) {
            controller.abort()
        }
        uploadControllers.clear()
        listCache.clear()
        activeUploadCounts.clear()
    })

    function resolveRow(rowKey: string): TableRow<TCells> | undefined {
        return (
            options.rows.value.find((row) => row._key === rowKey) ??
            options.findRow?.(rowKey)
        )
    }

    function resolveSchemaProps(
        row: TableRow<TCells> | undefined,
        columnKey: string,
    ): {
        columnLabel: string
        schemaProps: Partial<AttachmentCellSchemaProps>
    } {
        const column = options.schema.value.columns.find((col) => col.key === columnKey)
        const baseProps = (column?.component.props ?? {}) as Partial<AttachmentCellSchemaProps>
        const rowProps = (row?._component_props?.[columnKey] ??
            {}) as Partial<AttachmentCellSchemaProps>
        return {
            columnLabel: column?.label ?? columnKey,
            schemaProps: {
                ...baseProps,
                ...rowProps,
            },
        }
    }

    function isLockedRow(row: TableRow<TCells> | undefined): boolean {
        return row !== undefined && options.isRowLockedByOther?.(row) === true
    }

    function setCellError(cellId: string, message: string): void {
        attachmentErrors.value = {
            ...attachmentErrors.value,
            [cellId]: message,
        }
    }

    function clearAttachmentError(rowKey: string, columnKey: string): void {
        const cellId = cellIdentity(rowKey, columnKey)
        if (!(cellId in attachmentErrors.value)) {
            return
        }
        const next = { ...attachmentErrors.value }
        delete next[cellId]
        attachmentErrors.value = next
    }

    function incrementUploading(cellId: string, active: boolean): void {
        const current = activeUploadCounts.get(cellId) ?? 0
        const nextCount = active ? current + 1 : Math.max(0, current - 1)
        const nextSet = new Set(uploadingAttachmentKeys.value)
        if (nextCount > 0) {
            activeUploadCounts.set(cellId, nextCount)
            nextSet.add(cellId)
        } else {
            activeUploadCounts.delete(cellId)
            nextSet.delete(cellId)
        }
        uploadingAttachmentKeys.value = nextSet
    }

    function updateOpenDrawer(
        rowKey: string,
        columnKey: string,
        updater: (current: AttachmentDrawerState) => AttachmentDrawerState,
    ): void {
        const current = attachmentDrawer.value
        if (!current || current.rowKey !== rowKey || current.columnKey !== columnKey) {
            return
        }
        attachmentDrawer.value = updater(current)
    }

    function extractHttpErrorMessage(
        err: unknown,
        fallbackKey: string,
        rowKey: string,
        columnKey: string,
    ): { message: string; wasLocked: boolean } {
        if (err instanceof TableHttpError) {
            if (err.isRowLocked) {
                const payloadRow = err.payload?.row as TableRow<TCells> | undefined
                if (payloadRow) {
                    options.patchRow(rowKey, payloadRow)
                }
                const lockedName =
                    err.payload?.locked_by?.name ??
                    payloadRow?._locked_by?.name ??
                    translate(
                        options.schema.value,
                        options.pluginTranslator,
                        'ai.diagnostics_another_user',
                    )
                updateOpenDrawer(rowKey, columnKey, (current) => ({
                    ...current,
                    canUpload: false,
                    canDelete: false,
                }))
                return {
                    message: translate(
                        options.schema.value,
                        options.pluginTranslator,
                        'attachments.row_locked',
                        { name: lockedName },
                    ),
                    wasLocked: true,
                }
            }
            const fieldMsg = firstValidationError(err.errors)
            return {
                message:
                    fieldMsg ||
                    resolveHttpErrorMessage(
                        err,
                        options.schema.value,
                        options.pluginTranslator,
                        fallbackKey,
                    ),
                wasLocked: false,
            }
        }
        return {
            message: resolveHttpErrorMessage(
                err,
                options.schema.value,
                options.pluginTranslator,
                fallbackKey,
            ),
            wasLocked: false,
        }
    }

    async function fetchList(endpoint: string, signal?: AbortSignal): Promise<AttachmentListResponse> {
        if (options.transport.listAttachments) {
            return await options.transport.listAttachments(endpoint, signal)
        }
        const response = await options.httpClient.request<AttachmentListResponse>({
            url: endpoint,
            method: 'GET',
            ...(signal !== undefined ? { signal } : {}),
        })
        return response.data
    }

    async function openAttachmentDrawer(
        rowKey: string,
        columnKey: string,
        initialIndex = 0,
    ): Promise<void> {
        listSeq++
        const seq = listSeq
        if (listController !== null) {
            listController.abort()
            listController = null
        }

        const row = resolveRow(rowKey)
        const { columnLabel, schemaProps } = resolveSchemaProps(row, columnKey)
        const cellValue = coerceAttachmentCellValue(row?.cells[columnKey], schemaProps)
        const locked = isLockedRow(row)
        const endpoints = options.endpoints.value
        const hasUploadEndpoint = Boolean(endpoints.attachments_upload)
        const hasDeleteEndpoint = Boolean(endpoints.attachments_delete)

        const initialItems = cellValue?.items ?? []
        const initialCanUpload = Boolean(
            hasUploadEndpoint &&
                !locked &&
                (cellValue ? cellValue.can_upload : schemaProps.allow_upload === true),
        )
        const initialCanDelete = Boolean(
            hasDeleteEndpoint &&
                !locked &&
                (cellValue ? cellValue.can_delete : schemaProps.allow_delete === true),
        )

        const cacheKey = cellIdentity(rowKey, columnKey)
        const listTemplate = endpoints.attachments

        if (!listTemplate) {
            // Public embed / read-only payloads carry pre-minted URLs directly in cell items.
            attachmentDrawer.value = {
                rowKey,
                columnKey,
                columnLabel,
                items: initialItems,
                selectedIndex: clampIndex(initialIndex, initialItems.length),
                canUpload: false,
                canDelete: false,
                isLoading: false,
                error: null,
                uploadProgress: null,
                uploadError: null,
                deleteError: null,
                deletingId: null,
                schemaProps,
            }
            return
        }

        const cached = listCache.get(cacheKey)
        if (
            cached &&
            Date.now() < cached.expiresAtMs &&
            cacheMatchesCellValue(cached.response, cellValue)
        ) {
            attachmentDrawer.value = {
                rowKey,
                columnKey,
                columnLabel,
                items: cached.response.items,
                selectedIndex: clampIndex(initialIndex, cached.response.items.length),
                canUpload: hasUploadEndpoint && !locked && cached.response.can_upload,
                canDelete: hasDeleteEndpoint && !locked && cached.response.can_delete,
                isLoading: false,
                error: null,
                uploadProgress: null,
                uploadError: null,
                deleteError: null,
                deletingId: null,
                schemaProps,
            }
            return
        }
        if (cached) {
            listCache.delete(cacheKey)
        }

        attachmentDrawer.value = {
            rowKey,
            columnKey,
            columnLabel,
            items: initialItems,
            selectedIndex: clampIndex(initialIndex, initialItems.length),
            canUpload: initialCanUpload,
            canDelete: initialCanDelete,
            isLoading: true,
            error: null,
            uploadProgress: null,
            uploadError: null,
            deleteError: null,
            deletingId: null,
            schemaProps,
        }

        const controller = new AbortController()
        listController = controller
        try {
            const url = buildAttachmentsUrl(listTemplate, rowKey, columnKey)
            const response = await fetchList(url, controller.signal)
            if (seq !== listSeq) {
                return
            }
            setCachedList(cacheKey, response)
            const current = attachmentDrawer.value
            const nextSelected =
                current && current.rowKey === rowKey && current.columnKey === columnKey
                    ? clampIndex(current.selectedIndex, response.items.length)
                    : clampIndex(initialIndex, response.items.length)
            attachmentDrawer.value = {
                rowKey,
                columnKey,
                columnLabel,
                items: response.items,
                selectedIndex: nextSelected,
                canUpload: hasUploadEndpoint && !locked && response.can_upload,
                canDelete: hasDeleteEndpoint && !locked && response.can_delete,
                isLoading: false,
                error: null,
                uploadProgress: current?.uploadProgress ?? null,
                uploadError: current?.uploadError ?? null,
                deleteError: current?.deleteError ?? null,
                deletingId: current?.deletingId ?? null,
                schemaProps,
            }
        } catch (err) {
            if (isAbortError(err) || seq !== listSeq) {
                return
            }
            const errObj = err instanceof Error ? err : new Error(String(err))
            const resolvedMessage = resolveHttpErrorMessage(
                err,
                options.schema.value,
                options.pluginTranslator,
                'errors.generic',
            )
            updateOpenDrawer(rowKey, columnKey, (current) => ({
                ...current,
                isLoading: false,
                error: resolvedMessage,
            }))
            options.onError?.(errObj)
        } finally {
            if (listController === controller) {
                listController = null
            }
        }
    }

    function closeAttachmentDrawer(): void {
        listSeq++
        if (listController !== null) {
            listController.abort()
            listController = null
        }
        attachmentDrawer.value = null
    }

    function selectAttachmentIndex(index: number): void {
        const current = attachmentDrawer.value
        if (!current) {
            return
        }
        attachmentDrawer.value = {
            ...current,
            selectedIndex: clampIndex(index, current.items.length),
            deleteError: null,
        }
    }

    function navigateAttachment(direction: 'prev' | 'next'): void {
        const current = attachmentDrawer.value
        if (!current || current.items.length === 0) {
            return
        }
        const delta = direction === 'prev' ? -1 : 1
        selectAttachmentIndex(current.selectedIndex + delta)
    }

    async function uploadAttachments(
        rowKey: string,
        columnKey: string,
        files: FileList | File[],
    ): Promise<AttachmentUploadResponse | null> {
        const fileList = Array.from(files)
        if (fileList.length === 0) {
            return null
        }

        const cellId = cellIdentity(rowKey, columnKey)
        const row = resolveRow(rowKey)
        const { schemaProps } = resolveSchemaProps(row, columnKey)
        const cellValue = coerceAttachmentCellValue(row?.cells[columnKey], schemaProps)

        if (isLockedRow(row)) {
            const lockedName =
                row?._locked_by?.name ??
                translate(
                    options.schema.value,
                    options.pluginTranslator,
                    'ai.diagnostics_another_user',
                )
            const lockedMessage = translate(
                options.schema.value,
                options.pluginTranslator,
                'attachments.row_locked',
                { name: lockedName },
            )
            setCellError(cellId, lockedMessage)
            updateOpenDrawer(rowKey, columnKey, (current) => ({
                ...current,
                uploadError: lockedMessage,
                uploadProgress: null,
            }))
            return null
        }

        const uploadTemplate = options.endpoints.value.attachments_upload
        const canCellUpload = cellValue ? cellValue.can_upload : schemaProps.allow_upload !== false
        if (!uploadTemplate || !canCellUpload) {
            const message = translate(
                options.schema.value,
                options.pluginTranslator,
                'attachments.upload_failed',
            )
            setCellError(cellId, message)
            updateOpenDrawer(rowKey, columnKey, (current) => ({
                ...current,
                uploadError: message,
                uploadProgress: null,
            }))
            return null
        }

        const drawer = attachmentDrawer.value
        const isCurrentDrawer = drawer?.rowKey === rowKey && drawer.columnKey === columnKey
        const currentCount = isCurrentDrawer
            ? drawer.items.length
            : (cellValue?.count ?? cellValue?.items.length ?? 0)
        const multiple = schemaProps.multiple ?? true
        const maxFiles =
            typeof schemaProps.max_files === 'number'
                ? schemaProps.max_files
                : multiple
                  ? 0
                  : 1

        if (!multiple && fileList.length > 1) {
            const message = translate(
                options.schema.value,
                options.pluginTranslator,
                'attachments.limit_exceeded',
                { max: 1 },
            )
            setCellError(cellId, message)
            updateOpenDrawer(rowKey, columnKey, (current) => ({
                ...current,
                uploadError: message,
                uploadProgress: null,
            }))
            return null
        }

        for (const file of fileList) {
            const validation = validateAttachmentFileClient(file, {
                currentCount,
                incomingCount: fileList.length,
                multiple,
                maxFiles,
                maxFileSizeKb:
                    typeof schemaProps.max_file_size_kb === 'number'
                        ? schemaProps.max_file_size_kb
                        : undefined,
                acceptedMimes: schemaProps.accepted_mimes,
                acceptedLabel: schemaProps.accepted_label,
                schema: options.schema.value,
                translator: options.pluginTranslator,
            })
            if (!validation.valid) {
                setCellError(cellId, validation.message)
                updateOpenDrawer(rowKey, columnKey, (current) => ({
                    ...current,
                    uploadError: validation.message,
                    uploadProgress: null,
                }))
                return null
            }
        }

        const formData = new FormData()
        for (const file of fileList) {
            formData.append('files[]', file)
        }

        clearAttachmentError(rowKey, columnKey)
        updateOpenDrawer(rowKey, columnKey, (current) => ({
            ...current,
            uploadError: null,
            uploadProgress: 0,
        }))

        const controller = new AbortController()
        uploadControllers.add(controller)
        incrementUploading(cellId, true)

        try {
            const url = buildAttachmentsUrl(uploadTemplate, rowKey, columnKey)
            const idempotencyKey = generateIdempotencyKey()
            const onProgress = (percent: number): void => {
                updateOpenDrawer(rowKey, columnKey, (current) => ({
                    ...current,
                    uploadProgress: percent,
                }))
            }

            let response: AttachmentUploadResponse
            if (options.transport.uploadAttachment) {
                response = await options.transport.uploadAttachment(url, formData, {
                    idempotencyKey,
                    signal: controller.signal,
                    onProgress,
                })
            } else {
                onProgress(0)
                const raw = await options.httpClient.request<AttachmentUploadResponse>({
                    url,
                    method: 'POST',
                    body: formData,
                    idempotencyKey,
                    signal: controller.signal,
                })
                onProgress(100)
                response = raw.data
            }

            const existingRow = resolveRow(rowKey)
            if (existingRow) {
                options.patchRow(rowKey, {
                    ...existingRow,
                    cells: {
                        ...existingRow.cells,
                        [columnKey]: response.cell_value,
                    },
                })
            }

            const previousCached = listCache.get(cellId)
            listCache.delete(cellId)
            const validPreviousItems =
                previousCached && Date.now() < previousCached.expiresAtMs
                    ? previousCached.response.items
                    : undefined

            const openDrawer = attachmentDrawer.value
            if (openDrawer && openDrawer.rowKey === rowKey && openDrawer.columnKey === columnKey) {
                const mergedItems = mergeItemSignedUrls(
                    response.cell_value.items,
                    validPreviousItems,
                    openDrawer.items,
                    response.uploaded,
                )
                const uploadedFirstId = response.uploaded[0]?.id
                const nextIndex =
                    uploadedFirstId !== undefined
                        ? Math.max(
                              0,
                              mergedItems.findIndex((item) => item.id === uploadedFirstId),
                          )
                        : clampIndex(openDrawer.selectedIndex, mergedItems.length)

                const hasUploadEndpoint = Boolean(options.endpoints.value.attachments_upload)
                const hasDeleteEndpoint = Boolean(options.endpoints.value.attachments_delete)
                attachmentDrawer.value = {
                    ...openDrawer,
                    items: mergedItems,
                    selectedIndex: nextIndex,
                    canUpload: hasUploadEndpoint && response.cell_value.can_upload,
                    canDelete: hasDeleteEndpoint && response.cell_value.can_delete,
                    uploadProgress: null,
                    uploadError: null,
                }

                const missingSignedUrls = mergedItems.some(
                    (item) => item.can_preview && !item.preview_url,
                )
                const listTemplate = options.endpoints.value.attachments
                if (missingSignedUrls && listTemplate) {
                    const listUrl = buildAttachmentsUrl(listTemplate, rowKey, columnKey)
                    try {
                        const refreshedList = await fetchList(listUrl, controller.signal)
                        setCachedList(cellId, refreshedList)
                        updateOpenDrawer(rowKey, columnKey, (current) => ({
                            ...current,
                            items: refreshedList.items,
                            selectedIndex: clampIndex(
                                nextIndex,
                                refreshedList.items.length,
                            ),
                            canUpload: hasUploadEndpoint && refreshedList.can_upload,
                            canDelete: hasDeleteEndpoint && refreshedList.can_delete,
                        }))
                    } catch {
                        // Best-effort signed URL hydration; cell value is already updated.
                    }
                }
            }

            return response
        } catch (err) {
            if (isAbortError(err)) {
                updateOpenDrawer(rowKey, columnKey, (current) => ({
                    ...current,
                    uploadProgress: null,
                }))
                return null
            }
            const errObj = err instanceof Error ? err : new Error(String(err))
            const { message } = extractHttpErrorMessage(
                err,
                'attachments.upload_failed',
                rowKey,
                columnKey,
            )
            setCellError(cellId, message)
            updateOpenDrawer(rowKey, columnKey, (current) => ({
                ...current,
                uploadProgress: null,
                uploadError: message,
            }))
            options.onError?.(errObj)
            return null
        } finally {
            uploadControllers.delete(controller)
            incrementUploading(cellId, false)
        }
    }

    async function deleteAttachment(
        rowKey: string,
        columnKey: string,
        attachmentId: string,
    ): Promise<boolean> {
        const cellId = cellIdentity(rowKey, columnKey)
        const row = resolveRow(rowKey)

        if (isLockedRow(row)) {
            const lockedName =
                row?._locked_by?.name ??
                translate(
                    options.schema.value,
                    options.pluginTranslator,
                    'ai.diagnostics_another_user',
                )
            const lockedMessage = translate(
                options.schema.value,
                options.pluginTranslator,
                'attachments.row_locked',
                { name: lockedName },
            )
            setCellError(cellId, lockedMessage)
            updateOpenDrawer(rowKey, columnKey, (current) => ({
                ...current,
                deleteError: lockedMessage,
                deletingId: null,
            }))
            return false
        }

        const deleteTemplate = options.endpoints.value.attachments_delete
        if (!deleteTemplate) {
            const message = translate(
                options.schema.value,
                options.pluginTranslator,
                'attachments.delete_failed',
            )
            setCellError(cellId, message)
            updateOpenDrawer(rowKey, columnKey, (current) => ({
                ...current,
                deleteError: message,
                deletingId: null,
            }))
            return false
        }

        clearAttachmentError(rowKey, columnKey)
        updateOpenDrawer(rowKey, columnKey, (current) => ({
            ...current,
            deletingId: attachmentId,
            deleteError: null,
        }))

        const controller = new AbortController()
        uploadControllers.add(controller)

        try {
            const url = buildAttachmentDeleteUrl(deleteTemplate, rowKey, columnKey, attachmentId)
            const idempotencyKey = generateIdempotencyKey()
            let response: AttachmentDeleteResponse
            if (options.transport.deleteAttachment) {
                response = await options.transport.deleteAttachment(url, {
                    idempotencyKey,
                    signal: controller.signal,
                })
            } else {
                const raw = await options.httpClient.request<AttachmentDeleteResponse>({
                    url,
                    method: 'DELETE',
                    idempotencyKey,
                    signal: controller.signal,
                })
                response = raw.data
            }

            const existingRow = resolveRow(rowKey)
            if (existingRow) {
                options.patchRow(rowKey, {
                    ...existingRow,
                    cells: {
                        ...existingRow.cells,
                        [columnKey]: response.cell_value,
                    },
                })
            }

            const previousCached = listCache.get(cellId)
            listCache.delete(cellId)
            const validPreviousItems =
                previousCached && Date.now() < previousCached.expiresAtMs
                    ? previousCached.response.items
                    : undefined

            updateOpenDrawer(rowKey, columnKey, (current) => {
                const nextItems = mergeItemSignedUrls(
                    response.cell_value.items,
                    validPreviousItems,
                    current.items,
                )
                const hasUploadEndpoint = Boolean(options.endpoints.value.attachments_upload)
                const hasDeleteEndpoint = Boolean(options.endpoints.value.attachments_delete)
                return {
                    ...current,
                    items: nextItems,
                    selectedIndex: clampIndex(current.selectedIndex, nextItems.length),
                    canUpload: hasUploadEndpoint && response.cell_value.can_upload,
                    canDelete: hasDeleteEndpoint && response.cell_value.can_delete,
                    deletingId: null,
                    deleteError: null,
                }
            })

            return true
        } catch (err) {
            if (isAbortError(err)) {
                updateOpenDrawer(rowKey, columnKey, (current) => ({
                    ...current,
                    deletingId: null,
                }))
                return false
            }
            const errObj = err instanceof Error ? err : new Error(String(err))
            const { message } = extractHttpErrorMessage(
                err,
                'attachments.delete_failed',
                rowKey,
                columnKey,
            )
            setCellError(cellId, message)
            updateOpenDrawer(rowKey, columnKey, (current) => ({
                ...current,
                deletingId: null,
                deleteError: message,
            }))
            options.onError?.(errObj)
            return false
        } finally {
            uploadControllers.delete(controller)
        }
    }

    return {
        attachmentDrawer: attachmentDrawer as Readonly<Ref<AttachmentDrawerState | null>>,
        uploadingAttachmentKeys: uploadingAttachmentKeys as Readonly<Ref<ReadonlySet<string>>>,
        attachmentErrors: attachmentErrors as Readonly<Ref<Record<string, string>>>,
        openAttachmentDrawer,
        closeAttachmentDrawer,
        selectAttachmentIndex,
        navigateAttachment,
        uploadAttachments,
        deleteAttachment,
        clearAttachmentError,
        clearListCache,
    }
}
