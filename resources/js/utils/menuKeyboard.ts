import type { GroupActionSchema } from '../types/schema'

export type RovingOrientation = 'vertical' | 'horizontal'

export interface ComputeRovingIndexOptions {
    orientation?: RovingOrientation | undefined
    rtl?: boolean | undefined
}

export interface HandleMenuKeydownOptions {
    closeMenu: () => void
    itemSelector?: string | undefined
    triggerSelector?: string | undefined
    container?: HTMLElement | null | undefined
    fallbackIndex?: number | undefined
    orientation?: RovingOrientation | undefined
    rtl?: boolean | undefined
    stopPropagationOnNav?: boolean | undefined
    closeOnTab?: boolean | undefined
    focusTriggerOnEscape?: boolean | undefined
}

export interface HandleMenuTriggerKeydownOptions {
    isOpen: boolean
    open: () => void
    close: () => void
    waitForRender?: (() => Promise<void>) | undefined
    menuEl?: HTMLElement | null | undefined
    resolveMenu?: ((triggerEl: HTMLElement | null) => HTMLElement | null) | undefined
    menuSelector?: string | undefined
    itemSelector?: string | undefined
    stopPropagationOnNav?: boolean | undefined
}

const DEFAULT_ITEM_SELECTOR = 'button[role="menuitem"]:not([disabled])'
const DEFAULT_TRIGGER_SELECTOR = '[data-tabula-action-menu], [aria-haspopup="menu"]'

/**
 * Returns true when an action group renders as an ellipsis or icon-only trigger.
 */
export function isEllipsisGroup(action: GroupActionSchema): boolean {
    return action.trigger_style === 'ellipsis' || action.icon_only === true
}

/**
 * Queries all focusable menu/option items inside `container` using `itemSelector`.
 */
export function getFocusableMenuItems(
    container: HTMLElement,
    itemSelector = DEFAULT_ITEM_SELECTOR,
): HTMLElement[] {
    return Array.from(container.querySelectorAll<HTMLElement>(itemSelector))
}

/**
 * Computes the next active index for roving tabindex / keyboard navigation.
 * Returns `null` when `key` is not a navigation key or `length <= 0`.
 */
export function computeRovingIndex(
    key: string,
    currentIndex: number,
    length: number,
    options?: ComputeRovingIndexOptions,
): number | null {
    if (length <= 0) {
        return null
    }

    if (key === 'Home') {
        return 0
    }
    if (key === 'End') {
        return length - 1
    }

    const orientation = options?.orientation ?? 'vertical'
    const rtl = options?.rtl === true

    const stepNext = (): number => (currentIndex < 0 ? 0 : (currentIndex + 1) % length)
    const stepPrev = (): number =>
        currentIndex < 0 ? length - 1 : (currentIndex - 1 + length) % length

    if (orientation === 'horizontal') {
        if (key === 'ArrowRight') {
            return rtl ? stepPrev() : stepNext()
        }
        if (key === 'ArrowLeft') {
            return rtl ? stepNext() : stepPrev()
        }
        return null
    }

    if (key === 'ArrowDown') {
        return stepNext()
    }
    if (key === 'ArrowUp') {
        return stepPrev()
    }
    return null
}

/**
 * Handles Escape, Tab, Arrow, Home, and End navigation within an open menu/listbox.
 */
export function handleMenuKeydown(
    event: KeyboardEvent,
    optionsOrClose: (() => void) | HandleMenuKeydownOptions,
): void {
    const options: HandleMenuKeydownOptions =
        typeof optionsOrClose === 'function' ? { closeMenu: optionsOrClose } : optionsOrClose

    const container =
        options.container ??
        (typeof HTMLElement !== 'undefined' && event.currentTarget instanceof HTMLElement
            ? event.currentTarget
            : null)
    if (!container) {
        return
    }

    if (event.key === 'Escape') {
        event.preventDefault()
        event.stopPropagation()
        options.closeMenu()
        if (options.focusTriggerOnEscape !== false) {
            container.parentElement
                ?.querySelector<HTMLElement>(options.triggerSelector ?? DEFAULT_TRIGGER_SELECTOR)
                ?.focus()
        }
        return
    }

    if (options.closeOnTab !== false && event.key === 'Tab') {
        options.closeMenu()
        return
    }

    const items = getFocusableMenuItems(container, options.itemSelector)
    if (items.length === 0) {
        return
    }

    const activeEl = typeof document !== 'undefined' ? document.activeElement : null
    const domIndex = items.findIndex((el) => el === activeEl)
    const currentIndex = domIndex >= 0 ? domIndex : (options.fallbackIndex ?? -1)

    const nextIndex = computeRovingIndex(event.key, currentIndex, items.length, {
        orientation: options.orientation,
        rtl: options.rtl,
    })

    if (nextIndex === null) {
        return
    }

    event.preventDefault()
    if (options.stopPropagationOnNav) {
        event.stopPropagation()
    }
    items[nextIndex]?.focus()
}

/**
 * Handles ArrowDown / ArrowUp / Escape keyboard interaction on a menu/listbox trigger button.
 */
export async function handleMenuTriggerKeydown(
    event: KeyboardEvent,
    options: HandleMenuTriggerKeydownOptions,
): Promise<void> {
    if (event.key === 'Escape' && options.isOpen) {
        event.preventDefault()
        event.stopPropagation()
        options.close()
        return
    }

    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
        return
    }

    event.preventDefault()
    if (options.stopPropagationOnNav) {
        event.stopPropagation()
    }

    // Capture currentTarget before awaiting render because browsers clear currentTarget after dispatch.
    const triggerEl =
        typeof HTMLElement !== 'undefined'
            ? event.currentTarget instanceof HTMLElement
                ? event.currentTarget
                : null
            : ((event.currentTarget as HTMLElement | null) ?? null)
    if (!options.isOpen) {
        options.open()
        await options.waitForRender?.()
    }

    const menuEl =
        options.resolveMenu?.(triggerEl) ??
        options.menuEl ??
        triggerEl?.parentElement?.querySelector<HTMLElement>(options.menuSelector ?? '[role="menu"]')
    if (!menuEl) {
        return
    }

    const items = getFocusableMenuItems(menuEl, options.itemSelector)
    if (items.length === 0) {
        return
    }

    const target = event.key === 'ArrowUp' ? items[items.length - 1] : items[0]
    target?.focus()
}
