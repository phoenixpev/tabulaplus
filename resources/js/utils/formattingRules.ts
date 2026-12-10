import type { ConditionalFormattingRule } from '../types/wire'

export function stripTransientFormattingRule(
    rule: ConditionalFormattingRule,
): ConditionalFormattingRule {
    const cloned = JSON.parse(JSON.stringify(rule)) as Record<string, unknown>
    delete cloned['transient']
    return cloned as unknown as ConditionalFormattingRule
}

export function mergeFormattingRulesForDraft(options: {
    existingRules: readonly ConditionalFormattingRule[]
    incomingRules: readonly ConditionalFormattingRule[]
    mergeMode: 'merge' | 'replace'
    maxRules: number
}): ConditionalFormattingRule[] {
    const base =
        options.mergeMode === 'merge'
            ? options.existingRules.map(stripTransientFormattingRule)
            : []
    const incoming = options.incomingRules.map(stripTransientFormattingRule)
    const limit = Math.max(0, options.maxRules)
    return [...base, ...incoming]
        .slice(0, limit)
        .map((rule, index) => ({
            ...rule,
            priority: index,
        }))
}
