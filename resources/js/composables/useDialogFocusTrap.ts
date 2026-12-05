import { nextTick, onScopeDispose, watch, type Ref } from 'vue'

const FOCUSABLE_SELECTOR = [
    'a[href]',
    'button:not([disabled])',
    'input:not([disabled]):not([type="hidden"])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
].join(', ')

function getFocusableElements(container: HTMLElement): HTMLElement[] {
    const candidates = container.querySelectorAll(FOCUSABLE_SELECTOR)
    const focusables: HTMLElement[] = []

    for (const node of candidates) {
        if (!(node instanceof HTMLElement)) {
            continue
        }
        if (
            node.hasAttribute('disabled') ||
            ('disabled' in node && (node as { disabled?: boolean }).disabled === true) ||
            node.hasAttribute('hidden') ||
            node.getAttribute('aria-hidden') === 'true' ||
            node.getAttribute('tabindex') === '-1' ||
            node.closest('[hidden], [inert]') !== null ||
            node.style.display === 'none' ||
            node.style.visibility === 'hidden'
        ) {
            continue
        }
        focusables.push(node)
    }

    return focusables
}

/**
 * Traps Tab/Shift+Tab focus inside an open modal dialog, handles Escape close,
 * moves focus into the dialog on open, and restores focus to the trigger on close.
 */
export function useDialogFocusTrap(
    isOpen: Readonly<Ref<boolean>> | (() => boolean),
    dialogRef: Readonly<Ref<HTMLElement | null>>,
    onClose: () => void,
): void {
    let wasOpen = false
    let openSeq = 0
    let disposed = false
    let listenerAttached = false
    let previousActiveElement: HTMLElement | null = null

    function getOpen(): boolean {
        return typeof isOpen === 'function' ? isOpen() : isOpen.value
    }

    function restoreFocus(): void {
        const target = previousActiveElement
        previousActiveElement = null
        if (target && target.isConnected && typeof target.focus === 'function') {
            target.focus()
        }
    }

    function handleKeyDown(event: KeyboardEvent): void {
        const dialog = dialogRef.value
        if (!getOpen() || !dialog) {
            return
        }

        // Let nested modal dialogs (e.g. TableActionModal inside EmbeddedDataTable) handle keys first.
        if (dialog.querySelector('[role="dialog"][aria-modal="true"]') !== null) {
            return
        }

        if (event.key === 'Escape') {
            if (event.defaultPrevented) {
                return
            }
            event.preventDefault()
            onClose()
            return
        }

        if (event.key !== 'Tab') {
            return
        }

        const focusables = getFocusableElements(dialog)
        if (focusables.length === 0) {
            event.preventDefault()
            if (!dialog.hasAttribute('tabindex')) {
                dialog.setAttribute('tabindex', '-1')
            }
            dialog.focus()
            return
        }

        const first = focusables[0]!
        const last = focusables[focusables.length - 1]!
        const active = typeof document !== 'undefined' ? document.activeElement : null

        if (event.shiftKey) {
            if (active === first || active === dialog || !active || !dialog.contains(active)) {
                event.preventDefault()
                last.focus()
            }
        } else if (active === last || active === dialog || !active || !dialog.contains(active)) {
            event.preventDefault()
            first.focus()
        }
    }

    function attachKeyDown(): void {
        if (listenerAttached || typeof document === 'undefined') {
            return
        }
        document.addEventListener('keydown', handleKeyDown)
        listenerAttached = true
    }

    function detachKeyDown(): void {
        if (!listenerAttached || typeof document === 'undefined') {
            return
        }
        document.removeEventListener('keydown', handleKeyDown)
        listenerAttached = false
    }

    watch(
        getOpen,
        async (open) => {
            if (open) {
                if (wasOpen) {
                    return
                }
                wasOpen = true
                const seq = ++openSeq
                previousActiveElement =
                    typeof document !== 'undefined' &&
                    document.activeElement instanceof HTMLElement
                        ? document.activeElement
                        : null
                attachKeyDown()

                await nextTick()
                if (disposed || seq !== openSeq || !getOpen()) {
                    return
                }

                const dialog = dialogRef.value
                if (!dialog) {
                    return
                }

                const activeEl = typeof document !== 'undefined' ? document.activeElement : null
                if (!activeEl || !dialog.contains(activeEl)) {
                    const focusables = getFocusableElements(dialog)
                    if (focusables.length > 0) {
                        focusables[0]!.focus()
                    } else {
                        if (!dialog.hasAttribute('tabindex')) {
                            dialog.setAttribute('tabindex', '-1')
                        }
                        dialog.focus()
                    }
                }
                return
            }

            if (wasOpen) {
                wasOpen = false
                openSeq++
                detachKeyDown()
                restoreFocus()
            }
        },
        { immediate: true },
    )

    onScopeDispose(() => {
        disposed = true
        openSeq++
        detachKeyDown()
        previousActiveElement = null
    })
}
