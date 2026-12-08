// @vitest-environment node
import { describe, expect, it } from 'vitest'
import {
    createColumnSchema,
    createFilterSchema,
    createTablePayload,
    createTableRow,
} from '../../../resources/js/testing'
import {
    buildInitialFieldValues,
    buildQuickCreateFieldValues,
    cohortsMatch,
    evaluateActionFieldCondition,
    flattenActions,
    isActionFieldRequired,
    isActionFieldVisible,
    isBulkEditAction,
    resolveActionFieldOptions,
    stripErrorKeyPrefix,
} from '../../../resources/js/utils/actionFields'
import { mapBatchErrorsToCellIds, parseBatchChangeErrorKey } from '../../../resources/js/utils/batchErrors'
import {
    normalizeSelectOptions,
    resolveOptionLabel,
    resolveOptionTone,
} from '../../../resources/js/utils/cellOptions'
import {
    DATE_PERIOD_OPTIONS,
    buildCalendarVisibleDays,
    buildWeekdayHeaders,
    resolveCalendarPeriodTitle,
    resolveDateWindowLabel,
    stepCalendarAnchor,
} from '../../../resources/js/utils/dateWindow'
import { escapeSelectorAttr, isTypingTarget, readDocumentHidden } from '../../../resources/js/utils/dom'
import { formatFilterChipValue } from '../../../resources/js/utils/filterChips'
import {
    alignmentClass,
    fallbackColumnSchema,
    headerAlignmentFlexClass,
    resolveColumnWidthStyle,
    resolveDensityTokens,
    resolveWrapModeClass,
} from '../../../resources/js/utils/gridLayout'
import { doesRowMatchGroup } from '../../../resources/js/utils/grouping'
import { isPlainRecord } from '../../../resources/js/utils/guards'
import { extractXsrfToken, isAbortError } from '../../../resources/js/utils/http'
import {
    normalizeMaxHeight,
    parseNumericPx,
    resolveMobileBreakpointMaxPx,
    shallowEqualNumberRecords,
} from '../../../resources/js/utils/layout'
import { computeProgressPercent } from '../../../resources/js/utils/progress'
import {
    extractKeyValuePairs,
    extractStats,
    formatDetailValue,
    resolveSectionComponentProps,
    resolveSubTableKey,
} from '../../../resources/js/utils/rowDetail'
import {
    getFilterSlotNames,
    getPrefixedSlotNames,
    isFilterSlotName,
} from '../../../resources/js/utils/slots'
import {
    BADGE_TONE_CLASSES,
    DRAWER_WIDTH_CLASSES,
    getSkeletonBarWidthClass,
    isSemanticTone,
} from '../../../resources/js/utils/styles'
import {
    filterVisibleColumns,
    findColumnByKey,
    resolveAvatarColumn,
    resolveBadgeColumns,
    resolveDateColumn,
    resolveMetaColumns,
    resolveOrderedSchemaColumns,
    resolvePrimaryBadgeColumn,
    resolveSubtitleColumn,
    resolveTimestampColumn,
    resolveTitleColumn,
} from '../../../resources/js/utils/viewColumns'

