import { shallowRef, watch, type ComputedRef, type Ref } from 'vue'
import { resolveHttpErrorMessage } from '../formatters'
import {
    TableHttpError,
    generateIdempotencyKey,
    triggerBlobDownload,
    triggerUrlDownload,
} from '../transports/types'
import { sanitizeSafeUrl } from '../utils/url'
import { useStatusPoller } from './useStatusPoller'
import type { TableImportState, TabulaTranslator } from '../types/components'
import type {
    ImportMappingProfile,
    ImportMatchMode,
    ImportTransformRule,
    TableSchema,
} from '../types/schema'
import type { TableHttpClient, TableTransport } from '../types/transport'
import type {
    ActionDownloadResponse,
    ImportCommitPayload,
    ImportPreviewResponse,
    ImportProfileDeleteResponse,
    ImportProfileListResponse,
    ImportProfileMutationResponse,
    ImportProfileSavePayload,
    ImportRepreviewPayload,
    TableEndpoints,
} from '../types/wire'

const FORBIDDEN_KEYS = new Set(['__proto__', 'constructor', 'prototype'])

export interface UseTableImportOptions {
    schema: ComputedRef<TableSchema>
    endpoints: ComputedRef<TableEndpoints>
    transport: TableTransport
    httpClient: TableHttpClient
    pluginTranslator?: TabulaTranslator | undefined
    onCompleted?: (() => Promise<void>) | undefined
    onError?: ((error: Error) => void) | undefined
}

export interface UploadImportPreviewExtra {
    profile_id?: string | null | undefined
    match_mode?: ImportMatchMode | undefined
    transforms?: Record<string, ImportTransformRule[]> | undefined
    column_defaults?: Record<string, string | number | boolean | null> | undefined
    sheet_mappings?: Record<string, string> | undefined
}

export interface UseTableImportReturn {
    importState: Readonly<Ref<TableImportState>>
    downloadImportTemplate: (format?: 'csv' | 'xlsx') => Promise<void>
    uploadImportPreview: (
        file: File,
        mapping?: Record<string, string>,
        slotMappings?: Record<string, string[]>,
        extra?: UploadImportPreviewExtra,
    ) => Promise<ImportPreviewResponse | null>
    repreviewImport: (
        overrides?: Partial<Omit<ImportRepreviewPayload, 'import_token'>>,
    ) => Promise<ImportPreviewResponse | null>
    loadImportProfiles: (force?: boolean) => Promise<readonly ImportMappingProfile[]>
    applyImportProfile: (profileId: string | null) => Promise<ImportPreviewResponse | null>
    clearImportProfile: (options?: {
        keepDraft?: boolean | undefined
    }) => Promise<ImportPreviewResponse | null>
    setImportMapping: (mapping: Record<string, string>) => void
    setImportSlotMappings: (slotMappings: Record<string, string[]>) => void
    setImportTransforms: (transforms: Record<string, ImportTransformRule[]>) => void
    setImportColumnDefaults: (
        columnDefaults: Record<string, string | number | boolean | null>,
    ) => void
    setImportSheetMappings: (sheetMappings: Record<string, string>) => void
    setImportMatchMode: (matchMode: ImportMatchMode) => void
    saveImportProfile: (
        payload: ImportProfileSavePayload,
    ) => Promise<ImportMappingProfile | null>
    updateImportProfile: (
        profileId: string,
        payload: Partial<ImportProfileSavePayload>,
    ) => Promise<ImportMappingProfile | null>
    deleteImportProfile: (profileId: string) => Promise<boolean>
    downloadImportErrorReport: () => void
    commitImport: (skipInvalidRows?: boolean) => Promise<void>
    cancelImportPolling: () => void
    resetImport: () => void
}

function isPlainRecord(value: unknown): value is Record<string, unknown> {
    return value !== null && typeof value === 'object' && !Array.isArray(value)
}

function cloneStringRecord(source: unknown): Record<string, string> {
    if (!isPlainRecord(source)) {
        return {}
    }
    const cloned: Record<string, string> = {}
    for (const [key, val] of Object.entries(source)) {
        if (!FORBIDDEN_KEYS.has(key) && typeof val === 'string') {
            cloned[key] = val
        }
    }
    return cloned
}

function cloneSlotMappings(source: unknown): Record<string, string[]> {
    if (!isPlainRecord(source)) {
        return {}
    }
    const cloned: Record<string, string[]> = {}
    for (const [colKey, headers] of Object.entries(source)) {
        if (FORBIDDEN_KEYS.has(colKey) || !Array.isArray(headers)) {
            continue
        }
        cloned[colKey] = headers.filter((item): item is string => typeof item === 'string')
    }
    return cloned
}

function cloneTransforms(source: unknown): Record<string, ImportTransformRule[]> {
    if (!isPlainRecord(source)) {
        return {}
    }
    const cloned: Record<string, ImportTransformRule[]> = {}
    for (const [colKey, rules] of Object.entries(source)) {
        if (FORBIDDEN_KEYS.has(colKey) || !Array.isArray(rules)) {
            continue
        }
        cloned[colKey] = rules
            .filter((rule): rule is ImportTransformRule => isPlainRecord(rule) && typeof rule['type'] === 'string')
            .map((rule) => ({
                type: rule.type,
                ...(isPlainRecord(rule.params) ? { params: { ...rule.params } } : {}),
            }))
    }
    return cloned
}

