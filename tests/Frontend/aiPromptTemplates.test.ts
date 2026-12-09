import { describe, expect, it } from 'vitest'
import {
    buildDefaultParamValues,
    coercePromptParamSubmissionValues,
    extractPromptPlaceholders,
    tokenizePromptTemplate,
    validatePromptParams,
    validatePromptTemplateSyntax,
} from '../../resources/js/utils/aiPromptTemplates'
import type { AiPromptTemplateSchema } from '../../resources/js/types/wire'

function makeTemplate(
    overrides: Partial<AiPromptTemplateSchema> = {},
): AiPromptTemplateSchema {
    return {
        id: 'code:orders_by_status_customer',
        title: 'Orders by Status & Customer',
        description: 'Filter orders for a customer above a threshold.',
        category: 'Sales',
        target: 'query',
        template: 'Show {status} orders for {customer} over {amount} since {since}',
        merge_mode: null,
        parameters: [
            {
                key: 'status',
                label: 'Status',
                type: 'enum',
                required: true,
                default: 'paid',
                options: [
                    { value: 'paid', label: 'Paid' },
                    { value: 'unpaid', label: 'Unpaid' },
                ],
                options_source: { type: 'filter', filter_key: 'status' },
            },
            {
                key: 'customer',
                label: 'Customer',
                type: 'string',
                required: true,
                min_length: 2,
                max_length: 40,
            },
            {
                key: 'amount',
                label: 'Amount',
                type: 'number',
                required: true,
                default: 500,
                min: 0,
                max: 100000,
            },
            {
                key: 'since',
                label: 'Since',
                type: 'date',
                required: false,
                min: '2026-01-01',
                max: '2026-12-31',
            },
        ],
        source: 'code',
        scope: 'code',
        is_pinned: true,
        can_edit: false,
        can_delete: false,
        owner_name: null,
        ...overrides,
    }
}

