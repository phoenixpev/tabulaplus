import { computed, getCurrentScope, onScopeDispose, shallowRef, type Ref } from 'vue'
import { translate } from '../formatters'
import type {
    AiVoiceInsertMode,
    AiVoiceStatus,
    TabulaSpeechRecognitionConstructor,
    TabulaSpeechRecognitionErrorCode,
    TabulaSpeechRecognitionErrorEvent,
    TabulaSpeechRecognitionEvent,
    TabulaSpeechRecognitionInstance,
    UseAiVoiceInputOptions,
    UseAiVoiceInputReturn,
} from '../types/speech'

interface WindowWithSpeech {
    isSecureContext?: boolean | undefined
    SpeechRecognition?: unknown
    webkitSpeechRecognition?: unknown
}

export function resolveSpeechRecognitionConstructor(
    ...args: [win?: unknown]
): TabulaSpeechRecognitionConstructor | null {
    const win = args.length > 0 ? args[0] : typeof window !== 'undefined' ? window : undefined
    if (typeof win !== 'object' || win === null) {
        return null
    }

    const candidate = win as WindowWithSpeech
    if (candidate.isSecureContext === false) {
        return null
    }

    const ctor = candidate.SpeechRecognition ?? candidate.webkitSpeechRecognition
    return typeof ctor === 'function' ? (ctor as TabulaSpeechRecognitionConstructor) : null
}

export function isSpeechRecognitionSupported(...args: [win?: unknown]): boolean {
    return resolveSpeechRecognitionConstructor(...args) !== null
}

export function normalizeSpeechLocale(rawLocale: string | null | undefined): string {
    const trimmed = (rawLocale ?? '').trim().replace(/_/g, '-')
    if (/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/.test(trimmed)) {
        return trimmed
    }
    if (
        typeof navigator !== 'undefined' &&
        typeof navigator.language === 'string' &&
        navigator.language.trim() !== ''
    ) {
        return navigator.language.trim()
    }
    return 'en-US'
}

function stripControlChars(text: string): string {
    return text.replace(/[\x00-\x1F\x7F]+/g, ' ').replace(/\s{2,}/g, ' ')
}

function sliceUnicodeSafe(value: string, maxLength: number): { text: string; truncated: boolean } {
    if (maxLength <= 0 || value.length <= maxLength) {
        return { text: value, truncated: false }
    }
    let end = maxLength
    // Avoid splitting a UTF-16 surrogate pair at the slice boundary.
    const code = value.charCodeAt(end - 1)
    if (code >= 0xd800 && code <= 0xdbff) {
        end -= 1
    }
    return { text: value.slice(0, end), truncated: true }
}

export function combineVoicePrompt(
    basePrompt: string,
    finalSpoken: string,
    interimSpoken: string,
    maxLength: number,
    mode: AiVoiceInsertMode,
): { fullText: string; spokenText: string; truncated: boolean } {
    const spokenRaw = stripControlChars(`${finalSpoken} ${interimSpoken}`).trim()
    const cleanBase = mode === 'append' ? basePrompt.trimEnd() : ''
    const joined =
        cleanBase !== '' && spokenRaw !== ''
            ? `${cleanBase} ${spokenRaw}`
            : cleanBase !== ''
              ? cleanBase
              : spokenRaw

    const { text, truncated } = sliceUnicodeSafe(joined, maxLength)
    return { fullText: text, spokenText: spokenRaw, truncated }
}

