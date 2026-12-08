import { onScopeDispose, toValue, watch, type MaybeRefOrGetter } from 'vue'

export type OutsideDismissReason = 'outside' | 'escape'

export interface UseOutsideDismissOptions {
    /** Return true when `target` is inside the active surface and should NOT dismiss. */
    isInside: (target: EventTarget | null) => boolean
    /** Called when an outside click/focusin or Escape key triggers dismissal. */
    onDismiss: (reason: OutsideDismissReason, event: Event) => void
    /** Use capture phase for document click listener (focusin always uses capture when enabled). */
    capture?: boolean | undefined
    /** Also listen for document `focusin` outside `isInside`. */
    listenFocusIn?: boolean | undefined
    /** Attach listeners immediately during setup if `isOpen` is initially true. */
    immediate?: boolean | undefined
    /** Optional lifecycle hook invoked whenever active state changes (and `false` on dispose). */
    onActiveChange?: ((active: boolean) => void) | undefined
}

/**
 * Manages document click, Escape keydown, and optional focusin dismissal listeners
 * tied to an active reactive boolean flag with automatic `onScopeDispose` cleanup.
 */
export function useOutsideDismiss(
    isOpen: MaybeRefOrGetter<boolean>,
    options: UseOutsideDismissOptions,
): void {
    const clickCapture = options.capture === true
    let attached = false

    function onDocumentClick(event: MouseEvent): void {
        if (!toValue(isOpen)) {
            return
        }
        if (options.isInside(event.target)) {
            return
        }
        options.onDismiss('outside', event)
    }

    function onDocumentKeydown(event: KeyboardEvent): void {
        if (event.key === 'Escape' && toValue(isOpen)) {
            options.onDismiss('escape', event)
        }
    }

    function onDocumentFocusIn(event: FocusEvent): void {
        if (!toValue(isOpen)) {
            return
        }
        if (options.isInside(event.target)) {
            return
        }
        options.onDismiss('outside', event)
    }

    function attach(): void {
        if (attached || typeof document === 'undefined') {
            return
        }
        attached = true
        document.addEventListener('click', onDocumentClick, clickCapture)
        document.addEventListener('keydown', onDocumentKeydown)
        if (options.listenFocusIn) {
            document.addEventListener('focusin', onDocumentFocusIn, true)
        }
    }

    function detach(): void {
        if (!attached || typeof document === 'undefined') {
            return
        }
        attached = false
        document.removeEventListener('click', onDocumentClick, clickCapture)
        document.removeEventListener('keydown', onDocumentKeydown)
        if (options.listenFocusIn) {
            document.removeEventListener('focusin', onDocumentFocusIn, true)
        }
    }

    watch(
        () => toValue(isOpen),
        (active) => {
            options.onActiveChange?.(active)
            if (active) {
                attach()
            } else {
                detach()
            }
        },
        ...(options.immediate ? [{ immediate: true } as const] : []),
    )

    onScopeDispose(() => {
        detach()
        options.onActiveChange?.(false)
    })
}