describe('aiPromptTemplates utilities', () => {
    it('extracts unique placeholders in first-appearance order and validates brace syntax', () => {
        expect(
            extractPromptPlaceholders(
                'Show {status} orders for {customer} with {status} over {amount_1}',
            ),
        ).toEqual(['status', 'customer', 'amount_1'])

        expect(extractPromptPlaceholders('No placeholders here')).toEqual([])

        expect(validatePromptTemplateSyntax('Show {status} orders')).toBeNull()
        expect(validatePromptTemplateSyntax('')).not.toBeNull()
        expect(validatePromptTemplateSyntax('Show {Status} orders')).not.toBeNull()
        expect(validatePromptTemplateSyntax('Show {1bad} orders')).not.toBeNull()
        expect(validatePromptTemplateSyntax('Show {{status}} orders')).not.toBeNull()
        expect(validatePromptTemplateSyntax('Show {unclosed orders')).not.toBeNull()
        expect(validatePromptTemplateSyntax('Show stray} orders')).not.toBeNull()
        expect(
            validatePromptTemplateSyntax(
                '{a} {b} {c} {d} {e} {f} {g} {h} {i} {j} {k}',
            ),
        ).not.toBeNull()
    })

    it('tokenizes template text and parameter placeholders cleanly', () => {
        const tpl = makeTemplate()
        const tokens = tokenizePromptTemplate(tpl.template, tpl.parameters)

        expect(tokens).toEqual([
            { kind: 'text', text: 'Show ' },
            { kind: 'param', key: 'status', param: tpl.parameters[0]! },
            { kind: 'text', text: ' orders for ' },
            { kind: 'param', key: 'customer', param: tpl.parameters[1]! },
            { kind: 'text', text: ' over ' },
            { kind: 'param', key: 'amount', param: tpl.parameters[2]! },
            { kind: 'text', text: ' since ' },
            { kind: 'param', key: 'since', param: tpl.parameters[3]! },
        ])
    })

    it('seeds default values preserving zero defaults and empty strings otherwise', () => {
        const tpl = makeTemplate({
            parameters: [
                { key: 'status', label: 'Status', type: 'enum', required: true, default: 'paid' },
                { key: 'customer', label: 'Customer', type: 'string', required: true },
                { key: 'min_amt', label: 'Min', type: 'number', required: false, default: 0 },
            ],
        })

        expect(buildDefaultParamValues(tpl)).toEqual({
            status: 'paid',
            customer: '',
            min_amt: 0,
        })
    })

    it('performs single-pass non-recursive substitution, strips control chars, and renders enum labels', () => {
        const tpl = makeTemplate()
        const result = validatePromptParams(
            tpl,
            {
                status: 'unpaid',
                customer: 'Acme\r\n\t{status}\x00 Corp',
                amount: '1000.00',
                since: '',
            },
            500,
        )

        expect(result.valid).toBe(true)
        expect(result.errors).toEqual({})
        // {status} inside customer MUST stay literal and NOT re-expand; optional {since} collapses spaces
        expect(result.rendered).toBe('Show Unpaid orders for Acme {status} Corp over 1000 since')
    })

    it('validates string, number, date, enum bounds, calendar dates, prototype-pollution keys, and maxPromptLength', () => {
        const tpl = makeTemplate()

        // Invalid string length, out-of-range number, invalid calendar date 2026-02-30, invalid enum
        const invalid = validatePromptParams(
            tpl,
            {
                status: 'hacked_status',
                customer: 'A',
                amount: -10,
                since: '2026-02-30',
            },
            500,
        )
        expect(invalid.valid).toBe(false)
        expect(invalid.errors['status']).toBeDefined()
        expect(invalid.errors['customer']).toBeDefined()
        expect(invalid.errors['amount']).toBeDefined()
        expect(invalid.errors['since']).toBeDefined()

        // Out-of-range date
        const outOfRangeDate = validatePromptParams(
            tpl,
            {
                status: 'paid',
                customer: 'Acme',
                amount: 100,
                since: '2025-12-31',
            },
            500,
        )
        expect(outOfRangeDate.valid).toBe(false)
        expect(outOfRangeDate.errors['since']).toBeDefined()

        // Non-numeric / NaN / Infinity rejection
        const nanAmount = validatePromptParams(
            tpl,
            {
                status: 'paid',
                customer: 'Acme',
                amount: 'Infinity',
                since: '2026-03-01',
            },
            500,
        )
        expect(nanAmount.valid).toBe(false)
        expect(nanAmount.errors['amount']).toBeDefined()

        // Prototype pollution keys rejected
        const polluted = JSON.parse(
            '{"status":"paid","customer":"Acme","amount":100,"__proto__":"evil"}',
        ) as Record<string, string | number | null>
        const protoRes = validatePromptParams(tpl, polluted, 500)
        expect(protoRes.valid).toBe(false)
        expect(protoRes.errors['__proto__']).toBeDefined()

        const ctorRes = validatePromptParams(
            tpl,
            { status: 'paid', customer: 'Acme', amount: 100, constructor: 'bad', prototype: 'bad' },
            500,
        )
        expect(ctorRes.valid).toBe(false)
        expect(ctorRes.errors['constructor']).toBeDefined()
        expect(ctorRes.errors['prototype']).toBeDefined()

        // Max prompt length overflow rejected
        const tooLong = validatePromptParams(
            tpl,
            {
                status: 'paid',
                customer: 'Acme Enterprise Worldwide',
                amount: 500,
                since: '2026-05-01',
            },
            20,
        )
        expect(tooLong.valid).toBe(false)
        expect(tooLong.errors['prompt']).toBeDefined()
    })

    it('coerces numeric submission values and omits dangerous keys', () => {
        const tpl = makeTemplate()
        const raw = JSON.parse(
            '{"status":"paid","customer":"Acme\\nCorp","amount":"1500","since":"","__proto__":"bad"}',
        ) as Record<string, string | number | null>

        expect(coercePromptParamSubmissionValues(tpl, raw)).toEqual({
            status: 'paid',
            customer: 'Acme Corp',
            amount: 1500,
            since: null,
        })
    })
})
