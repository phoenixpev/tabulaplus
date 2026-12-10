import type {
    AiActionProposalResponse,
    AiBatchEditStagingResponse,
    AiImpactPreviewAffectedColumn,
    AiImpactPreviewPerRuleCount,
    AiProposalImpactPreview,
} from '../types/wire'

/** Enforces the invariant `delta_vs_current = matched_count - total_count` (or null when either is null). */
export function applyImpactDelta(preview: AiProposalImpactPreview): AiProposalImpactPreview {
    const delta =
        preview.matched_count !== null && preview.total_count !== null
            ? preview.matched_count - preview.total_count
            : null
    return {
        ...preview,
        delta_vs_current: delta,
    }
}

/** Derives a normalized impact preview from an already-authorized batch-edit staging response (0 network). */
export function buildBatchEditImpactPreview(
    result: AiBatchEditStagingResponse,
): AiProposalImpactPreview {
    const columnCounts = new Map<string, { label: string; count: number }>()
    for (const draft of result.drafts) {
        const existing = columnCounts.get(draft.column)
        if (existing) {
            existing.count += 1
        } else {
            columnCounts.set(draft.column, {
                label: draft.column_label || draft.column,
                count: 1,
            })
        }
    }

    const perRuleCounts: AiImpactPreviewPerRuleCount[] = []
    const affectedColumns: AiImpactPreviewAffectedColumn[] = []
    for (const [key, entry] of columnCounts.entries()) {
        perRuleCounts.push({
            key,
            label: entry.label,
            matched: entry.count,
            total: result.drafts.length,
        })
        affectedColumns.push({
            key,
            label: entry.label,
            kind: 'column',
            changed: true,
        })
    }

    return applyImpactDelta({
        kind: 'batch_edits',
        status: 'ready',
        matched_count: result.affected_row_count,
        total_count: result.total_matching_rows,
        delta_vs_current: null,
        per_rule_counts: perRuleCounts,
        affected_column_summary: affectedColumns,
        truncated: result.truncated,
        unavailable_reason: null,
        computed_at: new Date().toISOString(),
        cached: false,
    })
}

/** Derives a normalized impact preview from an already-authorized AI action proposal response (0 network). */
export function buildActionImpactPreview(
    proposal: AiActionProposalResponse,
): AiProposalImpactPreview {
    const totalCount = proposal.eligible_count + proposal.skipped_count
    const perRuleCounts: AiImpactPreviewPerRuleCount[] = proposal.skipped_reasons.map((reason) => ({
        key: reason.code,
        label: reason.label,
        matched: reason.count,
        total: totalCount,
    }))

    const seenFields = new Set<string>()
    const affectedColumns: AiImpactPreviewAffectedColumn[] = []
    for (const field of proposal.fields) {
        if (seenFields.has(field.name)) {
            continue
        }
        seenFields.add(field.name)
        affectedColumns.push({
            key: field.name,
            label: field.label,
            kind: 'field',
            changed: true,
        })
    }

    return applyImpactDelta({
        kind: 'action',
        status: 'ready',
        matched_count: proposal.eligible_count,
        total_count: totalCount,
        delta_vs_current: null,
        per_rule_counts: perRuleCounts,
        affected_column_summary: affectedColumns,
        truncated: proposal.affected_items.meta.has_more,
        unavailable_reason: null,
        computed_at: new Date().toISOString(),
        cached: false,
    })
}
