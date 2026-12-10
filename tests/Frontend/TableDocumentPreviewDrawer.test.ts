import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { effectScope, nextTick, type EffectScope } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableDocumentPreviewDrawer from '../../resources/js/components/TableDocumentPreviewDrawer.vue'
import { useServerTable } from '../../resources/js/index'
import {
    createAttachmentCellValue,
    createAttachmentItem,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { AttachmentItem } from '../../resources/js/types/wire'
import tabula from '../../resources/js/vite-plugin.mjs'

function createAttachmentTableSetup(
    items: AttachmentItem[],
    overrides: Partial<Parameters<typeof createTablePayload>[0]> = {},
) {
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
                    max_files: 5,
                    max_file_size_kb: 2048,
                    accepted_mimes: ['*/*'],
                    allow_upload: true,
                    allow_delete: true,
                    allow_download: true,
                    show_thumbnails: true,
                    max_inline_thumbnails: 3,
                },
                interactions: [],
            },
        }),
    ]

    const rows = [
        createTableRow({
            _key: '1',
            cells: {
                id: 1,
                name: 'Row One',
                docs: createAttachmentCellValue(items),
            },
        }),
        createTableRow({
            _key: '2',
            cells: {
                id: 2,
                name: 'Row Two',
                docs: createAttachmentCellValue([]),
            },
        }),
    ]

    const transport = createMockTransport()
    transport.enqueueAttachmentsListResponse({
        row_key: '1',
        column: 'docs',
        can_upload: true,
        can_delete: true,
        items,
    })

    const payload = createTablePayload({
        columns,
        rows,
        schema: {
            capabilities: {
                attachments: true,
                attachments_upload: true,
                attachments_delete: true,
                ...(overrides.schema?.capabilities ?? {}),
            },
            ...(overrides.schema ?? {}),
        },
        endpoints: {
            attachments: '/tabula/test/attachments/{rowKey}/{column}',
            attachments_upload: '/tabula/test/attachments/{rowKey}/{column}',
            attachments_delete: '/tabula/test/attachments/{rowKey}/{column}/{attachmentId}',
            ...(overrides.endpoints ?? {}),
        },
        ...overrides,
    })

    return { payload, transport }
}

