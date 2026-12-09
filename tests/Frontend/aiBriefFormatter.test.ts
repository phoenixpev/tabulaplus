import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createColumnSchema, createFilterSchema, createTablePayload } from '../../resources/js/testing'
import type { AiBriefSnapshot } from '../../resources/js/types/components'
import type { NonPaginatedTableQueryState } from '../../resources/js/types/state'
import type { AiSummaryResponse } from '../../resources/js/types/wire'
import {
    copyAiExecutiveBrief,
    extractBriefScopeChips,
    formatAiExecutiveBrief,
    formatBriefTimestamp,
    resolveBriefTitle,
    sanitizeBriefSnapshotUrl,
} from '../../resources/js/utils/aiBriefFormatter'

function makeQueryState(
    overrides?: Partial<NonPaginatedTableQueryState>,
): NonPaginatedTableQueryState {
    return {
        sort: [],
        search: '',
        filters: {},
        tab: 'all',
        filter_presets: [],
        group_by: null,
        view: null,
        mode: 'table',
        now: '2026-12-09',
        timezone: 'UTC',
        ...overrides,
    }
}

function makeRichSchema() {
    return createTablePayload({
        schema: {
            name: 'enterprise_orders',
            url_param_prefix: null,
            locale: 'en',
            timezone: 'UTC',
            printable_config: { title: 'Printable Orders Title' },
            capabilities: {
                ai_summarize: true,
                ai_copyable_brief: true,
                shareable_snapshots: true,
            },
            ai: {
                query: true,
                summarize: true,
                import_assist: false,
                copyable_brief: true,
                copyable_brief_default_snapshot: false,
                copyable_brief_audit: false,
                brief_title: 'Enterprise Orders',
                snapshot_ttl_days: 14,
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: [],
                allow_row_sample: false,
            },
            tabs: [
                { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                { key: 'open', label: 'Open', badge_tone: 'info', defaults: null },
            ],
            filter_presets: [{ key: 'this_quarter', label: 'This Quarter' }],
            group_by_options: [{ key: 'account_owner', label: 'Account Owner' }],
            view_modes: [
                {
                    key: 'table',
                    label: 'Table',
                    icon: null,
                    component: 'tabula:view-table',
                    default: true,
                    props: {},
                },
                {
                    key: 'kanban',
                    label: 'Kanban Board',
                    icon: 'kanban',
                    component: 'tabula:view-kanban',
                    default: false,
                    props: {},
                },
            ],
        },
        columns: [
            createColumnSchema({ key: 'total', label: 'Total', sortable: true }),
            createColumnSchema({ key: 'created_at', label: 'Created', sortable: true }),
        ],
        filters: [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'overdue', label: 'Overdue' },
                    { value: 'paid', label: 'Paid' },
                ],
            }),
            createFilterSchema({
                key: 'region',
                label: 'Region',
                type: 'select',
                options: [{ value: 'emea', label: 'EMEA' }],
            }),
        ],
    }).schema
}

function makeRichSummary(overrides?: Partial<AiSummaryResponse>): AiSummaryResponse {
    return {
        headline: 'Overdue EMEA orders rose 18% this quarter, concentrated in 3 enterprise accounts.',
        bullets: [
            'Total overdue balance stands at $412,500 across 24 open orders.',
            'Enterprise tier accounts for 76% of overdue value ($313,500).',
        ],
        anomalies: [
            {
                severity: 'critical',
                title: 'Concentration risk',
                detail: 'Top 3 accounts represent $313,500 in overdue receivables.',
                metric: '76% of total',
            },
            {
                severity: 'warning',
                title: 'Aging drift',
                detail: 'Median overdue age rose week-over-week.',
                metric: '+8 days',
            },
            {
                severity: 'info',
                title: 'Collection cadence',
                detail: 'Automated reminders dispatched.',
            },
        ],
        suggested_follow_ups: ['Filter by top 3 accounts'],
        based_on_row_count: 24,
        included_row_sample: false,
        cached: false,
        generated_at: '2026-12-09T01:15:50Z',
        ...overrides,
    }
}