describe('utils remaining pure modules (Node environment)', () => {
    it('covers guards, styles, slots, and progress', () => {
        expect(isPlainRecord({ a: 1 })).toBe(true)
        expect(isPlainRecord(null)).toBe(false)
        expect(isPlainRecord([])).toBe(false)

        expect(isSemanticTone('success')).toBe(true)
        expect(isSemanticTone('bogus')).toBe(false)
        expect(BADGE_TONE_CLASSES.info).toContain('bg-')
        expect(DRAWER_WIDTH_CLASSES['lg']).toBe('max-w-lg')
        expect(getSkeletonBarWidthClass(0, 0)).toBe('w-3/4')
        expect(getSkeletonBarWidthClass(1, 3)).toBe('w-2/3')

        expect(isFilterSlotName('filter-status')).toBe(true)
        expect(isFilterSlotName('filter-chips')).toBe(false)
        expect(isFilterSlotName('cell-name')).toBe(false)
        expect(
            getFilterSlotNames({ 'header-id': 1, 'filter-status': 1, 'filter-chips': 1 }),
        ).toEqual(['filter-status'])
        expect(
            getPrefixedSlotNames({ 'filter-a': 1, 'cell-b': 2, 'row-detail': 3 }, 'filter-'),
        ).toEqual(['filter-a'])

        expect(computeProgressPercent(25, 200)).toBe(13)
        expect(computeProgressPercent(150, 100)).toBe(100)
        expect(computeProgressPercent(-5, 100)).toBe(0)
        expect(computeProgressPercent(5, 0)).toBe(0)
    })

    it('covers dom, http, layout, and batchErrors safely in Node', () => {
        expect(escapeSelectorAttr('a"b\\c')).toBeTruthy()
        expect(isTypingTarget(null)).toBe(false)
        expect(readDocumentHidden()).toBe(false)

        expect(extractXsrfToken()).toBeNull()
        const abortErr = new Error('Aborted')
        abortErr.name = 'AbortError'
        expect(isAbortError(abortErr)).toBe(true)
        expect(isAbortError(new Error('Other'))).toBe(false)

        expect(parseNumericPx('120px')).toBe(120)
        expect(parseNumericPx('80')).toBe(80)
        expect(parseNumericPx('auto')).toBeNull()
        expect(normalizeMaxHeight(480)).toBe('480px')
        expect(shallowEqualNumberRecords({ a: 1 }, { a: 1 })).toBe(true)
        expect(shallowEqualNumberRecords({ a: 1 }, { a: 2 })).toBe(false)
        expect(resolveMobileBreakpointMaxPx('md')).toBe(767)
        expect(resolveMobileBreakpointMaxPx('900px')).toBe(900)

        expect(parseBatchChangeErrorKey('changes.2.payload.amount')).toBe(2)
        expect(parseBatchChangeErrorKey('payload.amount')).toBeNull()
        expect(
            mapBatchErrorsToCellIds(
                { 'changes.0.payload.status': ['Required'], other: ['Ignored'] },
                [{ row_key: 'r1', column: 'status' }],
            ),
        ).toEqual({ 'r1:status': 'Required' })
    })

    it('covers actionFields helpers and cellOptions normalizers', () => {
        expect(evaluateActionFieldCondition({ field: 'kind', operator: '=', value: 1 }, { kind: '1' })).toBe(true)
        expect(evaluateActionFieldCondition({ field: 'kind', operator: 'in', value: ['a', 'b'] }, { kind: 'b' })).toBe(true)
        expect(evaluateActionFieldCondition({ field: 'flag', operator: 'truthy', value: true }, { flag: 1 })).toBe(true)

        const field = {
            name: 'sub',
            label: 'Sub',
            type: 'select' as const,
            visible_when: { field: 'type', operator: '=' as const, value: 'pro' },
            required_when: { field: 'type', operator: '=' as const, value: 'pro' },
            options_map: {
                field: 'type',
                options: { pro: [{ value: 'x', label: 'X' }] },
            },
        }
        expect(isActionFieldVisible(field, { type: 'pro' })).toBe(true)
        expect(isActionFieldRequired(field, { type: 'pro' })).toBe(true)
        expect(resolveActionFieldOptions(field, { type: 'pro' })).toEqual([{ value: 'x', label: 'X' }])

        expect(
            buildInitialFieldValues([
                { name: 'ok', label: 'Ok', type: 'checkbox' },
                { name: 'role', label: 'Role', type: 'text', default: 'member' },
            ]),
        ).toEqual({ ok: false, role: 'member' })
        expect(
            buildQuickCreateFieldValues([{ name: 'role', label: 'Role', type: 'text' }], {
                role: 'admin',
            }),
        ).toEqual({ role: 'admin' })
        expect(cohortsMatch({ org: 1 }, { org: 1 })).toBe(true)
        expect(cohortsMatch({ org: 2 }, { org: 1 })).toBe(false)
        expect(stripErrorKeyPrefix('input.email', ['input.', 'values.'])).toBe('email')
        expect(
            isBulkEditAction({
                key: 'bulk_edit',
                label: 'Bulk Edit',
                type: 'function',
                icon: null,
                confirm: null,
                variant: 'secondary',
                fields: [],
                route: null,
                frontend: null,
            }),
        ).toBe(true)
        expect(
            flattenActions([
                {
                    key: 'grp',
                    label: 'Group',
                    type: 'group',
                    icon: null,
                    confirm: null,
                    variant: 'secondary',
                    fields: [],
                    actions: [
                        {
                            key: 'edit',
                            label: 'Edit',
                            type: 'function',
                            icon: null,
                            confirm: null,
                            variant: 'primary',
                            fields: [],
                            route: null,
                            frontend: null,
                        },
                    ],
                },
            ]).map((a) => a.key),
        ).toEqual(['edit'])

        const opts = normalizeSelectOptions([
            'draft',
            { value: 'live', label: 'Live', tone: 'success' },
        ])
        expect(opts).toEqual([
            { value: 'draft', label: 'draft' },
            { value: 'live', label: 'Live', tone: 'success' },
        ])
        const optMap = new Map(opts.map((o) => [o.value, o]))
        expect(resolveOptionLabel('live', optMap, true, { live: 'Fallback' })).toBe('Live')
        expect(resolveOptionLabel('live', optMap, false, { live: 'Custom' })).toBe('Custom')
        expect(resolveOptionTone('live', optMap, true, { live: 'info' })).toBe('success')
        expect(resolveOptionTone('draft', optMap, false, { draft: 'warning' })).toBe('warning')
    })

    it('covers filterChips, gridLayout, grouping, rowDetail, viewColumns, and dateWindow', () => {
        const payload = createTablePayload()
        const statusFilter = createFilterSchema({
            key: 'status',
            type: 'select',
            options: [{ value: 'open', label: 'Open Stage' }],
        })
        expect(formatFilterChipValue(statusFilter, 'open', payload.schema)).toBe('Open Stage')
        expect(
            formatFilterChipValue(
                createFilterSchema({ key: 'qb', type: 'query_builder' }),
                { combinator: 'and', rules: [{ field: 'id', operator: 'equals', value: '1' }] },
                payload.schema,
            ),
        ).toBe('1 rule (AND)')

        expect(resolveDensityTokens('compact', false).cellPadding).toBe('px-3 py-1.5')
        expect(resolveDensityTokens('compact', true).cellPadding).toContain('text-xs')
        expect(resolveWrapModeClass('nowrap')).toBe('whitespace-nowrap')
        expect(alignmentClass('right')).toBe('text-end')
        expect(headerAlignmentFlexClass('center')).toBe('justify-center')
        expect(fallbackColumnSchema('x').key).toBe('x')
        expect(resolveColumnWidthStyle(createColumnSchema({ key: 'a', width: '100px' }))).toEqual({
            width: '100px',
        })

        expect(
            doesRowMatchGroup(
                createTableRow({ _key: '1', cells: { created_at: '2026-06-15T10:00:00Z' } }),
                { key: '2026-06', label: 'June', count: 1 },
                'created_at',
            ),
        ).toBe(true)

        expect(formatDetailValue(true)).toBe('Yes')
        expect(
            extractKeyValuePairs({ items: [{ label: 'Owner', value: 'Alice' }] }),
        ).toEqual([{ label: 'Owner', value: 'Alice' }])
        expect(
            extractStats({ stats: [{ label: 'Total', value: 5, helper: 'today' }] }),
        ).toEqual([{ label: 'Total', value: '5', helper: 'today' }])
        expect(
            resolveSubTableKey({
                key: 'orders',
                type: 'sub_table',
                title: 'Orders',
                data: { sub_table_key: 'recent_orders' },
            }),
        ).toBe('recent_orders')
        expect(
            resolveSectionComponentProps({
                key: 'c',
                type: 'component',
                data: { props: { compact: true } },
            }),
        ).toEqual({ compact: true })

        const cols = [
            createColumnSchema({ key: 'avatar', component: { name: 'tabula:avatar', props: {}, interactions: [] } }),
            createColumnSchema({ key: 'title', mobile_primary: true }),
            createColumnSchema({ key: 'status', component: { name: 'tabula:badge', props: {}, interactions: [] } }),
            createColumnSchema({ key: 'due', component: { name: 'tabula:date', props: {}, interactions: [] } }),
            createColumnSchema({ key: 'notes' }),
        ]
        expect(findColumnByKey(cols, 'due')?.key).toBe('due')
        expect(resolveOrderedSchemaColumns(cols, ['notes', 'title']).map((c) => c.key)[0]).toBe('notes')
        expect(filterVisibleColumns(cols, { notes: false }).map((c) => c.key)).not.toContain('notes')
        expect(resolveAvatarColumn(cols, cols)?.key).toBe('avatar')
        expect(resolveDateColumn(cols)?.key).toBe('due')
        expect(resolveTimestampColumn(cols, cols, undefined, ['title'])?.key).toBe('due')
        expect(resolveTitleColumn(cols)?.key).toBe('title')
        expect(resolvePrimaryBadgeColumn(cols, { matchBadgeComponents: true })?.key).toBe('status')
        expect(resolveBadgeColumns(cols).map((c) => c.key)).toEqual(['status'])
        expect(
            resolveSubtitleColumn(cols, { excludedKeys: ['avatar', 'title', 'status', 'due'] })?.key,
        ).toBe('notes')
        expect(
            resolveMetaColumns(cols, { excludedKeys: ['avatar', 'title', 'status', 'due'] }).map(
                (c) => c.key,
            ),
        ).toEqual(['notes'])

        expect(DATE_PERIOD_OPTIONS.length).toBe(4)
        expect(stepCalendarAnchor('month', '2026-06-15', 1)).toBe('2026-07-01')
        expect(buildWeekdayHeaders('en')).toHaveLength(7)
        expect(buildCalendarVisibleDays('month', '2026-06-15')).toHaveLength(42)
        expect(
            resolveDateWindowLabel({
                activePeriod: 'month',
                locale: 'en',
                queryDateStart: '2026-06-01',
                queryDateEnd: '2026-06-30',
            }),
        ).toBeTruthy()
        expect(
            resolveCalendarPeriodTitle({ mode: 'day', anchorDay: '2026-06-15', locale: 'en' }),
        ).toContain('2026')
    })
})