function cloneColumnDefaults(
    source: unknown,
): Record<string, string | number | boolean | null> {
    if (!isPlainRecord(source)) {
        return {}
    }
    const cloned: Record<string, string | number | boolean | null> = {}
    for (const [colKey, value] of Object.entries(source)) {
        if (FORBIDDEN_KEYS.has(colKey)) {
            continue
        }
        if (
            value === null ||
            typeof value === 'string' ||
            typeof value === 'number' ||
            typeof value === 'boolean'
        ) {
            cloned[colKey] = value
        }
    }
    return cloned
}

function normalizeProfile(profile: ImportMappingProfile): ImportMappingProfile {
    return {
        ...profile,
        mapping: cloneStringRecord(profile.mapping),
        header_aliases: cloneStringRecord(profile.header_aliases),
        slot_mappings: cloneSlotMappings(profile.slot_mappings),
        sheet_mappings: cloneStringRecord(profile.sheet_mappings),
        transforms: cloneTransforms(profile.transforms),
        column_defaults: cloneColumnDefaults(profile.column_defaults),
    }
}

function buildProfileItemUrl(baseEndpoint: string, profileId: string): string {
    const queryIndex = baseEndpoint.indexOf('?')
    const basePath = (queryIndex >= 0 ? baseEndpoint.slice(0, queryIndex) : baseEndpoint).replace(
        /\/+$/,
        '',
    )
    const query = queryIndex >= 0 ? baseEndpoint.slice(queryIndex) : ''
    return `${basePath}/${encodeURIComponent(profileId)}${query}`
}

function extractValidationErrors(err: unknown): Record<string, string[]> {
    return err instanceof TableHttpError && err.status === 422 ? err.errors : {}
}

function resolveDefaultMatchMode(schema: TableSchema): ImportMatchMode {
    return schema.imports?.mapping_profiles?.default_match_mode ?? 'upsert'
}

function createInitialImportState(
    defaultMatchMode: ImportMatchMode = 'upsert',
    preserved?: {
        profiles?: ImportMappingProfile[] | undefined
        loadingProfiles?: boolean | undefined
        profilesLoaded?: boolean | undefined
    },
): TableImportState {
    return {
        step: 'upload',
        status: 'idle',
        file: null,
        preview: null,
        mapping: {},
        slotMappings: {},
        skipInvalidRows: false,
        importId: null,
        processedRows: 0,
        totalRows: null,
        imported: 0,
        updated: 0,
        skipped: 0,
        errorReportUrl: null,
        error: null,
        validationErrors: {},
        profiles: preserved?.profiles ? [...preserved.profiles] : [],
        loadingProfiles: preserved?.loadingProfiles ?? false,
        profilesLoaded: preserved?.profilesLoaded ?? false,
        selectedProfileId: null,
        profileAutoMatched: false,
        profileMatchReason: null,
        profileMatchScore: null,
        suggestedProfiles: [],
        transforms: {},
        columnDefaults: {},
        sheetMappings: {},
        matchMode: defaultMatchMode,
        dryRun: null,
        repreviewing: false,
        profileError: null,
        profileWarnings: [],
    }
}

