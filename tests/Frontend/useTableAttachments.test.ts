import { computed, effectScope, nextTick, ref, type EffectScope } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
    buildAttachmentDeleteUrl,
    buildAttachmentsUrl,
    formatFileSize,
    hasExternalFileDrag,
    isAttachmentCellValue,
    resolvePreviewKind,
    TableHttpError,
    useTableAttachments,
    validateAttachmentFileClient,
} from '../../resources/js/headless'
import { formatAttachmentAccessibleLabel } from '../../resources/js/utils/attachments'
import { useServerTable } from '../../resources/js/index'
import {
    createAttachmentCellValue,
    createAttachmentItem,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { createDefaultHttpClient } from '../../resources/js/transports/httpClient'
import type { AttachmentCellValue } from '../../resources/js/types/wire'

function buildAttachmentTablePayload(overrides: Partial<Parameters<typeof createTablePayload>[0]> = {}) {
    const item1 = createAttachmentItem({
        id: 'att_1',
        name: 'invoice.pdf',
        mime_type: 'application/pdf',
        size_bytes: 2048,
        preview_kind: 'pdf',
        thumbnail_url: null,
    })
    const item2 = createAttachmentItem({
        id: 'att_2',
        name: 'receipt.png',
        mime_type: 'image/png',
        size_bytes: 4096,
        preview_kind: 'image',
        thumbnail_url: '/tabula/test/attachments/1/docs/att_2/preview?thumbnail=1&sig=abc',
    })

    const columns = [
        createColumnSchema({ key: 'id', label: 'ID' }),
        createColumnSchema({ key: 'name', label: 'Name' }),
        createColumnSchema({
            key: 'docs',
            label: 'Documents',
            component: {
                name: 'tabula:attachment',
                props: {
                    multiple: true,
                    max_files: 3,
                    max_file_size_kb: 1024,
                    accepted_mimes: ['application/pdf', 'image/*'],
                    accepted_label: 'PDF & Images',
                    allow_upload: true,
                    allow_delete: true,
                    allow_download: true,
                    show_thumbnails: true,
                    max_inline_thumbnails: 3,
                    empty_text: 'No files',
                },
                interactions: [],
            },
        }),
    ]

    const rows = [
        createTableRow({
            _key: 'row/1',
            cells: {
                id: 1,
                name: 'Acme Order',
                docs: createAttachmentCellValue([item1, item2]),
            },
        }),
    ]

    return createTablePayload({
        columns,
        rows,
        schema: {
            capabilities: {
                attachments: true,
                attachments_upload: true,
                attachments_delete: true,
            },
        },
        endpoints: {
            attachments: '/tabula/test/attachments/{rowKey}/{column}',
            attachments_upload: '/tabula/test/attachments/{rowKey}/{column}',
            attachments_delete: '/tabula/test/attachments/{rowKey}/{column}/{attachmentId}',
        },
        ...overrides,
    })
}

describe('attachment URL builders, TableHttpError getters & utilities', () => {
    it('builds encoded URLs for camelCase, snake_case, percent-encoded, and placeholder tokens', () => {
        expect(
            buildAttachmentsUrl(
                '/tables/orders/attachments/{rowKey}/{column}',
                'row/1',
                'tax docs',
            ),
        ).toBe('/tables/orders/attachments/row%2F1/tax%20docs')

        expect(
            buildAttachmentsUrl(
                '/tables/orders/attachments/%7Brow_key%7D/%7Bcolumn_key%7D',
                '42',
                'files',
            ),
        ).toBe('/tables/orders/attachments/42/files')

        expect(
            buildAttachmentDeleteUrl(
                '/tables/orders/attachments/__ROW_KEY__/__COLUMN__/__ATTACHMENT_ID__',
                'row#1',
                'docs',
                'att/99',
            ),
        ).toBe('/tables/orders/attachments/row%231/docs/att%2F99')
    })

    it('exposes attachment error classification getters on TableHttpError', () => {
        const legacyLock = new TableHttpError({
            message: 'Locked',
            status: 409,
            code: 'row_locked',
        })
        const attachmentLock = new TableHttpError({
            message: 'Row locked',
            status: 423,
            code: 'attachment_row_locked',
        })
        const quarantined423 = new TableHttpError({
            message: 'Quarantined',
            status: 423,
            code: 'attachment_quarantined',
        })
        const pending423 = new TableHttpError({
            message: 'Pending scan',
            status: 423,
            code: 'attachment_scan_pending',
        })

        expect(legacyLock.isRowLocked).toBe(true)
        expect(attachmentLock.isRowLocked).toBe(true)
        expect(attachmentLock.isAttachmentQuarantined).toBe(false)
        expect(quarantined423.isRowLocked).toBe(false)
        expect(quarantined423.isAttachmentQuarantined).toBe(true)
        expect(pending423.isAttachmentScanPending).toBe(true)
    })

    it('formats sizes, detects external file drags, resolves preview kinds, and validates client-side constraints', () => {
        expect(formatFileSize(0)).toBe('0 B')
        expect(formatFileSize(512)).toBe('512 B')
        expect(formatFileSize(1536)).toBe('1.5 KB')
        expect(formatFileSize(5 * 1024 * 1024)).toBe('5 MB')

        expect(resolvePreviewKind('application/pdf')).toBe('pdf')
        expect(resolvePreviewKind('image/png')).toBe('image')
        expect(resolvePreviewKind('video/mp4')).toBe('video')
        expect(resolvePreviewKind('audio/mpeg')).toBe('audio')
        expect(resolvePreviewKind('text/csv')).toBe('text')
        expect(
            resolvePreviewKind(
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ),
        ).toBe('office')
        expect(resolvePreviewKind('application/zip')).toBe('archive')
        expect(resolvePreviewKind('application/octet-stream')).toBe('generic')

        expect(isAttachmentCellValue(createAttachmentCellValue([]))).toBe(true)
        expect(isAttachmentCellValue({ items: [] })).toBe(false)

        expect(
            hasExternalFileDrag({ dataTransfer: { types: ['Files'] } } as unknown as DragEvent),
        ).toBe(true)
        expect(
            hasExternalFileDrag({ dataTransfer: { types: ['text/plain'] } } as unknown as DragEvent),
        ).toBe(false)
        expect(
            hasExternalFileDrag({
                dataTransfer: { types: ['text/x-tabula-column'] },
            } as unknown as DragEvent),
        ).toBe(false)

        const validFile = new File([new Uint8Array(512)], 'doc.pdf', { type: 'application/pdf' })
        expect(
            validateAttachmentFileClient(validFile, {
                currentCount: 1,
                incomingCount: 1,
                maxFiles: 3,
                maxFileSizeKb: 1024,
                acceptedMimes: ['application/pdf', 'image/*'],
            }).valid,
        ).toBe(true)

        const oversized = new File([new Uint8Array(2048)], 'big.pdf', { type: 'application/pdf' })
        const sizeRes = validateAttachmentFileClient(oversized, {
            currentCount: 0,
            maxFiles: 3,
            maxFileSizeKb: 1,
            acceptedMimes: ['application/pdf'],
        })
        expect(sizeRes.valid).toBe(false)
        if (!sizeRes.valid) {
            expect(sizeRes.code).toBe('attachment_size_exceeded')
        }

        const badMime = new File(['bad'], 'script.exe', { type: 'application/x-msdownload' })
        const mimeRes = validateAttachmentFileClient(badMime, {
            currentCount: 0,
            maxFiles: 3,
            maxFileSizeKb: 1024,
            acceptedMimes: ['application/pdf', 'image/*'],
        })
        expect(mimeRes.valid).toBe(false)
        if (!mimeRes.valid) {
            expect(mimeRes.code).toBe('attachment_mime_rejected')
        }

        const limitRes = validateAttachmentFileClient(validFile, {
            currentCount: 3,
            incomingCount: 1,
            maxFiles: 3,
            maxFileSizeKb: 1024,
            acceptedMimes: ['application/pdf'],
        })
        expect(limitRes.valid).toBe(false)
        if (!limitRes.valid) {
            expect(limitRes.code).toBe('attachment_limit_exceeded')
        }
    })
})

describe('useTableAttachments & useServerTable integration', () => {
    const scopes: EffectScope[] = []

    function createScoped<T>(fn: () => T): T {
        const scope = effectScope()
        scopes.push(scope)
        const res = scope.run(fn)
        if (res === undefined) {
            throw new Error('Failed to create scope result.')
        }
        return res
    }

    afterEach(() => {
        while (scopes.length > 0) {
            scopes.pop()?.stop()
        }
        vi.useRealTimers()
        vi.restoreAllMocks()
    })

    it('fetches list lazily, caches unchanged items, and falls back directly in public embeds', async () => {
        const transport = createMockTransport()
        transport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [
                createAttachmentItem({
                    id: 'att_1',
                    name: 'invoice.pdf',
                    preview_url: '/signed/preview/att_1',
                    download_url: '/signed/download/att_1',
                }),
                createAttachmentItem({
                    id: 'att_2',
                    name: 'receipt.png',
                    mime_type: 'image/png',
                    preview_kind: 'image',
                    preview_url: '/signed/preview/att_2',
                    download_url: '/signed/download/att_2',
                }),
            ],
        })

        const payload = buildAttachmentTablePayload()
        const table = createScoped(() => useServerTable(payload, { transport, syncUrl: false }))

        expect(table.attachmentDrawer.value).toBeNull()
        await table.openAttachmentDrawer('row/1', 'docs', 1)

        expect(transport.attachmentsListCalls).toHaveLength(1)
        expect(transport.attachmentsListCalls[0]?.endpoint).toBe(
            '/tabula/test/attachments/row%2F1/docs',
        )
        expect(table.attachmentDrawer.value?.selectedIndex).toBe(1)
        expect(table.attachmentDrawer.value?.items[0]?.preview_url).toBe('/signed/preview/att_1')
        expect(table.isPollingPaused.value).toBe(true)

        table.closeAttachmentDrawer()
        expect(table.attachmentDrawer.value).toBeNull()
        expect(table.isPollingPaused.value).toBe(false)

        // Second open uses cache without triggering a duplicate GET request.
        await table.openAttachmentDrawer('row/1', 'docs', 0)
        expect(transport.attachmentsListCalls).toHaveLength(1)
        expect(table.attachmentDrawer.value?.selectedIndex).toBe(0)

        // Public embed fallback when endpoints.attachments is null.
        const embedItem = createAttachmentItem({
            id: 'att_embed',
            name: 'public.pdf',
            preview_url: '/embed/preview/att_embed?embed=1',
            download_url: '/embed/download/att_embed?embed=1',
            can_delete: false,
        })
        const embedTransport = createMockTransport()
        const embedTable = createScoped(() =>
            useServerTable(
                buildAttachmentTablePayload({
                    rows: [
                        createTableRow({
                            _key: '1',
                            cells: {
                                id: 1,
                                name: 'Public Row',
                                docs: createAttachmentCellValue([embedItem], {
                                    can_upload: false,
                                    can_delete: false,
                                }),
                            },
                        }),
                    ],
                    endpoints: {
                        attachments: null,
                        attachments_upload: null,
                        attachments_delete: null,
                    },
                }),
                { transport: embedTransport, syncUrl: false },
            ),
        )

        await embedTable.openAttachmentDrawer('1', 'docs', 0)
        expect(embedTransport.attachmentsListCalls).toHaveLength(0)
        expect(embedTable.attachmentDrawer.value?.isLoading).toBe(false)
        expect(embedTable.attachmentDrawer.value?.canUpload).toBe(false)
        expect(embedTable.attachmentDrawer.value?.canDelete).toBe(false)
        expect(embedTable.attachmentDrawer.value?.items[0]?.preview_url).toBe(
            '/embed/preview/att_embed?embed=1',
        )
    })

    it('uploads files with FormData + Idempotency-Key, patches row without full reload, and deletes items', async () => {
        const transport = createMockTransport()
        const newItem = createAttachmentItem({
            id: 'att_3',
            name: 'contract.pdf',
            preview_url: '/signed/preview/att_3',
            download_url: '/signed/download/att_3',
        })
        const initialValue = buildAttachmentTablePayload().data[0]!.cells['docs'] as AttachmentCellValue
        const afterUploadCell = createAttachmentCellValue([...initialValue.items, newItem])

        transport.enqueueAttachmentUploadResponse({
            ok: true,
            row_key: 'row/1',
            column: 'docs',
            uploaded: [newItem],
            cell_value: afterUploadCell,
        })
        transport.enqueueAttachmentDeleteResponse({
            ok: true,
            deleted_id: 'att_3',
            row_key: 'row/1',
            column: 'docs',
            cell_value: initialValue,
        })

        const table = createScoped(() =>
            useServerTable(buildAttachmentTablePayload(), { transport, syncUrl: false }),
        )
        const badFile = new File(['abc'], 'malware.exe', { type: 'application/x-msdownload' })
        const rejected = await table.uploadAttachments('row/1', 'docs', [badFile])
        expect(rejected).toBeNull()
        expect(transport.attachmentUploadCalls).toHaveLength(0)
        expect(table.attachmentErrors?.value['row/1:docs']).toBeTruthy()

        const pdfFile = new File(['%PDF-1.4'], 'contract.pdf', { type: 'application/pdf' })
        const uploaded = await table.uploadAttachments('row/1', 'docs', [pdfFile])

        expect(uploaded?.ok).toBe(true)
        expect(transport.attachmentUploadCalls).toHaveLength(1)
        const uploadCall = transport.attachmentUploadCalls[0]!
        expect(uploadCall.endpoint).toBe('/tabula/test/attachments/row%2F1/docs')
        expect(uploadCall.formData.getAll('files[]')).toHaveLength(1)
        expect(uploadCall.options?.idempotencyKey).toBeTruthy()
        expect(transport.refreshCalls).toHaveLength(0)
        expect(transport.getCalls).toHaveLength(0)

        const patchedCell = table.rows.value[0]?.cells['docs'] as AttachmentCellValue
        expect(patchedCell.count).toBe(3)
        expect(patchedCell.items.map((i) => i.id)).toContain('att_3')
        expect(table.uploadingAttachmentKeys.value.size).toBe(0)

        const deleted = await table.deleteAttachment('row/1', 'docs', 'att_3')
        expect(deleted).toBe(true)
        expect(transport.attachmentDeleteCalls).toHaveLength(1)
        expect(transport.attachmentDeleteCalls[0]?.endpoint).toBe(
            '/tabula/test/attachments/row%2F1/docs/att_3',
        )
        expect(transport.attachmentDeleteCalls[0]?.options?.idempotencyKey).toBeTruthy()
        expect(transport.refreshCalls).toHaveLength(0)

        const afterDeleteCell = table.rows.value[0]?.cells['docs'] as AttachmentCellValue
        expect(afterDeleteCell.count).toBe(2)
    })

    it('handles 423 attachment_row_locked conflicts by patching fresh row and surfacing locked holder', async () => {
        const transport = createMockTransport()
        const lockedRow = createTableRow({
            _key: 'row/1',
            _locked_by: { user_id: 99, name: 'Bob Reviewer', expires_at: '2026-12-09T20:00:00Z' },
            cells: {
                id: 1,
                name: 'Acme Order',
                docs: createAttachmentCellValue([]),
            },
        })

        transport.enqueueAttachmentUploadResponse(
            new TableHttpError({
                message: 'Row is locked by Bob Reviewer.',
                status: 423,
                code: 'attachment_row_locked',
                data: {
                    message: 'Row is locked by Bob Reviewer.',
                    code: 'attachment_row_locked',
                    locked_by: lockedRow._locked_by,
                    row: lockedRow,
                },
            }),
        )

        const errors: Error[] = []
        const table = createScoped(() =>
            useServerTable(buildAttachmentTablePayload(), {
                transport,
                syncUrl: false,
                onError: (err) => errors.push(err),
            }),
        )

        const pdf = new File(['%PDF'], 'a.pdf', { type: 'application/pdf' })
        const result = await table.uploadAttachments('row/1', 'docs', [pdf])
        expect(result).toBeNull()
        expect(errors).toHaveLength(1)
        expect(table.rows.value[0]?._locked_by?.name).toBe('Bob Reviewer')
        expect(table.attachmentErrors?.value['row/1:docs']).toContain('Bob Reviewer')
    })

    it('closes open attachment drawer when switching to a different table schema', async () => {
        const source = ref(buildAttachmentTablePayload())
        const transport = createMockTransport()
        const rows = computed(() => source.value.data)
        const schema = computed(() => source.value.schema)
        const endpoints = computed(() => source.value.endpoints)
        const patchRow = vi.fn()

        const attachments = createScoped(() =>
            useTableAttachments({
                schema,
                endpoints,
                rows,
                patchRow,
                transport,
                httpClient: createDefaultHttpClient(),
            }),
        )

        expect(attachments.attachmentDrawer.value).toBeNull()

        const table = createScoped(() => useServerTable(source, { transport, syncUrl: false }))
        await table.openAttachmentDrawer('row/1', 'docs', 0)
        expect(table.attachmentDrawer.value).not.toBeNull()

        source.value = buildAttachmentTablePayload({
            schema: { name: 'other-table' },
        })
        await nextTick()
        expect(table.attachmentDrawer.value).toBeNull()
    })

    it('bypasses listCache when signed URLs near ?expires= or fallback TTL elapses', async () => {
        vi.useFakeTimers()
        vi.setSystemTime(new Date('2026-12-09T12:00:00Z'))
        const nowSec = Math.floor(Date.now() / 1000)

        const transport = createMockTransport()
        const signedItem1 = createAttachmentItem({
            id: 'att_1',
            name: 'invoice.pdf',
            preview_url: `/signed/preview/att_1?expires=${nowSec + 60}&signature=sig1`,
            download_url: `/signed/download/att_1?expires=${nowSec + 90}&signature=dl1`,
        })
        const signedItem2 = createAttachmentItem({
            id: 'att_1',
            name: 'invoice.pdf',
            preview_url: `/signed/preview/att_1?expires=${nowSec + 180}&signature=sig2`,
            download_url: `/signed/download/att_1?expires=${nowSec + 180}&signature=dl2`,
        })
        transport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [signedItem1],
        })
        transport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [signedItem2],
        })

        const payload = buildAttachmentTablePayload({
            rows: [
                createTableRow({
                    _key: 'row/1',
                    cells: {
                        id: 1,
                        name: 'Acme Order',
                        docs: createAttachmentCellValue([
                            createAttachmentItem({ id: 'att_1', name: 'invoice.pdf' }),
                        ]),
                    },
                }),
            ],
        })

        const table = createScoped(() => useServerTable(payload, { transport, syncUrl: false }))

        await table.openAttachmentDrawer('row/1', 'docs', 0)
        expect(transport.attachmentsListCalls).toHaveLength(1)
        expect(table.attachmentDrawer.value?.items[0]?.preview_url).toContain('signature=sig1')
        table.closeAttachmentDrawer()

        // 30s elapsed -> still 30s until ?expires= (outside 10s buffer) -> cache hit
        vi.advanceTimersByTime(30_000)
        await table.openAttachmentDrawer('row/1', 'docs', 0)
        expect(transport.attachmentsListCalls).toHaveLength(1)
        table.closeAttachmentDrawer()

        // +21s (51s elapsed, only 9s left before ?expires=60) -> inside 10s buffer -> cache bypassed
        vi.advanceTimersByTime(21_000)
        await table.openAttachmentDrawer('row/1', 'docs', 0)
        expect(transport.attachmentsListCalls).toHaveLength(2)
        expect(table.attachmentDrawer.value?.items[0]?.preview_url).toContain('signature=sig2')
        table.closeAttachmentDrawer()

        // URLs without ?expires= expire after fallback TTL (20s)
        const unsignedTransport = createMockTransport()
        unsignedTransport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [
                createAttachmentItem({
                    id: 'att_1',
                    name: 'invoice.pdf',
                    preview_url: '/unsigned/preview/v1',
                }),
            ],
        })
        unsignedTransport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [
                createAttachmentItem({
                    id: 'att_1',
                    name: 'invoice.pdf',
                    preview_url: '/unsigned/preview/v2',
                }),
            ],
        })

        const unsignedTable = createScoped(() =>
            useServerTable(
                buildAttachmentTablePayload({
                    rows: [
                        createTableRow({
                            _key: 'row/1',
                            cells: {
                                id: 1,
                                name: 'Acme Order',
                                docs: createAttachmentCellValue([
                                    createAttachmentItem({ id: 'att_1', name: 'invoice.pdf' }),
                                ]),
                            },
                        }),
                    ],
                }),
                { transport: unsignedTransport, syncUrl: false },
            ),
        )

        await unsignedTable.openAttachmentDrawer('row/1', 'docs', 0)
        expect(unsignedTransport.attachmentsListCalls).toHaveLength(1)
        unsignedTable.closeAttachmentDrawer()

        vi.advanceTimersByTime(15_000)
        await unsignedTable.openAttachmentDrawer('row/1', 'docs', 0)
        expect(unsignedTransport.attachmentsListCalls).toHaveLength(1)
        unsignedTable.closeAttachmentDrawer()

        vi.advanceTimersByTime(6_000)
        await unsignedTable.openAttachmentDrawer('row/1', 'docs', 0)
        expect(unsignedTransport.attachmentsListCalls).toHaveLength(2)
        expect(unsignedTable.attachmentDrawer.value?.items[0]?.preview_url).toBe(
            '/unsigned/preview/v2',
        )
    })

    it('bypasses listCache on item permission drift, null cellValue, table refresh, initialSource update, and schema/endpoints changes', async () => {
        const basePayload = buildAttachmentTablePayload({
            rows: [
                createTableRow({
                    _key: 'row/1',
                    cells: {
                        id: 1,
                        name: 'Acme Order',
                        docs: createAttachmentCellValue([
                            createAttachmentItem({
                                id: 'att_1',
                                name: 'invoice.pdf',
                                can_preview: true,
                                can_download: true,
                                can_delete: true,
                            }),
                        ]),
                    },
                }),
            ],
        })

        const transport = createMockTransport()
        transport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [
                createAttachmentItem({
                    id: 'att_1',
                    name: 'invoice.pdf',
                    can_preview: true,
                    can_download: true,
                    can_delete: true,
                    preview_url: '/signed/v1',
                }),
            ],
        })
        transport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [
                createAttachmentItem({
                    id: 'att_1',
                    name: 'invoice.pdf',
                    can_preview: false,
                    can_download: true,
                    can_delete: true,
                    preview_url: null,
                }),
            ],
        })

        const source = ref(basePayload)
        const rowsRef = ref(basePayload.data)
        const schemaRef = ref(basePayload.schema)
        const endpointsRef = ref(basePayload.endpoints)
        const attachments = createScoped(() =>
            useTableAttachments({
                schema: computed(() => schemaRef.value),
                endpoints: computed(() => endpointsRef.value),
                rows: computed(() => rowsRef.value),
                patchRow: vi.fn(),
                transport,
                httpClient: createDefaultHttpClient(),
            }),
        )

        // 1. Permission drift (can_preview true -> false) bypasses cache
        await attachments.openAttachmentDrawer('row/1', 'docs', 0)
        expect(transport.attachmentsListCalls).toHaveLength(1)
        attachments.closeAttachmentDrawer()

        rowsRef.value = [
            createTableRow({
                _key: 'row/1',
                cells: {
                    id: 1,
                    name: 'Acme Order',
                    docs: createAttachmentCellValue([
                        createAttachmentItem({
                            id: 'att_1',
                            name: 'invoice.pdf',
                            can_preview: false,
                            can_download: true,
                            can_delete: true,
                        }),
                    ]),
                },
            }),
        ]
        await attachments.openAttachmentDrawer('row/1', 'docs', 0)
        expect(transport.attachmentsListCalls).toHaveLength(2)
        expect(attachments.attachmentDrawer.value?.items[0]?.can_preview).toBe(false)
        attachments.closeAttachmentDrawer()

        // 2. Null cellValue bypasses cache even if cached empty/matching previously
        transport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [],
        })
        transport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [],
        })
        rowsRef.value = [
            createTableRow({
                _key: 'row/1',
                cells: { id: 1, name: 'Acme Order', docs: createAttachmentCellValue([]) },
            }),
        ]
        await attachments.openAttachmentDrawer('row/1', 'docs', 0)
        expect(transport.attachmentsListCalls).toHaveLength(3)
        attachments.closeAttachmentDrawer()

        rowsRef.value = [
            createTableRow({
                _key: 'row/1',
                cells: { id: 1, name: 'Acme Order', docs: null },
            }),
        ]
        await attachments.openAttachmentDrawer('row/1', 'docs', 0)
        expect(transport.attachmentsListCalls).toHaveLength(4)
        attachments.closeAttachmentDrawer()

        // 3. Synchronous schema/endpoints change clears listCache immediately (flush: 'sync')
        rowsRef.value = basePayload.data
        transport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [createAttachmentItem({ id: 'att_1', name: 'invoice.pdf', preview_url: '/v3' })],
        })
        transport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [createAttachmentItem({ id: 'att_1', name: 'invoice.pdf', preview_url: '/v4' })],
        })
        await attachments.openAttachmentDrawer('row/1', 'docs', 0)
        expect(transport.attachmentsListCalls).toHaveLength(5)
        attachments.closeAttachmentDrawer()

        endpointsRef.value = { ...endpointsRef.value }
        await attachments.openAttachmentDrawer('row/1', 'docs', 0)
        expect(transport.attachmentsListCalls).toHaveLength(6)
        expect(attachments.attachmentDrawer.value?.items[0]?.preview_url).toBe('/v4')

        // 4. useServerTable refresh() (via retry()) and initialSource update clear listCache
        const tableTransport = createMockTransport()
        tableTransport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [createAttachmentItem({ id: 'att_1', name: 'invoice.pdf', preview_url: '/t1' })],
        })
        tableTransport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [createAttachmentItem({ id: 'att_1', name: 'invoice.pdf', preview_url: '/t2' })],
        })
        tableTransport.enqueueAttachmentsListResponse({
            row_key: 'row/1',
            column: 'docs',
            can_upload: true,
            can_delete: true,
            items: [createAttachmentItem({ id: 'att_1', name: 'invoice.pdf', preview_url: '/t3' })],
        })
        tableTransport.enqueueGetResponse({
            ...basePayload,
            schema: null,
        })

        const table = createScoped(() => useServerTable(source, { transport: tableTransport, syncUrl: false }))
        await table.openAttachmentDrawer('row/1', 'docs', 0)
        expect(tableTransport.attachmentsListCalls).toHaveLength(1)
        expect(table.attachmentDrawer.value?.items[0]?.preview_url).toBe('/t1')
        table.closeAttachmentDrawer()

        await table.retry()
        await table.openAttachmentDrawer('row/1', 'docs', 0)
        expect(tableTransport.attachmentsListCalls).toHaveLength(2)
        expect(table.attachmentDrawer.value?.items[0]?.preview_url).toBe('/t2')
        table.closeAttachmentDrawer()

        source.value = buildAttachmentTablePayload({
            rows: basePayload.data,
        })
        await nextTick()
        await table.openAttachmentDrawer('row/1', 'docs', 0)
        expect(tableTransport.attachmentsListCalls).toHaveLength(3)
        expect(table.attachmentDrawer.value?.items[0]?.preview_url).toBe('/t3')

        expect(
            formatAttachmentAccessibleLabel(
                createAttachmentItem({
                    id: 'q1',
                    name: 'bad.pdf',
                    size_bytes: 2048,
                    scan_status: 'quarantined',
                }),
                basePayload.schema,
                undefined,
            ),
        ).toContain('2 KB')
    })
})
