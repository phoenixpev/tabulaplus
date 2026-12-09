import { computed, type ComputedRef } from 'vue'
import type { TabulaCellEnvironment } from '../cells/cellEnv'
import type { CellComponentProps } from '../types/components'
import type { DirtyCellChange } from '../types/components'

export interface CommitOrStageOptions {
    onCancelled?: (() => void) | undefined
    onError?: ((err: unknown) => void) | undefined
}

export type CommitOrStageOutcome = 'staged' | 'committed' | 'cancelled' | 'skipped'

export interface UseCellBatchStateReturn<TValue> {
    canInteract: ComputedRef<boolean>
    cellDirtyKey: ComputedRef<string>
    stagedEntry: ComputedRef<DirtyCellChange | undefined>
    isDirty: ComputedRef<boolean>
    isAiStaged: ComputedRef<boolean>
    effectiveValue: ComputedRef<TValue>
    commitOrStage: (
        nextValue: unknown,
        options?: CommitOrStageOptions,
    ) => Promise<CommitOrStageOutcome>
}

/**
 * Shared batch-edit staging, dirty state tracking, and immediate interaction commit
 * helper used by all editable, toggleable, and selectable cell components.
 */
export function useCellBatchState<TValue = unknown>(
    props: Pick<
        CellComponentProps<TValue, object>,
        'row' | 'column' | 'value' | 'allowedInteractions' | 'isBusy' | 'invoke'
    >,
    env: TabulaCellEnvironment,
    interaction = 'update',
): UseCellBatchStateReturn<TValue> {
    const canInteract = computed(() => props.allowedInteractions.includes(interaction))
    const cellDirtyKey = computed(() => `${props.row._key}:${props.column.key}`)
    const stagedEntry = computed(() => env.dirtyCells.value.get(cellDirtyKey.value))
    const isDirty = computed(() => stagedEntry.value !== undefined)
    const isAiStaged = computed(() => stagedEntry.value?.source === 'ai')
    const effectiveValue = computed<TValue>(() =>
        stagedEntry.value !== undefined
            ? (stagedEntry.value.value as TValue)
            : props.value,
    )

    async function commitOrStage(
        nextValue: unknown,
        options?: CommitOrStageOptions,
    ): Promise<CommitOrStageOutcome> {
        if (!canInteract.value || props.isBusy) {
            return 'skipped'
        }

        if (env.isBatchEditMode.value && env.stageCellChange) {
            env.stageCellChange(props.row._key, props.column.key, nextValue, {
                interaction,
                payload: { value: nextValue },
                ...(props.row._version !== undefined ? { version: props.row._version } : {}),
            })
            return 'staged'
        }

        try {
            const res = await props.invoke(
                interaction,
                { value: nextValue },
                { optimisticValue: nextValue },
            )
            if (!res.ok && res.meta['cancelled'] === true) {
                options?.onCancelled?.()
                return 'cancelled'
            }
            return 'committed'
        } catch (err) {
            if (options?.onError) {
                options.onError(err)
                return 'cancelled'
            }
            throw err
        }
    }

    return {
        canInteract,
        cellDirtyKey,
        stagedEntry,
        isDirty,
        isAiStaged,
        effectiveValue,
        commitOrStage,
    }
}