describe('aiBriefFormatter', () => {
    const validUlid = '01JQR4C8V2W6P9M3K7N5T1X8YZ'

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        vi.restoreAllMocks()
        vi.unstubAllGlobals()
    })

    it('resolves brief title with precedence ai.brief_title > printable_config.title > humanized name > fallback', () => {
        const schema = makeRichSchema()
        expect(resolveBriefTitle(schema)).toBe('Enterprise Orders')

        schema.ai = { ...schema.ai!, brief_title: '  \u202E\u0000  ' }
        expect(resolveBriefTitle(schema)).toBe('Printable Orders Title')

        schema.printable_config = null
        expect(resolveBriefTitle(schema)).toBe('Enterprise Orders')

        schema.name = '___'
        expect(resolveBriefTitle(schema)).toBe('Table Summary')
    })

    it('extracts deterministic scope chips and omits unauthorized filters not in schema.filters', () => {
        const schema = makeRichSchema()
        const state = makeQueryState({
            tab: 'open',
            search: 'acme',
            filter_presets: ['this_quarter'],
            filters: {
                status: 'overdue',
                secret_margin_filter: 'high',
                empty_filter: '',
            },
            date_start: '2026-10-01',
            date_end: '2026-12-31',
            date_period: 'quarter',
            group_by: 'account_owner',
            sort: [
                { column: 'total', direction: 'desc' },
                { column: 'created_at', direction: 'asc' },
            ],
            mode: 'kanban',
        })

        const chips = extractBriefScopeChips(state, schema)
        expect(chips).toEqual([
            { kind: 'tab', label: 'Tab', value: 'Open' },
            { kind: 'search', label: 'Search', value: 'acme' },
            { kind: 'preset', label: 'Preset', value: 'This Quarter' },
            { kind: 'filter', label: 'Status', value: 'Overdue' },
            { kind: 'date_window', label: 'Date window', value: 'Q4 2026' },
            { kind: 'group_by', label: 'Grouped by', value: 'Account Owner' },
            { kind: 'sort', label: 'Sorted by', value: 'Total (Desc), Created (Asc)' },
            { kind: 'mode', label: 'View', value: 'Kanban Board' },
        ])
    })

    it('formats Slack mrkdwn, dual-MIME Email (plainText + html), and GFM Markdown briefs completely', () => {
        const schema = makeRichSchema()
        const state = makeQueryState({
            tab: 'open',
            filters: { status: 'overdue', region: 'emea' },
            group_by: 'account_owner',
            sort: [{ column: 'total', direction: 'desc' }],
        })
        const summary = makeRichSummary()
        const snapshot: AiBriefSnapshot = {
            snapshotId: validUlid,
            url: `/orders?snapshot=${validUlid}`,
            expiresAt: '2026-12-23T01:15:50Z',
            ttlDays: 14,
            stateKey: 'k1',
        }
        const expectedAbsoluteUrl = `${window.location.origin}/orders?snapshot=${validUlid}`

        const slack = formatAiExecutiveBrief('slack', {
            summary,
            queryState: state,
            schema,
            snapshot,
        })
        expect(slack.snapshotUrl).toBe(expectedAbsoluteUrl)
        expect(slack.html).toBeUndefined()
        expect(slack.plainText).toContain('*Enterprise Orders — AI Executive Brief*')
        expect(slack.plainText).toContain(
            '_Scope:_ 24 matching rows · Tab: Open · Status: Overdue · Region: EMEA · Grouped by: Account Owner · Sorted by: Total (Desc)',
        )
        expect(slack.plainText).toContain('*Headline*\nOverdue EMEA orders rose 18%')
        expect(slack.plainText).toContain('*Key Takeaways*\n• Total overdue balance stands at $412,500')
        expect(slack.plainText).toContain(
            '• *[CRITICAL]* Concentration risk (76% of total): Top 3 accounts represent $313,500 in overdue receivables.',
        )
        expect(slack.plainText).toContain(`<${expectedAbsoluteUrl}|Open live table snapshot> (expires in 14 days)`)
        expect(slack.plainText).toContain('Aggregates only — 0 raw rows sent')

        const email = formatAiExecutiveBrief('email', {
            summary,
            queryState: state,
            schema,
            snapshot,
        })
        expect(email.snapshotUrl).toBe(expectedAbsoluteUrl)
        expect(email.plainText).toContain('Enterprise Orders — AI Executive Brief')
        expect(email.plainText).toContain('======================================')
        expect(email.plainText).toContain(
            `Open live table snapshot (expires in 14 days):\n${expectedAbsoluteUrl}`,
        )
        expect(email.html).toBeDefined()
        expect(email.html).toContain('<h2')
        expect(email.html).toContain(`<a href="${expectedAbsoluteUrl}"`)
        expect(email.html).toContain('[CRITICAL] Concentration risk')
        expect(email.html).toContain('[WARNING] Aging drift')
        expect(email.html).toContain('[INFO] Collection cadence')

        const markdown = formatAiExecutiveBrief('markdown', {
            summary,
            queryState: state,
            schema,
            snapshot,
        })
        expect(markdown.snapshotUrl).toBe(expectedAbsoluteUrl)
        expect(markdown.plainText).toContain('## Enterprise Orders — AI Executive Brief')
        expect(markdown.plainText).toContain(
            '**Scope:** 24 matching rows · `Tab: Open` · `Status: Overdue` · `Region: EMEA` · `Grouped by: Account Owner` · `Sorted by: Total (Desc)`',
        )
        expect(markdown.plainText).toContain('> Overdue EMEA orders rose 18%')
        expect(markdown.plainText).toContain(
            '- **[CRITICAL]** **Concentration risk** (`76% of total`) — Top 3 accounts represent $313,500 in overdue receivables.',
        )
        expect(markdown.plainText).toContain(
            `[Open live table snapshot](${expectedAbsoluteUrl}) _(expires in 14 days)_`,
        )
    })

    it('gracefully omits empty bullets, callouts, scope, and snapshot sections and notes row sample disclosure', () => {
        const schema = makeRichSchema()
        const emptySummary = makeRichSummary({
            bullets: [],
            anomalies: [],
            based_on_row_count: null,
            included_row_sample: true,
        })
        const emptyState = makeQueryState()

        const md = formatAiExecutiveBrief('markdown', {
            summary: emptySummary,
            queryState: emptyState,
            schema,
            snapshot: null,
        })
        expect(md.snapshotUrl).toBeNull()
        expect(md.plainText).not.toContain('**Scope:**')
        expect(md.plainText).not.toContain('### Key Takeaways')
        expect(md.plainText).not.toContain('### Callouts')
        expect(md.plainText).not.toContain('snapshot')
        expect(md.plainText).toContain('Includes redacted sample rows')

        const email = formatAiExecutiveBrief('email', {
            summary: emptySummary,
            queryState: emptyState,
            schema,
            snapshot: null,
        })
        expect(email.html).not.toContain('<ul')
        expect(email.html).not.toContain('<a href=')
        expect(email.html).toContain('Includes redacted sample rows')
    })

    it('neutralizes Slack mrkdwn spoofing, channel pings, control/BiDi chars, and wrapped delimiters', () => {
        const schema = makeRichSchema()
        schema.ai!.brief_title = 'Q4 *Urgent* _Brief_ ~x~ `tag`\u202E\u0007'
        const state = makeQueryState({
            search: '<!here> <@U999>',
        })
        const summary = makeRichSummary({
            headline: 'Alert <!channel> <https://phishing.test|View Order> & check > 10 < 20',
            bullets: ['<https://evil.test|Fake link> & <!everyone>'],
            anomalies: [
                {
                    severity: 'critical',
                    title: '<#C123|general>',
                    detail: '<!subteam^S123> & <https://bad.test|Reset>',
                    metric: '<100>',
                },
            ],
        })
        const snapshot: AiBriefSnapshot = {
            snapshotId: validUlid,
            url: `/orders?snapshot=${validUlid}`,
            expiresAt: null,
            ttlDays: 14,
            stateKey: 'k',
        }

        const slack = formatAiExecutiveBrief('slack', {
            summary,
            queryState: state,
            schema,
            snapshot,
        })

        const firstLine = slack.plainText.split('\n')[0] ?? ''
        expect(firstLine).toMatch(/^\*[^*]+\*$/)
        expect(firstLine).not.toContain('\u202E')
        expect(firstLine).not.toContain('\u0007')
        expect(slack.plainText).not.toContain('<!channel>')
        expect(slack.plainText).not.toContain('<!here>')
        expect(slack.plainText).not.toContain('<!everyone>')
        expect(slack.plainText).not.toContain('<@U999>')
        expect(slack.plainText).not.toContain('<#C123|general>')
        expect(slack.plainText).not.toContain('<https://phishing.test|View Order>')
        expect(slack.plainText).toContain('&lt;!channel&gt;')
        expect(slack.plainText).toContain('&lt;https://phishing.test|View Order&gt;')
        expect(slack.plainText).toContain('&amp; check &gt; 10 &lt; 20')
        expect(slack.plainText).toContain(
            `<${window.location.origin}/orders?snapshot=${validUlid}|Open live table snapshot>`,
        )
    })

    it('escapes Markdown link syntax, raw HTML tags, block prefixes, inline code backticks, and URL delimiters', () => {
        const schema = makeRichSchema()
        const state = makeQueryState({
            search: 'foo`[evil](https://evil.test)`bar',
        })
        const summary = makeRichSummary({
            headline: '[Click here](https://evil.test) <script>alert(1)</script>',
            bullets: [
                '<img src=x onerror=alert(1)>\n# Injected Heading\n- Injected bullet\n> Injected quote',
            ],
            anomalies: [
                {
                    severity: 'warning',
                    title: 'Risk **breakout**',
                    detail: 'Check [link](https://bad.test)',
                    metric: '`bad`metric',
                },
            ],
        })
        const snapshot: AiBriefSnapshot = {
            snapshotId: validUlid,
            url: `/orders(test)?snapshot=${validUlid}`,
            expiresAt: null,
            ttlDays: 14,
            stateKey: 'k',
        }

        const md = formatAiExecutiveBrief('markdown', {
            summary,
            queryState: state,
            schema,
            snapshot,
        })

        expect(md.plainText).not.toMatch(/(?<!\\)<script\b/)
        expect(md.plainText).not.toMatch(/(?<!\\)<img\b/)
        expect(md.plainText).toContain('\\<script\\>alert(1)\\</script\\>')
        expect(md.plainText).toContain('\\<img src=x onerror=alert(1)\\>')
        expect(md.plainText).toContain('\\[Click here\\](https://evil.test)')
        expect(md.plainText).toContain('\\# Injected Heading')
        expect(md.plainText).toContain('\\- Injected bullet')
        expect(md.plainText).toContain('\\> Injected quote')
        expect(md.plainText).toContain('``Search: foo`[evil](https://evil.test)`bar``')
        expect(md.plainText).toContain('`` `bad`metric ``')
        expect(md.plainText).toContain(
            `[Open live table snapshot](${window.location.origin}/orders%28test%29?snapshot=${validUlid})`,
        )
    })

    it('escapes all HTML entities in Email HTML across every field and applies RTL direction when dir=rtl', () => {
        const schema = makeRichSchema()
        schema.dir = 'rtl'
        schema.ai!.brief_title = '<script>alert("title")</script>'
        const xss = `<img src=x onerror="alert(1)">'&\u202E`
        const state = makeQueryState({ search: xss })
        const summary = makeRichSummary({
            headline: xss,
            bullets: [xss],
            anomalies: [{ severity: 'critical', title: xss, detail: xss, metric: xss }],
        })

        const email = formatAiExecutiveBrief('email', {
            summary,
            queryState: state,
            schema,
            snapshot: {
                snapshotId: validUlid,
                url: 'javascript:alert(1)',
                expiresAt: null,
                ttlDays: 14,
                stateKey: 'k',
            },
        })

        expect(email.snapshotUrl).toBeNull()
        expect(email.html).toContain('dir="rtl"')
        expect(email.html).not.toContain('<script>')
        expect(email.html).not.toContain('<img ')
        expect(email.html).not.toContain('javascript:')
        expect(email.html).not.toContain('\u202E')
        expect(email.html).toContain('&lt;script&gt;alert(&quot;title&quot;)&lt;/script&gt;')
        expect(email.html).toContain('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;&#39;&amp;')
    })

    it('validates snapshot URLs strictly across relative, prefixed, absolute same-origin, and attack vectors', () => {
        expect(sanitizeBriefSnapshotUrl(`/orders?snapshot=${validUlid}`)).toBe(
            `${window.location.origin}/orders?snapshot=${validUlid}`,
        )
        expect(
            sanitizeBriefSnapshotUrl(`/orders?orders%5Bsnapshot%5D=${validUlid}`, {
                urlParamPrefix: 'orders',
            }),
        ).toBe(`${window.location.origin}/orders?orders%5Bsnapshot%5D=${validUlid}`)
        expect(
            sanitizeBriefSnapshotUrl(`/orders?orders[snapshot]=${validUlid}`, {
                urlParamPrefix: 'orders',
            }),
        ).toBe(`${window.location.origin}/orders?orders[snapshot]=${validUlid}`)
        expect(
            sanitizeBriefSnapshotUrl(`https://app.example.test/orders?snapshot=${validUlid}`, {
                origin: 'https://app.example.test',
            }),
        ).toBe(`https://app.example.test/orders?snapshot=${validUlid}`)

        const rejected = [
            null,
            undefined,
            '',
            '   ',
            `/orders?snapshot=${validUlid} `,
            `/orders?snapshot=short`,
            `/orders?other=1`,
            `/orders?wrong[snapshot]=${validUlid}`,
            'javascript:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            `//evil.test/orders?snapshot=${validUlid}`,
            `/\\evil.test/orders?snapshot=${validUlid}`,
            `https://evil.test/orders?snapshot=${validUlid}`,
            `https://user:pass@localhost/orders?snapshot=${validUlid}`,
            `/orders?snapshot=${validUlid}\u202E`,
            `/orders?snapshot=${validUlid}\u0000`,
            `/orders?snapshot=${validUlid}|Injected`,
            `/orders?snapshot=${validUlid}<script>`,
        ]
        for (const candidate of rejected) {
            expect(
                sanitizeBriefSnapshotUrl(candidate, { urlParamPrefix: 'orders' }),
                `Expected URL to be rejected: ${String(candidate)}`,
            ).toBeNull()
        }
    })

    it('formats UTC and non-UTC timestamps safely with graceful fallback for invalid locales/timezones', () => {
        const utc = formatBriefTimestamp('2026-12-09T01:15:50Z', 'en', 'UTC')
        expect(utc.utc).toBe('2026-12-09 01:15 UTC')
        expect(utc.display).toContain('2026')

        const ny = formatBriefTimestamp('2026-12-09T01:15:50Z', 'en', 'America/New_York')
        expect(ny.utc).toBe('2026-12-09 01:15 UTC')
        expect(ny.display).toContain('Dec 8, 2026')

        const badTz = formatBriefTimestamp('2026-12-09T01:15:50Z', 'en', 'Invalid/Zone')
        expect(badTz.utc).toBe('2026-12-09 01:15 UTC')
        expect(badTz.display).toContain('UTC')

        const badDate = formatBriefTimestamp('not-a-date\u202E', 'en', 'UTC')
        expect(badDate.display).toBe('not-a-date')
    })

    it('copies Email via ClipboardItem dual-MIME, falls back to writeText/execCommand, and handles in-flight deferred blobs', async () => {
        const schema = makeRichSchema()
        const state = makeQueryState()
        const summary = makeRichSummary()

        // 1. Email dual-MIME via ClipboardItem
        const writeMock = vi.fn().mockResolvedValue(undefined)
        const writeTextMock = vi.fn().mockResolvedValue(undefined)
        class FakeClipboardItem {
            readonly items: Record<string, Blob | Promise<Blob>>
            constructor(items: Record<string, Blob | Promise<Blob>>) {
                this.items = items
            }
        }
        vi.stubGlobal('ClipboardItem', FakeClipboardItem)
        Object.defineProperty(navigator, 'clipboard', {
            value: { write: writeMock, writeText: writeTextMock },
            configurable: true,
        })

        const emailRes = await copyAiExecutiveBrief('email', {
            summary,
            queryState: state,
            schema,
        })
        expect(emailRes.ok).toBe(true)
        expect(emailRes.usedRichHtml).toBe(true)
        expect(writeMock).toHaveBeenCalledTimes(1)
        const firstItem = writeMock.mock.calls[0]?.[0]?.[0] as FakeClipboardItem
        expect(firstItem.items['text/plain']).toBeInstanceOf(Blob)
        expect(firstItem.items['text/html']).toBeInstanceOf(Blob)
        expect(await (firstItem.items['text/html'] as Blob).text()).toContain('<h2')

        // 2. In-flight snapshot Promise calls navigator.clipboard.write synchronously BEFORE promise settles
        writeMock.mockClear()
        let resolveSnap!: (snap: AiBriefSnapshot | null) => void
        const inflightPromise = new Promise<AiBriefSnapshot | null>((resolve) => {
            resolveSnap = resolve
        })
        const pendingCopy = copyAiExecutiveBrief(
            'email',
            { summary, queryState: state, schema },
            inflightPromise,
        )
        // Must have called clipboard.write synchronously on the same tick!
        expect(writeMock).toHaveBeenCalledTimes(1)
        const deferredItem = writeMock.mock.calls[0]?.[0]?.[0] as FakeClipboardItem
        expect(deferredItem.items['text/plain']).toBeInstanceOf(Promise)
        expect(deferredItem.items['text/html']).toBeInstanceOf(Promise)

        resolveSnap({
            snapshotId: validUlid,
            url: `/orders?snapshot=${validUlid}`,
            expiresAt: null,
            ttlDays: 14,
            stateKey: 'k',
        })
        const deferredRes = await pendingCopy
        expect(deferredRes.ok).toBe(true)
        expect(deferredRes.usedRichHtml).toBe(true)
        expect(deferredRes.brief.snapshotUrl).toBe(
            `${window.location.origin}/orders?snapshot=${validUlid}`,
        )
        expect(await (await deferredItem.items['text/html'] as Blob).text()).toContain(validUlid)

        // 3. ClipboardItem rejection falls back cleanly to writeText
        writeMock.mockRejectedValueOnce(new Error('ClipboardItem denied'))
        const fallbackEmailRes = await copyAiExecutiveBrief('email', {
            summary,
            queryState: state,
            schema,
        })
        expect(fallbackEmailRes.ok).toBe(true)
        expect(fallbackEmailRes.usedRichHtml).toBe(false)
        expect(writeTextMock).toHaveBeenCalledTimes(1)

        // 4. Both clipboard.write and writeText/execCommand blocked -> clipboard_blocked
        writeMock.mockRejectedValue(new Error('Blocked'))
        writeTextMock.mockRejectedValue(new Error('Blocked'))
        Object.defineProperty(document, 'execCommand', {
            value: vi.fn(() => false),
            configurable: true,
        })
        const blockedRes = await copyAiExecutiveBrief('slack', {
            summary,
            queryState: state,
            schema,
        })
        expect(blockedRes.ok).toBe(false)
        expect(blockedRes.reason).toBe('clipboard_blocked')
        expect(blockedRes.brief.plainText).toContain('*Enterprise Orders — AI Executive Brief*')
    })
})
