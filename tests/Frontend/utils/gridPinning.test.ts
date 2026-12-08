// @vitest-environment node
import { describe, expect, it } from 'vitest'
import { createColumnSchema } from '../../../resources/js/testing'
import {
    computePinnedLayout,
    getColumnPinZone,
    getLeadingUtilityPinnedClass,
    getPinEdgeAttr,
    getPinnedColumnClass,
    getPinnedColumnOffsetStyle,
    getPinnedSurfaceClass,
    getPinnedZClass,
    getRowActionsPinnedClass,
    resolvePinnedColumnWidthPx,
} from '../../../resources/js/utils/gridPinning'

describe('utils/gridPinning', () => {
    it('identifies pin zones and resolves pinned column widths in strict fallback order', () => {
        const pinning = { start: ['id', 'name'], end: ['total'] }
        expect(getColumnPinZone(pinning, 'id')).toBe('start')
        expect(getColumnPinZone(pinning, 'total')).toBe('end')
        expect(getColumnPinZone(pinning, 'email')).toBe('center')

        const col = createColumnSchema({ key: 'name', width: '180px', min_width: '120px' })
        expect(
            resolvePinnedColumnWidthPx(col, { measuredWidth: 210, sizedWidth: 190, tanstackSize: 150 }),
        ).toBe(210)
        expect(
            resolvePinnedColumnWidthPx(col, { sizedWidth: 190, tanstackSize: 150 }),
        ).toBe(190)
        expect(resolvePinnedColumnWidthPx(col, { tanstackSize: 150 })).toBe(180)
        expect(
            resolvePinnedColumnWidthPx(
                createColumnSchema({ key: 'email', min_width: '90px' }),
                { tanstackSize: 150 },
            ),
        ).toBe(90)
        expect(
            resolvePinnedColumnWidthPx(createColumnSchema({ key: 'notes' }), { tanstackSize: 165 }),
        ).toBe(165)
        expect(resolvePinnedColumnWidthPx(undefined, {})).toBe(150)
    })

    it('computes cumulative start utility + column offsets and right-to-left end offsets', () => {
        const layout = computePinnedLayout({
            startColumns: [
                { id: 'id', width: 80 },
                { id: 'name', width: 200 },
            ],
            endColumns: [
                { id: 'subtotal', width: 110 },
                { id: 'total', width: 130 },
            ],
            isMinimal: false,
            flags: {
                reorder: true,
                rowPinning: false,
                selection: true,
                expanding: true,
                rowActions: true,
            },
            utilWidths: {
                reorder: 50,
                selection: 40,
                expanding: 38,
                rowActions: 100,
            },
        })

        expect(layout.leadingOffsets).toEqual({
            reorder: 0,
            selection: 50,
            expanding: 90,
        })
        expect(layout.startColumnOffsets).toEqual({
            id: 128,
            name: 208,
        })
        expect(layout.rowActionsOffset).toBe(0)
        expect(layout.endColumnOffsets).toEqual({
            total: 100,
            subtotal: 230,
        })
        expect(layout.lastStartPinnedId).toBe('name')
        expect(layout.firstEndPinnedId).toBe('subtotal')

        expect(getPinEdgeAttr('name', layout)).toBe('start')
        expect(getPinEdgeAttr('subtotal', layout)).toBe('end')
        expect(getPinEdgeAttr('id', layout)).toBeUndefined()

        expect(getPinnedColumnOffsetStyle('start', 'name', layout)).toEqual({
            insetInlineStart: '208px',
        })
        expect(getPinnedColumnOffsetStyle('end', 'subtotal', layout)).toEqual({
            insetInlineEnd: '230px',
        })
        expect(getPinnedColumnOffsetStyle(false, 'email', layout)).toBeUndefined()
    })

    it('builds sticky surface, z-index, edge shadow, and utility classes cleanly', () => {
        expect(getPinnedSurfaceClass('thead', false)).toBe('bg-tabula-surface-subtle')
        expect(getPinnedSurfaceClass('thead', true)).toBe('bg-tabula-surface')
        expect(getPinnedSurfaceClass('tbody', false)).toBe('bg-tabula-surface')
        expect(getPinnedZClass('thead', true)).toBe('z-30')
        expect(getPinnedZClass('thead', false)).toBe('z-20')
        expect(getPinnedZClass('tbody', true)).toBe('z-10')

        const startEdgeCls = getPinnedColumnClass('start', {
            isEdge: true,
            section: 'tbody',
            isMinimal: false,
            hasMaxHeight: false,
        })
        expect(startEdgeCls).toContain('sticky z-10 bg-tabula-surface border-e')
        expect(startEdgeCls).toContain('shadow-[4px_0_8px_-4px')

        const endNonEdgeCls = getPinnedColumnClass('end', {
            isEdge: false,
            section: 'thead',
            isMinimal: true,
            hasMaxHeight: true,
        })
        expect(endNonEdgeCls).toContain('sticky z-30 bg-tabula-surface border-s')
        expect(endNonEdgeCls).not.toContain('shadow-')

        const layout = computePinnedLayout({
            startColumns: [{ id: 'id', width: 80 }],
            endColumns: [{ id: 'total', width: 100 }],
            isMinimal: false,
            flags: {
                reorder: false,
                rowPinning: false,
                selection: true,
                expanding: false,
                rowActions: true,
            },
        })
        expect(getLeadingUtilityPinnedClass(layout, 'selection', 'tbody', false, false)).toContain(
            'sticky z-10 bg-tabula-surface border-e',
        )
        expect(getLeadingUtilityPinnedClass(layout, 'reorder', 'tbody', false, false)).toBe('')
        expect(getRowActionsPinnedClass(layout, 'tbody', false, false, true)).toContain('z-30')
    })
})