export function useAiVoiceInput(options: UseAiVoiceInputOptions): UseAiVoiceInputReturn {
    const status = shallowRef<AiVoiceStatus>('idle')
    const interimTranscript = shallowRef<string>('')
    const finalTranscript = shallowRef<string>('')
    const insertMode = shallowRef<AiVoiceInsertMode>(options.initialInsertMode ?? 'append')
    const elapsedSeconds = shallowRef<number>(0)
    const error = shallowRef<string | null>(null)
    const errorCode = shallowRef<TabulaSpeechRecognitionErrorCode | null>(null)
    const notice = shallowRef<string | null>(null)
    const announcement = shallowRef<string>('')

    let recognition: TabulaSpeechRecognitionInstance | null = null
    let basePromptAtStart = ''
    let userAborted = false
    let sessionHadError = false
    let sessionTruncated = false
    let maxDurationTimer: ReturnType<typeof setTimeout> | null = null
    let elapsedInterval: ReturnType<typeof setInterval> | null = null
    let forceAbortTimer: ReturnType<typeof setTimeout> | null = null
    let listenersAttached = false

    const maxDurationSeconds = computed<number>(() => {
        const raw = options.maxDurationSeconds?.() ?? 30
        if (!Number.isFinite(raw)) {
            return 30
        }
        return Math.max(5, Math.min(60, Math.round(raw)))
    })

    const isSupported = computed<boolean>(() =>
        options.recognitionFactory
            ? options.recognitionFactory() !== null
            : isSpeechRecognitionSupported(),
    )

    const isListening = computed<boolean>(
        () => status.value === 'starting' || status.value === 'listening',
    )

    function t(key: string, params?: Record<string, string | number>): string {
        return translate(null, options.translateKey, key, params)
    }

    function mapSpeechError(code: TabulaSpeechRecognitionErrorCode, locale: string): string {
        switch (code) {
            case 'not-allowed':
            case 'service-not-allowed':
                return t('ai.voice_error_permission')
            case 'no-speech':
                return t('ai.voice_error_no_speech')
            case 'audio-capture':
                return t('ai.voice_error_no_mic')
            case 'network':
                return t('ai.voice_error_network')
            case 'language-not-supported':
                return t('ai.voice_error_language', { locale })
            default:
                return t('ai.voice_error_generic')
        }
    }

    function clearTimers(): void {
        if (maxDurationTimer !== null) {
            clearTimeout(maxDurationTimer)
            maxDurationTimer = null
        }
        if (elapsedInterval !== null) {
            clearInterval(elapsedInterval)
            elapsedInterval = null
        }
        if (forceAbortTimer !== null) {
            clearTimeout(forceAbortTimer)
            forceAbortTimer = null
        }
    }

    function onVisibilityChange(): void {
        if (typeof document !== 'undefined' && document.visibilityState === 'hidden') {
            abort()
        }
    }

    function onPageHide(): void {
        abort()
    }

    function attachLifecycleListeners(): void {
        if (listenersAttached) {
            return
        }
        listenersAttached = true
        if (typeof document !== 'undefined') {
            document.addEventListener('visibilitychange', onVisibilityChange)
        }
        if (typeof window !== 'undefined') {
            window.addEventListener('pagehide', onPageHide)
        }
    }

    function removeLifecycleListeners(): void {
        if (!listenersAttached) {
            return
        }
        listenersAttached = false
        if (typeof document !== 'undefined') {
            document.removeEventListener('visibilitychange', onVisibilityChange)
        }
        if (typeof window !== 'undefined') {
            window.removeEventListener('pagehide', onPageHide)
        }
    }

    function detachRecognition(rec: TabulaSpeechRecognitionInstance): void {
        rec.onstart = null
        rec.onresult = null
        rec.onerror = null
        rec.onend = null
        rec.onspeechend = null
    }

    function emitFinalOnlyPrompt(maxLen: number): void {
        const reconciled = combineVoicePrompt(
            basePromptAtStart,
            finalTranscript.value,
            '',
            maxLen,
            insertMode.value,
        )
        options.onTranscriptChange(reconciled.fullText, {
            interimText: '',
            isFinal: true,
            truncated: reconciled.truncated,
        })
    }

    function finalizeSession(forceAbort: boolean): void {
        const rec = recognition
        recognition = null
        clearTimers()
        removeLifecycleListeners()
        if (rec) {
            detachRecognition(rec)
            if (forceAbort) {
                try {
                    rec.abort()
                } catch {
                    // Ignore InvalidStateError when engine already stopped.
                }
            }
        }

        const maxLen = options.maxPromptLength()

        if (userAborted || sessionHadError) {
            const hadInterim = interimTranscript.value !== ''
            interimTranscript.value = ''
            if (userAborted && finalTranscript.value.trim() === '') {
                options.onTranscriptChange(basePromptAtStart, {
                    interimText: '',
                    isFinal: true,
                    truncated: false,
                })
            } else if (hadInterim) {
                emitFinalOnlyPrompt(maxLen)
            }
            status.value = userAborted ? 'idle' : 'error'
            return
        }

        const trailingInterim = interimTranscript.value.trim()
        if (trailingInterim !== '') {
            finalTranscript.value = [finalTranscript.value.trim(), trailingInterim]
                .filter((part) => part !== '')
                .join(' ')
        }
        interimTranscript.value = ''
        status.value = 'idle'

        const combined = combineVoicePrompt(
            basePromptAtStart,
            finalTranscript.value,
            '',
            maxLen,
            insertMode.value,
        )

        if (trailingInterim !== '') {
            options.onTranscriptChange(combined.fullText, {
                interimText: '',
                isFinal: true,
                truncated: combined.truncated,
            })
        }

        if (combined.spokenText !== '') {
            if (notice.value === null) {
                announcement.value = t('ai.voice_ready')
            }
            options.onComplete?.(combined.fullText, combined.spokenText)
        }
    }

    function stop(): void {
        const rec = recognition
        if (
            !rec ||
            status.value === 'idle' ||
            status.value === 'error' ||
            status.value === 'stopping'
        ) {
            return
        }

        status.value = 'stopping'
        clearTimers()
        forceAbortTimer = setTimeout(() => {
            forceAbortTimer = null
            finalizeSession(true)
        }, 1500)

        try {
            rec.stop()
        } catch {
            finalizeSession(true)
        }
    }

    function abort(): void {
        const rec = recognition
        if (!rec) {
            clearTimers()
            removeLifecycleListeners()
            return
        }

        userAborted = true
        clearTimers()
        removeLifecycleListeners()
        try {
            rec.abort()
        } catch {
            // Ignore InvalidStateError when engine already stopped.
        }
        if (recognition === rec) {
            finalizeSession(false)
        }
        announcement.value = ''
    }

    function start(): boolean {
        if (
            status.value === 'starting' ||
            status.value === 'listening' ||
            status.value === 'stopping'
        ) {
            return false
        }

        const Ctor = options.recognitionFactory
            ? options.recognitionFactory()
            : resolveSpeechRecognitionConstructor()
        if (!Ctor) {
            return false
        }

        // Clean up any orphaned recognition handle (e.g. an error without onend).
        if (recognition !== null) {
            detachRecognition(recognition)
            try {
                recognition.abort()
            } catch {
                // Ignore already-stopped InvalidStateError.
            }
            recognition = null
        }

        basePromptAtStart = options.getCurrentPrompt()
        error.value = null
        errorCode.value = null
        notice.value = null
        announcement.value = ''
        interimTranscript.value = ''
        finalTranscript.value = ''
        elapsedSeconds.value = 0
        userAborted = false
        sessionHadError = false
        sessionTruncated = false

        const rec = new Ctor()
        const resolvedLang = normalizeSpeechLocale(options.locale())
        rec.lang = resolvedLang
        rec.continuous = true
        rec.interimResults = true
        rec.maxAlternatives = 1

        recognition = rec
        status.value = 'starting'
        attachLifecycleListeners()

        rec.onstart = () => {
            if (recognition !== rec) {
                return
            }
            clearTimers()
            status.value = 'listening'
            announcement.value = t('ai.voice_listening_status')
            elapsedSeconds.value = 0

            elapsedInterval = setInterval(() => {
                elapsedSeconds.value += 1
            }, 1000)

            const seconds = maxDurationSeconds.value
            maxDurationTimer = setTimeout(() => {
                maxDurationTimer = null
                const msg = t('ai.voice_timeout', { seconds })
                notice.value = msg
                announcement.value = msg
                stop()
            }, seconds * 1000)
        }

        rec.onresult = (event: TabulaSpeechRecognitionEvent) => {
            if (recognition !== rec) {
                return
            }
            const results = event.results
            const finalParts: string[] = []
            const interimParts: string[] = []

            for (let i = 0; i < results.length; i += 1) {
                const result = results.item ? results.item(i) : results[i]
                if (!result) {
                    continue
                }
                const alt = result.item ? result.item(0) : result[0]
                const transcript = alt?.transcript ?? ''
                if (transcript === '') {
                    continue
                }
                if (result.isFinal) {
                    finalParts.push(transcript)
                } else {
                    interimParts.push(transcript)
                }
            }

            const finalStr = finalParts.join(' ').trim()
            const interimStr = interimParts.join(' ').trim()
            finalTranscript.value = finalStr
            interimTranscript.value = interimStr

            const maxLen = options.maxPromptLength()
            const combined = combineVoicePrompt(
                basePromptAtStart,
                finalStr,
                interimStr,
                maxLen,
                insertMode.value,
            )

            options.onTranscriptChange(combined.fullText, {
                interimText: interimStr,
                isFinal: interimStr === '' && finalStr !== '',
                truncated: combined.truncated,
            })

            if (combined.truncated && !sessionTruncated) {
                sessionTruncated = true
                const msg = t('ai.voice_truncated')
                notice.value = msg
                announcement.value = msg
                stop()
            }
        }

        rec.onerror = (event: TabulaSpeechRecognitionErrorEvent) => {
            if (recognition !== rec) {
                return
            }
            if (event.error === 'aborted' && userAborted) {
                return
            }

            sessionHadError = true
            clearTimers()
            removeLifecycleListeners()
            const msg = mapSpeechError(event.error, resolvedLang)
            error.value = msg
            errorCode.value = event.error
            announcement.value = msg
            status.value = 'error'
        }

        rec.onend = () => {
            if (recognition !== rec) {
                return
            }
            finalizeSession(false)
        }

        try {
            rec.start()
        } catch (err) {
            const domName = err instanceof Error ? err.name : ''
            const mappedCode: TabulaSpeechRecognitionErrorCode =
                domName === 'NotAllowedError' || domName === 'SecurityError'
                    ? 'not-allowed'
                    : 'aborted'
            sessionHadError = true
            const msg = mapSpeechError(mappedCode, resolvedLang)
            error.value = msg
            errorCode.value = mappedCode
            announcement.value = msg
            status.value = 'error'
            clearTimers()
            removeLifecycleListeners()
            detachRecognition(rec)
            recognition = null
            return false
        }

        return !sessionHadError
    }

    function toggle(): boolean {
        if (isListening.value) {
            stop()
            return false
        }
        if (status.value === 'stopping') {
            abort()
            return false
        }
        return start()
    }

    function setInsertMode(mode: AiVoiceInsertMode): void {
        if (insertMode.value === mode) {
            return
        }
        insertMode.value = mode
        if (
            status.value === 'starting' ||
            status.value === 'listening' ||
            status.value === 'stopping'
        ) {
            const maxLen = options.maxPromptLength()
            const combined = combineVoicePrompt(
                basePromptAtStart,
                finalTranscript.value,
                interimTranscript.value,
                maxLen,
                mode,
            )
            options.onTranscriptChange(combined.fullText, {
                interimText: interimTranscript.value,
                isFinal: interimTranscript.value === '' && finalTranscript.value !== '',
                truncated: combined.truncated,
            })
        }
    }

    function clearError(): void {
        error.value = null
        errorCode.value = null
        if (status.value === 'error') {
            status.value = 'idle'
            announcement.value = ''
        }
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            abort()
        })
    }

    return {
        isSupported,
        status: status as Readonly<Ref<AiVoiceStatus>>,
        isListening,
        interimTranscript: interimTranscript as Readonly<Ref<string>>,
        finalTranscript: finalTranscript as Readonly<Ref<string>>,
        insertMode: insertMode as Readonly<Ref<AiVoiceInsertMode>>,
        elapsedSeconds: elapsedSeconds as Readonly<Ref<number>>,
        maxDurationSeconds,
        error: error as Readonly<Ref<string | null>>,
        errorCode: errorCode as Readonly<Ref<TabulaSpeechRecognitionErrorCode | null>>,
        notice: notice as Readonly<Ref<string | null>>,
        announcement: announcement as Readonly<Ref<string>>,
        setInsertMode,
        start,
        stop,
        abort,
        toggle,
        clearError,
    }
}
