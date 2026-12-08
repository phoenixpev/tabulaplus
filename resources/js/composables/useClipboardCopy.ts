import { onScopeDispose, shallowRef, type Ref } from 'vue'
import { copyTextToClipboard } from '../utils/clipboard'

export interface UseClipboardCopyOptions {
    resetMs?: number | undefined
}

export interface UseClipboardCopyReturn {
    copied: Readonly<Ref<boolean>>
    copy: (text: string) => Promise<boolean>
    reset: () => void
}

/**
 * Copies text via `copyTextToClipboard` (with `execCommand('copy')` fallback),
 * manages transient `copied` indicator state, and cleans up timers on scope dispose.
 */
export function useClipboardCopy(
    options?: UseClipboardCopyOptions,
): UseClipboardCopyReturn {
    const resetMs = options?.resetMs ?? 1500
    const copied = shallowRef(false)
    let copyTimer: ReturnType<typeof setTimeout> | undefined

    function reset(): void {
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
            copyTimer = undefined
        }
        copied.value = false
    }

    async function copy(text: string): Promise<boolean> {
        if (text === '') {
            return false
        }
        const ok = await copyTextToClipboard(text)
        if (!ok) {
            return false
        }
        copied.value = true
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copied.value = false
            copyTimer = undefined
        }, resetMs)
        return true
    }

    onScopeDispose(reset)

    return {
        copied: copied as Readonly<Ref<boolean>>,
        copy,
        reset,
    }
}
