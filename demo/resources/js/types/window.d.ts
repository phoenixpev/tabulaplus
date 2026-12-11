/**
 * Global `window` augmentations used by the demo app.
 */
export {}

declare global {
    interface Window {
        /**
         * Debug handle for the mounted 1.05M-row virtualized table on
         * `/demo/scale/virtualized`, set by `Scale/Virtualized.vue` for manual
         * console inspection and Vitest assertions. Removed on table dispose.
         */
        __tabulaVirtualTable?: unknown
    }
}
