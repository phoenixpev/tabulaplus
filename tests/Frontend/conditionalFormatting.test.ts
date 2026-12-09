import { describe, expect, it } from 'vitest'
import { createTableRow } from '../../resources/js/testing/createTablePayload'
import type { FormattingFieldSchema, FormattingOperator } from '../../resources/js/types/schema'
import type { ConditionalFormattingRule, TableRow } from '../../resources/js/types/wire'
import {
    countFormattingPredicates,
    countRuleMatches,
    createDefaultFormattingConditionLeaf,
    createEmptyFormattingRule,
    evaluateFormattingForRows,
    formattingOperatorLabelKey,
    type FormattingEvalContext,
} from '../../resources/js/utils/conditionalFormatting'

const NUMBER_OPS: FormattingOperator[] = [
    'equals',
    'not_equals',
    'gt',
    'gte',
    'lt',
    'lte',
    'between',
    'is_null',
    'is_not_null',
]

const TEXT_OPS: FormattingOperator[] = [
    'equals',
    'not_equals',
    'contains',
    'not_contains',
    'starts_with',
    'ends_with',
    'in',
    'not_in',
    'is_null',
    'is_not_null',
    'is_empty',
    'is_not_empty',
]

const ENUM_OPS: FormattingOperator[] = [
    'equals',
    'not_equals',
    'in',
    'not_in',
    'is_null',
    'is_not_null',
    'is_empty',
    'is_not_empty',
]

const DATE_OPS: FormattingOperator[] = [
    'on',
    'before',
    'after',
    'between',
    'within_days',
    'in_last_days',
    'in_next_days',
    'is_today',
    'is_past',
    'is_future',
    'is_null',
    'is_not_null',
]

const BOOLEAN_OPS: FormattingOperator[] = ['is_true', 'is_false', 'is_null', 'is_not_null']

function buildDefaultFields(): Map<string, FormattingFieldSchema> {
    const fields: FormattingFieldSchema[] = [
        {
            key: 'name',
            label: 'Name',
            type: 'text',
            operators: TEXT_OPS,
            column_compare_operators: ['equals', 'not_equals'],
        },
        {
            key: 'code',
            label: 'Code',
            type: 'text',
            operators: TEXT_OPS,
            column_compare_operators: ['equals', 'not_equals'],
        },
        {
            key: 'status',
            label: 'Status',
            type: 'enum',
            operators: ENUM_OPS,
            column_compare_operators: ['equals', 'not_equals'],
            options: [
                { value: 'pending', label: 'Pending' },
                { value: 'paid', label: 'Paid' },
                { value: 'review', label: 'Review' },
            ],
        },
        {
            key: 'amount',
            label: 'Amount',
            type: 'number',
            operators: NUMBER_OPS,
            column_compare_operators: ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte'],
        },
        {
            key: 'total_cents',
            label: 'Total',
            type: 'number',
            operators: NUMBER_OPS,
            column_compare_operators: ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte'],
            multiplier: 100,
        },
        {
            key: 'budget_cents',
            label: 'Budget',
            type: 'number',
            operators: NUMBER_OPS,
            column_compare_operators: ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte'],
            multiplier: 100,
        },
        {
            key: 'due_date',
            label: 'Due Date',
            type: 'date',
            operators: DATE_OPS,
            column_compare_operators: ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte'],
        },
        {
            key: 'promised_at',
            label: 'Promised At',
            type: 'date',
            operators: DATE_OPS,
            column_compare_operators: ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte'],
        },
        {
            key: 'is_vip',
            label: 'VIP',
            type: 'boolean',
            operators: BOOLEAN_OPS,
            column_compare_operators: ['equals', 'not_equals'],
        },
        {
            key: 'is_verified',
            label: 'Verified',
            type: 'boolean',
            operators: BOOLEAN_OPS,
            column_compare_operators: ['equals', 'not_equals'],
        },
    ]
    return new Map(fields.map((f) => [f.key, f]))
}

function makeCtx(overrides: Partial<FormattingEvalContext> = {}): FormattingEvalContext {
    return {
        nowIso: '2026-06-15T14:30:00Z',
        timezone: 'UTC',
        fieldsByKey: buildDefaultFields(),
        precedence: 'user_wins',
        mergeStrategy: 'first_match',
        ...overrides,
    }
}

