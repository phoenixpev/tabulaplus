import { onScopeDispose, shallowRef, type Ref } from 'vue'

export interface UseStatusPollerOptions<TStatus> {
    fetchStatus: (statusUrl: string) => Promise<TStatus>
    isTerminal: (status: TStatus) => boolean
    onProgress?: ((status: TStatus) => void | Promise<void>) | undefined
    onTerminal: (status: TStatus) => void | Promise<void>
    onError?: ((error: Error) => void) | undefined
}

export interface UseStatusPollerReturn {
    isPolling: Readonly<Ref<boolean>>
    startPolling: (statusUrl: string, intervalMs: number) => number
    cancelPolling: () => number
    isCurrentToken: (token: number) => boolean
}

/**
 * Recursive `setTimeout` status poller with sequence-token cancellation,
 * 50ms minimum polling delay, and automatic `onScopeDispose` cleanup.
 */
export function useStatusPoller<TStatus>(
    options: UseStatusPollerOptions<TStatus>,
): UseStatusPollerReturn {
    const isPolling = shallowRef(false)
    let timer: ReturnType<typeof setTimeout> | undefined
    let seq = 0

    function clearTimer(): void {
        if (timer !== undefined) {
            clearTimeout(timer)
            timer = undefined
        }
    }

    function cancelPolling(): number {
        clearTimer()
        isPolling.value = false
        return ++seq
    }

    function isCurrentToken(token: number): boolean {
        return token === seq
    }

    function scheduleNext(statusUrl: string, intervalMs: number, token: number): void {
        clearTimer()
        const delay = Math.max(50, intervalMs)
        timer = setTimeout(async () => {
            if (token !== seq) {
                return
            }
            try {
                const status = await options.fetchStatus(statusUrl)
                if (token !== seq) {
                    return
                }

                if (options.isTerminal(status)) {
                    clearTimer()
                    isPolling.value = false
                    await options.onTerminal(status)
                    return
                }

                await options.onProgress?.(status)
                if (token !== seq) {
                    return
                }
                scheduleNext(statusUrl, intervalMs, token)
            } catch (err) {
                if (token !== seq) {
                    return
                }
                clearTimer()
                isPolling.value = false
                const errObj = err instanceof Error ? err : new Error(String(err))
                options.onError?.(errObj)
            }
        }, delay)
    }

    function startPolling(statusUrl: string, intervalMs: number): number {
        const token = cancelPolling()
        isPolling.value = true
        scheduleNext(statusUrl, intervalMs, token)
        return token
    }

    onScopeDispose(() => {
        cancelPolling()
    })

    return {
        isPolling: isPolling as Readonly<Ref<boolean>>,
        startPolling,
        cancelPolling,
        isCurrentToken,
    }
}
