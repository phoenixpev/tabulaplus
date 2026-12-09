import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import {
    combineVoicePrompt,
    isSpeechRecognitionSupported,
    normalizeSpeechLocale,
    resolveSpeechRecognitionConstructor,
    useAiVoiceInput,
} from '../../resources/js/composables/useAiVoiceInput'
import type {
    TabulaSpeechRecognitionErrorCode,
    TabulaSpeechRecognitionErrorEvent,
    TabulaSpeechRecognitionEvent,
    TabulaSpeechRecognitionInstance,
} from '../../resources/js/types/speech'

class FakeSpeechRecognition implements TabulaSpeechRecognitionInstance {
    static instances: FakeSpeechRecognition[] = []
    static autoEndOnStop = true
    static emitErrorOnAbort = false
    static throwOnStart: Error | null = null

    lang = ''
    continuous = false
    interimResults = false
    maxAlternatives = 1
    onstart: ((event: Event) => void) | null = null
    onresult: ((event: TabulaSpeechRecognitionEvent) => void) | null = null
    onerror: ((event: TabulaSpeechRecognitionErrorEvent) => void) | null = null
    onend: ((event: Event) => void) | null = null
    onspeechend: ((event: Event) => void) | null = null

    started = false
    stopped = false
    aborted = false

    constructor() {
        FakeSpeechRecognition.instances.push(this)
    }

    start(): void {
        if (FakeSpeechRecognition.throwOnStart) {
            throw FakeSpeechRecognition.throwOnStart
        }
        this.started = true
        this.onstart?.(new Event('start'))
    }

    stop(): void {
        this.stopped = true
        if (FakeSpeechRecognition.autoEndOnStop) {
            this.onend?.(new Event('end'))
        }
    }

    abort(): void {
        this.aborted = true
        if (FakeSpeechRecognition.emitErrorOnAbort) {
            this.onerror?.({ error: 'aborted' })
        }
        this.onend?.(new Event('end'))
    }

    emitResults(entries: Array<{ transcript: string; isFinal: boolean; confidence?: number }>): void {
        const list = entries.map((e) => {
            const alt = { transcript: e.transcript, confidence: e.confidence ?? 0.95 }
            return Object.assign([alt], {
                isFinal: e.isFinal,
                length: 1,
                item: (idx: number) => (idx === 0 ? alt : undefined)!,
            })
        })
        const results = Object.assign(list, {
            length: list.length,
            item: (idx: number) => list[idx]!,
        })
        this.onresult?.({ resultIndex: 0, results })
    }

    emitError(error: TabulaSpeechRecognitionErrorCode, message?: string): void {
        this.onerror?.({ error, message })
        this.onend?.(new Event('end'))
    }
}

interface SpeechWindowStub {
    isSecureContext?: boolean
    SpeechRecognition?: unknown
    webkitSpeechRecognition?: unknown
}

