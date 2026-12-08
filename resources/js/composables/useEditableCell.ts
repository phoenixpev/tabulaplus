import { computed, nextTick, shallowRef, type ComputedRef, type Ref } from 'vue'
import type { TabulaCellEnvironment } from '../cells/cellEnv'
import { TableHttpError } from '../transports/types'
import type { CellComponentProps } from '../types/components'
import { useCellBatchState } from './useCellBatchState'

export interface UseEditableCellOptions<TValue, TSerialized = TValue> {
    props: Pick<
        CellComponentProps<TValue, object>,
        'row' | 'column' | 'value' | 'allowedInteractions' | 'isBusy' | 'error' | 'invoke' | 'validate'
    >
    env: TabulaCellEnvironment
    toDraft: (effectiveValue: TValue, isEmpty: boolean) => string | number
    parseDraft: (
        draft: string | number,
    ) => { ok: true; value: TSerialized } | { ok: false; error: string }
    isUnchanged?: ((nextValue: TSerialized, effectiveValue: TValue) => boolean) | undefined
    focusInput?: (() => void) | undefined
    triggerEl?: (() => HTMLElement | null | undefined) | undefined
    inputEl?: (() => HTMLElement | null | undefined) | undefined
}

export interface UseEditableCellReturn<TValue> {
    isEditing: Readonly<Ref<boolean>>
    draft: Ref<string | number>
    localError: Readonly<Ref<string | null>>
    displayError: ComputedRef<string | null>
    canEdit: ComputedRef<boolean>
    isDirty: ComputedRef<boolean>
    effectiveValue: ComputedRef<TValue>
    isEmpty: ComputedRef<boolean>
    startEditing: () => Promise<void>
    cancelEditing: () => void
    commitEditing: () => Promise<void>
    onBlur: () => Promise<void>
    onCompositionStart: () => void
    onCompositionEnd: (event: CompositionEvent) => void
    onEnterKeydown: (event: KeyboardEvent) => void
    onEscapeKeydown: (event: KeyboardEvent) => void
    onTabKeydown: (event: KeyboardEvent) => Promise<void>
}

/**
 * Shared inline-cell editing controller managing draft state, IME composition guards,
 * unchanged no-op suppression, Precognition blur validation, batch-mode staging,
 * 409 conflict exit, and Tab roving in batch mode.
 */
export function useEditableCell<TValue, TSerialized = TValue>(
    options: UseEditableCellOptions<TValue, TSerialized>,
): UseEditableCellReturn<TValue> {
    const batch = useCellBatchState<TValue>(options.props, options.env, 'update')

    const isEditing = shallowRef(false)
    const draft = shallowRef<string | number>('')
    const localError = shallowRef<string | null>(null)
    let isComposing = false

    const isEmpty = computed(
        () =>
            batch.effectiveValue.value === null ||
            batch.effectiveValue.value === undefined ||
            batch.effectiveValue.value === '',
    )
    const displayError = computed(() => options.props.error ?? localError.value)

    async function startEditing(): Promise<void> {
        if (!batch.canInteract.value || options.props.isBusy) {
            return
        }
        isComposing = false
        localError.value = null
        draft.value = options.toDraft(batch.effectiveValue.value, isEmpty.value)
        isEditing.value = true
        await nextTick()
        if (options.focusInput) {
            options.focusInput()
            return
        }
        const el = options.inputEl?.()
        el?.focus()
        if (el && 'select' in el && typeof (el as HTMLInputElement).select === 'function') {
            ;(el as HTMLInputElement).select()
        }
    }

    function cancelEditing(): void {
        isComposing = false
        isEditing.value = false
        localError.value = null
        void nextTick(() => options.triggerEl?.()?.focus())
    }

    function onCompositionStart(): void {
        isComposing = true
    }

    function onCompositionEnd(event: CompositionEvent): void {
        isComposing = false
        const target = event.target
        if (target instanceof HTMLInputElement || target instanceof HTMLTextAreaElement) {
            draft.value = target.value
        }
    }

    function onEnterKeydown(event: KeyboardEvent): void {
        if (isComposing || event.isComposing) {
            return
        }
        event.preventDefault()
        void commitEditing()
    }

    function onEscapeKeydown(event: KeyboardEvent): void {
        if (isComposing || event.isComposing) {
            return
        }
        event.preventDefault()
        cancelEditing()
    }

    async function onBlur(): Promise<void> {
        if (!isEditing.value || !options.env.precognitionEnabled.value) {
            return
        }
        const parsed = options.parseDraft(draft.value)
        if (!parsed.ok) {
            return
        }
        const payload = { value: parsed.value }
        if (options.props.validate) {
            await options.props.validate('update', payload, ['value'])
        } else if (options.env.validateCellInteraction) {
            await options.env.validateCellInteraction(
                options.props.row._key,
                options.props.column.key,
                'update',
                payload,
                ['value'],
            )
        }
    }

    async function commitEditing(): Promise<void> {
        if (!isEditing.value || options.props.isBusy) {
            return
        }
        localError.value = null
        const parsed = options.parseDraft(draft.value)
        if (!parsed.ok) {
            localError.value = parsed.error
            return
        }

        if (options.env.isBatchEditMode.value && options.env.stageCellChange) {
            await batch.commitOrStage(parsed.value)
            isEditing.value = false
            return
        }

        if (options.isUnchanged?.(parsed.value, batch.effectiveValue.value)) {
            isEditing.value = false
            return
        }

        try {
            const outcome = await batch.commitOrStage(parsed.value)
            isEditing.value = false
            if (outcome === 'committed') {
                void nextTick(() => options.triggerEl?.()?.focus())
            }
        } catch (err) {
            if (err instanceof TableHttpError && err.isVersionConflict) {
                isEditing.value = false
            }
        }
    }

    async function onTabKeydown(event: KeyboardEvent): Promise<void> {
        if (isComposing || event.isComposing) {
            return
        }
        if (!options.env.isBatchEditMode.value || !options.env.stageCellChange) {
            return
        }
        const rootTable = options.inputEl?.()?.closest('[data-tabula-table]')
        await commitEditing()
        await nextTick()
        const trigger = options.triggerEl?.()
        if (!rootTable || !trigger) {
            return
        }
        const triggers = Array.from(
            rootTable.querySelectorAll<HTMLElement>('[data-tabula-editable-trigger]'),
        )
        const idx = triggers.indexOf(trigger)
        const target = idx >= 0 ? triggers[idx + (event.shiftKey ? -1 : 1)] : undefined
        if (target) {
            event.preventDefault()
            target.focus()
        }
    }

    return {
        isEditing: isEditing as Readonly<Ref<boolean>>,
        draft,
        localError: localError as Readonly<Ref<string | null>>,
        displayError,
        canEdit: batch.canInteract,
        isDirty: batch.isDirty,
        effectiveValue: batch.effectiveValue,
        isEmpty,
        startEditing,
        cancelEditing,
        commitEditing,
        onBlur,
        onCompositionStart,
        onCompositionEnd,
        onEnterKeydown,
        onEscapeKeydown,
        onTabKeydown,
    }
}