describe('TableDocumentPreviewDrawer, row D&D & Vite lazy chunking', () => {
    const tempDirs: string[] = []
    const scopes: EffectScope[] = []

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        document.body.innerHTML = ''
    })

    afterEach(() => {
        while (scopes.length > 0) {
            scopes.pop()?.stop()
        }
        vi.useRealTimers()
        vi.restoreAllMocks()
        document.body.innerHTML = ''
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    it('renders preview stages by preview_kind, escapes text previews against XSS, and blocks quarantined 423 files', async () => {
        const items: AttachmentItem[] = [
            createAttachmentItem({
                id: 'img_1',
                name: 'diagram.png',
                mime_type: 'image/png',
                preview_kind: 'image',
                thumbnail_url: '/signed/thumb/img_1',
                preview_url: '/signed/preview/img_1',
                download_url: '/signed/download/img_1',
            }),
            createAttachmentItem({
                id: 'pdf_1',
                name: 'spec.pdf',
                mime_type: 'application/pdf',
                preview_kind: 'pdf',
                preview_url: '/signed/preview/pdf_1',
                download_url: '/signed/download/pdf_1',
            }),
            createAttachmentItem({
                id: 'vid_1',
                name: 'demo.mp4',
                mime_type: 'video/mp4',
                preview_kind: 'video',
                preview_url: '/signed/preview/vid_1',
                download_url: '/signed/download/vid_1',
            }),
            createAttachmentItem({
                id: 'aud_1',
                name: 'note.mp3',
                mime_type: 'audio/mpeg',
                preview_kind: 'audio',
                preview_url: '/signed/preview/aud_1',
                download_url: '/signed/download/aud_1',
            }),
            createAttachmentItem({
                id: 'txt_1',
                name: 'notes.txt',
                mime_type: 'text/plain',
                preview_kind: 'text',
                preview_url: '/signed/preview/txt_1',
                download_url: '/signed/download/txt_1',
            }),
            createAttachmentItem({
                id: 'off_1',
                name: 'sheet.xlsx',
                mime_type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                preview_kind: 'office',
                can_preview: false,
                download_url: '/signed/download/off_1',
            }),
            createAttachmentItem({
                id: 'quar_1',
                name: 'eicar.txt',
                mime_type: 'text/plain',
                preview_kind: 'text',
                scan_status: 'quarantined',
                can_preview: false,
                can_download: false,
                preview_url: 'https://evil.invalid/should-never-load',
                download_url: 'https://evil.invalid/should-never-download',
            }),
        ]

        const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
            const url = typeof input === 'string' ? input : input.toString()
            if (url.includes('txt_1')) {
                return new Response('<script>alert(1)</script><img src=x onerror=alert(2)>', {
                    status: 200,
                    headers: { 'Content-Type': 'text/plain' },
                })
            }
            return new Response(
                JSON.stringify({ code: 'attachment_quarantined', message: 'Quarantined' }),
                { status: 423, headers: { 'Content-Type': 'application/json' } },
            )
        })

        const { payload, transport } = createAttachmentTableSetup(items)
        const scope = effectScope()
        scopes.push(scope)
        const table = scope.run(() => useServerTable(payload, { transport, syncUrl: false }))!

        const wrapper = mount(TableDocumentPreviewDrawer, {
            props: { table },
        })

        try {
            expect(wrapper.find('[data-tabula-attachment-drawer]').exists()).toBe(false)

            await table.openAttachmentDrawer('1', 'docs', 0)
            await flushPromises()

            // 0: image & accessible filmstrip + non-tabbable hidden file input
            expect(wrapper.find('[role="dialog"]').exists()).toBe(true)
            const filmstrip = wrapper.find('ul[aria-label="Attachments"]')
            expect(filmstrip.exists()).toBe(true)
            expect(filmstrip.findAll('li > button[data-tabula-attachment-thumb]')).toHaveLength(7)
            expect(wrapper.find('[data-tabula-attachment-thumb="img_1"]').attributes('role')).toBeUndefined()

            const drawerFileInput = wrapper.find('[data-tabula-attachment-drawer-file-input]')
            expect(drawerFileInput.attributes('tabindex')).toBe('-1')
            expect(drawerFileInput.attributes('aria-hidden')).toBe('true')
            expect(drawerFileInput.attributes('disabled')).toBeUndefined()

            expect(wrapper.find('[data-tabula-attachment-preview-image]').attributes('src')).toBe(
                '/signed/preview/img_1',
            )
            expect(wrapper.find('[data-tabula-attachment-counter]').text()).toBe('1 / 7')

            // Keyboard ArrowRight switches to 1: pdf
            await wrapper.find('[data-tabula-attachment-drawer]').trigger('keydown', { key: 'ArrowRight' })
            await flushPromises()
            expect(wrapper.find('[data-tabula-attachment-preview-pdf]').attributes('src')).toBe(
                '/signed/preview/pdf_1',
            )

            // ArrowRight -> 2: video
            await wrapper.find('[data-tabula-attachment-drawer]').trigger('keydown', { key: 'ArrowRight' })
            await flushPromises()
            expect(wrapper.find('[data-tabula-attachment-preview-video]').attributes('src')).toBe(
                '/signed/preview/vid_1',
            )

            // ArrowRight -> 3: audio
            await wrapper.find('[data-tabula-attachment-drawer]').trigger('keydown', { key: 'ArrowRight' })
            await flushPromises()
            expect(wrapper.find('[data-tabula-attachment-preview-audio]').attributes('src')).toBe(
                '/signed/preview/aud_1',
            )

            // Filmstrip click -> 4: text (escaped inside <pre>, ZERO injected HTML tags)
            await wrapper.find('[data-tabula-attachment-thumb="txt_1"]').trigger('click')
            await flushPromises()
            expect(fetchMock).toHaveBeenCalled()
            const pre = wrapper.find('[data-tabula-attachment-text-preview]')
            expect(pre.exists()).toBe(true)
            expect(pre.text()).toContain('<script>alert(1)</script>')
            expect(pre.find('script').exists()).toBe(false)
            expect(pre.find('img').exists()).toBe(false)

            // Filmstrip click -> 5: office metadata card + download button
            await wrapper.find('[data-tabula-attachment-thumb="off_1"]').trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-tabula-attachment-preview-card]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-attachment-card-download]').attributes('href')).toBe(
                '/signed/download/off_1',
            )

            // Filmstrip click -> 6: quarantined warning banner blocks preview & hides download
            await wrapper.find('[data-tabula-attachment-thumb="quar_1"]').trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-tabula-attachment-quarantined]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-attachment-preview-image]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-attachment-download]').exists()).toBe(false)

            // Escape closes drawer
            await wrapper.find('[data-tabula-attachment-drawer]').trigger('keydown', { key: 'Escape' })
            await flushPromises()
            expect(table.attachmentDrawer.value).toBeNull()
        } finally {
            wrapper.unmount()
        }
    })

    it('keeps hidden file input out of dialog focus trap, disables it while uploading, and localizes filmstrip label', async () => {
        const items: AttachmentItem[] = [
            createAttachmentItem({
                id: 'img_1',
                name: 'diagram.png',
                mime_type: 'image/png',
                preview_kind: 'image',
                preview_url: '/signed/preview/img_1',
                download_url: '/signed/download/img_1',
            }),
        ]

        let resolveUpload!: (value: {
            ok: true
            row_key: string
            column: string
            uploaded: AttachmentItem[]
            cell_value: ReturnType<typeof createAttachmentCellValue>
        }) => void
        const { payload, transport } = createAttachmentTableSetup(items, {
            schema: {
                i18n: {
                    'attachments.preview_title': 'Pièces jointes',
                },
            },
        })
        transport.setAttachmentUploadHandler(
            () =>
                new Promise((resolve) => {
                    resolveUpload = resolve
                }),
        )

        const scope = effectScope()
        scopes.push(scope)
        const table = scope.run(() => useServerTable(payload, { transport, syncUrl: false }))!

        const wrapper = mount(TableDocumentPreviewDrawer, {
            props: { table },
            attachTo: document.body,
        })

        try {
            await table.openAttachmentDrawer('1', 'docs', 0)
            await flushPromises()

            expect(wrapper.find('ul[aria-label="Pièces jointes"]').exists()).toBe(true)

            const firstFocusable = wrapper.find('[data-tabula-attachment-download]').element as HTMLElement
            const uploadBtn = wrapper.find('[data-tabula-attachment-drawer-upload-btn]').element as HTMLElement
            const fileInput = wrapper.find('[data-tabula-attachment-drawer-file-input]')

            expect(document.activeElement).toBe(firstFocusable)
            document.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true }),
            )
            expect(document.activeElement).toBe(uploadBtn)
            expect(document.activeElement).not.toBe(fileInput.element)

            // During upload, both button and hidden input are disabled
            const pdf = new File(['%PDF'], 'new.pdf', { type: 'application/pdf' })
            const uploadPromise = table.uploadAttachments('1', 'docs', [pdf])
            await flushPromises()
            expect(fileInput.attributes('disabled')).toBeDefined()

            const newItem = createAttachmentItem({ id: 'img_2', name: 'new.pdf' })
            resolveUpload({
                ok: true,
                row_key: '1',
                column: 'docs',
                uploaded: [newItem],
                cell_value: createAttachmentCellValue([...items, newItem]),
            })
            await uploadPromise
            await flushPromises()
            expect(fileInput.attributes('disabled')).toBeUndefined()
        } finally {
            wrapper.unmount()
        }
    })

    it('handles two-step delete confirmation and external-file drag-and-drop without breaking row/column reorder', async () => {
        const items: AttachmentItem[] = [
            createAttachmentItem({
                id: 'img_1',
                name: 'photo.png',
                mime_type: 'image/png',
                preview_kind: 'image',
                preview_url: '/signed/preview/img_1',
                download_url: '/signed/download/img_1',
            }),
        ]

        const { payload, transport } = createAttachmentTableSetup(items, {
            schema: {
                capabilities: {
                    reorderable: true,
                    attachments: true,
                    attachments_upload: true,
                    attachments_delete: true,
                },
            },
        })

        const newItem = createAttachmentItem({
            id: 'att_new',
            name: 'dropped.pdf',
            preview_url: '/signed/preview/att_new',
            download_url: '/signed/download/att_new',
        })
        transport.enqueueAttachmentUploadResponse({
            ok: true,
            row_key: '2',
            column: 'docs',
            uploaded: [newItem],
            cell_value: createAttachmentCellValue([newItem]),
        })
        transport.enqueueAttachmentUploadResponse({
            ok: true,
            row_key: '2',
            column: 'docs',
            uploaded: [newItem],
            cell_value: createAttachmentCellValue([newItem]),
        })
        transport.enqueueAttachmentDeleteResponse({
            ok: true,
            deleted_id: 'img_1',
            row_key: '1',
            column: 'docs',
            cell_value: createAttachmentCellValue([]),
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        try {
            await flushPromises()

            // Drawer is lazily gated until opened
            expect(wrapper.find('[data-tabula-attachment-drawer]').exists()).toBe(false)

            // Dropping an external file on a non-attachment cell in row 2 triggers upload
            const row2 = wrapper.find('tr[data-tabula-row="2"]')
            const nonAttachmentCell = row2.find('td[data-tabula-cell="name"]')
            const droppedPdf = new File(['%PDF'], 'dropped.pdf', { type: 'application/pdf' })

            // Internal drag (reorderable row) does NOT trigger attachment drop indicator
            await row2.trigger('dragover', {
                dataTransfer: { types: ['text/plain'], files: [] },
            })
            expect(row2.attributes('data-tabula-attachment-row-drop')).toBeUndefined()

            // Row reorder drop continues working via set operation
            const row1 = wrapper.find('tr[data-tabula-row="1"]')
            await row1.trigger('dragstart', {
                dataTransfer: {
                    effectAllowed: 'move',
                    setData: vi.fn(),
                },
            })
            await row2.trigger('drop', {
                dataTransfer: { types: ['text/plain'], files: [] },
            })
            await flushPromises()
            expect(transport.setCalls.some((c) => c.payload.operation === 'reorder')).toBe(true)

            // External file drop onto row 2 uploads into `docs`
            await nonAttachmentCell.trigger('dragenter', {
                dataTransfer: { types: ['Files'], files: [droppedPdf] },
            })
            expect(row2.attributes('data-tabula-attachment-row-drop')).toBe('true')

            await nonAttachmentCell.trigger('drop', {
                dataTransfer: { types: ['Files'], files: [droppedPdf] },
            })
            await flushPromises()

            expect(row2.attributes('data-tabula-attachment-row-drop')).toBeUndefined()
            expect(transport.attachmentUploadCalls).toHaveLength(1)
            expect(transport.attachmentUploadCalls[0]?.endpoint).toBe('/tabula/test/attachments/2/docs')

            // Hovering row 2 then dropping directly onto AttachmentCell (which stops drop propagation)
            // must STILL clear row 2's data-tabula-attachment-row-drop highlight.
            await vi.waitFor(() => {
                expect(row2.find('[data-tabula-attachment-cell]').exists()).toBe(true)
            })
            await nonAttachmentCell.trigger('dragenter', {
                dataTransfer: { types: ['Files'], files: [droppedPdf] },
            })
            expect(row2.attributes('data-tabula-attachment-row-drop')).toBe('true')

            const row2AttachmentCell = row2.find('[data-tabula-attachment-cell]')
            await row2AttachmentCell.trigger('dragenter', {
                dataTransfer: { types: ['Files'], files: [droppedPdf] },
            })
            await row2AttachmentCell.trigger('dragover', {
                dataTransfer: { types: ['Files'], files: [droppedPdf] },
            })
            expect(row2AttachmentCell.attributes('data-tabula-attachment-drop-active')).toBe('true')
            expect(row2.attributes('data-tabula-attachment-row-drop')).toBeUndefined()

            // Also verify direct drop from row-hover without intermediate dragover clears row highlight
            await nonAttachmentCell.trigger('dragenter', {
                dataTransfer: { types: ['Files'], files: [droppedPdf] },
            })
            expect(row2.attributes('data-tabula-attachment-row-drop')).toBe('true')
            await row2AttachmentCell.trigger('drop', {
                dataTransfer: { types: ['Files'], files: [droppedPdf] },
            })
            await flushPromises()
            expect(row2.attributes('data-tabula-attachment-row-drop')).toBeUndefined()
            expect(row2AttachmentCell.attributes('data-tabula-attachment-drop-active')).toBeUndefined()
            expect(transport.attachmentUploadCalls).toHaveLength(2)

            // Open drawer from row 1's thumbnail and perform two-step delete
            await vi.waitFor(() => {
                expect(
                    wrapper.find('tr[data-tabula-row="1"] [data-tabula-attachment-item="img_1"]').exists(),
                ).toBe(true)
            })
            await wrapper.find('tr[data-tabula-row="1"] [data-tabula-attachment-item="img_1"]').trigger('click')
            await vi.waitFor(() => {
                expect(wrapper.find('[data-tabula-attachment-drawer]').exists()).toBe(true)
            })
            await flushPromises()

            expect(wrapper.find('[data-tabula-attachment-drawer]').exists()).toBe(true)
            await wrapper.find('[data-tabula-attachment-delete]').trigger('click')
            expect(wrapper.find('[data-tabula-attachment-delete-confirm]').exists()).toBe(true)
            await wrapper.find('[data-tabula-attachment-delete-confirm]').trigger('click')
            await flushPromises()

            expect(transport.attachmentDeleteCalls).toHaveLength(1)
            expect(transport.attachmentDeleteCalls[0]?.endpoint).toBe(
                '/tabula/test/attachments/1/docs/img_1',
            )
        } finally {
            wrapper.unmount()
        }
    })

    it(
        'keeps AttachmentCell.vue and TableDocumentPreviewDrawer.vue out of the initial @tabula entry chunk',
        { timeout: 30_000 },
        async () => {
            const currentDir = path.dirname(fileURLToPath(import.meta.url))
            const packageRoot = path.resolve(currentDir, '../..')
            const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-att-bundle-'))
            tempDirs.push(projectRoot)

            const vendorParent = path.join(projectRoot, 'vendor', 'resurgencebird')
            fs.mkdirSync(vendorParent, { recursive: true })
            fs.symlinkSync(packageRoot, path.join(vendorParent, 'tabulaplus'), 'dir')
            fs.symlinkSync(
                path.join(packageRoot, 'node_modules'),
                path.join(projectRoot, 'node_modules'),
                'dir',
            )

            const entryPath = path.join(projectRoot, 'entry.ts')
            fs.writeFileSync(
                entryPath,
                `import { DataTable } from '@tabula'\nexport { DataTable }\n`,
                'utf8',
            )

            const result = await build({
                root: projectRoot,
                logLevel: 'silent',
                plugins: [tabula({ hasTanStackQuery: false }), vue()],
                build: {
                    write: false,
                    minify: true,
                    rollupOptions: { input: entryPath },
                },
            })

            const outputs = (Array.isArray(result) ? result : [result]).flatMap((item) =>
                'output' in item ? item.output : [],
            )
            const chunks = outputs.filter(
                (chunk): chunk is Extract<(typeof outputs)[number], { type: 'chunk' }> =>
                    chunk.type === 'chunk',
            )
            const entryChunk = chunks.find((c) => c.isEntry)
            expect(entryChunk).toBeDefined()
            const entryModules = entryChunk?.moduleIds ?? []

            expect(entryModules.some((id) => id.endsWith('/AttachmentCell.vue'))).toBe(false)
            expect(entryModules.some((id) => id.endsWith('/TableDocumentPreviewDrawer.vue'))).toBe(
                false,
            )
        },
    )

    it('preserves keyboard focus across delete confirm/cancel/complete and exposes polite live announcements and filmstrip scan status', async () => {
        const items: AttachmentItem[] = [
            createAttachmentItem({
                id: 'img_1',
                name: 'first.png',
                mime_type: 'image/png',
                size_bytes: 2048,
                preview_kind: 'image',
                preview_url: '/signed/preview/img_1',
                download_url: '/signed/download/img_1',
                can_delete: true,
            }),
            createAttachmentItem({
                id: 'img_2',
                name: 'second.png',
                mime_type: 'image/png',
                size_bytes: 4096,
                preview_kind: 'image',
                preview_url: '/signed/preview/img_2',
                download_url: '/signed/download/img_2',
                can_delete: true,
            }),
            createAttachmentItem({
                id: 'quar_1',
                name: 'blocked.pdf',
                mime_type: 'application/pdf',
                size_bytes: 1024,
                preview_kind: 'pdf',
                scan_status: 'quarantined',
                can_preview: false,
                can_download: false,
                can_delete: false,
            }),
            createAttachmentItem({
                id: 'pend_1',
                name: 'scanning.pdf',
                mime_type: 'application/pdf',
                size_bytes: 1024,
                preview_kind: 'pdf',
                scan_status: 'pending',
                can_preview: false,
                can_download: false,
                can_delete: false,
            }),
            createAttachmentItem({
                id: 'fail_1',
                name: 'errored.pdf',
                mime_type: 'application/pdf',
                size_bytes: 1024,
                preview_kind: 'pdf',
                scan_status: 'failed',
                can_preview: false,
                can_download: false,
                can_delete: false,
            }),
        ]

        let resolveUpload!: (value: {
            ok: true
            row_key: string
            column: string
            uploaded: AttachmentItem[]
            cell_value: ReturnType<typeof createAttachmentCellValue>
        }) => void
        let resolveDelete!: (value: {
            ok: true
            deleted_id: string
            row_key: string
            column: string
            cell_value: ReturnType<typeof createAttachmentCellValue>
        }) => void

        const { payload, transport } = createAttachmentTableSetup(items)
        transport.setAttachmentUploadHandler(
            () =>
                new Promise((resolve) => {
                    resolveUpload = resolve
                }),
        )
        transport.setAttachmentDeleteHandler(
            () =>
                new Promise((resolve) => {
                    resolveDelete = resolve
                }),
        )

        const scope = effectScope()
        scopes.push(scope)
        const table = scope.run(() => useServerTable(payload, { transport, syncUrl: false }))!

        const wrapper = mount(TableDocumentPreviewDrawer, {
            props: { table },
            attachTo: document.body,
        })

        try {
            await table.openAttachmentDrawer('1', 'docs', 0)
            await flushPromises()

            const liveRegion = wrapper.find('[data-tabula-attachment-live-region]')
            expect(liveRegion.exists()).toBe(true)
            expect(liveRegion.attributes('aria-live')).toBe('polite')
            expect(liveRegion.attributes('aria-atomic')).toBe('true')
            expect(liveRegion.classes()).toContain('sr-only')
            expect(liveRegion.text()).toBe('first.png (2 KB) (1 / 5)')

            // Filmstrip labels include file size and non-clean scan statuses
            const quarThumb = wrapper.find('[data-tabula-attachment-thumb="quar_1"]')
            const pendThumb = wrapper.find('[data-tabula-attachment-thumb="pend_1"]')
            const failThumb = wrapper.find('[data-tabula-attachment-thumb="fail_1"]')
            expect(quarThumb.attributes('aria-label')).toContain('blocked.pdf (1 KB)')
            expect(quarThumb.attributes('aria-label')).toContain('quarantined')
            expect(quarThumb.attributes('title')).toBe(quarThumb.attributes('aria-label'))
            expect(pendThumb.attributes('aria-label')).toContain('Security scan is pending')
            expect(failThumb.attributes('aria-label')).toContain('Security scan could not complete')

            // Entering delete confirmation moves focus to Cancel (never body)
            await wrapper.find('[data-tabula-attachment-delete]').trigger('click')
            await nextTick()
            expect(document.activeElement).toBe(
                wrapper.find('[data-tabula-attachment-delete-cancel]').element,
            )

            // Navigating to another item while confirm-cancel is focused restores focus cleanly
            await wrapper.find('[data-tabula-attachment-drawer]').trigger('keydown', { key: 'ArrowRight' })
            await flushPromises()
            expect(liveRegion.text()).toBe('second.png (4 KB) (2 / 5)')
            expect(document.activeElement).toBe(
                wrapper.find('[data-tabula-attachment-delete]').element,
            )

            // Cancelling delete confirmation returns focus to Delete button
            await wrapper.find('[data-tabula-attachment-delete]').trigger('click')
            await nextTick()
            expect(document.activeElement).toBe(
                wrapper.find('[data-tabula-attachment-delete-cancel]').element,
            )
            await wrapper.find('[data-tabula-attachment-delete-cancel]').trigger('click')
            await nextTick()
            expect(document.activeElement).toBe(
                wrapper.find('[data-tabula-attachment-delete]').element,
            )

            // Navigating to quarantined item updates live region with scan status
            await wrapper.find('[data-tabula-attachment-drawer]').trigger('keydown', { key: 'ArrowRight' })
            await flushPromises()
            expect(liveRegion.text()).toContain('blocked.pdf (1 KB)')
            expect(liveRegion.text()).toContain('quarantined')
            expect(liveRegion.text()).toContain('(3 / 5)')

            // Return to item 0 and confirm delete -> announces Deleting..., then focuses surviving Delete button
            table.selectAttachmentIndex?.(0)
            await flushPromises()
            await wrapper.find('[data-tabula-attachment-delete]').trigger('click')
            await nextTick()
            await wrapper.find('[data-tabula-attachment-delete-confirm]').trigger('click')
            await nextTick()
            expect(liveRegion.text()).toBe('Deleting...')

            const remainingAfterFirst = items.slice(1)
            resolveDelete({
                ok: true,
                deleted_id: 'img_1',
                row_key: '1',
                column: 'docs',
                cell_value: createAttachmentCellValue(remainingAfterFirst),
            })
            await flushPromises()
            expect(document.activeElement).toBe(
                wrapper.find('[data-tabula-attachment-delete]').element,
            )
            expect(liveRegion.text()).toBe('second.png (4 KB) (1 / 4)')

            // Delete second item where surviving item (quar_1) has can_delete: false -> focus falls back to Close button
            await wrapper.find('[data-tabula-attachment-delete]').trigger('click')
            await nextTick()
            await wrapper.find('[data-tabula-attachment-delete-confirm]').trigger('click')
            await nextTick()
            resolveDelete({
                ok: true,
                deleted_id: 'img_2',
                row_key: '1',
                column: 'docs',
                cell_value: createAttachmentCellValue(items.slice(2)),
            })
            await flushPromises()
            expect(document.activeElement).toBe(
                wrapper.find('[data-tabula-attachment-close]').element,
            )

            // Upload announces Uploading... while active, then the uploaded file
            const pdf = new File(['%PDF'], 'uploaded.pdf', { type: 'application/pdf' })
            const uploadPromise = table.uploadAttachments('1', 'docs', [pdf])
            await nextTick()
            expect(liveRegion.text()).toBe('Uploading...')

            const uploadedItem = createAttachmentItem({
                id: 'att_up',
                name: 'uploaded.png',
                mime_type: 'image/png',
                preview_kind: 'image',
                size_bytes: 512,
                preview_url: '/signed/preview/att_up',
                download_url: '/signed/download/att_up',
                can_delete: true,
            })
            resolveUpload({
                ok: true,
                row_key: '1',
                column: 'docs',
                uploaded: [uploadedItem],
                cell_value: createAttachmentCellValue([...items.slice(2), uploadedItem]),
            })
            await uploadPromise
            await flushPromises()
            expect(liveRegion.text()).toBe('uploaded.png (512 B) (4 / 4)')

            // Deleting the last remaining deletable item in a single-item drawer moves focus to Close and announces empty
            const singleItem = createAttachmentItem({
                id: 'only_1',
                name: 'only.png',
                mime_type: 'image/png',
                preview_kind: 'image',
                size_bytes: 1024,
                preview_url: '/signed/preview/only_1',
                download_url: '/signed/download/only_1',
                can_delete: true,
            })
            const singleSetup = createAttachmentTableSetup([singleItem])
            singleSetup.transport.enqueueAttachmentDeleteResponse({
                ok: true,
                deleted_id: 'only_1',
                row_key: '1',
                column: 'docs',
                cell_value: createAttachmentCellValue([]),
            })
            const singleTable = scope.run(() =>
                useServerTable(singleSetup.payload, {
                    transport: singleSetup.transport,
                    syncUrl: false,
                }),
            )!
            const singleWrapper = mount(TableDocumentPreviewDrawer, {
                props: { table: singleTable },
                attachTo: document.body,
            })
            try {
                await singleTable.openAttachmentDrawer('1', 'docs', 0)
                await flushPromises()
                await singleWrapper.find('[data-tabula-attachment-delete]').trigger('click')
                await nextTick()
                await singleWrapper.find('[data-tabula-attachment-delete-confirm]').trigger('click')
                await flushPromises()
                expect(document.activeElement).toBe(
                    singleWrapper.find('[data-tabula-attachment-close]').element,
                )
                expect(
                    singleWrapper.find('[data-tabula-attachment-live-region]').text(),
                ).toBe('No attachments')
            } finally {
                singleWrapper.unmount()
            }
        } finally {
            wrapper.unmount()
        }
    })
})
