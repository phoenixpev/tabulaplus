import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableMentionTextarea from '../../resources/js/components/TableMentionTextarea.vue'
import { createColumnSchema, createMockTransport, createTablePayload, createTableRow } from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { CommentItem, MentionCandidateItem } from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function createStubHttpClient(
    handler: (req: TableHttpRequest) => TableHttpResponse | Promise<TableHttpResponse>,
): {
    client: TableHttpClient
    calls: TableHttpRequest[]
} {
    const calls: TableHttpRequest[] = []
    const client: TableHttpClient = {
        async request<TResponse = unknown>(
            input: TableHttpRequest,
        ): Promise<TableHttpResponse<TResponse>> {
            calls.push(input)
            const response = await handler(input)
            return response as TableHttpResponse<TResponse>
        },
    }
    return { client, calls }
}

function makeComment(overrides: Partial<CommentItem> = {}): CommentItem {
    return {
        id: '01JTHREAD1',
        column_key: 'total',
        column_label: 'Total',
        parent_id: null,
        author: {
            id: '12',
            label: 'Alex Rivera',
            handle: 'alex',
            avatar_url: 'javascript:alert(1)',
        },
        body: '<script>alert(1)</script> @maya check <img src=x onerror=alert(1)>',
        mentions: [{ actor_id: '42', handle: 'maya', label: 'Maya Lin' }],
        is_resolved: false,
        resolved_at: null,
        resolved_by: null,
        edited_at: null,
        created_at: '2026-12-09T14:20:00Z',
        can_edit: true,
        can_delete: true,
        can_resolve: true,
        replies: [],
        ...overrides,
    }
}

function makePayload(options?: {
    enabled?: boolean
    dir?: 'ltr' | 'rtl'
    contextMenu?: boolean
    canCreate?: boolean
    secondRowComments?: boolean
}) {
    const enabled = options?.enabled ?? true
    return createTablePayload({
        schema: {
            name: 'invoices_comments_ui',
            dir: options?.dir ?? 'ltr',
            capabilities: {
                comments: enabled,
                context_menu: options?.contextMenu ?? true,
                row_pinning: false,
            },
            comments: enabled
                ? {
                      enabled: true,
                      allow_cell_comments: true,
                      allow_replies: true,
                      allow_resolve: true,
                      track_unread: true,
                      mentions_enabled: true,
                      show_row_indicator: true,
                      show_cell_indicators: true,
                      can_create: options?.canCreate ?? true,
                      can_resolve: true,
                      can_moderate: false,
                      max_body_length: 2000,
                      max_mentions: 10,
                      edit_window_minutes: 15,
                      drawer_width: 'lg',
                      commentable_columns: ['total', 'status'],
                  }
                : null,
        },
        columns: [
            createColumnSchema({ key: 'invoice', label: 'Invoice' }),
            createColumnSchema({ key: 'total', label: 'Total' }),
            createColumnSchema({
                key: 'tax_id',
                label: 'Tax ID',
                component: { name: 'tabula:masked-text', props: {}, interactions: [] },
            }),
        ],
        rows: [
            createTableRow({
                _key: 'tb1_1',
                _ref: 'INV-1001',
                cells: {
                    invoice: 'INV-1001',
                    total: '$420.00',
                    tax_id: '•••-••-9999',
                },
                _comments: enabled
                    ? {
                          total: 2,
                          unresolved: 1,
                          resolved: 1,
                          unread: true,
                          row_unresolved: 0,
                          cells: {
                              total: { total: 2, unresolved: 1, resolved: 1, unread: true },
                              // Guarded column absent from commentable_columns must never show indicator
                              tax_id: { total: 1, unresolved: 1, resolved: 0, unread: false },
                          },
                      }
                    : undefined,
            }),
            createTableRow({
                _key: 'tb1_2',
                _ref: 'INV-1002',
                cells: {
                    invoice: 'INV-1002',
                    total: '$190.00',
                    tax_id: '•••-••-1111',
                },
                ...(enabled && options?.secondRowComments
                    ? {
                          _comments: {
                              total: 1,
                              unresolved: 1,
                              resolved: 0,
                              unread: false,
                              row_unresolved: 0,
                              cells: {
                                  total: { total: 1, unresolved: 1, resolved: 0, unread: false },
                              },
                          },
                      }
                    : {}),
            }),
        ],
        endpoints: {
            comments: enabled ? '/tabula/invoices/row/{rowKey}/comments' : null,
            comment_mentions: enabled ? '/tabula/invoices/comments/mentions' : null,
        },
    })
}