function makeRule(
    overrides: Partial<ConditionalFormattingRule> & { id?: string },
): ConditionalFormattingRule {
    return {
        id: overrides.id ?? 'r1',
        name: overrides.name ?? 'Rule 1',
        enabled: overrides.enabled ?? true,
        priority: overrides.priority ?? 0,
        scope: overrides.scope ?? 'row',
        target_column: overrides.target_column ?? null,
        condition: overrides.condition ?? {
            combinator: 'and',
            rules: [{ field: 'status', operator: 'equals', value_type: 'literal', value: 'paid' }],
        },
        style: overrides.style ?? {
            tone: 'success',
            palette: null,
            emphasis: 'tinted',
            font_weight: null,
            text_decoration: null,
            indicator: null,
            tooltip: null,
        },
    }
}

describe('conditionalFormatting evaluator', () => {
    it('evaluates text and enum operators including null, empty, and UTF-8 case-insensitive matching', () => {
        const ctx = makeCtx()
        const rows: TableRow[] = [
            createTableRow({
                _key: '1',
                cells: { name: 'Über Café', code: 'ORD-100', status: 'review' },
            }),
            createTableRow({
                _key: '2',
                cells: { name: '', code: '', status: '' },
            }),
            createTableRow({
                _key: '3',
                cells: { name: null, code: null, status: null },
            }),
        ]

        const check = (
            field: string,
            operator: FormattingOperator,
            value?: ConditionalFormattingRule['condition']['rules'][number] extends infer L
                ? L extends { value?: infer V }
                    ? V
                    : never
                : never,
        ): string[] => {
            const rule = makeRule({
                condition: {
                    combinator: 'and',
                    rules: [{ field, operator, value_type: 'literal', value }],
                },
            })
            const res = evaluateFormattingForRows(rows, [rule], ctx)
            return rows.filter((r) => res.has(r._key)).map((r) => r._key)
        }

        expect(check('name', 'equals', 'Über Café')).toEqual(['1'])
        expect(check('name', 'equals', 'über café')).toEqual([]) // exact string comparison
        expect(check('name', 'not_equals', 'Über Café')).toEqual(['2', '3'])
        expect(check('name', 'contains', 'CAFÉ')).toEqual(['1'])
        expect(check('name', 'not_contains', 'café')).toEqual(['2', '3'])
        expect(check('name', 'starts_with', 'über')).toEqual(['1'])
        expect(check('name', 'ends_with', 'café')).toEqual(['1'])
        expect(check('status', 'in', ['pending', 'review'])).toEqual(['1'])
        expect(check('status', 'not_in', ['pending', 'review'])).toEqual(['2', '3'])
        expect(check('name', 'is_null')).toEqual(['3'])
        expect(check('name', 'is_not_null')).toEqual(['1', '2'])
        expect(check('name', 'is_empty')).toEqual(['2', '3'])
        expect(check('name', 'is_not_empty')).toEqual(['1'])
    })

    it('evaluates number operators, MoneyCell multiplier scaling, and rejects null/empty/boolean/NaN', () => {
        const ctx = makeCtx()
        const rows: TableRow[] = [
            createTableRow({
                _key: 'valid',
                cells: { amount: 150, total_cents: 1999 }, // $19.99
            }),
            createTableRow({
                _key: 'str_num',
                cells: { amount: '250.5', total_cents: '50000' }, // $500.00
            }),
            createTableRow({
                _key: 'null_val',
                cells: { amount: null, total_cents: null },
            }),
            createTableRow({
                _key: 'empty_val',
                cells: { amount: '', total_cents: '' },
            }),
            createTableRow({
                _key: 'bool_val',
                cells: { amount: true, total_cents: false },
            }),
            createTableRow({
                _key: 'nan_val',
                cells: { amount: Number.NaN, total_cents: 'abc' },
            }),
        ]

        const checkNum = (
            field: string,
            operator: FormattingOperator,
            value: number | [number, number],
        ): string[] => {
            const rule = makeRule({
                condition: {
                    combinator: 'and',
                    rules: [{ field, operator, value_type: 'literal', value }],
                },
            })
            const res = evaluateFormattingForRows(rows, [rule], ctx)
            return rows.filter((r) => res.has(r._key)).map((r) => r._key)
        }

        expect(checkNum('amount', 'equals', 150)).toEqual(['valid'])
        // Null, empty, boolean, and NaN must return false even for not_equals!
        expect(checkNum('amount', 'not_equals', 150)).toEqual(['str_num'])
        expect(checkNum('amount', 'gt', 200)).toEqual(['str_num'])
        expect(checkNum('amount', 'gte', 150)).toEqual(['valid', 'str_num'])
        expect(checkNum('amount', 'lt', 200)).toEqual(['valid'])
        expect(checkNum('amount', 'lte', 150)).toEqual(['valid'])
        expect(checkNum('amount', 'between', [100, 200])).toEqual(['valid'])

        // MoneyCell multiplier scaling (19.99 * 100 => 1999)
        expect(checkNum('total_cents', 'equals', 19.99)).toEqual(['valid'])
        expect(checkNum('total_cents', 'between', [15, 25])).toEqual(['valid'])
        expect(checkNum('total_cents', 'gte', 500)).toEqual(['str_num'])
    })

    it('evaluates boolean operators strictly while rejecting null and empty strings', () => {
        const ctx = makeCtx()
        const rows: TableRow[] = [
            createTableRow({ _key: 't_bool', cells: { is_vip: true } }),
            createTableRow({ _key: 't_str', cells: { is_vip: 'true' } }),
            createTableRow({ _key: 't_one', cells: { is_vip: '1' } }),
            createTableRow({ _key: 'f_bool', cells: { is_vip: false } }),
            createTableRow({ _key: 'f_str', cells: { is_vip: 'false' } }),
            createTableRow({ _key: 'f_zero', cells: { is_vip: '0' } }),
            createTableRow({ _key: 'null_v', cells: { is_vip: null } }),
            createTableRow({ _key: 'empty_v', cells: { is_vip: '' } }),
        ]

        const trueRule = makeRule({
            condition: {
                combinator: 'and',
                rules: [{ field: 'is_vip', operator: 'is_true', value_type: 'literal', value: null }],
            },
        })
        const falseRule = makeRule({
            condition: {
                combinator: 'and',
                rules: [{ field: 'is_vip', operator: 'is_false', value_type: 'literal', value: null }],
            },
        })

        const trueRes = evaluateFormattingForRows(rows, [trueRule], ctx)
        const falseRes = evaluateFormattingForRows(rows, [falseRule], ctx)

        expect(rows.filter((r) => trueRes.has(r._key)).map((r) => r._key)).toEqual([
            't_bool',
            't_str',
            't_one',
        ])
        expect(rows.filter((r) => falseRes.has(r._key)).map((r) => r._key)).toEqual([
            'f_bool',
            'f_str',
            'f_zero',
        ])
    })

    it('evaluates date operators deterministically with timezone conversion', () => {
        // 2026-06-15T02:30:00Z is still 2026-06-14 22:30:00 in America/New_York (UTC-4)!
        const ctx = makeCtx({
            nowIso: '2026-06-15T02:30:00Z',
            timezone: 'America/New_York',
        })

        const rows: TableRow[] = [
            // In New York: 2026-06-14 20:00:00 (today in NY, 2.5h before now)
            createTableRow({ _key: 'ny_today_past', cells: { due_date: '2026-06-15T00:00:00Z' } }),
            // In New York: 2026-06-14 23:30:00 (today in NY, 1h after now)
            createTableRow({ _key: 'ny_today_future', cells: { due_date: '2026-06-15T03:30:00Z' } }),
            // Date-only 2026-06-14 (00:00:00 NY -> today in NY, past)
            createTableRow({ _key: 'date_only_today', cells: { due_date: '2026-06-14' } }),
            // Date-only 2026-06-16 (00:00:00 NY -> +1 day 1.5h from now)
            createTableRow({ _key: 'date_only_plus_2', cells: { due_date: '2026-06-16' } }),
            // 10 days ago
            createTableRow({ _key: 'old', cells: { due_date: '2026-06-05' } }),
            // Null
            createTableRow({ _key: 'empty', cells: { due_date: null } }),
        ]

        const checkDate = (
            operator: FormattingOperator,
            value?: string | number | [string, string] | null,
        ): string[] => {
            const rule = makeRule({
                condition: {
                    combinator: 'and',
                    rules: [{ field: 'due_date', operator, value_type: 'literal', value }],
                },
            })
            const res = evaluateFormattingForRows(rows, [rule], ctx)
            return rows.filter((r) => res.has(r._key)).map((r) => r._key)
        }

        expect(checkDate('is_today')).toEqual([
            'ny_today_past',
            'ny_today_future',
            'date_only_today',
        ])
        expect(checkDate('is_past')).toEqual(['ny_today_past', 'date_only_today', 'old'])
        expect(checkDate('is_future')).toEqual(['ny_today_future', 'date_only_plus_2'])
        expect(checkDate('within_days', 2)).toEqual(['ny_today_future', 'date_only_plus_2'])
        expect(checkDate('within_days', -1)).toEqual(['ny_today_past', 'date_only_today'])
        expect(checkDate('in_last_days', 0)).toEqual([
            'ny_today_past',
            'ny_today_future',
            'date_only_today',
        ])
        expect(checkDate('in_last_days', 10)).toEqual([
            'ny_today_past',
            'ny_today_future',
            'date_only_today',
            'old',
        ])
        expect(checkDate('in_next_days', 2)).toEqual([
            'ny_today_past',
            'ny_today_future',
            'date_only_today',
            'date_only_plus_2',
        ])
        expect(checkDate('on', '2026-06-14')).toEqual([
            'ny_today_past',
            'ny_today_future',
            'date_only_today',
        ])
        expect(checkDate('before', '2026-06-14')).toEqual(['old'])
        expect(checkDate('after', '2026-06-14')).toEqual(['date_only_plus_2'])
        expect(checkDate('between', ['2026-06-14', '2026-06-16'])).toEqual([
            'ny_today_past',
            'ny_today_future',
            'date_only_today',
            'date_only_plus_2',
        ])
    })

    it('evaluates column-to-column comparisons and rejects unknown/masked columns', () => {
        const ctx = makeCtx()
        const rows: TableRow[] = [
            createTableRow({
                _key: 'over',
                cells: {
                    total_cents: 15000,
                    budget_cents: 10000,
                    amount: 120,
                    due_date: '2026-06-20T10:00:00Z',
                    promised_at: '2026-06-18T10:00:00Z',
                    name: 'Alpha',
                    code: null,
                    is_vip: true,
                    is_verified: false,
                    ssn: '4111',
                },
            }),
            createTableRow({
                _key: 'under',
                cells: {
                    total_cents: 8000,
                    budget_cents: 10000,
                    amount: 90,
                    due_date: '2026-06-15T10:00:00Z',
                    promised_at: '2026-06-18T10:00:00Z',
                    name: null,
                    code: null,
                    is_vip: true,
                    is_verified: true,
                    ssn: '4111',
                },
            }),
        ]

        // Same multiplier: 15000 > 10000
        const overBudget = makeRule({
            condition: {
                combinator: 'and',
                rules: [
                    {
                        field: 'total_cents',
                        operator: 'gt',
                        value_type: 'column',
                        compare_column: 'budget_cents',
                    },
                ],
            },
        })
        expect(
            Array.from(evaluateFormattingForRows(rows, [overBudget], ctx).keys()),
        ).toEqual(['over'])

        // Cross-multiplier: amount (mult=1, 120) > budget_cents (mult=100, 10000 => 100)
        const crossMult = makeRule({
            condition: {
                combinator: 'and',
                rules: [
                    {
                        field: 'amount',
                        operator: 'gt',
                        value_type: 'column',
                        compare_column: 'budget_cents',
                    },
                ],
            },
        })
        expect(
            Array.from(evaluateFormattingForRows(rows, [crossMult], ctx).keys()),
        ).toEqual(['over'])

        // Date column compare
        const lateDate = makeRule({
            condition: {
                combinator: 'and',
                rules: [
                    {
                        field: 'due_date',
                        operator: 'gt',
                        value_type: 'column',
                        compare_column: 'promised_at',
                    },
                ],
            },
        })
        expect(
            Array.from(evaluateFormattingForRows(rows, [lateDate], ctx).keys()),
        ).toEqual(['over'])

        // Text column compare not_equals: true iff one side null and other non-null (false when both null!)
        const textDiff = makeRule({
            condition: {
                combinator: 'and',
                rules: [
                    {
                        field: 'name',
                        operator: 'not_equals',
                        value_type: 'column',
                        compare_column: 'code',
                    },
                ],
            },
        })
        expect(
            Array.from(evaluateFormattingForRows(rows, [textDiff], ctx).keys()),
        ).toEqual(['over'])

        // Masked / unknown field, compare_column, or target_column MUST NOT match!
        const maskedFieldRule = makeRule({
            condition: {
                combinator: 'and',
                rules: [{ field: 'ssn', operator: 'equals', value_type: 'literal', value: '4111' }],
            },
        })
        const maskedCompareRule = makeRule({
            condition: {
                combinator: 'and',
                rules: [
                    {
                        field: 'name',
                        operator: 'equals',
                        value_type: 'column',
                        compare_column: 'ssn',
                    },
                ],
            },
        })
        const maskedTargetRule = makeRule({
            scope: 'cell',
            target_column: 'ssn',
            condition: {
                combinator: 'and',
                rules: [{ field: 'amount', operator: 'gt', value_type: 'literal', value: 0 }],
            },
        })
        expect(
            evaluateFormattingForRows(
                rows,
                [maskedFieldRule, maskedCompareRule, maskedTargetRule],
                ctx,
            ).size,
        ).toBe(0)
    })

    it('evaluates nested AND/OR trees up to depth 2 and handles priority, merge, and php_wins vs user_wins precedence', () => {
        const rows: TableRow[] = [
            createTableRow({
                _key: '1',
                _tone: 'info',
                _cell_meta: {
                    amount: { tone: 'warning', tooltip: 'PHP warning' },
                },
                cells: { status: 'review', amount: 15000, is_vip: true },
            }),
            createTableRow({
                _key: '2',
                _tone: null,
                cells: { status: 'paid', amount: 15000, is_vip: false },
            }),
        ]

        const nestedRule = makeRule({
            id: 'r_nested',
            priority: 1,
            scope: 'row',
            condition: {
                combinator: 'and',
                rules: [
                    { field: 'amount', operator: 'gte', value_type: 'literal', value: 10000 },
                    {
                        combinator: 'or',
                        rules: [
                            { field: 'status', operator: 'equals', value_type: 'literal', value: 'review' },
                            {
                                combinator: 'and',
                                rules: [
                                    { field: 'status', operator: 'equals', value_type: 'literal', value: 'paid' },
                                    { field: 'is_vip', operator: 'is_true', value_type: 'literal', value: null },
                                ],
                            },
                        ],
                    },
                ],
            },
            style: {
                tone: 'danger',
                palette: null,
                emphasis: 'border_start',
                font_weight: 'bold',
                text_decoration: null,
                indicator: { type: 'icon', icon: 'alertCircle', label: null },
                tooltip: 'High risk',
            },
        })

        expect(countFormattingPredicates(nestedRule.condition)).toBe(4)

        const secondRowRule = makeRule({
            id: 'r_secondary',
            priority: 2,
            scope: 'row',
            condition: {
                combinator: 'and',
                rules: [{ field: 'amount', operator: 'gte', value_type: 'literal', value: 10000 }],
            },
            style: {
                tone: null,
                palette: 'violet',
                emphasis: 'tinted',
                font_weight: 'semibold',
                text_decoration: 'underline',
                indicator: { type: 'badge', icon: null, label: 'Big' },
                tooltip: 'Secondary tip',
            },
        })

        // 1) php_wins + first_match: row 1 has _tone: 'info', so returns null (untouched),
        // while row 2 (_tone: null) falls through nestedRule to secondRowRule!
        const phpFirst = evaluateFormattingForRows(
            rows,
            [nestedRule, secondRowRule],
            makeCtx({ precedence: 'php_wins', mergeStrategy: 'first_match' }),
        )
        expect(phpFirst.has('1')).toBe(false)
        expect(phpFirst.get('2')?.row?.matchedRuleIds).toEqual(['r_secondary'])

        // 2) user_wins + first_match: r_nested wins on row 1 (priority 1 < 2), overriding PHP _tone
        const userFirst = evaluateFormattingForRows(
            rows,
            [secondRowRule, nestedRule],
            makeCtx({ precedence: 'user_wins', mergeStrategy: 'first_match' }),
        )
        expect(userFirst.get('1')?.row).toEqual({
            tone: 'danger',
            palette: null,
            emphasis: 'border_start',
            fontWeight: 'bold',
            textDecoration: null,
            indicator: { type: 'icon', icon: 'alertCircle', label: null },
            tooltip: 'High risk',
            matchedRuleIds: ['r_nested'],
        })

        // 3) php_wins + merge: locks row 1 tone = 'info', palette = null, emphasis = 'subtle',
        // while folding non-color channels from r_nested & r_secondary in priority order!
        const phpMerge = evaluateFormattingForRows(
            rows,
            [secondRowRule, nestedRule],
            makeCtx({ precedence: 'php_wins', mergeStrategy: 'merge' }),
        )
        expect(phpMerge.get('1')?.row).toEqual({
            tone: 'info',
            palette: null,
            emphasis: 'subtle',
            fontWeight: 'bold',
            textDecoration: 'underline',
            indicator: { type: 'icon', icon: 'alertCircle', label: null },
            tooltip: 'High risk',
            matchedRuleIds: ['r_nested', 'r_secondary'],
        })

        // 4) user_wins + first_match with tone=null & palette=null on cell preserves PHP _cell_meta.tone & tooltip fallback
        const weightOnlyCellRule = makeRule({
            id: 'r_cell_weight',
            scope: 'cell',
            target_column: 'amount',
            condition: {
                combinator: 'and',
                rules: [{ field: 'amount', operator: 'gt', value_type: 'literal', value: 1000 }],
            },
            style: {
                tone: null,
                palette: null,
                emphasis: 'subtle',
                font_weight: 'bold',
                text_decoration: null,
                indicator: null,
                tooltip: null,
            },
        })
        const cellFallback = evaluateFormattingForRows(
            rows,
            [weightOnlyCellRule],
            makeCtx({ precedence: 'user_wins', mergeStrategy: 'first_match' }),
        )
        expect(cellFallback.get('1')?.cells.get('amount')).toEqual({
            tone: 'warning',
            palette: null,
            emphasis: 'subtle',
            fontWeight: 'bold',
            textDecoration: null,
            indicator: null,
            tooltip: 'PHP warning',
            matchedRuleIds: ['r_cell_weight'],
        })
    })

    it('provides rule factory helpers, match counting, and meets < 5ms benchmark for 20 rules x 200 rows', () => {
        const fields = Array.from(buildDefaultFields().values())
        const ctx = makeCtx()
        const sampleRule = createEmptyFormattingRule({
            config: {
                can_manage: true,
                max_rules: 20,
                max_condition_depth: 2,
                max_predicates_per_rule: 10,
                max_in_values: 50,
                precedence: 'php_wins',
                merge_strategy: 'first_match',
                allow_row_scope: true,
                allow_cell_scope: true,
                allow_column_comparison: true,
                allow_curated_palette: true,
                allow_export_styling: false,
                fields,
            },
            targetColumn: 'amount',
            priority: 0,
        })
        expect(sampleRule.scope).toBe('cell')
        expect(sampleRule.target_column).toBe('amount')
        expect(createDefaultFormattingConditionLeaf(fields[0]).field).toBe('name')
        expect(formattingOperatorLabelKey('within_days')).toBe('formatting.operators.within_days')

        const rows = Array.from({ length: 200 }, (_, i) =>
            createTableRow({
                _key: String(i + 1),
                cells: {
                    name: `Customer ${i}`,
                    status: i % 2 === 0 ? 'review' : 'paid',
                    amount: i * 100,
                    total_cents: i * 1000,
                    budget_cents: 50000,
                    due_date: '2026-06-16',
                    is_vip: i % 3 === 0,
                },
            }),
        )

        expect(countRuleMatches(rows, sampleRule, ctx)).toBe(0)
        const matchingSampleRule: ConditionalFormattingRule = {
            ...sampleRule,
            condition: {
                combinator: 'and',
                rules: [{ field: 'amount', operator: 'gte', value_type: 'literal', value: 0 }],
            },
        }
        expect(countRuleMatches(rows, matchingSampleRule, ctx)).toBe(200)

        const twentyRules: ConditionalFormattingRule[] = Array.from({ length: 20 }, (_, idx) =>
            makeRule({
                id: `bench_${idx}`,
                priority: idx,
                scope: idx % 2 === 0 ? 'row' : 'cell',
                target_column: idx % 2 === 0 ? null : 'amount',
                condition: {
                    combinator: 'and',
                    rules: [
                        { field: 'amount', operator: 'gte', value_type: 'literal', value: idx * 500 },
                        { field: 'status', operator: 'in', value_type: 'literal', value: ['review', 'paid'] },
                    ],
                },
            }),
        )

        // Warm up once, then measure
        evaluateFormattingForRows(rows, twentyRules, ctx)
        const start = performance.now()
        const evalResult = evaluateFormattingForRows(rows, twentyRules, ctx)
        const elapsed = performance.now() - start

        expect(evalResult.size).toBeGreaterThan(0)
        expect(elapsed).toBeLessThan(5)
    })
})
