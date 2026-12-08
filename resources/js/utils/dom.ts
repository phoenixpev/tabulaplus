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
