import type { ComputedRef, Ref } from 'vue'

export type TabulaSpeechRecognitionErrorCode =
    | 'no-speech'
    | 'aborted'
    | 'audio-capture'
    | 'network'
    | 'not-allowed'
    | 'service-not-allowed'
    | 'bad-grammar'
    | 'language-not-supported'
    | (string & {})

export interface TabulaSpeechRecognitionAlternative {
    readonly transcript: string
    readonly confidence: number
}

export interface TabulaSpeechRecognitionResult {
    readonly isFinal: boolean
    readonly length: number
    item?(index: number): TabulaSpeechRecognitionAlternative
    readonly [index: number]: TabulaSpeechRecognitionAlternative | undefined
}

export interface TabulaSpeechRecognitionResultList {
    readonly length: number
    item?(index: number): TabulaSpeechRecognitionResult
    readonly [index: number]: TabulaSpeechRecognitionResult | undefined
}

export interface TabulaSpeechRecognitionEvent {
    readonly resultIndex: number
    readonly results: TabulaSpeechRecognitionResultList
}

export interface TabulaSpeechRecognitionErrorEvent {
    readonly error: TabulaSpeechRecognitionErrorCode
    readonly message?: string | undefined
}

export interface TabulaSpeechRecognitionInstance {
    lang: string
    continuous: boolean
    interimResults: boolean
    maxAlternatives: number
    onstart: ((event: Event) => void) | null
    onresult: ((event: TabulaSpeechRecognitionEvent) => void) | null
    onerror: ((event: TabulaSpeechRecognitionErrorEvent) => void) | null
    onend: ((event: Event) => void) | null
    onspeechend?: ((event: Event) => void) | null
    start(): void
    stop(): void
    abort(): void
}

export type TabulaSpeechRecognitionConstructor = new () => TabulaSpeechRecognitionInstance

export type AiVoiceStatus = 'idle' | 'starting' | 'listening' | 'stopping' | 'error'

export type AiVoiceInsertMode = 'append' | 'replace'

export interface UseAiVoiceInputOptions {
    /** BCP-47 or Laravel locale string (e.g. 'en', 'en_US', 'ar_SA'). */
    locale: () => string
    /** Max prompt length enforced during live transcription (defaults to 500). */
    maxPromptLength: () => number
    /** Maximum recording duration in seconds before graceful auto-stop (clamped 5..60, default 30). */
    maxDurationSeconds?: (() => number) | undefined
    /** Reads the current prompt input value when starting dictation. */
    getCurrentPrompt: () => string
    /** Writes live/final transcribed prompt text back into the prompt input. */
    onTranscriptChange: (
        nextPrompt: string,
        meta: { interimText: string; isFinal: boolean; truncated: boolean },
    ) => void
    /** Optional callback invoked ONLY after clean non-empty final completion (never on abort/error). */
    onComplete?: ((finalPrompt: string, spokenText: string) => void) | undefined
    /** Optional translator for localized error/status strings. */
    translateKey?: ((key: string, params?: Record<string, string | number>) => string) | undefined
    /** Optional override for insert mode when prompt already contains text ('append' | 'replace'). */
    initialInsertMode?: AiVoiceInsertMode | undefined
    /** Optional injectable SpeechRecognition constructor for deterministic unit testing. */
    recognitionFactory?: (() => TabulaSpeechRecognitionConstructor | null) | undefined
}

export interface UseAiVoiceInputReturn {
    isSupported: ComputedRef<boolean>
    status: Readonly<Ref<AiVoiceStatus>>
    isListening: ComputedRef<boolean>
    interimTranscript: Readonly<Ref<string>>
    finalTranscript: Readonly<Ref<string>>
    insertMode: Readonly<Ref<AiVoiceInsertMode>>
    elapsedSeconds: Readonly<Ref<number>>
    maxDurationSeconds: ComputedRef<number>
    error: Readonly<Ref<string | null>>
    errorCode: Readonly<Ref<TabulaSpeechRecognitionErrorCode | null>>
    notice: Readonly<Ref<string | null>>
    announcement: Readonly<Ref<string>>
    setInsertMode: (mode: AiVoiceInsertMode) => void
    start: () => boolean
    stop: () => void
    abort: () => void
    toggle: () => boolean
    clearError: () => void
}
