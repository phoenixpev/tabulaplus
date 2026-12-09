// @vitest-environment node
import { describe, expect, it } from 'vitest'
import { createColumnSchema, createTableRow } from '../../../resources/js/testing'
import type { GanttCapacityConfigSchema, GanttViewModeProps } from '../../../resources/js/types/schema'
import {
    MS_PER_DAY,
    buildDependencyEdges,
    buildGanttLanes,
    buildTimeScaleAxis,
    computeLaneCapacity,
    computeSnappedRange,
    resolveVirtualLaneWindow,
    shiftSnappedRangeBySteps,
} from '../../../resources/js/utils/ganttGeometry'

function makeGanttProps(overrides: Partial<GanttViewModeProps> = {}): GanttViewModeProps {
    return {
        start_date_column: 'starts_at',
        end_date_column: 'ends_at',
        title_column: 'title',
        resource_column: 'assignee_id',
        default_period: 'month',
        snap_unit: 'day',
        working_days: [1, 2, 3, 4, 5],
        can_reschedule: true,
        can_resize: true,
        can_reassign: true,
        ...overrides,
    }
}

describe('utils/ganttGeometry', () => {
    describe('buildTimeScaleAxis', () => {
        it('generates 24 hourly ticks for day period and locates todayPct', () => {
            const axis = buildTimeScaleAxis({
                windowStartIso: '2026-06-03',
                windowEndIso: '2026-06-03',
                period: 'day',
                todayIso: '2026-06-03T12:00:00Z',
            })

            expect(axis.ticks).toHaveLength(24)
            expect(axis.groups).toHaveLength(1)
            expect(axis.groups[0]?.spanTicks).toBe(24)
            expect(axis.ticks[0]?.label).toBe('00:00')
            expect(axis.ticks[23]?.label).toBe('23:00')
            expect(axis.ticks[0]?.isToday).toBe(true)
            expect(axis.todayPct).toBeCloseTo(50, 2)
        })

        it('handles leap-year February (29 days), non-leap February (28 days), and DST boundaries without drift', () => {
            const leapFeb = buildTimeScaleAxis({
                windowStartIso: '2024-02-01',
                windowEndIso: '2024-02-29',
                period: 'month',
            })
            expect(leapFeb.ticks).toHaveLength(29)
            expect(leapFeb.ticks[28]?.isoDate).toBe('2024-02-29')

            const commonFeb = buildTimeScaleAxis({
                windowStartIso: '2026-02-01',
                windowEndIso: '2026-02-28',
                period: 'month',
            })
            expect(commonFeb.ticks).toHaveLength(28)
            expect(commonFeb.ticks[27]?.isoDate).toBe('2026-02-28')

            // US Spring-Forward DST transition (2026-03-08)
            const dstSpringWeek = buildTimeScaleAxis({
                windowStartIso: '2026-03-08',
                windowEndIso: '2026-03-14',
                period: 'week',
                timezone: 'America/New_York',
            })
            expect(dstSpringWeek.ticks).toHaveLength(7)
            expect(dstSpringWeek.ticks.map((t) => t.isoDate)).toEqual([
                '2026-03-08',
                '2026-03-09',
                '2026-03-10',
                '2026-03-11',
                '2026-03-12',
                '2026-03-13',
                '2026-03-14',
            ])
            expect(dstSpringWeek.ticks[0]?.isNonWorking).toBe(true) // Sunday
            expect(dstSpringWeek.ticks[1]?.isNonWorking).toBe(false) // Monday

            // US Fall-Back DST transition (2026-11-01)
            const dstFallWeek = buildTimeScaleAxis({
                windowStartIso: '2026-11-01',
                windowEndIso: '2026-11-07',
                period: 'week',
                timezone: 'America/New_York',
                workingDays: null,
            })
            expect(dstFallWeek.ticks).toHaveLength(7)
            expect(dstFallWeek.ticks.every((t) => !t.isNonWorking)).toBe(true)
        })

        it('splits cross-month weeks into separate groups and builds quarter month bands + weekly buckets', () => {
            const crossMonthWeek = buildTimeScaleAxis({
                windowStartIso: '2026-05-31',
                windowEndIso: '2026-06-06',
                period: 'week',
            })
            expect(crossMonthWeek.ticks).toHaveLength(7)
            expect(crossMonthWeek.groups).toHaveLength(2)
            expect(crossMonthWeek.groups[0]?.spanTicks).toBe(1)
            expect(crossMonthWeek.groups[1]?.spanTicks).toBe(6)

            const quarter = buildTimeScaleAxis({
                windowStartIso: '2026-04-01',
                windowEndIso: '2026-06-30',
                period: 'quarter',
            })
            expect(quarter.groups).toHaveLength(3)
            expect(quarter.ticks.length).toBe(13)
            const lastBucket = quarter.ticks[quarter.ticks.length - 1]!
            expect(lastBucket.endMs).toBe(quarter.windowEndMs)
        })
    })

    describe('buildGanttLanes', () => {
        it('merges explicit + dynamic lanes, packs overlapping sub-tracks greedily, marks clipped bars & milestones', () => {
            const axis = buildTimeScaleAxis({
                windowStartIso: '2026-06-01',
                windowEndIso: '2026-06-30',
                period: 'month',
            })

            const viewProps = makeGanttProps({
                resources: [
                    { key: '1', label: 'Ada', capacity: 8 },
                    { key: '2', label: 'Grace', capacity: 8 },
                ],
                allow_unassigned_reassign: true,
                progress_column: 'progress',
            })

            const rows = [
                // 5 simultaneously overlapping bars in lane '1' + 1 contiguous bar reusing track 0
                createTableRow({
                    _key: 't1',
                    cells: { title: 'T1', starts_at: '2026-05-28', ends_at: '2026-06-05', progress: 120 },
                    meta: { gantt: { resource_key: '1', resource_label: 'Ada', is_milestone: false, progress: 100, effort: 8, depends_on: [], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                createTableRow({
                    _key: 't2',
                    cells: { title: 'T2', starts_at: '2026-06-02', ends_at: '2026-06-06' },
                    meta: { gantt: { resource_key: '1', resource_label: 'Ada', is_milestone: false, progress: 50, effort: 8, depends_on: [], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                createTableRow({
                    _key: 't3',
                    cells: { title: 'T3', starts_at: '2026-06-02', ends_at: '2026-06-04' },
                    meta: { gantt: { resource_key: '1', resource_label: 'Ada', is_milestone: false, progress: null, effort: null, depends_on: [], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                createTableRow({
                    _key: 't4',
                    cells: { title: 'T4', starts_at: '2026-06-03', ends_at: '2026-06-08' },
                    meta: { gantt: { resource_key: '1', resource_label: 'Ada', is_milestone: false, progress: 0, effort: null, depends_on: [], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                createTableRow({
                    _key: 't5',
                    cells: { title: 'T5', starts_at: '2026-06-03', ends_at: '2026-06-05' },
                    meta: { gantt: { resource_key: '1', resource_label: 'Ada', is_milestone: false, progress: null, effort: null, depends_on: [], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                // Contiguous with T1 (starts 2026-06-05 after T1 ends 2026-06-05) and clipped on end
                createTableRow({
                    _key: 't6',
                    cells: { title: 'T6', starts_at: '2026-06-05', ends_at: '2026-07-05' },
                    meta: { gantt: { resource_key: '1', resource_label: 'Ada', is_milestone: false, progress: null, effort: null, depends_on: [], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                // Milestone in dynamic lane '3'
                createTableRow({
                    _key: 'm1',
                    cells: { title: 'Release', starts_at: '2026-06-15', ends_at: '2026-06-15' },
                    meta: { gantt: { resource_key: '3', resource_label: 'Linus', is_milestone: true, progress: null, effort: null, depends_on: [], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
            ]

            const lanes = buildGanttLanes({
                rows,
                axis,
                viewProps,
                columns: [createColumnSchema({ key: 'title', label: 'Title' })],
            })

            expect(lanes.map((l) => l.key)).toEqual(['1', '2', '3', ''])
            const adaLane = lanes[0]!
            expect(adaLane.trackCount).toBe(5)
            expect(adaLane.bars).toHaveLength(6)

            const t1 = adaLane.bars.find((b) => b.rowKey === 't1')!
            expect(t1.clippedStart).toBe(true)
            expect(t1.clippedEnd).toBe(false)
            expect(t1.trackIndex).toBe(0)

            const t6 = adaLane.bars.find((b) => b.rowKey === 't6')!
            expect(t6.clippedStart).toBe(false)
            expect(t6.clippedEnd).toBe(true)
            expect(t6.trackIndex).toBe(0) // reused track 0 after t1 ended

            const graceLane = lanes[1]!
            expect(graceLane.bars).toHaveLength(0)
            expect(graceLane.topPx).toBe(adaLane.heightPx)

            const linusLane = lanes[2]!
            const milestone = linusLane.bars[0]!
            expect(milestone.isMilestone).toBe(true)
            expect(milestone.widthPct).toBe(0)
            expect(milestone.canResize).toBe(false)

            expect(lanes[3]?.isUnassigned).toBe(true)
        })

        it('enforces minimum 1.5% visual bar width and supports collapsed lanes', () => {
            const axis = buildTimeScaleAxis({
                windowStartIso: '2026-04-01',
                windowEndIso: '2026-06-30',
                period: 'quarter',
            })
            const viewProps = makeGanttProps()
            const rows = [
                createTableRow({
                    _key: 'short',
                    cells: { title: 'Tiny', starts_at: '2026-06-30', ends_at: '2026-06-30' },
                    meta: { gantt: { resource_key: 'r1', resource_label: 'R1', is_milestone: false, progress: null, effort: null, depends_on: [], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
            ]

            const expanded = buildGanttLanes({ rows, axis, viewProps })
            const bar = expanded[0]!.bars[0]!
            expect(bar.widthPct).toBeGreaterThanOrEqual(1.5)
            expect(bar.leftPct + bar.widthPct).toBeLessThanOrEqual(100)

            const collapsed = buildGanttLanes({
                rows,
                axis,
                viewProps,
                collapsedKeys: new Set(['r1']),
            })
            expect(collapsed[0]?.collapsed).toBe(true)
            expect(collapsed[0]?.bars).toHaveLength(0)
            expect(collapsed[0]?.taskCount).toBe(1)
        })
    })

    describe('buildDependencyEdges', () => {
        it('routes normal & overlapping FS detours, deduplicates, ignores self/missing/collapsed, flags 2-node and 3-node cycles, and mirrors RTL', () => {
            const axis = buildTimeScaleAxis({
                windowStartIso: '2026-06-01',
                windowEndIso: '2026-06-15',
                period: 'month',
            })
            const viewProps = makeGanttProps({ has_dependencies: true })
            const rows = [
                createTableRow({
                    _key: 'x',
                    cells: { title: 'Feed', starts_at: '2026-06-01', ends_at: '2026-06-02' },
                    meta: { gantt: { resource_key: 'r1', resource_label: 'R1', is_milestone: false, progress: null, effort: null, depends_on: [], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                // 3-node cycle a -> b -> c -> a, plus self-loop, duplicate, missing
                createTableRow({
                    _key: 'a',
                    cells: { title: 'A', starts_at: '2026-06-03', ends_at: '2026-06-05' },
                    meta: { gantt: { resource_key: 'r1', resource_label: 'R1', is_milestone: false, progress: null, effort: null, depends_on: ['x', 'c', 'a', 'missing_key'], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                createTableRow({
                    _key: 'b',
                    cells: { title: 'B', starts_at: '2026-06-04', ends_at: '2026-06-07' }, // overlaps A -> tight detour
                    meta: { gantt: { resource_key: 'r1', resource_label: 'R1', is_milestone: false, progress: null, effort: null, depends_on: ['a', 'a'], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                createTableRow({
                    _key: 'c',
                    cells: { title: 'C', starts_at: '2026-06-08', ends_at: '2026-06-10' },
                    meta: { gantt: { resource_key: 'r2', resource_label: 'R2', is_milestone: false, progress: null, effort: null, depends_on: ['b'], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                // 2-node cycle d <-> e
                createTableRow({
                    _key: 'd',
                    cells: { title: 'D', starts_at: '2026-06-11', ends_at: '2026-06-12' },
                    meta: { gantt: { resource_key: 'r2', resource_label: 'R2', is_milestone: false, progress: null, effort: null, depends_on: ['e'], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                createTableRow({
                    _key: 'e',
                    cells: { title: 'E', starts_at: '2026-06-13', ends_at: '2026-06-14' },
                    meta: { gantt: { resource_key: 'r2', resource_label: 'R2', is_milestone: false, progress: null, effort: null, depends_on: ['d'], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
            ]

            const lanes = buildGanttLanes({ rows, axis, viewProps })
            const edgesLtr = buildDependencyEdges(lanes, { containerWidthPx: 1000, dir: 'ltr' })

            expect(edgesLtr.map((e) => e.id).sort()).toEqual([
                'a->b',
                'b->c',
                'c->a',
                'd->e',
                'e->d',
                'x->a',
            ])

            const feedEdge = edgesLtr.find((e) => e.id === 'x->a')!
            expect(feedEdge.isCyclic).toBe(false)
            expect(feedEdge.path).toContain('M ')

            expect(edgesLtr.find((e) => e.id === 'a->b')?.isCyclic).toBe(true)
            expect(edgesLtr.find((e) => e.id === 'b->c')?.isCyclic).toBe(true)
            expect(edgesLtr.find((e) => e.id === 'c->a')?.isCyclic).toBe(true)
            expect(edgesLtr.find((e) => e.id === 'd->e')?.isCyclic).toBe(true)
            expect(edgesLtr.find((e) => e.id === 'e->d')?.isCyclic).toBe(true)

            // RTL mirroring
            const edgesRtl = buildDependencyEdges(lanes, { containerWidthPx: 1000, dir: 'rtl' })
            const feedEdgeRtl = edgesRtl.find((e) => e.id === 'x->a')!
            expect(feedEdgeRtl.predX).toBeCloseTo(1000 - feedEdge.predX, 3)
            expect(feedEdgeRtl.succX).toBeCloseTo(1000 - feedEdge.succX, 3)

            // Collapsing r2 drops edges touching c/d/e
            const collapsedLanes = buildGanttLanes({
                rows,
                axis,
                viewProps,
                collapsedKeys: new Set(['r2']),
            })
            const collapsedEdges = buildDependencyEdges(collapsedLanes, { containerWidthPx: 1000 })
            expect(collapsedEdges.map((e) => e.id).sort()).toEqual(['a->b', 'x->a'])
            expect(collapsedEdges.find((e) => e.id === 'a->b')?.isCyclic).toBe(false)
        })
    })

    describe('computeLaneCapacity', () => {
        it('aggregates working-day effort, supports per-resource overrides, weekend fallback, per=week, and threshold classification', () => {
            const axis = buildTimeScaleAxis({
                windowStartIso: '2026-06-01', // Monday
                windowEndIso: '2026-06-07', // Sunday
                period: 'week',
                workingDays: [1, 2, 3, 4, 5],
            })

            const capacityConfig: GanttCapacityConfigSchema = {
                enabled: true,
                effort_column: 'hours',
                unit: 'h',
                default_capacity: 8,
                per: 'day',
                warning_threshold: 0.85,
                danger_threshold: 1.0,
            }

            const viewProps = makeGanttProps({
                resources: [
                    { key: '1', label: 'Ada', capacity: 8 },
                    { key: '2', label: 'Grace', capacity: 4 },
                ],
                capacity: capacityConfig,
            })

            const rows = [
                // Mon..Wed (3 working days), 24h => 8h/day => ratio 1.0 => 'warning' (not > 1.0)
                createTableRow({
                    _key: 'w1',
                    cells: { title: 'W1', starts_at: '2026-06-01', ends_at: '2026-06-04', hours: 24 },
                    meta: { gantt: { resource_key: '1', resource_label: 'Ada', is_milestone: false, progress: null, effort: 24, depends_on: [], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                // Overlaps Tuesday with +4h => Tuesday = 12h => ratio 1.5 => 'danger'
                createTableRow({
                    _key: 'w2',
                    cells: { title: 'W2', starts_at: '2026-06-02', ends_at: '2026-06-03', hours: 4 },
                    meta: { gantt: { resource_key: '1', resource_label: 'Ada', is_milestone: false, progress: null, effort: 4, depends_on: [], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                // Weekend-only task (Sat-Sun, 2026-06-06..2026-06-08): falls back to 2 weekend calendar days => 4h/day
                createTableRow({
                    _key: 'wknd',
                    cells: { title: 'Patch', starts_at: '2026-06-06', ends_at: '2026-06-08', hours: 8 },
                    meta: { gantt: { resource_key: '1', resource_label: 'Ada', is_milestone: false, progress: null, effort: 8, depends_on: [], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
                // Lane 2 override capacity = 4h/day, allocated = 3h on Thu => 0.75 => 'ok'
                createTableRow({
                    _key: 'g1',
                    cells: { title: 'G1', starts_at: '2026-06-04', ends_at: '2026-06-05', hours: 3 },
                    meta: { gantt: { resource_key: '2', resource_label: 'Grace', is_milestone: false, progress: null, effort: 3, depends_on: [], can_reschedule: true, can_resize: true, can_reassign: true } },
                }),
            ]

            const lanes = buildGanttLanes({ rows, axis, viewProps })
            const cap = computeLaneCapacity(lanes, axis, capacityConfig, [1, 2, 3, 4, 5])

            const ada = cap.get('1')!
            expect(ada.status).toBe('danger')
            expect(ada.peakPct).toBe(150)

            const monCell = ada.cells.find((c) => c.tickKey === '2026-06-01')!
            expect(monCell.allocated).toBeCloseTo(8, 3)
            expect(monCell.status).toBe('warning') // 1.0 >= 0.85 and <= 1.0

            const tueCell = ada.cells.find((c) => c.tickKey === '2026-06-02')!
            expect(tueCell.allocated).toBeCloseTo(12, 3)
            expect(tueCell.status).toBe('danger')

            const satCell = ada.cells.find((c) => c.tickKey === '2026-06-06')!
            expect(satCell.allocated).toBeCloseTo(4, 3)
            expect(satCell.status).toBe('ok')

            const grace = cap.get('2')!
            expect(grace.status).toBe('ok')
            expect(grace.peakPct).toBe(75)

            // per = 'week' (40h / 5 working days = 8h/day)
            const weeklyCap = computeLaneCapacity(
                lanes,
                axis,
                { ...capacityConfig, default_capacity: 40, per: 'week' },
                [1, 2, 3, 4, 5],
            )
            expect(weeklyCap.get('1')?.cells.find((c) => c.tickKey === '2026-06-01')?.allocated).toBeCloseTo(8, 3)
        })
    })

    describe('computeSnappedRange & shiftSnappedRangeBySteps', () => {
        it('snaps LTR and RTL pixel deltas to discrete UTC days without DST drift and clamps resize', () => {
            const startMs = Date.UTC(2026, 2, 7) // 2026-03-07 (day before US DST)
            const endMs = Date.UTC(2026, 2, 10) // 2026-03-10
            const windowDurationMs = 10 * MS_PER_DAY

            // +200px on 1000px grid => +2 days => 2026-03-09 .. 2026-03-12
            const ltrMove = computeSnappedRange({
                action: 'reschedule',
                startMs,
                endMs,
                dxPx: 200,
                gridWidthPx: 1000,
                windowDurationMs,
                snapUnit: 'day',
                dir: 'ltr',
            })
            expect(ltrMove.startDate).toBe('2026-03-09')
            expect(ltrMove.endDate).toBe('2026-03-12')

            // In RTL, +200px moves backward (-2 days) => 2026-03-05 .. 2026-03-08
            const rtlMove = computeSnappedRange({
                action: 'reschedule',
                startMs,
                endMs,
                dxPx: 200,
                gridWidthPx: 1000,
                windowDurationMs,
                snapUnit: 'day',
                dir: 'rtl',
            })
            expect(rtlMove.startDate).toBe('2026-03-05')
            expect(rtlMove.endDate).toBe('2026-03-08')

            // Resizing end handle aggressively negative clamps to min 1 day after start
            const clampedEnd = computeSnappedRange({
                action: 'resize',
                edge: 'end',
                startMs,
                endMs,
                dxPx: -900,
                gridWidthPx: 1000,
                windowDurationMs,
                snapUnit: 'day',
            })
            expect(clampedEnd.startDate).toBe('2026-03-07')
            expect(clampedEnd.endDate).toBe('2026-03-08')

            // Hourly snap unit emits ISO timestamps
            const hourMove = shiftSnappedRangeBySteps({
                action: 'reschedule',
                startMs: Date.UTC(2026, 5, 3, 9, 0, 0),
                endMs: Date.UTC(2026, 5, 3, 12, 0, 0),
                stepDelta: 3,
                snapUnit: 'hour',
            })
            expect(hourMove.startDate).toBe('2026-06-03T12:00:00Z')
            expect(hourMove.endDate).toBe('2026-06-03T15:00:00Z')
        })
    })

    describe('resolveVirtualLaneWindow', () => {
        it('disables virtualization for <= 30 lanes and <= 80 tracks, and slices with 4-lane overscan above threshold', () => {
            const axis = buildTimeScaleAxis({
                windowStartIso: '2026-06-01',
                windowEndIso: '2026-06-30',
                period: 'month',
            })

            const smallLanes = buildGanttLanes({
                rows: [],
                axis,
                viewProps: makeGanttProps({
                    resources: Array.from({ length: 10 }, (_, i) => ({
                        key: String(i + 1),
                        label: `Res ${i + 1}`,
                    })),
                }),
            })
            const smallWin = resolveVirtualLaneWindow(smallLanes, 0, 600)
            expect(smallWin.virtualized).toBe(false)
            expect(smallWin.startIndex).toBe(0)
            expect(smallWin.endIndex).toBe(10)

            const manyLanes = buildGanttLanes({
                rows: [],
                axis,
                viewProps: makeGanttProps({
                    resources: Array.from({ length: 150 }, (_, i) => ({
                        key: String(i + 1),
                        label: `Res ${i + 1}`,
                    })),
                }),
            })
            const scrolledWin = resolveVirtualLaneWindow(manyLanes, 1000, 400, 4)
            expect(scrolledWin.virtualized).toBe(true)
            expect(scrolledWin.startIndex).toBeGreaterThan(0)
            expect(scrolledWin.endIndex).toBeLessThan(150)
            expect(scrolledWin.offsetTopPx).toBe(manyLanes[scrolledWin.startIndex]!.topPx)
            expect(scrolledWin.offsetTopPx + scrolledWin.offsetBottomPx).toBeLessThan(
                scrolledWin.totalHeightPx,
            )
        })
    })
})
