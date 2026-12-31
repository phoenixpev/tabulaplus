/**
 * Escapes an attribute value for safe interpolation inside CSS attribute selectors.
 */
export function escapeSelectorAttr(value: string): string {
    return typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
        ? CSS.escape(value)
        : value.replace(/["\\]/g, '\\$&')
}

/**
 * Returns true when an event target is an editable form element (`INPUT`,
 * `TEXTAREA`, `SELECT`, or `contentEditable`) so table keyboard shortcuts stand down.
 */
export function isTypingTarget(target: EventTarget | null): boolean {
    return (
        typeof HTMLElement !== 'undefined' &&
        target instanceof HTMLElement &&
        (target.tagName === 'INPUT' ||
            target.tagName === 'TEXTAREA' ||
            target.tagName === 'SELECT' ||
            target.isContentEditable)
    )
}

/**
 * Returns true when the current document is hidden (`document.hidden` or `visibilityState === 'hidden'`).
 */
export function readDocumentHidden(): boolean {
    if (typeof document === 'undefined') {
        return false
    }
    return document.hidden === true || document.visibilityState === 'hidden'
}

/**
 * Resolves the effective `dir` attribute for table surfaces so a default `'ltr'`
 * schema dynamically inherits ambient document direction on runtime toggles.
 */
export function resolveEffectiveDir(
    schemaDir: 'ltr' | 'rtl' | undefined,
): 'ltr' | 'rtl' | undefined {
    return schemaDir === 'rtl' ? 'rtl' : undefined
}

/**
 * Returns true when the effective DOM direction for an element (or document root) is RTL.
 */
export function isElementRtl(el: Element | null | undefined): boolean {
    if (el && typeof window !== 'undefined' && typeof window.getComputedStyle === 'function') {
        if (window.getComputedStyle(el).direction === 'rtl') {
            return true
        }
    }
    return typeof document !== 'undefined' && document.documentElement?.dir === 'rtl'
}
