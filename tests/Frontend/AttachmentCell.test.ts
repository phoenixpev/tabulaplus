import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { computed, defineComponent, h, ref } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import AttachmentCell from '../../resources/js/cells/AttachmentCell.vue'
import { provideTabulaCellEnv } from '../../resources/js/cells/cellEnv'
import { formatCellDisplayValue, formatRowsForClipboard } from '../../resources/js/headless'
import {
    createAttachmentCellValue,
    createAttachmentItem,
    createColumnSchema,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { AttachmentCellValue, AttachmentUploadResponse, ComponentInteractionResponse } from '../../resources/js/types/wire'

const mountedWrappers: VueWrapper[] = []

function mountAttachmentCell(options: {
    value: AttachmentCellValue | unknown
    componentProps?: Record<string, unknown>
    rowKey?: string
    isLocked?: boolean
    uploading?: boolean
    error?: string
    onParentClick?: () => void
    openAttachmentDrawer?: ReturnType<typeof vi.fn<(rowKey: string, columnKey: string, initialIndex?: number) => Promise<void>>>
    uploadAttachments?: ReturnType<typeof vi.fn<(rowKey: string, columnKey: string, files: FileList | File[]) => Promise<AttachmentUploadResponse | null>>>
}) {
    const col = createColumnSchema({
        key: 'docs',
        label: 'Documents',
        component: {
            name: 'tabula:attachment',
            props: options.componentProps ?? {
                multiple: true,
                max_files: 5,
                max_file_size_kb: 2048,
                accepted_mimes: ['image/*', 'application/pdf'],
                allow_upload: true,
                allow_delete: true,
                allow_download: true,
                show_thumbnails: true,
                max_inline_thumbnails: 3,
                empty_text: 'No docs',
            },
            interactions: [],
        },
    })

    const row = createTableRow({
        _key: options.rowKey ?? '10',
        cells: { docs: options.value },
    })

    const openDrawerMock = options.openAttachmentDrawer ?? vi.fn(async () => {})
    const uploadMock = options.uploadAttachments ?? vi.fn<(rowKey: string, columnKey: string, files: FileList | File[]) => Promise<AttachmentUploadResponse | null>>(async () => null)
    const uploadingSet = ref<ReadonlySet<string>>(
        options.uploading ? new Set([`${row._key}:docs`]) : new Set(),
    )
    const errorsMap = ref<Record<string, string>>(
        options.error ? { [`${row._key}:docs`]: options.error } : {},
    )

    const Host = defineComponent({
        setup() {
            provideTabulaCellEnv({
                searchTerm: computed(() => ''),
                highlightSearch: computed(() => false),
                locale: computed(() => 'en'),
                timezone: computed(() => 'UTC'),
                precognitionEnabled: computed(() => false),
                formatters: {},
                icons: {},
                openAttachmentDrawer: openDrawerMock as unknown as NonNullable<
                    Parameters<typeof provideTabulaCellEnv>[0]['openAttachmentDrawer']
                >,
                uploadAttachments: uploadMock as unknown as NonNullable<
                    Parameters<typeof provideTabulaCellEnv>[0]['uploadAttachments']
                >,
                uploadingAttachmentKeys: uploadingSet,
                attachmentErrors: errorsMap,
                isRowLockedByOther: () => options.isLocked === true,
            })

            return () =>
                h(
                    'div',
                    {
                        'data-parent-row': 'true',
                        onClick: () => options.onParentClick?.(),
                    },
                    [
                        h(AttachmentCell, {
                            value: options.value,
                            row,
                            column: col,
                            componentProps: col.component.props,
                            allowedInteractions: [],
                            isBusy: false,
                            error: null,
                            invoke: async (): Promise<ComponentInteractionResponse> => ({
                                ok: true,
                                status: 'success',
                                refresh: 'none',
                                meta: {},
                            }),
                        }),
                    ],
                )
        },
    })

    const wrapper = mount(Host)
    mountedWrappers.push(wrapper)

    return {
        wrapper,
        openDrawerMock,
        uploadMock,
    }
}

describe('AttachmentCell & clipboard filename formatting', () => {
    afterEach(() => {
        while (mountedWrappers.length > 0) {
            mountedWrappers.pop()?.unmount()
        }
        vi.restoreAllMocks()
    })

    it('renders thumbnails, max_inline_thumbnails +M overflow, error fallback icons, and quarantine badges', async () => {
        const items = [
            createAttachmentItem({
                id: '1',
                name: 'photo.jpg',
                mime_type: 'image/jpeg',
                preview_kind: 'image',
                thumbnail_url: 'https://example.test/thumbs/1.jpg',
                scan_status: 'clean',
            }),
            createAttachmentItem({
                id: '2',
                name: 'xss.jpg',
                mime_type: 'image/jpeg',
                preview_kind: 'image',
                thumbnail_url: 'javascript:alert(1)',
                scan_status: 'clean',
            }),
            createAttachmentItem({
                id: '3',
                name: 'virus.pdf',
                mime_type: 'application/pdf',
                preview_kind: 'pdf',
                thumbnail_url: 'https://example.test/should-not-render.jpg',
                scan_status: 'quarantined',
            }),
            createAttachmentItem({
                id: '4',
                name: 'fourth.pdf',
                preview_kind: 'pdf',
            }),
            createAttachmentItem({
                id: '5',
                name: 'fifth.pdf',
                preview_kind: 'pdf',
            }),
        ]

        const parentClicks = vi.fn()
        const { wrapper, openDrawerMock } = mountAttachmentCell({
            value: createAttachmentCellValue(items),
            onParentClick: parentClicks,
        })

        // Renders only 3 inline thumbnails + '+2' overflow pill
        const renderedItems = wrapper.findAll('[data-tabula-attachment-item]')
        expect(renderedItems).toHaveLength(3)
        expect(renderedItems[0]!.find('img').attributes('src')).toBe(
            'https://example.test/thumbs/1.jpg',
        )
        // Unsafe URL and quarantined items do not render <img> tags
        expect(renderedItems[1]!.find('img').exists()).toBe(false)
        expect(renderedItems[2]!.find('img').exists()).toBe(false)
        expect(renderedItems[2]!.attributes('data-tabula-attachment-scan-status')).toBe('quarantined')

        // Image @error swaps thumbnail cleanly to fallback SVG icon
        await renderedItems[0]!.find('img').trigger('error')
        expect(renderedItems[0]!.find('img').exists()).toBe(false)
        expect(renderedItems[0]!.find('svg').exists()).toBe(true)

        const overflow = wrapper.find('[data-tabula-attachment-overflow]')
        expect(overflow.exists()).toBe(true)
        expect(overflow.text()).toBe('+2')
        expect(overflow.attributes('data-tabula-stop-row-click')).toBeDefined()

        // Clicking item and overflow stops row-click propagation
        await renderedItems[0]!.trigger('click')
        await overflow.trigger('click')
        expect(parentClicks).not.toHaveBeenCalled()
        expect(openDrawerMock).toHaveBeenNthCalledWith(1, '10', 'docs', 0)
        expect(openDrawerMock).toHaveBeenNthCalledWith(2, '10', 'docs', 3)
    })

    it('renders empty_text, enforces row locking, and uploads only on external Files drops', async () => {
        const parentClicks = vi.fn()
        const uploadMock = vi.fn<
            (rowKey: string, columnKey: string, files: FileList | File[]) => Promise<AttachmentUploadResponse | null>
        >(async () => null)
        const { wrapper } = mountAttachmentCell({
            value: createAttachmentCellValue([], { can_upload: true }),
            onParentClick: parentClicks,
            uploadAttachments: uploadMock,
        })

        expect(wrapper.find('[data-tabula-attachment-empty]').text()).toBe('No docs')
        const uploadBtn = wrapper.find('[data-tabula-attachment-upload-btn]')
        const fileInput = wrapper.find('[data-tabula-attachment-file-input]')
        expect(uploadBtn.exists()).toBe(true)
        expect(uploadBtn.attributes('data-tabula-stop-row-click')).toBeDefined()
        expect(fileInput.attributes('tabindex')).toBe('-1')
        expect(fileInput.attributes('aria-hidden')).toBe('true')
        expect(fileInput.attributes('disabled')).toBeUndefined()
        const inputClickSpy = vi.spyOn(fileInput.element as HTMLInputElement, 'click')
        await uploadBtn.trigger('click')
        expect(parentClicks).not.toHaveBeenCalled()
        expect(inputClickSpy).toHaveBeenCalledTimes(1)

        // While uploading, the hidden file input is also disabled alongside the upload button
        const { wrapper: uploadingWrapper } = mountAttachmentCell({
            value: createAttachmentCellValue([], { can_upload: true }),
            uploading: true,
        })
        expect(
            uploadingWrapper.find('[data-tabula-attachment-file-input]').attributes('disabled'),
        ).toBeDefined()

        const cell = wrapper.find('[data-tabula-attachment-cell]')

        // Internal drag (row/column) does NOT highlight dropzone or trigger upload
        await cell.trigger('dragover', {
            dataTransfer: { types: ['text/plain'], files: [] },
        })
        expect(cell.attributes('data-tabula-attachment-drop-active')).toBeUndefined()

        // External file drop triggers uploadAttachments
        const droppedFile = new File(['hello'], 'dropped.pdf', { type: 'application/pdf' })
        await cell.trigger('dragover', {
            dataTransfer: { types: ['Files'], files: [droppedFile] },
        })
        expect(cell.attributes('data-tabula-attachment-drop-active')).toBe('true')

        await cell.trigger('drop', {
            dataTransfer: { types: ['Files'], files: [droppedFile] },
        })
        await flushPromises()
        expect(cell.attributes('data-tabula-attachment-drop-active')).toBeUndefined()
        expect(uploadMock).toHaveBeenCalledTimes(1)
        expect(uploadMock.mock.calls[0]?.[0]).toBe('10')
        expect(uploadMock.mock.calls[0]?.[1]).toBe('docs')
        expect(Array.from(uploadMock.mock.calls[0]?.[2] ?? [])).toEqual([droppedFile])

        // Locked row hides upload controls and displays error banner cleanly
        const { wrapper: lockedWrapper } = mountAttachmentCell({
            value: null,
            isLocked: true,
            error: 'This row is currently locked by Bob.',
        })
        expect(lockedWrapper.find('[data-tabula-attachment-upload-btn]').exists()).toBe(false)
        expect(lockedWrapper.find('[data-tabula-attachment-error]').text()).toBe(
            'This row is currently locked by Bob.',
        )
    })

    it('formats attachment cells as safe filenames only for clipboard export', () => {
        const attachmentCol = createColumnSchema({
            key: 'docs',
            label: 'Documents',
            component: {
                name: 'tabula:attachment',
                props: { empty_text: 'None' },
                interactions: [],
            },
        })
        const row = createTableRow({
            _key: '1',
            cells: {
                docs: createAttachmentCellValue([
                    createAttachmentItem({
                        id: 'a1',
                        name: 'contract.pdf',
                        thumbnail_url: 'https://secret.internal/storage/ulid/thumb.jpg',
                        preview_url: 'https://secret.internal/signed/preview',
                    }),
                    createAttachmentItem({
                        id: 'a2',
                        name: 'appendix.png',
                    }),
                ]),
            },
        })
        const emptyRow = createTableRow({
            _key: '2',
            cells: { docs: null },
        })
        const payload = createTablePayload({
            columns: [attachmentCol],
            rows: [row, emptyRow],
        })

        expect(formatCellDisplayValue(row, attachmentCol, payload.schema)).toBe(
            'contract.pdf, appendix.png',
        )
        expect(formatCellDisplayValue(emptyRow, attachmentCol, payload.schema)).toBe('None')

        const copiedTsv = formatRowsForClipboard([row], [attachmentCol], payload.schema, 'tsv')
        expect(copiedTsv).toContain('contract.pdf, appendix.png')
        expect(copiedTsv).not.toContain('secret.internal')
        expect(copiedTsv).not.toContain('ulid')
    })

    it('exposes file size and non-clean scan statuses via button aria-label alongside title', () => {
        const items = [
            createAttachmentItem({
                id: 'clean_1',
                name: 'clean.pdf',
                size_bytes: 1024,
                scan_status: 'clean',
            }),
            createAttachmentItem({
                id: 'quar_1',
                name: 'infected.pdf',
                size_bytes: 2048,
                scan_status: 'quarantined',
            }),
            createAttachmentItem({
                id: 'pend_1',
                name: 'checking.pdf',
                size_bytes: 3072,
                scan_status: 'pending',
            }),
            createAttachmentItem({
                id: 'fail_1',
                name: 'broken-scan.pdf',
                size_bytes: 4096,
                scan_status: 'failed',
            }),
        ]

        const { wrapper } = mountAttachmentCell({
            value: createAttachmentCellValue(items),
            componentProps: {
                max_inline_thumbnails: 4,
            },
        })

        const buttons = wrapper.findAll('[data-tabula-attachment-item]')
        expect(buttons).toHaveLength(4)

        expect(buttons[0]!.attributes('aria-label')).toBe('clean.pdf (1 KB)')
        expect(buttons[0]!.attributes('title')).toBe('clean.pdf (1 KB)')

        expect(buttons[1]!.attributes('aria-label')).toContain('infected.pdf (2 KB)')
        expect(buttons[1]!.attributes('aria-label')).toContain('quarantined')
        expect(buttons[1]!.attributes('title')).toBe(buttons[1]!.attributes('aria-label'))

        expect(buttons[2]!.attributes('aria-label')).toContain('checking.pdf (3 KB)')
        expect(buttons[2]!.attributes('aria-label')).toContain('Security scan is pending')
        expect(buttons[2]!.attributes('title')).toBe(buttons[2]!.attributes('aria-label'))

        expect(buttons[3]!.attributes('aria-label')).toContain('broken-scan.pdf (4 KB)')
        expect(buttons[3]!.attributes('aria-label')).toContain('Security scan could not complete')
        expect(buttons[3]!.attributes('title')).toBe(buttons[3]!.attributes('aria-label'))
    })
})