describe('useAiVoiceInput & Speech Helpers', () => {
    const activeScopes: EffectScope[] = []

    function installSpeechWindow(
        opts: {
            standard?: boolean
            webkit?: boolean
            isSecureContext?: boolean
        } = {},
    ): void {
        const win = window as unknown as SpeechWindowStub
        if (opts.standard ?? true) {
            win.SpeechRecognition = FakeSpeechRecognition
        } else {
            delete win.SpeechRecognition
        }
        if (opts.webkit ?? false) {
            win.webkitSpeechRecognition = FakeSpeechRecognition
        } else {
            delete win.webkitSpeechRecognition
        }
        Object.defineProperty(window, 'isSecureContext', {
            value: opts.isSecureContext ?? true,
            configurable: true,
        })
    }

    function uninstallSpeechWindow(): void {
        const win = window as unknown as SpeechWindowStub
        delete win.SpeechRecognition
        delete win.webkitSpeechRecognition
        Object.defineProperty(window, 'isSecureContext', {
            value: true,
            configurable: true,
        })
    }

    function runInScope<T>(fn: () => T): { scope: EffectScope; result: T } {
        const scope = effectScope()
        activeScopes.push(scope)
        let result!: T
        scope.run(() => {
            result = fn()
        })
        return { scope, result }
    }

    beforeEach(() => {
        FakeSpeechRecognition.instances = []
        FakeSpeechRecognition.autoEndOnStop = true
        FakeSpeechRecognition.emitErrorOnAbort = false
        FakeSpeechRecognition.throwOnStart = null
        installSpeechWindow({ standard: true, webkit: false, isSecureContext: true })
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        uninstallSpeechWindow()
        vi.useRealTimers()
        vi.restoreAllMocks()
    })

    it('detects SpeechRecognition, webkitSpeechRecognition, insecure contexts, and SSR safely', () => {
        expect(resolveSpeechRecognitionConstructor(undefined)).toBeNull()
        expect(resolveSpeechRecognitionConstructor(null)).toBeNull()
        expect(isSpeechRecognitionSupported(undefined)).toBe(false)

        expect(
            resolveSpeechRecognitionConstructor({
                isSecureContext: true,
                SpeechRecognition: FakeSpeechRecognition,
            }),
        ).toBe(FakeSpeechRecognition)
        expect(
            resolveSpeechRecognitionConstructor({
                isSecureContext: true,
                webkitSpeechRecognition: FakeSpeechRecognition,
            }),
        ).toBe(FakeSpeechRecognition)
        expect(
            isSpeechRecognitionSupported({
                isSecureContext: false,
                SpeechRecognition: FakeSpeechRecognition,
            }),
        ).toBe(false)
        expect(isSpeechRecognitionSupported({ isSecureContext: true })).toBe(false)

        installSpeechWindow({ standard: false, webkit: true, isSecureContext: true })
        expect(isSpeechRecognitionSupported()).toBe(true)

        installSpeechWindow({ standard: false, webkit: false, isSecureContext: true })
        expect(isSpeechRecognitionSupported()).toBe(false)
    })

    it('normalizes Laravel and BCP-47 locales and applies resolved lang to SpeechRecognition', () => {
        expect(normalizeSpeechLocale('en_US')).toBe('en-US')
        expect(normalizeSpeechLocale('ar_SA')).toBe('ar-SA')
        expect(normalizeSpeechLocale('fr')).toBe('fr')

        const langSpy = vi.spyOn(navigator, 'language', 'get').mockReturnValue('de-DE')
        expect(normalizeSpeechLocale('')).toBe('de-DE')
        expect(normalizeSpeechLocale(null)).toBe('de-DE')
        expect(normalizeSpeechLocale('not a valid locale!')).toBe('de-DE')
        langSpy.mockReturnValue('')
        expect(normalizeSpeechLocale('')).toBe('en-US')

        const { result } = runInScope(() =>
            useAiVoiceInput({
                locale: () => 'ar_SA',
                maxPromptLength: () => 500,
                getCurrentPrompt: () => '',
                onTranscriptChange: () => {},
            }),
        )

        expect(result.start()).toBe(true)
        expect(FakeSpeechRecognition.instances[0]?.lang).toBe('ar-SA')
        expect(FakeSpeechRecognition.instances[0]?.continuous).toBe(true)
        expect(FakeSpeechRecognition.instances[0]?.interimResults).toBe(true)
        expect(FakeSpeechRecognition.instances[0]?.maxAlternatives).toBe(1)
    })

    it('combines prompts with control-char stripping, append/replace, and surrogate-safe clamping', () => {
        expect(
            combineVoicePrompt('status paid  ', 'unpaid\n\torders', 'over\x00 100', 500, 'append'),
        ).toEqual({
            fullText: 'status paid unpaid orders over 100',
            spokenText: 'unpaid orders over 100',
            truncated: false,
        })

        expect(
            combineVoicePrompt('status paid', 'new query', '', 500, 'replace'),
        ).toEqual({
            fullText: 'new query',
            spokenText: 'new query',
            truncated: false,
        })

        // 'abcd😀' has length 6 (4 ASCII + 2-code-unit surrogate pair); maxLength 5 avoids splitting surrogate
        const surrogateResult = combineVoicePrompt('', 'abcd😀ef', '', 5, 'append')
        expect(surrogateResult).toEqual({
            fullText: 'abcd',
            spokenText: 'abcd😀ef',
            truncated: true,
        })
        expect(surrogateResult.fullText.length).toBe(4)
    })

    it('streams interim and cumulative final results without duplicate segments and calls onComplete on clean end', () => {
        let prompt = ''
        const changes: Array<{ nextPrompt: string; interimText: string; isFinal: boolean }> = []
        const onComplete = vi.fn()

        const { result } = runInScope(() =>
            useAiVoiceInput({
                locale: () => 'en_US',
                maxPromptLength: () => 500,
                getCurrentPrompt: () => prompt,
                onTranscriptChange: (nextPrompt, meta) => {
                    prompt = nextPrompt
                    changes.push({ nextPrompt, interimText: meta.interimText, isFinal: meta.isFinal })
                },
                onComplete,
            }),
        )

        expect(result.start()).toBe(true)
        expect(result.start()).toBe(false) // double-start protection
        expect(FakeSpeechRecognition.instances).toHaveLength(1)
        const rec = FakeSpeechRecognition.instances[0]!

        expect(result.isListening.value).toBe(true)
        expect(result.announcement.value).toBe('Listening for voice query...')

        rec.emitResults([{ transcript: 'unpaid', isFinal: false }])
        expect(prompt).toBe('unpaid')
        expect(result.interimTranscript.value).toBe('unpaid')
        expect(onComplete).not.toHaveBeenCalled()

        // Android-style cumulative results array
        rec.emitResults([
            { transcript: 'unpaid orders', isFinal: true },
            { transcript: 'sorted by total', isFinal: false },
        ])
        expect(prompt).toBe('unpaid orders sorted by total')
        expect(result.finalTranscript.value).toBe('unpaid orders')
        expect(result.interimTranscript.value).toBe('sorted by total')
        expect(onComplete).not.toHaveBeenCalled()

        // Stop commits trailing interim if engine fires onend directly without flipping isFinal
        expect(result.toggle()).toBe(false)
        expect(rec.stopped).toBe(true)
        expect(result.status.value).toBe('idle')
        expect(result.isListening.value).toBe(false)
        expect(result.interimTranscript.value).toBe('')
        expect(prompt).toBe('unpaid orders sorted by total')
        expect(result.announcement.value).toBe(
            'Voice input stopped. Review your prompt before submitting.',
        )
        expect(onComplete).toHaveBeenCalledTimes(1)
        expect(onComplete).toHaveBeenCalledWith(
            'unpaid orders sorted by total',
            'unpaid orders sorted by total',
        )
        expect(changes.at(-1)).toEqual({
            nextPrompt: 'unpaid orders sorted by total',
            interimText: '',
            isFinal: true,
        })
    })

    it('supports append vs replace insertMode, live mode switching, and basePrompt restoration on abort', () => {
        let prompt = 'status paid'
        const onComplete = vi.fn()

        const { result } = runInScope(() =>
            useAiVoiceInput({
                locale: () => 'en',
                maxPromptLength: () => 500,
                getCurrentPrompt: () => prompt,
                onTranscriptChange: (nextPrompt) => {
                    prompt = nextPrompt
                },
                onComplete,
            }),
        )

        expect(result.start()).toBe(true)
        const rec1 = FakeSpeechRecognition.instances[0]!
        rec1.emitResults([{ transcript: 'sorted by total', isFinal: false }])
        expect(prompt).toBe('status paid sorted by total')

        result.setInsertMode('replace')
        expect(prompt).toBe('sorted by total')

        result.setInsertMode('append')
        expect(prompt).toBe('status paid sorted by total')

        // Switch back to replace and abort with zero finalized text -> restores basePrompt
        result.setInsertMode('replace')
        expect(prompt).toBe('sorted by total')
        result.abort()
        expect(rec1.aborted).toBe(true)
        expect(prompt).toBe('status paid')
        expect(result.status.value).toBe('idle')
        expect(onComplete).not.toHaveBeenCalled()
    })

    it('clamps to maxPromptLength cleanly, emits voice_truncated notice, and stops recognition', () => {
        let prompt = ''
        const { result } = runInScope(() =>
            useAiVoiceInput({
                locale: () => 'en',
                maxPromptLength: () => 12,
                getCurrentPrompt: () => prompt,
                onTranscriptChange: (nextPrompt) => {
                    prompt = nextPrompt
                },
            }),
        )

        expect(result.start()).toBe(true)
        const rec = FakeSpeechRecognition.instances[0]!
        rec.emitResults([{ transcript: 'unpaid orders over ten thousand', isFinal: false }])

        expect(prompt).toBe('unpaid order')
        expect(rec.stopped).toBe(true)
        expect(result.notice.value).toBe('Transcript reached the maximum prompt length.')
        expect(result.announcement.value).toBe('Transcript reached the maximum prompt length.')
        expect(result.status.value).toBe('idle')
    })

    it('enforces clamped maxDurationSeconds timeout and 1500ms fallback abort when onend stalls', () => {
        vi.useFakeTimers()
        FakeSpeechRecognition.autoEndOnStop = false
        let prompt = ''
        const onComplete = vi.fn()

        const { result } = runInScope(() =>
            useAiVoiceInput({
                locale: () => 'en',
                maxPromptLength: () => 500,
                maxDurationSeconds: () => 120, // clamps to 60
                getCurrentPrompt: () => prompt,
                onTranscriptChange: (nextPrompt) => {
                    prompt = nextPrompt
                },
                onComplete,
            }),
        )

        expect(result.maxDurationSeconds.value).toBe(60)
        expect(result.start()).toBe(true)
        const rec = FakeSpeechRecognition.instances[0]!

        rec.emitResults([{ transcript: 'paid invoices', isFinal: true }])
        vi.advanceTimersByTime(59_000)
        expect(result.elapsedSeconds.value).toBe(59)
        expect(rec.stopped).toBe(false)

        vi.advanceTimersByTime(1_000)
        expect(rec.stopped).toBe(true)
        expect(rec.aborted).toBe(false)
        expect(result.status.value).toBe('stopping')
        expect(result.notice.value).toBe('Voice listening limit reached (60 s).')
        expect(result.announcement.value).toBe('Voice listening limit reached (60 s).')

        // onend stalled -> 1500ms fallback forces recognition.abort() and finalizes cleanly
        vi.advanceTimersByTime(1_500)
        expect(rec.aborted).toBe(true)
        expect(result.status.value).toBe('idle')
        expect(result.notice.value).toBe('Voice listening limit reached (60 s).')
        expect(result.announcement.value).toBe('Voice listening limit reached (60 s).')
        expect(onComplete).toHaveBeenCalledWith('paid invoices', 'paid invoices')
    })

    it('maps every speech error code to actionable messages and suppresses user abort errors', () => {
        const cases: Array<{ code: TabulaSpeechRecognitionErrorCode; expected: string }> = [
            {
                code: 'not-allowed',
                expected:
                    'Microphone access was blocked. Allow microphone permission in your browser settings and try again.',
            },
            {
                code: 'service-not-allowed',
                expected:
                    'Microphone access was blocked. Allow microphone permission in your browser settings and try again.',
            },
            {
                code: 'no-speech',
                expected: 'No speech was detected. Try speaking closer to your microphone.',
            },
            {
                code: 'audio-capture',
                expected:
                    'No microphone was found. Check that a microphone is connected and enabled.',
            },
            {
                code: 'network',
                expected:
                    'Voice recognition requires a network connection in this browser. Check your connection or type your query.',
            },
            {
                code: 'language-not-supported',
                expected: 'Voice recognition is not supported for language xx-YY.',
            },
            {
                code: 'bad-grammar',
                expected: 'Voice input stopped unexpectedly. Please try again or type your query.',
            },
        ]

        const onComplete = vi.fn()
        const { result } = runInScope(() =>
            useAiVoiceInput({
                locale: () => 'xx_YY',
                maxPromptLength: () => 500,
                getCurrentPrompt: () => '',
                onTranscriptChange: () => {},
                onComplete,
            }),
        )

        for (const testCase of cases) {
            expect(result.start()).toBe(true)
            const rec = FakeSpeechRecognition.instances.at(-1)!
            rec.emitError(testCase.code)
            expect(result.status.value).toBe('error')
            expect(result.error.value).toBe(testCase.expected)
            expect(result.errorCode.value).toBe(testCase.code)
            expect(result.announcement.value).toBe(testCase.expected)
            expect(onComplete).not.toHaveBeenCalled()
            result.clearError()
            expect(result.error.value).toBeNull()
            expect(result.status.value).toBe('idle')
        }

        // User-initiated abort even if engine emits 'aborted' suppresses error display
        FakeSpeechRecognition.emitErrorOnAbort = true
        expect(result.start()).toBe(true)
        result.abort()
        expect(result.error.value).toBeNull()
        expect(result.status.value).toBe('idle')
        expect(onComplete).not.toHaveBeenCalled()

        // Synchronous start() exception
        FakeSpeechRecognition.throwOnStart = new DOMException('Denied', 'NotAllowedError')
        expect(result.start()).toBe(false)
        expect(result.status.value).toBe('error')
        expect(result.errorCode.value).toBe('not-allowed')
    })

    it('tears down recognition, timers, handlers, and global listeners on dispose, visibilitychange, and pagehide', () => {
        const docRemoveSpy = vi.spyOn(document, 'removeEventListener')
        const winRemoveSpy = vi.spyOn(window, 'removeEventListener')

        // 1. Scope disposal
        const { scope, result: disposedVoice } = runInScope(() =>
            useAiVoiceInput({
                locale: () => 'en',
                maxPromptLength: () => 500,
                getCurrentPrompt: () => '',
                onTranscriptChange: () => {},
            }),
        )
        expect(disposedVoice.start()).toBe(true)
        const rec1 = FakeSpeechRecognition.instances[0]!
        scope.stop()
        expect(rec1.aborted).toBe(true)
        expect(rec1.onstart).toBeNull()
        expect(rec1.onresult).toBeNull()
        expect(rec1.onerror).toBeNull()
        expect(rec1.onend).toBeNull()
        expect(rec1.onspeechend).toBeNull()
        expect(docRemoveSpy).toHaveBeenCalledWith('visibilitychange', expect.any(Function))
        expect(winRemoveSpy).toHaveBeenCalledWith('pagehide', expect.any(Function))

        // 2. Tab hidden via visibilitychange
        const { result: visVoice } = runInScope(() =>
            useAiVoiceInput({
                locale: () => 'en',
                maxPromptLength: () => 500,
                getCurrentPrompt: () => '',
                onTranscriptChange: () => {},
            }),
        )
        expect(visVoice.start()).toBe(true)
        const rec2 = FakeSpeechRecognition.instances[1]!
        Object.defineProperty(document, 'visibilityState', {
            value: 'hidden',
            configurable: true,
        })
        document.dispatchEvent(new Event('visibilitychange'))
        expect(rec2.aborted).toBe(true)
        expect(visVoice.isListening.value).toBe(false)
        Object.defineProperty(document, 'visibilityState', {
            value: 'visible',
            configurable: true,
        })

        // 3. pagehide
        const { result: pageHideVoice } = runInScope(() =>
            useAiVoiceInput({
                locale: () => 'en',
                maxPromptLength: () => 500,
                getCurrentPrompt: () => '',
                onTranscriptChange: () => {},
            }),
        )
        expect(pageHideVoice.start()).toBe(true)
        const rec3 = FakeSpeechRecognition.instances[2]!
        window.dispatchEvent(new Event('pagehide'))
        expect(rec3.aborted).toBe(true)
        expect(pageHideVoice.isListening.value).toBe(false)
    })
})