describe('Table Comments UI components', () => {
    afterEach(() => {
        vi.useRealTimers()
        document.body.innerHTML = ''
    })

    it('renders zero comment badges, indicators, or context menu items when comments are disabled', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(async () => ({
            status: 200,
            data: {},
            headers: {},
        }))

        const wrapper = mount(DataTable, {
            props: {
                initial: makePayload({ enabled: false, contextMenu: true }),
                transport,
                options: { httpClient: client, syncUrl: false },
            },
        })

        expect(wrapper.findAll('[data-tabula-row-comment-badge]')).toHaveLength(0)
        expect(wrapper.findAll('[data-tabula-cell-comment-indicator]')).toHaveLength(0)
        expect(wrapper.find('[data-tabula-comments-drawer]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-cell-comment-popover]').exists()).toBe(false)

        const cell = wrapper.find('[data-tabula-row="tb1_1"] [data-tabula-cell="total"]')
        await cell.trigger('contextmenu', { clientX: 50, clientY: 60 })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-context-menu]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-context-item="comments"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-context-item="cell-comment"]').exists()).toBe(false)
        expect(calls).toHaveLength(0)

        wrapper.unmount()
    })

    it('renders row badges & guarded cell indicators, blocks row-click propagation, and promotes popover to drawer', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(async (req) => {
            if (req.url.includes('/comments/mentions')) {
                return { status: 200, data: { candidates: [] }, headers: {} }
            }
            return {
                status: 200,
                data: {
                    row_key: 'tb1_1',
                    threads: [makeComment()],
                    next_cursor: null,
                    has_more: false,
                    row_summary: {
                        total: 2,
                        unresolved: 1,
                        resolved: 1,
                        unread: false,
                        row_unresolved: 0,
                        cells: {
                            total: { total: 2, unresolved: 1, resolved: 1, unread: false },
                        },
                    },
                },
                headers: {},
            }
        })

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: {
                initial: makePayload({ enabled: true }),
                transport,
                options: { httpClient: client, syncUrl: false },
            },
        })

        // Row 1 renders row badge + total indicator ONLY (never tax_id guarded column)
        const rowBadge = wrapper.find('[data-tabula-row-comment-badge="tb1_1"]')
        expect(rowBadge.exists()).toBe(true)
        expect(rowBadge.text()).toContain('2')
        expect(rowBadge.attributes('aria-label')).toBe('2 comment(s) on row (1 unresolved)')
        expect(rowBadge.classes()).toContain('min-h-6')
        expect(rowBadge.find('[data-tabula-row-comment-unread]').exists()).toBe(true)

        const totalIndicator = wrapper.find('[data-tabula-cell-comment-indicator="total"]')
        expect(totalIndicator.exists()).toBe(true)
        expect(totalIndicator.attributes('data-tabula-cell-comment-state')).toBe('unresolved')
        expect(totalIndicator.attributes('aria-label')).toBe('2 comment(s) on Total (1 unresolved)')
        expect(totalIndicator.attributes('title')).toBe('2 comment(s) on Total (1 unresolved)')
        expect(totalIndicator.classes()).toContain('min-h-6')
        expect(totalIndicator.classes()).toContain('min-w-6')
        expect(totalIndicator.classes()).toContain('rounded-es-sm')
        expect(totalIndicator.classes()).not.toContain('h-4')
        expect(totalIndicator.classes()).not.toContain('w-4')
        expect(totalIndicator.classes()).not.toContain('rounded-bl-sm')
        expect(wrapper.find('[data-tabula-cell-comment-indicator="tax_id"]').exists()).toBe(false)

        // Row 2 has no comments -> 0 badge nodes
        expect(wrapper.find('[data-tabula-row-comment-badge="tb1_2"]').exists()).toBe(false)

        // Click cell corner indicator -> opens lazy popover without triggering row-click
        await totalIndicator.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.emitted('row-click')).toBeUndefined()
        const popover = wrapper.find('[data-tabula-cell-comment-popover]')
        expect(popover.exists()).toBe(true)
        expect(calls[0]?.url).toContain('column_key=total')
        expect(calls[0]?.url).toContain('mark_read=1')

        // mark_read response immediately clears unread dot on grid badge
        expect(wrapper.find('[data-tabula-row-comment-unread]').exists()).toBe(false)

        // XSS payload strictly escaped & javascript: avatar omitted
        const bodyEl = popover.find('[data-tabula-comment-body]')
        expect(bodyEl.element.querySelector('script')).toBeNull()
        expect(bodyEl.element.querySelector('img')).toBeNull()
        expect(bodyEl.text()).toContain('<script>alert(1)</script>')
        expect(bodyEl.text()).toContain('<img src=x onerror=alert(1)>')
        expect(popover.find('[data-tabula-comment-mention]').text()).toBe('@maya')
        expect(popover.find('img[src^="javascript:"]').exists()).toBe(false)

        // Promote from popover -> drawer
        await popover.find('[data-tabula-comments-view-all]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-cell-comment-popover]').exists()).toBe(false)
        const drawer = wrapper.find('[data-tabula-comments-drawer]')
        expect(drawer.exists()).toBe(true)
        expect(drawer.find('[role="dialog"]').attributes('aria-modal')).toBe('true')

        wrapper.unmount()
    })

    it('extracts column target for row context menu and omits cell option on guarded columns', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(async () => ({
            status: 200,
            data: {
                row_key: 'tb1_1',
                threads: [],
                next_cursor: null,
                has_more: false,
                row_summary: null,
            },
            headers: {},
        }))

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: {
                initial: makePayload({ enabled: true, contextMenu: true }),
                transport,
                options: { httpClient: client, syncUrl: false },
            },
        })

        // Right-click guarded column -> Comments item yes, Comment on Tax ID NO
        await wrapper.find('[data-tabula-row="tb1_1"] [data-tabula-cell="tax_id"]').trigger('contextmenu', {
            clientX: 40,
            clientY: 40,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-context-item="comments"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-context-item="cell-comment"]').exists()).toBe(false)

        // Right-click commentable column -> BOTH Comments and Comment on Total visible
        await wrapper.find('[data-tabula-row="tb1_1"] [data-tabula-cell="total"]').trigger('contextmenu', {
            clientX: 60,
            clientY: 80,
        })
        await flushPromises()

        expect(wrapper.find('[data-tabula-context-item="comments"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-context-item="comments"]').text()).toContain('Comments')
        const cellItem = wrapper.find('[data-tabula-context-item="cell-comment"]')
        expect(cellItem.exists()).toBe(true)
        expect(cellItem.text()).toBe('Comment on Total')

        await cellItem.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-cell-comment-popover]').exists()).toBe(true)

        wrapper.unmount()
    })

    it('supports WAI-ARIA @mention combobox keyboard selection, isolates Escape to close listbox first, then restores focus on drawer close', async () => {
        const transport = createMockTransport()
        const mentionCandidates: MentionCandidateItem[] = [
            { id: '12', label: 'Alex Rivera', handle: 'alex', avatar_url: null, subtitle: 'Ops' },
            { id: '42', label: 'Maya Lin', handle: 'maya', avatar_url: null, subtitle: 'Finance' },
        ]
        const { client } = createStubHttpClient(async (req) => {
            if (req.url.includes('/comments/mentions')) {
                return { status: 200, data: { candidates: mentionCandidates }, headers: {} }
            }
            return {
                status: 200,
                data: {
                    row_key: 'tb1_1',
                    threads: [],
                    next_cursor: null,
                    has_more: false,
                    row_summary: {
                        total: 2,
                        unresolved: 1,
                        resolved: 1,
                        unread: false,
                        row_unresolved: 0,
                        cells: {
                            total: { total: 2, unresolved: 1, resolved: 1, unread: false },
                        },
                    },
                },
                headers: {},
            }
        })

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: {
                initial: makePayload({ enabled: true }),
                transport,
                options: { httpClient: client, syncUrl: false },
            },
        })

        const badgeBtn = wrapper.find('[data-tabula-row-comment-badge="tb1_1"]')
        ;(badgeBtn.element as HTMLButtonElement).focus()
        await badgeBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        vi.useFakeTimers()
        const drawer = wrapper.find('[data-tabula-comments-drawer]')
        expect(drawer.exists()).toBe(true)
        expect(drawer.element.contains(document.activeElement)).toBe(true)

        const textarea = drawer.find('[data-tabula-mention-input]')
        const textareaEl = textarea.element as HTMLTextAreaElement
        textareaEl.value = 'Check with @m'
        textareaEl.selectionStart = textareaEl.value.length
        await textarea.trigger('input')

        vi.advanceTimersByTime(220)
        await flushPromises()

        const listbox = drawer.find('[data-tabula-mention-listbox]')
        expect(listbox.exists()).toBe(true)
        expect(textarea.attributes('aria-expanded')).toBe('true')
        expect(textarea.attributes('aria-controls')).toBe(listbox.attributes('id'))

        // First Escape closes ONLY the mention listbox, NOT the drawer!
        await textarea.trigger('keydown', { key: 'Escape' })
        await flushPromises()

        expect(drawer.find('[data-tabula-mention-listbox]').exists()).toBe(false)
        expect(textarea.attributes('aria-expanded')).toBe('false')
        expect(wrapper.find('[data-tabula-comments-drawer]').exists()).toBe(true)

        // Retrigger mention list, ArrowDown to Maya Lin (index 1), Enter selects @maya
        textareaEl.value = 'Check with @ma'
        textareaEl.selectionStart = textareaEl.value.length
        await textarea.trigger('input')
        vi.advanceTimersByTime(220)
        await flushPromises()

        await textarea.trigger('keydown', { key: 'ArrowDown' })
        const options = drawer.findAll('[role="option"]')
        expect(options[1]?.attributes('aria-selected')).toBe('true')
        expect(textarea.attributes('aria-activedescendant')).toBe(options[1]?.attributes('id'))

        await textarea.trigger('keydown', { key: 'Enter' })
        await flushPromises()

        expect(textareaEl.value).toBe('Check with @maya ')
        expect(drawer.find('[data-tabula-mention-listbox]').exists()).toBe(false)

        // Submit comment -> sends mention_ids: ['42']
        transport.enqueueSetResponse({
            comment: makeComment({
                id: 'c_new',
                body: 'Check with @maya ',
                mentions: [{ actor_id: '42', handle: 'maya', label: 'Maya Lin' }],
            }),
            row_summary: {
                total: 1,
                unresolved: 1,
                resolved: 0,
                unread: false,
                row_unresolved: 1,
            },
        })
        await drawer.find('[data-tabula-comment-submit]').trigger('click')
        await flushPromises()

        expect(transport.setCalls[0]?.payload).toMatchObject({
            operation: 'create_comment',
            row_key: 'tb1_1',
            body: 'Check with @maya ',
            mention_ids: ['42'],
        })
        expect(wrapper.find('[data-tabula-row-comment-badge="tb1_1"]').text()).toContain('1')

        // Second Escape (with listbox closed) dismisses drawer & restores focus to row badge button
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
        await flushPromises()

        expect(wrapper.find('[data-tabula-comments-drawer]').exists()).toBe(false)
        expect(document.activeElement).toBe(badgeBtn.element)

        wrapper.unmount()
    })

    it('supports resolve, reply, edit, delete permissions and logical RTL drawer styling', async () => {
        const transport = createMockTransport()
        const threadEditable = makeComment({
            id: 'c_edit',
            body: 'Editable thread',
            mentions: [],
            can_edit: true,
            can_delete: true,
            can_resolve: true,
        })
        const threadReadOnly = makeComment({
            id: 'c_ro',
            body: 'Someone else note',
            mentions: [],
            can_edit: false,
            can_delete: false,
            can_resolve: false,
        })

        const { client } = createStubHttpClient(async () => ({
            status: 200,
            data: {
                row_key: 'tb1_1',
                threads: [threadEditable, threadReadOnly],
                next_cursor: null,
                has_more: false,
                row_summary: {
                    total: 2,
                    unresolved: 2,
                    resolved: 0,
                    unread: false,
                    row_unresolved: 0,
                    cells: { total: { total: 2, unresolved: 2, resolved: 0, unread: false } },
                },
            },
            headers: {},
        }))

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: {
                initial: makePayload({ enabled: true, dir: 'rtl' }),
                transport,
                options: { httpClient: client, syncUrl: false },
            },
        })

        // RTL corner indicator uses logical end-0 + rtl:-scale-x-100
        const indicator = wrapper.find('[data-tabula-cell-comment-indicator="total"]')
        expect(indicator.classes()).toContain('end-0')

        await wrapper.find('[data-tabula-row-comment-badge="tb1_1"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const drawer = wrapper.find('[data-tabula-comments-drawer]')
        expect(drawer.find('[role="dialog"]').classes()).toContain('border-s')
        expect(drawer.find('[role="dialog"]').classes()).toContain('text-start')

        // Permission gates enforced
        const roArticle = drawer.find('[data-tabula-comment-thread="c_ro"]')
        expect(roArticle.find('[data-tabula-comment-edit="c_ro"]').exists()).toBe(false)
        expect(roArticle.find('[data-tabula-comment-delete="c_ro"]').exists()).toBe(false)
        expect(roArticle.find('[data-tabula-comment-resolve="c_ro"]').exists()).toBe(false)

        // Reply on c_edit
        await drawer.find('[data-tabula-comment-reply="c_edit"]').trigger('click')
        const replyTextarea = drawer.find('[data-tabula-comment-composer="reply"] [data-tabula-mention-input]')
        ;(replyTextarea.element as HTMLTextAreaElement).value = 'Checked!'
        await replyTextarea.trigger('input')
        transport.enqueueSetResponse({
            comment: makeComment({
                id: 'c_reply_1',
                parent_id: 'c_edit',
                body: 'Checked!',
                mentions: [],
            }),
            row_summary: {
                total: 3,
                unresolved: 2,
                resolved: 0,
                unread: false,
                row_unresolved: 0,
            },
        })
        await drawer.find('[data-tabula-comment-composer="reply"] [data-tabula-comment-submit]').trigger('click')
        await flushPromises()
        expect(drawer.find('[data-tabula-comment-reply-item="c_reply_1"]').text()).toContain('Checked!')

        // Edit c_edit
        await drawer.find('[data-tabula-comment-edit="c_edit"]').trigger('click')
        const editTextarea = drawer.find('[data-tabula-comment-composer="edit"] [data-tabula-mention-input]')
        ;(editTextarea.element as HTMLTextAreaElement).value = 'Updated thread note'
        await editTextarea.trigger('input')
        transport.enqueueSetResponse({
            comment: {
                ...threadEditable,
                body: 'Updated thread note',
                edited_at: '2026-12-09T15:00:00Z',
            },
            row_summary: {
                total: 3,
                unresolved: 2,
                resolved: 0,
                unread: false,
                row_unresolved: 0,
            },
        })
        await drawer.find('[data-tabula-comment-composer="edit"] [data-tabula-comment-submit]').trigger('click')
        await flushPromises()
        expect(drawer.find('[data-tabula-comment-thread="c_edit"] [data-tabula-comment-body]').text()).toContain(
            'Updated thread note',
        )

        // Resolve c_edit
        transport.enqueueSetResponse({
            comment: {
                ...threadEditable,
                body: 'Updated thread note',
                is_resolved: true,
                resolved_by: { id: '12', label: 'Alex Rivera' },
            },
            row_summary: {
                total: 3,
                unresolved: 1,
                resolved: 1,
                unread: false,
                row_unresolved: 0,
            },
        })
        await drawer.find('[data-tabula-comment-resolve="c_edit"]').trigger('click')
        await flushPromises()

        expect(drawer.find('[data-tabula-comment-reopen="c_edit"]').exists()).toBe(true)
        expect(drawer.find('[data-tabula-comment-resolved-badge]').text()).toContain('Alex Rivera')

        // Two-step delete c_edit
        await drawer.find('[data-tabula-comment-delete="c_edit"]').trigger('click')
        transport.enqueueSetResponse({
            deleted_id: 'c_edit',
            deleted_count: 2,
            row_summary: {
                total: 1,
                unresolved: 1,
                resolved: 0,
                unread: false,
                row_unresolved: 0,
            },
        })
        await drawer.find('[data-tabula-comment-delete-confirm="c_edit"]').trigger('click')
        await flushPromises()

        expect(drawer.find('[data-tabula-comment-thread="c_edit"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-row-comment-badge="tb1_1"]').text()).toContain('1')

        wrapper.unmount()
    })

    it('isolates Escape to mention listbox before closing TableCellCommentPopover', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(async (req) => {
            if (req.url.includes('/comments/mentions')) {
                return {
                    status: 200,
                    data: {
                        candidates: [
                            { id: '42', label: 'Maya Lin', handle: 'maya', avatar_url: null, subtitle: null },
                        ],
                    },
                    headers: {},
                }
            }
            return {
                status: 200,
                data: {
                    row_key: 'tb1_1',
                    threads: [],
                    next_cursor: null,
                    has_more: false,
                    row_summary: {
                        total: 2,
                        unresolved: 1,
                        resolved: 1,
                        unread: false,
                        row_unresolved: 0,
                        cells: { total: { total: 2, unresolved: 1, resolved: 1, unread: false } },
                    },
                },
                headers: {},
            }
        })

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: {
                initial: makePayload({ enabled: true }),
                transport,
                options: { httpClient: client, syncUrl: false },
            },
        })

        await wrapper.find('[data-tabula-cell-comment-indicator="total"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        vi.useFakeTimers()
        const popover = wrapper.find('[data-tabula-cell-comment-popover]')
        expect(popover.exists()).toBe(true)

        const textarea = popover.find('[data-tabula-mention-input]')
        ;(textarea.element as HTMLTextAreaElement).value = '@ma'
        ;(textarea.element as HTMLTextAreaElement).selectionStart = 3
        await textarea.trigger('input')
        vi.advanceTimersByTime(220)
        await flushPromises()

        expect(popover.find('[data-tabula-mention-listbox]').exists()).toBe(true)

        // First Escape closes mention listbox only
        await textarea.trigger('keydown', { key: 'Escape' })
        await flushPromises()
        expect(popover.find('[data-tabula-mention-listbox]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-cell-comment-popover]').exists()).toBe(true)

        // Second Escape closes popover
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
        await flushPromises()
        expect(wrapper.find('[data-tabula-cell-comment-popover]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('renders mention loading and empty states outside role="listbox" without dangling aria-controls', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(async (req) => {
            if (req.url.includes('/comments/mentions')) {
                const url = new URL(req.url, 'http://localhost')
                const q = url.searchParams.get('q') ?? ''
                if (q === 'zz') {
                    return { status: 200, data: { candidates: [] }, headers: {} }
                }
                return {
                    status: 200,
                    data: {
                        candidates: [
                            { id: '42', label: 'Maya Lin', handle: 'maya', avatar_url: null, subtitle: null },
                        ],
                    },
                    headers: {},
                }
            }
            return {
                status: 200,
                data: {
                    row_key: 'tb1_1',
                    threads: [],
                    next_cursor: null,
                    has_more: false,
                    row_summary: {
                        total: 1,
                        unresolved: 1,
                        resolved: 0,
                        unread: false,
                        row_unresolved: 1,
                    },
                },
                headers: {},
            }
        })

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: {
                initial: makePayload({ enabled: true }),
                transport,
                options: { httpClient: client, syncUrl: false },
            },
        })

        await wrapper.find('[data-tabula-row-comment-badge="tb1_1"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        vi.useFakeTimers()
        const drawer = wrapper.find('[data-tabula-comments-drawer]')
        const textarea = drawer.find('[data-tabula-mention-input]')
        const textareaEl = textarea.element as HTMLTextAreaElement

        // Searching state (before debounce fires): status outside listbox, aria-controls omitted
        textareaEl.value = 'Ping @zz'
        textareaEl.selectionStart = textareaEl.value.length
        await textarea.trigger('input')
        await flushPromises()

        expect(drawer.find('[data-tabula-mention-dropdown]').exists()).toBe(true)
        const loadingStatus = drawer.find('[data-tabula-mention-status]')
        expect(loadingStatus.exists()).toBe(true)
        expect(loadingStatus.attributes('role')).toBe('status')
        expect(loadingStatus.text()).toBe('Searching...')
        expect(drawer.find('[role="listbox"]').exists()).toBe(false)
        expect(textarea.attributes('aria-controls')).toBeUndefined()
        expect(textarea.attributes('aria-expanded')).toBe('false')

        // Empty results state: still no listbox, status says No matching users
        vi.advanceTimersByTime(220)
        await flushPromises()

        const emptyStatus = drawer.find('[data-tabula-mention-status]')
        expect(emptyStatus.exists()).toBe(true)
        expect(emptyStatus.attributes('role')).toBe('status')
        expect(emptyStatus.text()).toBe('No matching users')
        expect(drawer.find('[role="listbox"]').exists()).toBe(false)
        expect(textarea.attributes('aria-controls')).toBeUndefined()
        expect(textarea.attributes('aria-expanded')).toBe('false')

        // Escape in empty state closes dropdown without dismissing drawer
        await textarea.trigger('keydown', { key: 'Escape' })
        await flushPromises()
        expect(drawer.find('[data-tabula-mention-dropdown]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-comments-drawer]').exists()).toBe(true)

        // Non-empty results render <ul role="listbox"> with only [role="option"] children
        textareaEl.value = 'Ping @ma'
        textareaEl.selectionStart = textareaEl.value.length
        await textarea.trigger('input')
        vi.advanceTimersByTime(220)
        await flushPromises()

        const listbox = drawer.find('[data-tabula-mention-listbox]')
        expect(listbox.exists()).toBe(true)
        expect(listbox.attributes('role')).toBe('listbox')
        expect(textarea.attributes('aria-expanded')).toBe('true')
        expect(textarea.attributes('aria-controls')).toBe(listbox.attributes('id'))
        expect(drawer.find('[data-tabula-mention-status]').exists()).toBe(false)
        const listItems = listbox.findAll('li')
        expect(listItems).toHaveLength(1)
        expect(listItems.every((item) => item.attributes('role') === 'option')).toBe(true)

        wrapper.unmount()
    })

    it('focuses close button on read-only TableCellCommentPopover and restores trigger focus on Escape and close click', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(async () => ({
            status: 200,
            data: {
                row_key: 'tb1_1',
                threads: [makeComment({ can_edit: false, can_delete: false, can_resolve: false })],
                next_cursor: null,
                has_more: false,
                row_summary: {
                    total: 2,
                    unresolved: 1,
                    resolved: 1,
                    unread: false,
                    row_unresolved: 0,
                    cells: { total: { total: 2, unresolved: 1, resolved: 1, unread: false } },
                },
            },
            headers: {},
        }))

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: {
                initial: makePayload({ enabled: true, canCreate: false }),
                transport,
                options: { httpClient: client, syncUrl: false },
            },
        })

        const indicator = wrapper.find('[data-tabula-cell-comment-indicator="total"]')
        ;(indicator.element as HTMLElement).focus()
        await indicator.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const popover = wrapper.find('[data-tabula-cell-comment-popover]')
        expect(popover.exists()).toBe(true)
        expect(popover.attributes('tabindex')).toBe('-1')
        expect(popover.find('[data-tabula-comment-composer="popover"]').exists()).toBe(false)

        const closeBtn = popover.find('[data-tabula-cell-popover-close]')
        expect(document.activeElement).toBe(closeBtn.element)

        // Escape dismisses and restores focus to trigger indicator
        await popover.trigger('keydown', { key: 'Escape' })
        await flushPromises()
        expect(wrapper.find('[data-tabula-cell-comment-popover]').exists()).toBe(false)
        expect(document.activeElement).toBe(indicator.element)

        // Re-open and dismiss via close button -> restores focus to trigger indicator
        ;(indicator.element as HTMLElement).focus()
        await indicator.trigger('click')
        await flushPromises()
        const reopenedPopover = wrapper.find('[data-tabula-cell-comment-popover]')
        expect(document.activeElement).toBe(
            reopenedPopover.find('[data-tabula-cell-popover-close]').element,
        )

        await reopenedPopover.find('[data-tabula-cell-popover-close]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-cell-comment-popover]').exists()).toBe(false)
        expect(document.activeElement).toBe(indicator.element)

        wrapper.unmount()
    })

    it('moves focus across cell indicator switches, avoids restoring focus on outside click or promote, and exposes focus-visible outlines on delete buttons', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(async (req) => {
            const isRow2 = req.url.includes('/row/tb1_2/')
            return {
                status: 200,
                data: {
                    row_key: isRow2 ? 'tb1_2' : 'tb1_1',
                    threads: [makeComment({ id: 'c_del', can_delete: true })],
                    next_cursor: null,
                    has_more: false,
                    row_summary: {
                        total: isRow2 ? 1 : 2,
                        unresolved: 1,
                        resolved: isRow2 ? 0 : 1,
                        unread: false,
                        row_unresolved: 0,
                        cells: {
                            total: {
                                total: isRow2 ? 1 : 2,
                                unresolved: 1,
                                resolved: isRow2 ? 0 : 1,
                                unread: false,
                            },
                        },
                    },
                },
                headers: {},
            }
        })

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: {
                initial: makePayload({ enabled: true, canCreate: true, secondRowComments: true }),
                transport,
                options: { httpClient: client, syncUrl: false },
            },
        })

        const indicator1 = wrapper.find('[data-tabula-row="tb1_1"] [data-tabula-cell-comment-indicator="total"]')
        const indicator2 = wrapper.find('[data-tabula-row="tb1_2"] [data-tabula-cell-comment-indicator="total"]')

        // Open on Row 1 -> focuses composer textarea
        ;(indicator1.element as HTMLElement).focus()
        await indicator1.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const popover = wrapper.find('[data-tabula-cell-comment-popover]')
        expect(document.activeElement).toBe(
            popover.find('[data-tabula-comment-composer="popover"] [data-tabula-mention-input]').element,
        )

        // Delete confirm/cancel buttons include focus-visible outlines
        await popover.find('[data-tabula-comment-delete="c_del"]').trigger('click')
        const confirmBtn = popover.find('[data-tabula-comment-delete-confirm="c_del"]')
        const cancelBtn = popover.find('[data-tabula-comment-delete-cancel="c_del"]')
        expect(confirmBtn.classes()).toContain('focus-visible:outline-2')
        expect(confirmBtn.classes()).toContain('focus-visible:outline-tabula-accent')
        expect(cancelBtn.classes()).toContain('focus-visible:outline-2')
        expect(cancelBtn.classes()).toContain('focus-visible:outline-tabula-accent')

        // Switch directly to Row 2 cell indicator while popover stays mounted -> focus re-enters composer
        ;(indicator2.element as HTMLElement).focus()
        await indicator2.trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-cell-comment-popover]').exists()).toBe(true)
        expect(document.activeElement).toBe(
            wrapper
                .find('[data-tabula-cell-comment-popover] [data-tabula-comment-composer="popover"] [data-tabula-mention-input]')
                .element,
        )

        // Escape restores focus to the second trigger indicator
        await wrapper.find('[data-tabula-cell-comment-popover]').trigger('keydown', { key: 'Escape' })
        await flushPromises()
        expect(document.activeElement).toBe(indicator2.element)

        // Outside click does NOT restore focus to trigger indicator
        ;(indicator1.element as HTMLElement).focus()
        await indicator1.trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-cell-comment-popover]').exists()).toBe(true)

        document.body.dispatchEvent(new MouseEvent('click', { bubbles: true }))
        await flushPromises()
        expect(wrapper.find('[data-tabula-cell-comment-popover]').exists()).toBe(false)
        expect(document.activeElement).not.toBe(indicator1.element)

        // promotePopoverToDrawer does NOT restore focus to cell trigger
        ;(indicator1.element as HTMLElement).focus()
        await indicator1.trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-comments-view-all]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-cell-comment-popover]').exists()).toBe(false)
        const drawer = wrapper.find('[data-tabula-comments-drawer]')
        expect(drawer.exists()).toBe(true)
        expect(document.activeElement).not.toBe(indicator1.element)
        expect(drawer.element.contains(document.activeElement)).toBe(true)

        wrapper.unmount()
    })

    it('preserves Row 2 composer draft when Row 1 drawer mutation settles after switching rows', async () => {
        let resolveRow1Create!: (value: unknown) => void
        const transport = createMockTransport({
            setHandler: () =>
                new Promise((resolve) => {
                    resolveRow1Create = resolve
                }),
        })
        const row2Summary = {
            total: 1,
            unresolved: 1,
            resolved: 0,
            unread: false,
            row_unresolved: 1,
        }
        const { client } = createStubHttpClient(async (req) => {
            const isRow2 = req.url.includes('/row/tb1_2/')
            return {
                status: 200,
                data: {
                    row_key: isRow2 ? 'tb1_2' : 'tb1_1',
                    threads: isRow2
                        ? [
                              makeComment({
                                  id: 'c_row2',
                                  column_key: null,
                                  body: 'Row 2 existing thread',
                                  can_edit: true,
                              }),
                          ]
                        : [],
                    next_cursor: null,
                    has_more: false,
                    row_summary: isRow2 ? row2Summary : null,
                },
                headers: {},
            }
        })

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: {
                initial: makePayload({ enabled: true, secondRowComments: true }),
                transport,
                options: { httpClient: client, syncUrl: false },
            },
        })

        // Open drawer on Row 1 and submit a comment (kept in-flight)
        await wrapper.find('[data-tabula-row-comment-badge="tb1_1"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const drawer = wrapper.find('[data-tabula-comments-drawer]')
        const rootTextarea = drawer.find('[data-tabula-comment-composer="root"] [data-tabula-mention-input]')
        ;(rootTextarea.element as HTMLTextAreaElement).value = 'Row 1 in-flight note'
        await rootTextarea.trigger('input')
        await drawer.find('[data-tabula-comment-composer="root"] [data-tabula-comment-submit]').trigger('click')

        // Switch to Row 2 before Row 1 mutation resolves and populate Row 2's composer draft
        await drawer.find('[data-tabula-comments-drawer-next]').trigger('click')
        await flushPromises()

        const rootComposer = drawer.findComponent(TableMentionTextarea)
        expect(rootComposer.exists()).toBe(true)
        rootComposer.vm.$emit('update:modelValue', 'Row 2 active draft')
        await flushPromises()

        const row2Textarea = drawer.find('[data-tabula-comment-composer="root"] [data-tabula-mention-input]')
        expect((row2Textarea.element as HTMLTextAreaElement).value).toBe('Row 2 active draft')

        await drawer.find('[data-tabula-comment-edit="c_row2"]').trigger('click')
        await flushPromises()
        expect(drawer.find('[data-tabula-comment-composer="edit"]').exists()).toBe(true)

        // Resolve Row 1's mutation
        resolveRow1Create({
            comment: makeComment({ id: 'c_row1_saved', column_key: null, body: 'Row 1 in-flight note' }),
            row_summary: {
                total: 3,
                unresolved: 2,
                resolved: 1,
                unread: false,
                row_unresolved: 1,
            },
        })
        await flushPromises()

        expect((row2Textarea.element as HTMLTextAreaElement).value).toBe('Row 2 active draft')
        expect(drawer.find('[data-tabula-comment-composer="edit"]').exists()).toBe(true)
        expect(drawer.find('[data-tabula-comments-live]').text()).toBe('')
        expect(wrapper.find('[data-tabula-row-comment-badge="tb1_1"]').text()).toContain('3')

        wrapper.unmount()
    })
})
