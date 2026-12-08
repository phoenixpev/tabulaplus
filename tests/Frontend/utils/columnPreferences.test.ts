// @vitest-environment node
import { describe, expect, it } from 'vitest'
import { createColumnSchema, createTablePayload } from '../../../resources/js/testing'
import {
    VALID_DENSITIES,
    VALID_WRAP_MODES,
    buildSchemaDefaultColumnState,
    mergeColumnOrder,
    parseStoredPreferences,
    reconcileColumnPreferences,
    resolveDefaultWrapMode,
    resolveInitialOrder,
    resolveInitialPinning,
    resolveInitialVisibility,
    toStringArray,
    toTanStackPinning,
} from '../../../resources/js/utils/columnPreferences'

describe('utils/columnPreferences', () => {
    it('parses valid preference envelopes and rejects corrupt or out-of-range fields', () => {
        expect(VALID_DENSITIES.has('compact')).toBe(true)
        expect(VALID_WRAP_MODES.has('wrap')).toBe(true)
        expect(toStringArray(['a', '', 123, 'a', 'b'])).toEqual(['a', 'b'])

        expect(parseStoredPreferences('{bad json')).toBeNull()
        expect(parseStoredPreferences('[1,2,3]')).toBeNull()

        const parsed = parseStoredPreferences(
            JSON.stringify({
                density: 'spacious',
                per_page: 25,
                wrap_mode: 'wrap',
                columns: {
                    visible: ['id', 'name', 'id'],
                    order: ['name', 'id'],
                    pinned: { left: ['id'], right: ['actions'] },
                    widths: { id: 120, bad: -10, nope: '200' },
                },
            }),
        )

        expect(parsed).toEqual({
            density: 'spacious',
            per_page: 25,
            wrap_mode: 'wrap',
            columns: {
                visible: ['id', 'name'],
                order: ['name', 'id'],
                pinned: { left: ['id'], right: ['actions'] },
                widths: { id: 120 },
            },
        })
    })

    it('builds schema defaults and reconciles added/locked/pinnable/resized columns safely', () => {
        const columns = [
            createColumnSchema({
                key: 'id',
                pinnable: true,
                default_pin: 'left',
                toggleable: false,
                min_width: '60px',
                max_width: '200px',
            }),
            createColumnSchema({
                key: 'name',
                wrap: 'wrap',
                min_width: '100px',
            }),
            createColumnSchema({
                key: 'secret',
                hidden_by_default: true,
                pinnable: false,
            }),
            createColumnSchema({
                key: 'added_later',
                pinnable: true,
                default_pin: 'right',
            }),
        ]

        const payload = createTablePayload({
            columns,
            schema: {
                default_density: 'compact',
                default_per_page: 15,
                per_page_options: [10, 15, 25],
            },
        })

        expect(resolveDefaultWrapMode(payload.schema)).toBe('wrap')

        const defaults = buildSchemaDefaultColumnState(payload.schema)
        expect(defaults.visibility).toEqual({
            id: true,
            name: true,
            secret: false,
            added_later: true,
        })
        expect(defaults.pinning).toEqual({ start: ['id'], end: ['added_later'] })
        expect(defaults.density).toBe('compact')

        const reconciled = reconcileColumnPreferences(
            {
                density: 'comfortable',
                per_page: 999,
                columns: {
                    visible: ['name'],
                    order: ['name', 'removed_col', 'id', 'secret'],
                    pinned: {
                        left: ['secret', 'id', 'id'],
                        right: ['id', 'added_later'],
                    },
                    widths: {
                        id: 9999,
                        name: 20,
                        removed_col: 150,
                    },
                },
            },
            payload.schema,
        )

        expect(reconciled.order).toEqual(['name', 'id', 'secret', 'added_later'])
        expect(reconciled.visibility).toEqual({
            id: true,
            name: true,
            secret: false,
            added_later: true,
        })
        expect(reconciled.pinning).toEqual({
            start: ['id'],
            end: ['added_later'],
        })
        expect(reconciled.sizing).toEqual({
            id: 200,
            name: 100,
        })
        expect(reconciled.perPage).toBeNull()
        expect(reconciled.density).toBe('comfortable')
    })

    it('resolves initial payload visibility, order, pinning, and column-set order merges', () => {
        const payload = createTablePayload({
            columns: [
                createColumnSchema({ key: 'id', default_pin: 'left' }),
                createColumnSchema({ key: 'name' }),
                createColumnSchema({ key: 'email', hidden_by_default: true }),
            ],
            dynamic: {
                preferences: {
                    columns: {
                        visible: ['name'],
                        order: ['name', 'email'],
                        pinned: { left: ['name'], right: [] },
                    },
                },
            },
        })

        expect(toTanStackPinning({ left: ['a'], right: ['b'] })).toEqual({
            start: ['a'],
            end: ['b'],
        })
        expect(resolveInitialVisibility(payload)).toEqual({
            id: false,
            name: true,
            email: false,
        })
        expect(resolveInitialOrder(payload)).toEqual(['name', 'email', 'id'])
        expect(resolveInitialPinning(payload)).toEqual({ start: ['name'], end: [] })
        expect(mergeColumnOrder(['email', 'unknown', 'email'], ['id', 'name', 'email'])).toEqual([
            'email',
            'id',
            'name',
        ])
    })
})