export function useTableImport(options: UseTableImportOptions): UseTableImportReturn {
    const importState = shallowRef<TableImportState>(
        createInitialImportState(resolveDefaultMatchMode(options.schema.value)),
    )

    let autoMatchDisabled = false
    let hasCustomTransforms = false
    let hasCustomColumnDefaults = false
    let hasCustomSheetMappings = false
    let hasCustomMatchMode = false
    let loadedScopeKey = ''
    let inflightProfilesPromise: Promise<readonly ImportMappingProfile[]> | null = null
    let inflightProfilesScope = ''

    function currentProfilesScopeKey(): string {
        return `${options.schema.value.name}|${options.endpoints.value.import_profiles ?? ''}`
    }

    function canUseImportProfiles(): boolean {
        return Boolean(
            options.schema.value.capabilities.import_mapping_profiles &&
                options.endpoints.value.import_profiles,
        )
    }

    function findKnownProfile(profileId: string): ImportMappingProfile | undefined {
        const fromList = importState.value.profiles.find((entry) => entry.id === profileId)
        if (fromList) {
            return fromList
        }
        const fromPresets = options.schema.value.imports?.mapping_profiles?.preset_profiles?.find(
            (entry) => entry.id === profileId,
        )
        return fromPresets ? normalizeProfile(fromPresets) : undefined
    }

    watch(
        () => currentProfilesScopeKey(),
        (nextScope, prevScope) => {
            if (nextScope === prevScope) {
                return
            }
            loadedScopeKey = ''
            inflightProfilesPromise = null
            inflightProfilesScope = ''
            autoMatchDisabled = false
            hasCustomTransforms = false
            hasCustomColumnDefaults = false
            hasCustomSheetMappings = false
            hasCustomMatchMode = false
            importState.value = createInitialImportState(
                resolveDefaultMatchMode(options.schema.value),
            )
        },
    )

    const poller = useStatusPoller({
        fetchStatus: (statusUrl) => options.transport.pollImportStatus(statusUrl),
        isTerminal: (status) => status.status === 'completed' || status.status === 'failed',
        onProgress: (status) => {
            const safeErrorReport = sanitizeSafeUrl(status.error_report_url)
            importState.value = {
                ...importState.value,
                status: 'queued',
                importId: status.import_id,
                processedRows: status.processed_rows,
                totalRows: status.total_rows,
                imported: status.imported,
                updated: status.updated,
                skipped: status.skipped,
                errorReportUrl: safeErrorReport || importState.value.errorReportUrl,
            }
        },
        onTerminal: async (status) => {
            const safeErrorReport = sanitizeSafeUrl(status.error_report_url)
            if (status.status === 'completed') {
                importState.value = {
                    ...importState.value,
                    step: 'completed',
                    status: 'completed',
                    importId: status.import_id,
                    processedRows: status.processed_rows,
                    totalRows: status.total_rows,
                    imported: status.imported,
                    updated: status.updated,
                    skipped: status.skipped,
                    errorReportUrl: safeErrorReport || importState.value.errorReportUrl,
                    error: null,
                }
                await options.onCompleted?.()
                return
            }

            importState.value = {
                ...importState.value,
                step: 'failed',
                status: 'failed',
                importId: status.import_id,
                processedRows: status.processed_rows,
                totalRows: status.total_rows,
                errorReportUrl: safeErrorReport || importState.value.errorReportUrl,
                error: status.error ?? 'Import failed.',
            }
        },
        onError: (errObj) => {
            importState.value = {
                ...importState.value,
                step: 'failed',
                status: 'failed',
                error: resolveHttpErrorMessage(
                    errObj,
                    options.schema.value,
                    options.pluginTranslator,
                    'imports.failed',
                ),
            }
            options.onError?.(errObj)
        },
    })

    function cancelImportPolling(): void {
        poller.cancelPolling()
    }

    function resetImport(): void {
        cancelImportPolling()
        autoMatchDisabled = false
        hasCustomTransforms = false
        hasCustomColumnDefaults = false
        hasCustomSheetMappings = false
        hasCustomMatchMode = false
        importState.value = createInitialImportState(
            resolveDefaultMatchMode(options.schema.value),
            {
                profiles: importState.value.profiles,
                loadingProfiles: importState.value.loadingProfiles,
                profilesLoaded: importState.value.profilesLoaded,
            },
        )
    }

    async function downloadImportTemplate(format?: 'csv' | 'xlsx'): Promise<void> {
        const endpoint = options.endpoints.value.import_template
        if (!endpoint) {
            return
        }

        const safeUrl = sanitizeSafeUrl(endpoint)
        if (!safeUrl) {
            return
        }

        const requestUrl =
            format === 'xlsx'
                ? `${safeUrl}${safeUrl.includes('?') ? '&' : '?'}format=xlsx`
                : format === 'csv'
                  ? `${safeUrl}${safeUrl.includes('?') ? '&' : '?'}format=csv`
                  : safeUrl
        const fallbackFilename = `${options.schema.value.name}-import-template.${format === 'xlsx' ? 'xlsx' : 'csv'}`

        try {
            const response = await options.httpClient.request<ActionDownloadResponse | Blob>({
                url: requestUrl,
                method: 'GET',
                responseType: 'auto',
            })

            const data = response.data
            if (data instanceof Blob) {
                triggerBlobDownload(data, fallbackFilename)
                return
            }
            if (
                data !== null &&
                typeof data === 'object' &&
                'mode' in data &&
                data.mode === 'download'
            ) {
                triggerBlobDownload(data.blob, data.filename ?? fallbackFilename)
            }
        } catch (err) {
            const errObj = err instanceof Error ? err : new Error(String(err))
            importState.value = {
                ...importState.value,
                error: resolveHttpErrorMessage(
                    err,
                    options.schema.value,
                    options.pluginTranslator,
                    'imports.failed',
                ),
            }
            options.onError?.(errObj)
        }
    }

    async function loadImportProfiles(
        force = false,
    ): Promise<readonly ImportMappingProfile[]> {
        if (!canUseImportProfiles()) {
            return []
        }

        const endpoint = sanitizeSafeUrl(options.endpoints.value.import_profiles)
        if (!endpoint) {
            return []
        }

        const scopeKey = currentProfilesScopeKey()
        if (!force && importState.value.profilesLoaded && loadedScopeKey === scopeKey) {
            return importState.value.profiles
        }

        if (!force && inflightProfilesPromise !== null && inflightProfilesScope === scopeKey) {
            return await inflightProfilesPromise
        }

        importState.value = {
            ...importState.value,
            loadingProfiles: true,
            profileError: null,
        }

        const requestPromise = (async (): Promise<readonly ImportMappingProfile[]> => {
            try {
                const response = await options.httpClient.request<ImportProfileListResponse>({
                    url: endpoint,
                    method: 'GET',
                })

                if (currentProfilesScopeKey() !== scopeKey) {
                    return []
                }

                const rawProfiles = Array.isArray(response.data?.profiles)
                    ? response.data.profiles
                    : (options.schema.value.imports?.mapping_profiles?.preset_profiles ?? [])
                const profiles = rawProfiles.map(normalizeProfile)
                loadedScopeKey = scopeKey
                importState.value = {
                    ...importState.value,
                    profiles,
                    loadingProfiles: false,
                    profilesLoaded: true,
                    profileError: null,
                }
                return profiles
            } catch (err) {
                if (currentProfilesScopeKey() !== scopeKey) {
                    return []
                }
                const errObj = err instanceof Error ? err : new Error(String(err))
                const fallbackPresets = (
                    options.schema.value.imports?.mapping_profiles?.preset_profiles ?? []
                ).map(normalizeProfile)
                importState.value = {
                    ...importState.value,
                    profiles:
                        importState.value.profiles.length > 0
                            ? importState.value.profiles
                            : fallbackPresets,
                    loadingProfiles: false,
                    profileError: resolveHttpErrorMessage(
                        err,
                        options.schema.value,
                        options.pluginTranslator,
                        'errors.generic',
                    ),
                }
                options.onError?.(errObj)
                return importState.value.profiles
            } finally {
                if (inflightProfilesScope === scopeKey) {
                    inflightProfilesPromise = null
                }
            }
        })()

        inflightProfilesScope = scopeKey
        inflightProfilesPromise = requestPromise
        return await requestPromise
    }

    function applyPreviewResponse(
        preview: ImportPreviewResponse,
        file: File | null,
        fallback: {
            slotMappings?: Record<string, string[]> | undefined
            transforms?: Record<string, ImportTransformRule[]> | undefined
            columnDefaults?: Record<string, string | number | boolean | null> | undefined
            sheetMappings?: Record<string, string> | undefined
            matchMode?: ImportMatchMode | undefined
            selectedProfileId?: string | null | undefined
        } = {},
    ): void {
        const safeErrorReport = sanitizeSafeUrl(preview.error_report_url)
        const resolvedProfileId =
            preview.active_profile_id !== undefined
                ? preview.active_profile_id
                : fallback.selectedProfileId !== undefined
                  ? (fallback.selectedProfileId || null)
                  : importState.value.selectedProfileId

        if (resolvedProfileId) {
            autoMatchDisabled = false
        }

        const resolvedTransforms =
            preview.active_transforms !== undefined
                ? cloneTransforms(preview.active_transforms)
                : fallback.transforms !== undefined
                  ? cloneTransforms(fallback.transforms)
                  : {}

        const resolvedColumnDefaults =
            preview.active_column_defaults !== undefined
                ? cloneColumnDefaults(preview.active_column_defaults)
                : fallback.columnDefaults !== undefined
                  ? cloneColumnDefaults(fallback.columnDefaults)
                  : {}

        const resolvedSheetMappings =
            preview.active_sheet_mappings !== undefined
                ? cloneStringRecord(preview.active_sheet_mappings)
                : fallback.sheetMappings !== undefined
                  ? cloneStringRecord(fallback.sheetMappings)
                  : {}

        const resolvedMatchMode =
            preview.active_match_mode ??
            fallback.matchMode ??
            resolveDefaultMatchMode(options.schema.value)

        importState.value = {
            ...importState.value,
            step: 'preview',
            status: 'previewed',
            file,
            preview,
            mapping: cloneStringRecord(preview.detected_mapping),
            slotMappings:
                preview.detected_slot_mappings !== undefined
                    ? cloneSlotMappings(preview.detected_slot_mappings)
                    : fallback.slotMappings !== undefined
                      ? cloneSlotMappings(fallback.slotMappings)
                      : {},
            totalRows: preview.total_rows,
            errorReportUrl: safeErrorReport || null,
            error: null,
            validationErrors: {},
            selectedProfileId: resolvedProfileId,
            profileAutoMatched: preview.profile_auto_matched === true,
            profileMatchReason: preview.profile_match_reason ?? null,
            profileMatchScore: preview.profile_match_score ?? null,
            suggestedProfiles: Array.isArray(preview.suggested_profiles)
                ? [...preview.suggested_profiles]
                : [],
            transforms: resolvedTransforms,
            columnDefaults: resolvedColumnDefaults,
            sheetMappings: resolvedSheetMappings,
            matchMode: resolvedMatchMode,
            dryRun: preview.dry_run !== undefined ? preview.dry_run : null,
            repreviewing: false,
            profileError: null,
            profileWarnings: Array.isArray(preview.profile_warnings)
                ? [...preview.profile_warnings]
                : [],
        }

        hasCustomTransforms = false
        hasCustomColumnDefaults = false
        hasCustomSheetMappings = false
        hasCustomMatchMode = false
    }

    async function uploadImportPreview(
        file: File,
        mapping?: Record<string, string>,
        slotMappings?: Record<string, string[]>,
        extra?: UploadImportPreviewExtra,
    ): Promise<ImportPreviewResponse | null> {
        const endpoint = options.endpoints.value.import_preview
        if (!endpoint) {
            throw new Error('Table import preview endpoint is not configured.')
        }

        const formData = new FormData()
        formData.append('file', file)
        if (mapping) {
            for (const [colKey, headerName] of Object.entries(mapping)) {
                formData.append(`mapping[${colKey}]`, headerName)
            }
        }
        if (slotMappings) {
            for (const [colKey, headers] of Object.entries(slotMappings)) {
                headers.forEach((headerName, idx) => {
                    formData.append(`slot_mappings[${colKey}][${idx}]`, headerName)
                })
            }
        }

        const explicitProfileId =
            extra && 'profile_id' in extra
                ? extra.profile_id
                : importState.value.selectedProfileId !== null
                  ? importState.value.selectedProfileId
                  : autoMatchDisabled
                    ? ''
                    : undefined

        if (explicitProfileId !== undefined && explicitProfileId !== null) {
            formData.append('profile_id', explicitProfileId)
        }

        const effectiveSheetMappings =
            extra?.sheet_mappings ??
            (hasCustomSheetMappings && Object.keys(importState.value.sheetMappings).length > 0
                ? importState.value.sheetMappings
                : undefined)
        if (effectiveSheetMappings) {
            for (const [sheetName, targetKey] of Object.entries(effectiveSheetMappings)) {
                formData.append(`sheet_mappings[${sheetName}]`, targetKey)
            }
        }

        const effectiveTransforms =
            extra?.transforms ??
            (hasCustomTransforms && Object.keys(importState.value.transforms).length > 0
                ? importState.value.transforms
                : undefined)
        if (effectiveTransforms) {
            formData.append('transforms', JSON.stringify(effectiveTransforms))
        }

        const effectiveColumnDefaults =
            extra?.column_defaults ??
            (hasCustomColumnDefaults && Object.keys(importState.value.columnDefaults).length > 0
                ? importState.value.columnDefaults
                : undefined)
        if (effectiveColumnDefaults) {
            formData.append('column_defaults', JSON.stringify(effectiveColumnDefaults))
        }

        const effectiveMatchMode =
            extra?.match_mode ??
            (hasCustomMatchMode ? importState.value.matchMode : undefined)
        if (effectiveMatchMode !== undefined) {
            formData.append('match_mode', effectiveMatchMode)
        }

        importState.value = {
            ...importState.value,
            file,
            status: 'uploading',
            error: null,
            profileError: null,
            validationErrors: {},
        }

        try {
            const preview = await options.transport.importPreview(endpoint, formData)
            applyPreviewResponse(preview, file, {
                transforms: effectiveTransforms,
                columnDefaults: effectiveColumnDefaults,
                sheetMappings: effectiveSheetMappings,
                matchMode: effectiveMatchMode,
                selectedProfileId: explicitProfileId,
            })
            return preview
        } catch (err) {
            const validationErrors = extractValidationErrors(err)
            const errObj = err instanceof Error ? err : new Error(String(err))
            importState.value = {
                ...importState.value,
                status: 'failed',
                error: resolveHttpErrorMessage(
                    err,
                    options.schema.value,
                    options.pluginTranslator,
                    'imports.failed',
                ),
                validationErrors,
            }
            options.onError?.(errObj)
            return null
        }
    }

    async function executeRepreviewPayload(
        payload: ImportRepreviewPayload,
        fallback: {
            slotMappings?: Record<string, string[]> | undefined
            transforms?: Record<string, ImportTransformRule[]> | undefined
            columnDefaults?: Record<string, string | number | boolean | null> | undefined
            sheetMappings?: Record<string, string> | undefined
            matchMode?: ImportMatchMode | undefined
            selectedProfileId?: string | null | undefined
        },
    ): Promise<ImportPreviewResponse | null> {
        const endpoint = options.endpoints.value.import_preview
        if (!endpoint || !payload.import_token) {
            return null
        }

        importState.value = {
            ...importState.value,
            repreviewing: true,
            error: null,
            profileError: null,
            validationErrors: {},
        }

        try {
            const preview = await options.transport.importPreview(endpoint, payload)
            applyPreviewResponse(preview, importState.value.file, fallback)
            return preview
        } catch (err) {
            const validationErrors = extractValidationErrors(err)
            const errObj = err instanceof Error ? err : new Error(String(err))
            importState.value = {
                ...importState.value,
                repreviewing: false,
                profileError: resolveHttpErrorMessage(
                    err,
                    options.schema.value,
                    options.pluginTranslator,
                    'imports.failed',
                ),
                validationErrors,
            }
            options.onError?.(errObj)
            return null
        }
    }

    async function repreviewImport(
        overrides?: Partial<Omit<ImportRepreviewPayload, 'import_token'>>,
    ): Promise<ImportPreviewResponse | null> {
        const importToken = importState.value.preview?.import_token
        if (!importToken) {
            return null
        }

        const resolvedProfileId =
            overrides && 'profile_id' in overrides
                ? overrides.profile_id
                : (importState.value.selectedProfileId ?? (autoMatchDisabled ? '' : null))

        const resolvedMapping =
            overrides?.mapping !== undefined
                ? cloneStringRecord(overrides.mapping)
                : cloneStringRecord(importState.value.mapping)
        const resolvedSlotMappings =
            overrides?.slot_mappings !== undefined
                ? cloneSlotMappings(overrides.slot_mappings)
                : cloneSlotMappings(importState.value.slotMappings)
        const resolvedSheetMappings =
            overrides?.sheet_mappings !== undefined
                ? cloneStringRecord(overrides.sheet_mappings)
                : cloneStringRecord(importState.value.sheetMappings)
        const resolvedTransforms =
            overrides?.transforms !== undefined
                ? cloneTransforms(overrides.transforms)
                : cloneTransforms(importState.value.transforms)
        const resolvedColumnDefaults =
            overrides?.column_defaults !== undefined
                ? cloneColumnDefaults(overrides.column_defaults)
                : cloneColumnDefaults(importState.value.columnDefaults)
        const resolvedMatchMode = overrides?.match_mode ?? importState.value.matchMode

        const payload: ImportRepreviewPayload = {
            import_token: importToken,
            profile_id: resolvedProfileId ?? null,
            mapping: resolvedMapping,
            slot_mappings: resolvedSlotMappings,
            sheet_mappings: resolvedSheetMappings,
            transforms: resolvedTransforms,
            column_defaults: resolvedColumnDefaults,
            match_mode: resolvedMatchMode,
        }

        return await executeRepreviewPayload(payload, {
            slotMappings: resolvedSlotMappings,
            transforms: resolvedTransforms,
            columnDefaults: resolvedColumnDefaults,
            sheetMappings: resolvedSheetMappings,
            matchMode: resolvedMatchMode,
            selectedProfileId: resolvedProfileId,
        })
    }

    async function applyImportProfile(
        profileId: string | null,
    ): Promise<ImportPreviewResponse | null> {
        if (profileId === null || profileId === '') {
            return await clearImportProfile()
        }

        autoMatchDisabled = false
        const knownProfile = findKnownProfile(profileId)
        const importToken = importState.value.preview?.import_token

        if (!importToken) {
            importState.value = {
                ...importState.value,
                selectedProfileId: profileId,
                profileAutoMatched: false,
                profileMatchReason: 'explicit',
                profileMatchScore: null,
                profileError: null,
                ...(knownProfile
                    ? {
                          mapping: cloneStringRecord(knownProfile.mapping),
                          slotMappings: cloneSlotMappings(knownProfile.slot_mappings),
                          sheetMappings: cloneStringRecord(knownProfile.sheet_mappings),
                          transforms: cloneTransforms(knownProfile.transforms),
                          columnDefaults: cloneColumnDefaults(knownProfile.column_defaults),
                          matchMode: knownProfile.match_mode,
                      }
                    : {}),
            }
            hasCustomTransforms = false
            hasCustomColumnDefaults = false
            hasCustomSheetMappings = false
            hasCustomMatchMode = false
            return null
        }

        const payload: ImportRepreviewPayload = {
            import_token: importToken,
            profile_id: profileId,
        }

        return await executeRepreviewPayload(payload, {
            slotMappings: knownProfile ? cloneSlotMappings(knownProfile.slot_mappings) : {},
            transforms: knownProfile ? cloneTransforms(knownProfile.transforms) : {},
            columnDefaults: knownProfile ? cloneColumnDefaults(knownProfile.column_defaults) : {},
            sheetMappings: knownProfile ? cloneStringRecord(knownProfile.sheet_mappings) : {},
            matchMode: knownProfile?.match_mode ?? resolveDefaultMatchMode(options.schema.value),
            selectedProfileId: profileId,
        })
    }

    async function clearImportProfile(
        clearOptions?: { keepDraft?: boolean | undefined },
    ): Promise<ImportPreviewResponse | null> {
        const importToken = importState.value.preview?.import_token
        // In Step 2 (preview token exists), clearing explicitly suppresses server auto-match;
        // in Step 1 (before upload), returning to "" restores "Auto-detect best match".
        autoMatchDisabled = Boolean(importToken)
        const keepDraft = clearOptions?.keepDraft === true
        const defaultMode = resolveDefaultMatchMode(options.schema.value)

        const nextTransforms = keepDraft ? cloneTransforms(importState.value.transforms) : {}
        const nextColumnDefaults = keepDraft
            ? cloneColumnDefaults(importState.value.columnDefaults)
            : {}
        const nextSheetMappings = keepDraft
            ? cloneStringRecord(importState.value.sheetMappings)
            : {}
        const nextMatchMode = keepDraft ? importState.value.matchMode : defaultMode

        importState.value = {
            ...importState.value,
            selectedProfileId: null,
            profileAutoMatched: false,
            profileMatchReason: null,
            profileMatchScore: null,
            profileError: null,
            ...(keepDraft
                ? {}
                : {
                      transforms: {},
                      columnDefaults: {},
                      sheetMappings: {},
                      matchMode: defaultMode,
                  }),
        }

        if (!keepDraft) {
            hasCustomTransforms = false
            hasCustomColumnDefaults = false
            hasCustomSheetMappings = false
            hasCustomMatchMode = false
        }

        if (!importToken) {
            return null
        }

        const payload: ImportRepreviewPayload = keepDraft
            ? {
                  import_token: importToken,
                  profile_id: '',
                  mapping: cloneStringRecord(importState.value.mapping),
                  slot_mappings: cloneSlotMappings(importState.value.slotMappings),
                  sheet_mappings: nextSheetMappings,
                  transforms: nextTransforms,
                  column_defaults: nextColumnDefaults,
                  match_mode: nextMatchMode,
              }
            : {
                  import_token: importToken,
                  profile_id: '',
                  sheet_mappings: {},
                  transforms: {},
                  column_defaults: {},
                  match_mode: defaultMode,
              }

        return await executeRepreviewPayload(payload, {
            slotMappings: keepDraft ? cloneSlotMappings(importState.value.slotMappings) : {},
            transforms: nextTransforms,
            columnDefaults: nextColumnDefaults,
            sheetMappings: nextSheetMappings,
            matchMode: nextMatchMode,
            selectedProfileId: null,
        })
    }

    function setImportMapping(mapping: Record<string, string>): void {
        importState.value = {
            ...importState.value,
            mapping: cloneStringRecord(mapping),
        }
    }

    function setImportSlotMappings(slotMappings: Record<string, string[]>): void {
        importState.value = {
            ...importState.value,
            slotMappings: cloneSlotMappings(slotMappings),
        }
    }

    function setImportTransforms(transforms: Record<string, ImportTransformRule[]>): void {
        hasCustomTransforms = true
        importState.value = {
            ...importState.value,
            transforms: cloneTransforms(transforms),
        }
    }

    function setImportColumnDefaults(
        columnDefaults: Record<string, string | number | boolean | null>,
    ): void {
        hasCustomColumnDefaults = true
        importState.value = {
            ...importState.value,
            columnDefaults: cloneColumnDefaults(columnDefaults),
        }
    }

    function setImportSheetMappings(sheetMappings: Record<string, string>): void {
        hasCustomSheetMappings = true
        importState.value = {
            ...importState.value,
            sheetMappings: cloneStringRecord(sheetMappings),
        }
    }

    function setImportMatchMode(matchMode: ImportMatchMode): void {
        hasCustomMatchMode = true
        importState.value = {
            ...importState.value,
            matchMode,
        }
    }

    function upsertProfileInList(
        existing: readonly ImportMappingProfile[],
        saved: ImportMappingProfile,
    ): ImportMappingProfile[] {
        const normalized = normalizeProfile(saved)
        const updated = existing.map((entry) => {
            if (entry.id === normalized.id) {
                return normalized
            }
            if (
                normalized.is_default &&
                entry.visibility === normalized.visibility &&
                entry.owner_id === normalized.owner_id
            ) {
                return { ...entry, is_default: false }
            }
            return entry
        })
        if (!updated.some((entry) => entry.id === normalized.id)) {
            updated.push(normalized)
        }
        return updated
    }

    async function saveImportProfile(
        payload: ImportProfileSavePayload,
    ): Promise<ImportMappingProfile | null> {
        if (!canUseImportProfiles()) {
            return null
        }

        const endpoint = sanitizeSafeUrl(options.endpoints.value.import_profiles)
        if (!endpoint) {
            return null
        }

        importState.value = {
            ...importState.value,
            profileError: null,
            validationErrors: {},
        }

        const body: ImportProfileSavePayload = {
            ...payload,
            name: payload.name.trim(),
            mapping: cloneStringRecord(payload.mapping ?? importState.value.mapping),
            ...(payload.slot_mappings !== undefined
                ? { slot_mappings: cloneSlotMappings(payload.slot_mappings) }
                : {}),
            ...(payload.sheet_mappings !== undefined
                ? { sheet_mappings: cloneStringRecord(payload.sheet_mappings) }
                : {}),
            ...(payload.transforms !== undefined
                ? { transforms: cloneTransforms(payload.transforms) }
                : {}),
            ...(payload.column_defaults !== undefined
                ? { column_defaults: cloneColumnDefaults(payload.column_defaults) }
                : {}),
        }

        try {
            const response = await options.httpClient.request<ImportProfileMutationResponse>({
                url: endpoint,
                method: 'POST',
                body,
                headers: {
                    'Idempotency-Key': generateIdempotencyKey(),
                },
            })

            const saved = normalizeProfile(response.data.profile)
            autoMatchDisabled = false
            importState.value = {
                ...importState.value,
                profiles: upsertProfileInList(importState.value.profiles, saved),
                profilesLoaded: true,
                selectedProfileId: saved.id,
                profileAutoMatched: false,
                profileMatchReason: 'explicit',
                profileError: null,
                validationErrors: {},
            }
            loadedScopeKey = currentProfilesScopeKey()
            return saved
        } catch (err) {
            const validationErrors = extractValidationErrors(err)
            const errObj = err instanceof Error ? err : new Error(String(err))
            importState.value = {
                ...importState.value,
                profileError: resolveHttpErrorMessage(
                    err,
                    options.schema.value,
                    options.pluginTranslator,
                    'errors.generic',
                ),
                validationErrors,
            }
            options.onError?.(errObj)
            return null
        }
    }

    async function updateImportProfile(
        profileId: string,
        payload: Partial<ImportProfileSavePayload>,
    ): Promise<ImportMappingProfile | null> {
        if (!canUseImportProfiles()) {
            return null
        }

        const baseEndpoint = sanitizeSafeUrl(options.endpoints.value.import_profiles)
        if (!baseEndpoint) {
            return null
        }

        const itemUrl = sanitizeSafeUrl(buildProfileItemUrl(baseEndpoint, profileId))
        if (!itemUrl) {
            return null
        }

        importState.value = {
            ...importState.value,
            profileError: null,
            validationErrors: {},
        }

        const body: Partial<ImportProfileSavePayload> = {
            ...payload,
            ...(payload.name !== undefined ? { name: payload.name.trim() } : {}),
            ...(payload.mapping !== undefined ? { mapping: cloneStringRecord(payload.mapping) } : {}),
            ...(payload.slot_mappings !== undefined
                ? { slot_mappings: cloneSlotMappings(payload.slot_mappings) }
                : {}),
            ...(payload.sheet_mappings !== undefined
                ? { sheet_mappings: cloneStringRecord(payload.sheet_mappings) }
                : {}),
            ...(payload.transforms !== undefined
                ? { transforms: cloneTransforms(payload.transforms) }
                : {}),
            ...(payload.column_defaults !== undefined
                ? { column_defaults: cloneColumnDefaults(payload.column_defaults) }
                : {}),
        }

        try {
            const response = await options.httpClient.request<ImportProfileMutationResponse>({
                url: itemUrl,
                method: 'PATCH',
                body,
            })

            const updated = normalizeProfile(response.data.profile)
            importState.value = {
                ...importState.value,
                profiles: upsertProfileInList(importState.value.profiles, updated),
                profilesLoaded: true,
                profileError: null,
                validationErrors: {},
            }
            loadedScopeKey = currentProfilesScopeKey()
            return updated
        } catch (err) {
            const validationErrors = extractValidationErrors(err)
            const errObj = err instanceof Error ? err : new Error(String(err))
            importState.value = {
                ...importState.value,
                profileError: resolveHttpErrorMessage(
                    err,
                    options.schema.value,
                    options.pluginTranslator,
                    'errors.generic',
                ),
                validationErrors,
            }
            options.onError?.(errObj)
            return null
        }
    }

    async function deleteImportProfile(profileId: string): Promise<boolean> {
        if (!canUseImportProfiles()) {
            return false
        }

        const baseEndpoint = sanitizeSafeUrl(options.endpoints.value.import_profiles)
        if (!baseEndpoint) {
            return false
        }

        const itemUrl = sanitizeSafeUrl(buildProfileItemUrl(baseEndpoint, profileId))
        if (!itemUrl) {
            return false
        }

        importState.value = {
            ...importState.value,
            profileError: null,
        }

        try {
            await options.httpClient.request<ImportProfileDeleteResponse>({
                url: itemUrl,
                method: 'DELETE',
            })

            const wasSelected = importState.value.selectedProfileId === profileId
            importState.value = {
                ...importState.value,
                profiles: importState.value.profiles.filter((entry) => entry.id !== profileId),
                ...(wasSelected
                    ? {
                          selectedProfileId: null,
                          profileAutoMatched: false,
                          profileMatchReason: null,
                          profileMatchScore: null,
                      }
                    : {}),
                profileError: null,
            }
            return true
        } catch (err) {
            const errObj = err instanceof Error ? err : new Error(String(err))
            importState.value = {
                ...importState.value,
                profileError: resolveHttpErrorMessage(
                    err,
                    options.schema.value,
                    options.pluginTranslator,
                    'errors.generic',
                ),
            }
            options.onError?.(errObj)
            return false
        }
    }

    function downloadImportErrorReport(): void {
        const safeUrl = sanitizeSafeUrl(importState.value.errorReportUrl)
        if (safeUrl) {
            triggerUrlDownload(safeUrl)
        }
    }

    async function commitImport(skipInvalidRows?: boolean): Promise<void> {
        const endpoint = options.endpoints.value.import
        const preview = importState.value.preview
        if (!endpoint || !preview) {
            return
        }

        const seq = poller.cancelPolling()
        const skipInvalid = skipInvalidRows ?? importState.value.skipInvalidRows

        importState.value = {
            ...importState.value,
            step: 'committing',
            status: 'committing',
            skipInvalidRows: skipInvalid,
            error: null,
            validationErrors: {},
        }

        try {
            const includeSlotMappings =
                preview.detected_slot_mappings !== undefined ||
                Object.keys(importState.value.slotMappings).length > 0

            const profilesActive = canUseImportProfiles()
            const hasProfileOrTransformOverrides =
                profilesActive ||
                importState.value.selectedProfileId !== null ||
                hasCustomTransforms ||
                hasCustomColumnDefaults ||
                hasCustomSheetMappings ||
                hasCustomMatchMode ||
                Object.keys(importState.value.transforms).length > 0 ||
                Object.keys(importState.value.columnDefaults).length > 0 ||
                Object.keys(importState.value.sheetMappings).length > 0

            const commitPayload: ImportCommitPayload = {
                import_token: preview.import_token,
                mapping: cloneStringRecord(importState.value.mapping),
                ...(includeSlotMappings
                    ? { slot_mappings: cloneSlotMappings(importState.value.slotMappings) }
                    : {}),
                skip_invalid_rows: skipInvalid,
                ...(hasProfileOrTransformOverrides
                    ? {
                          ...(importState.value.selectedProfileId !== null
                              ? { profile_id: importState.value.selectedProfileId }
                              : {}),
                          match_mode: importState.value.matchMode,
                          ...(importState.value.selectedProfileId !== null ||
                          hasCustomTransforms ||
                          Object.keys(importState.value.transforms).length > 0
                              ? { transforms: cloneTransforms(importState.value.transforms) }
                              : {}),
                          ...(importState.value.selectedProfileId !== null ||
                          hasCustomColumnDefaults ||
                          Object.keys(importState.value.columnDefaults).length > 0
                              ? {
                                    column_defaults: cloneColumnDefaults(
                                        importState.value.columnDefaults,
                                    ),
                                }
                              : {}),
                          ...(importState.value.selectedProfileId !== null ||
                          hasCustomSheetMappings ||
                          Object.keys(importState.value.sheetMappings).length > 0
                              ? {
                                    sheet_mappings: cloneStringRecord(
                                        importState.value.sheetMappings,
                                    ),
                                }
                              : {}),
                      }
                    : {}),
            }

            const response = await options.transport.importCommit(
                endpoint,
                commitPayload,
                { idempotencyKey: generateIdempotencyKey() },
            )

            if (!poller.isCurrentToken(seq)) {
                return
            }

            if ('mode' in response && response.mode === 'queued') {
                importState.value = {
                    ...importState.value,
                    step: 'committing',
                    status: 'queued',
                    importId: response.import_id,
                }
                poller.startPolling(response.status_url, response.poll_interval_ms)
                return
            }

            const safeErrorReport = sanitizeSafeUrl(response.error_report_url)
            importState.value = {
                ...importState.value,
                step: 'completed',
                status: 'completed',
                imported: response.imported,
                updated: response.updated,
                skipped: response.skipped,
                errorReportUrl: safeErrorReport || importState.value.errorReportUrl,
            }
            await options.onCompleted?.()
        } catch (err) {
            if (!poller.isCurrentToken(seq)) {
                return
            }
            const validationErrors = extractValidationErrors(err)
            const errObj = err instanceof Error ? err : new Error(String(err))
            importState.value = {
                ...importState.value,
                step: 'failed',
                status: 'failed',
                error: resolveHttpErrorMessage(
                    err,
                    options.schema.value,
                    options.pluginTranslator,
                    'imports.failed',
                ),
                validationErrors,
            }
            options.onError?.(errObj)
        }
    }

    return {
        importState: importState as Readonly<Ref<TableImportState>>,
        downloadImportTemplate,
        uploadImportPreview,
        repreviewImport,
        loadImportProfiles,
        applyImportProfile,
        clearImportProfile,
        setImportMapping,
        setImportSlotMappings,
        setImportTransforms,
        setImportColumnDefaults,
        setImportSheetMappings,
        setImportMatchMode,
        saveImportProfile,
        updateImportProfile,
        deleteImportProfile,
        downloadImportErrorReport,
        commitImport,
        cancelImportPolling,
        resetImport,
    }
}
