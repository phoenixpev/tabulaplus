// @vitest-environment node
import { describe, expect, it } from 'vitest'
import type { QueryBuilderFieldSchema } from '../../../resources/js/types/schema'
import {
    OPERATORS_BY_TYPE,
    UNARY_OPERATORS,
    countLeafRules,
    defaultValueForOperator,
    getBetweenPair,
    getMultiValues,
    getOperatorsForField,
    getScalarString,
    isFieldSchemaCandidate,
    isRuleGroup,
    isRuleLeaf,
    normalizeGroup,
} from '../../../resources/js/utils/queryBuilder'

describe('utils/queryBuilder', () => {
    it('identifies field schemas, rule groups, and rule leaves safely', () => {
        expect(isFieldSchemaCandidate({ key: 'status', label: 'Status', type: 'enum' })).toBe(true)
        expect(isFieldSchemaCandidate({ key: 'status' })).toBe(false)
        expect(isFieldSchemaCandidate(null)).toBe(false)

        const group = { combinator: 'or', rules: [] }
        const leaf = { field: 'status', operator: 'equals', value: 'paid' }
        expect(isRuleGroup(group)).toBe(true)
        expect(isRuleGroup(leaf)).toBe(false)
        expect(isRuleLeaf(leaf)).toBe(true)
        expect(isRuleLeaf(group)).toBe(false)
        expect(isRuleLeaf(null)).toBe(false)
    })

    it('normalizes groups and recursively counts leaf rules inside nested groups', () => {
        expect(normalizeGroup(null)).toEqual({ combinator: 'and', rules: [] })
        const normalized = normalizeGroup({
            combinator: 'or',
            rules: [
                { field: 'a', operator: 'equals', value: '1' },
                {
                    combinator: 'and',
                    rules: [
                        { field: 'b', operator: 'gt', value: 10 },
                        { field: 'c', operator: 'is_true', value: null },
                    ],
                },
            ],
        })
        expect(normalized.combinator).toBe('or')
        expect(countLeafRules(normalized)).toBe(3)
    })

    it('resolves operators and default values across field types and unary/range/multi operators', () => {
        const enumField: QueryBuilderFieldSchema = {
            key: 'status',
            label: 'Status',
            type: 'enum',
            options: [
                { value: 'open', label: 'Open' },
                { value: 'closed', label: 'Closed' },
            ],
        }
        const customField: QueryBuilderFieldSchema = {
            key: 'code',
            label: 'Code',
            type: 'text',
            operators: ['equals'],
        }

        expect(getOperatorsForField(undefined)).toEqual(OPERATORS_BY_TYPE.text)
        expect(getOperatorsForField(enumField)).toEqual(OPERATORS_BY_TYPE.enum)
        expect(getOperatorsForField(customField)).toEqual(['equals'])

        expect(UNARY_OPERATORS.has('is_empty')).toBe(true)
        expect(defaultValueForOperator(enumField, 'is_empty')).toBeNull()
        expect(defaultValueForOperator(enumField, 'between')).toEqual(['', ''])
        expect(defaultValueForOperator(enumField, 'in')).toEqual([])
        expect(defaultValueForOperator(enumField, 'equals')).toBe('open')
        expect(defaultValueForOperator(customField, 'equals')).toBe('')
    })

    it('extracts between pairs, multi values, and scalar strings cleanly', () => {
        expect(getBetweenPair([10, 20])).toEqual(['10', '20'])
        expect(getBetweenPair({ min: 5, max: 15 })).toEqual(['5', '15'])
        expect(getBetweenPair({ from: '2026-01-01', to: '2026-01-31' })).toEqual([
            '2026-01-01',
            '2026-01-31',
        ])
        expect(getBetweenPair(null)).toEqual(['', ''])

        expect(getMultiValues(['a', 'b'])).toEqual(['a', 'b'])
        expect(getMultiValues('single')).toEqual([])

        expect(getScalarString('hello')).toBe('hello')
        expect(getScalarString(42)).toBe('42')
        expect(getScalarString(['a'])).toBe('')
        expect(getScalarString({ min: 1 })).toBe('')
        expect(getScalarString(null)).toBe('')
    })
})
