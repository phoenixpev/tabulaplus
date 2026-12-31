<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { formatNumber, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type {
    ImportMappingProfile,
    ImportMatchMode,
    ImportTransformRule,
} from '../types/schema'
import type { ImportDetectedSheet, ImportPreviewError } from '../types/wire'
import { computeProgressPercent } from '../utils/progress'

const TableAiImportSuggestions = defineAsyncComponent(
    () => import('@tabula/components/TableAiImportSuggestions.vue'),
)
const TableImportTransformEditor = defineAsyncComponent(
    () => import('@tabula/components/TableImportTransformEditor.vue'),
)

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const downloadIcon = computed(() => resolveIcon('arrowDownTray', plugin.icons))
const uploadIcon = computed(() => resolveIcon('upload', plugin.icons))
const slidersIcon = computed(() => resolveIcon('sliders', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))

const dialogRef = useTemplateRef<HTMLElement>('importDialogEl')
const selectedFile = shallowRef<File | null>(null)
const skipInvalid = shallowRef(true)

const expandedTransformCols = shallowRef<Record<string, boolean>>({})
const showProfileForm = shallowRef(false)
const profileFormMode = shallowRef<'create' | 'update'>('create')
const profileFormName = shallowRef('')
const profileFormDescription = shallowRef('')
const profileFormVisibility = shallowRef<'personal' | 'team'>('personal')
const profileFormIsDefault = shallowRef(false)
const savingProfile = shallowRef(false)
const deletingProfile = shallowRef(false)
const isRepreviewDirty = shallowRef(false)
const liveAnnouncement = shallowRef('')

useDialogFocusTrap(
    computed(() => props.open),
    dialogRef,
    () => emit('close'),
)

const profileSchemaConfig = computed(() =>
    props.table.schema.value.capabilities.import_mapping_profiles === true
        ? (props.table.schema.value.imports?.mapping_profiles ?? null)
        : null,
)

const canUseProfiles = computed(
    () => profileSchemaConfig.value !== null && profileSchemaConfig.value.enabled === true,
)

watch(
    [() => props.open, canUseProfiles],
    ([isOpen, profilesEnabled]) => {
        props.table.registerActiveOverlay('import-modal', isOpen)
        if (isOpen) {
            skipInvalid.value = props.table.importState.value.skipInvalidRows
            if (profilesEnabled) {
                void props.table.loadImportProfiles()
            }
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('import-modal', false)
})

const acceptAttr = computed(() => {
    const formats = props.table.schema.value.imports?.formats ?? ['csv', 'xlsx']
    return formats.map((fmt) => (fmt.startsWith('.') ? fmt : `.${fmt}`)).join(',')
})

const acceptedFormatsLabel = computed(() => {
    const formats = props.table.schema.value.imports?.formats ?? ['csv', 'xlsx']
    return formats
        .map((fmt) => fmt.replace(/^\./, '').toUpperCase())
        .join(', ')
})

const formattedMaxRows = computed(() => {
    const maxRows = props.table.schema.value.imports?.max_rows
    if (maxRows === undefined || maxRows === null) {
        return ''
    }
    return formatNumber(maxRows, { locale: props.table.schema.value.locale }, plugin.formatters)
})

const formattedMaxFileSize = computed(() => {
    const kb = props.table.schema.value.imports?.max_file_size_kb
    if (kb === undefined || kb === null) {
        return ''
    }
    if (kb >= 1024) {
        const mb = kb / 1024
        const decimals = Number.isInteger(mb) ? 0 : 1
        return `${formatNumber(Number(mb.toFixed(decimals)), { locale: props.table.schema.value.locale }, plugin.formatters)} MB`
    }
    return `${formatNumber(kb, { locale: props.table.schema.value.locale }, plugin.formatters)} KB`
})

const importColumns = computed(() => props.table.schema.value.imports?.columns ?? [])
const companionSheets = computed(() => props.table.schema.value.imports?.companion_sheets ?? [])

const supportsXlsxImport = computed(
    () => props.table.schema.value.imports?.formats.includes('xlsx') ?? false,
)

const detectedSheets = computed<readonly ImportDetectedSheet[]>(
    () => props.table.importState.value.preview?.detected_sheets ?? [],
)

const showDetectedSheets = computed(() => detectedSheets.value.length > 1)

const showCsvCompanionNotice = computed(() => {
    const preview = props.table.importState.value.preview
    const companionCount = props.table.schema.value.imports?.companion_sheets?.length ?? 0
    return preview !== null && companionCount > 0 && preview.detected_delimiter !== 'xlsx'
})

const visiblePreviewErrors = computed<readonly ImportPreviewError[]>(() =>
    (props.table.importState.value.preview?.errors ?? []).slice(0, 25),
)

const progressPercent = computed(() => {
    const state = props.table.importState.value
    return computeProgressPercent(state.processedRows, state.totalRows)
})

const availableProfiles = computed<readonly ImportMappingProfile[]>(() => {
    const stateProfiles = props.table.importState.value.profiles
    if (stateProfiles.length > 0) {
        return stateProfiles
    }
    return profileSchemaConfig.value?.preset_profiles ?? []
})

const presetProfiles = computed<readonly ImportMappingProfile[]>(() =>
    availableProfiles.value.filter(
        (profile) => profile.visibility === 'preset' || profile.is_preset === true,
    ),
)

const teamProfiles = computed<readonly ImportMappingProfile[]>(() =>
    availableProfiles.value.filter(
        (profile) => profile.visibility === 'team' && profile.is_preset !== true,
    ),
)

const personalProfiles = computed<readonly ImportMappingProfile[]>(() =>
    availableProfiles.value.filter(
        (profile) => profile.visibility === 'personal' && profile.is_preset !== true,
    ),
)

const activeProfile = computed<ImportMappingProfile | undefined>(() => {
    const id = props.table.importState.value.selectedProfileId
    if (!id) {
        return undefined
    }
    return availableProfiles.value.find((profile) => profile.id === id)
})

const isActivePreset = computed(
    () =>
        activeProfile.value !== undefined &&
        (activeProfile.value.visibility === 'preset' || activeProfile.value.is_preset === true),
)

const canManageProfiles = computed(() => profileSchemaConfig.value?.can_manage === true)
const canShareProfiles = computed(() => profileSchemaConfig.value?.can_share === true)

const canEditActiveProfile = computed(() => {
    if (!canManageProfiles.value || !activeProfile.value || isActivePreset.value) {
        return false
    }
    if (activeProfile.value.can_edit === false) {
        return false
    }
    if (activeProfile.value.visibility === 'team' && !canShareProfiles.value) {
        return activeProfile.value.can_edit === true
    }
    return true
})

const canDeleteActiveProfile = computed(() => {
    if (!canManageProfiles.value || !activeProfile.value || isActivePreset.value) {
        return false
    }
    return activeProfile.value.can_delete !== false
})

const showTransformControls = computed(
    () =>
        canUseProfiles.value &&
        (profileSchemaConfig.value?.allow_custom_transforms === true ||
            profileSchemaConfig.value?.allow_default_values === true),
)

const availableTransforms = computed(
    () => profileSchemaConfig.value?.available_transforms ?? [],
)

const availableMatchModes = computed<readonly ImportMatchMode[]>(() => {
    const modes = profileSchemaConfig.value?.available_match_modes
    if (modes && modes.length > 0) {
        return modes
    }
    return [props.table.importState.value.matchMode]
})

function formatMatchScore(score: number | null): string {
    if (score === null || !Number.isFinite(score)) {
        return ''
    }
    return translate(props.table.schema.value, plugin.t, 'imports.profiles.match_score', {
        score: String(Math.round(score * 100)),
    })
}

function getColumnTransformRules(colKey: string): readonly ImportTransformRule[] {
    return props.table.importState.value.transforms[colKey] ?? []
}

function getColumnDefaultValue(colKey: string): string | number | boolean | null | undefined {
    return props.table.importState.value.columnDefaults[colKey]
}

function getColumnCustomizationCount(colKey: string): number {
    const rulesCount = getColumnTransformRules(colKey).length
    const defaultVal = getColumnDefaultValue(colKey)
    const hasDefault = defaultVal !== undefined && defaultVal !== null && defaultVal !== ''
    return rulesCount + (hasDefault ? 1 : 0)
}

function toggleColumnTransformEditor(colKey: string): void {
    expandedTransformCols.value = {
        ...expandedTransformCols.value,
        [colKey]: expandedTransformCols.value[colKey] !== true,
    }
}

function onColumnTransformsUpdate(colKey: string, nextRules: ImportTransformRule[]): void {
    const next = { ...props.table.importState.value.transforms }
    if (nextRules.length === 0) {
        delete next[colKey]
    } else {
        next[colKey] = nextRules
    }
    props.table.setImportTransforms(next)
    isRepreviewDirty.value = true
}

function onColumnDefaultUpdate(
    colKey: string,
    nextVal: string | number | boolean | null,
): void {
    const next = { ...props.table.importState.value.columnDefaults }
    if (nextVal === null || nextVal === '') {
        delete next[colKey]
    } else {
        next[colKey] = nextVal
    }
    props.table.setImportColumnDefaults(next)
    isRepreviewDirty.value = true
}

function onSheetMappingChange(sheetName: string, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    const next = { ...props.table.importState.value.sheetMappings }
    if (target.value === '') {
        delete next[sheetName]
    } else {
        next[sheetName] = target.value
    }
    props.table.setImportSheetMappings(next)
    isRepreviewDirty.value = true
}

function onMatchModeChange(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    props.table.setImportMatchMode(target.value as ImportMatchMode)
    isRepreviewDirty.value = true
}

async function onProfileSelectChange(event: Event): Promise<void> {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    const val = target.value
    const result = await props.table.applyImportProfile(val === '' ? null : val)
    if (result !== null) {
        isRepreviewDirty.value = false
    }
}

async function onClearProfile(): Promise<void> {
    const result = await props.table.clearImportProfile()
    if (result !== null || props.table.importState.value.preview === null) {
        isRepreviewDirty.value = false
    }
}

async function onApplySuggestedProfile(profileId: string): Promise<void> {
    const result = await props.table.applyImportProfile(profileId)
    if (result !== null) {
        isRepreviewDirty.value = false
    }
}

async function onRepreview(): Promise<void> {
    const result = await props.table.repreviewImport()
    if (result !== null) {
        isRepreviewDirty.value = false
        liveAnnouncement.value = translate(
            props.table.schema.value,
            plugin.t,
            'imports.profiles.repreview',
        )
    }
}

function openProfileForm(): void {
    if (showProfileForm.value) {
        showProfileForm.value = false
        return
    }
    if (canEditActiveProfile.value && activeProfile.value) {
        profileFormMode.value = 'update'
        profileFormName.value = activeProfile.value.name
        profileFormDescription.value = activeProfile.value.description ?? ''
        profileFormVisibility.value =
            activeProfile.value.visibility === 'team' && canShareProfiles.value
                ? 'team'
                : 'personal'
        profileFormIsDefault.value = activeProfile.value.is_default
    } else {
        profileFormMode.value = 'create'
        profileFormName.value = activeProfile.value ? `${activeProfile.value.name} Copy` : ''
        profileFormDescription.value = ''
        profileFormVisibility.value = 'personal'
        profileFormIsDefault.value = false
    }
    showProfileForm.value = true
}

function buildProfileSavePayload() {
    return {
        name: profileFormName.value.trim(),
        description: profileFormDescription.value.trim() || null,
        visibility:
            profileFormVisibility.value === 'team' && canShareProfiles.value
                ? ('team' as const)
                : ('personal' as const),
        is_default: profileFormIsDefault.value,
        mapping: { ...props.table.importState.value.mapping },
        slot_mappings: { ...props.table.importState.value.slotMappings },
        sheet_mappings: { ...props.table.importState.value.sheetMappings },
        transforms: { ...props.table.importState.value.transforms },
        column_defaults: { ...props.table.importState.value.columnDefaults },
        match_mode: props.table.importState.value.matchMode,
    }
}

async function submitProfileForm(modeOverride?: 'create' | 'update'): Promise<void> {
    const trimmedName = profileFormName.value.trim()
    if (trimmedName === '' || savingProfile.value) {
        return
    }

    const effectiveMode = modeOverride ?? profileFormMode.value
    savingProfile.value = true
    try {
        const payload = buildProfileSavePayload()
        if (effectiveMode === 'update' && canEditActiveProfile.value && activeProfile.value) {
            const updated = await props.table.updateImportProfile(activeProfile.value.id, payload)
            if (updated !== null) {
                showProfileForm.value = false
                liveAnnouncement.value = translate(
                    props.table.schema.value,
                    plugin.t,
                    'imports.profiles.updated_notice',
                    { name: updated.name },
                )
            }
            return
        }

        const saved = await props.table.saveImportProfile(payload)
        if (saved !== null) {
            showProfileForm.value = false
            liveAnnouncement.value = translate(
                props.table.schema.value,
                plugin.t,
                'imports.profiles.saved_notice',
                { name: saved.name },
            )
        }
    } finally {
        savingProfile.value = false
    }
}

async function onDeleteActiveProfile(): Promise<void> {
    const current = activeProfile.value
    if (!current || !canDeleteActiveProfile.value || deletingProfile.value) {
        return
    }
    deletingProfile.value = true
    try {
        const ok = await props.table.deleteImportProfile(current.id)
        if (ok) {
            showProfileForm.value = false
            liveAnnouncement.value = translate(
                props.table.schema.value,
                plugin.t,
                'imports.profiles.deleted_notice',
            )
        }
    } finally {
        deletingProfile.value = false
    }
}

function getActiveSlotHeaders(colKey: string): readonly string[] | null {
    const headers = props.table.importState.value.slotMappings[colKey]
    return headers && headers.length >= 1 ? headers : null
}

function getDetectedSlotHeaders(colKey: string): readonly string[] | null {
    const headers = props.table.importState.value.preview?.detected_slot_mappings?.[colKey]
    return headers && headers.length >= 1 ? headers : null
}

function formatSlotSummary(colKey: string): string {
    const headers = getActiveSlotHeaders(colKey)
    if (!headers) {
        return ''
    }
    const first = headers[0] ?? ''
    const last = headers[headers.length - 1] ?? ''
    const range = headers.length === 1 ? first : `${first} – ${last}`
    return translate(props.table.schema.value, plugin.t, 'imports.slot_columns_merged', {
        count: headers.length,
        range,
        first,
        last,
    })
}

function switchToSingleColumnMapping(colKey: string): void {
    const next = { ...props.table.importState.value.slotMappings }
    delete next[colKey]
    props.table.setImportSlotMappings(next)
    if (canUseProfiles.value) {
        isRepreviewDirty.value = true
    }
}

function restoreSlotMapping(colKey: string): void {
    const detected = getDetectedSlotHeaders(colKey)
    if (!detected) {
        return
    }
    props.table.setImportSlotMappings({
        ...props.table.importState.value.slotMappings,
        [colKey]: [...detected],
    })
    if (canUseProfiles.value) {
        isRepreviewDirty.value = true
    }
}

function formatErrorLocation(err: ImportPreviewError): string {
    return err.sheet ? `${err.sheet}!Row ${err.row}` : `Row ${err.row}`
}

function sheetBadgeClass(role: ImportDetectedSheet['role']): string {
    if (role === 'primary') {
        return 'border-tabula-accent/40 bg-tabula-accent/10 text-tabula-text'
    }
    if (role === 'lookup' || role === 'ignored') {
        return 'border-tabula-border bg-tabula-surface text-tabula-muted'
    }
    return 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200'
}

function onFileChange(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    selectedFile.value = target.files?.[0] ?? null
}

async function onPreview(): Promise<void> {
    if (!selectedFile.value) {
        return
    }
    const result = await props.table.uploadImportPreview(selectedFile.value)
    if (result !== null) {
        isRepreviewDirty.value = false
        expandedTransformCols.value = {}
        showProfileForm.value = false
    }
}

function onMappingChange(colKey: string, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    props.table.setImportMapping({
        ...props.table.importState.value.mapping,
        [colKey]: target.value,
    })
    if (canUseProfiles.value) {
        isRepreviewDirty.value = true
    }
}

async function onCommit(): Promise<void> {
    await props.table.commitImport(skipInvalid.value)
}

function onReset(): void {
    selectedFile.value = null
    expandedTransformCols.value = {}
    showProfileForm.value = false
    isRepreviewDirty.value = false
    liveAnnouncement.value = ''
    props.table.resetImport()
}

function onClose(): void {
    props.table.cancelImportPolling()
    emit('close')
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-import-modal
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="onClose"
        @keydown.escape.prevent.stop="onClose"
    >
        <div
            ref="importDialogEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-import-modal-title"
            class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-tabula border border-tabula-border bg-tabula-surface p-5 text-start text-tabula-text shadow-xl"
            :class="props.ui?.modal"
        >
            <div class="flex items-start justify-between gap-3">
                <h3 id="tabula-import-modal-title" class="text-base font-semibold">
                    {{ translate(props.table.schema.value, plugin.t, 'imports.label') }}
                </h3>
                <button
                    type="button"
                    :aria-label="translate(props.table.schema.value, plugin.t, 'accessibility.close_modal')"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onClose"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <div class="sr-only" role="status" aria-live="polite">
                {{ liveAnnouncement }}
            </div>

            <p
                v-if="props.table.importState.value.error"
                role="alert"
                class="mt-3 rounded-md bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:bg-rose-950/40"
            >
                {{ props.table.importState.value.error }}
            </p>

            <p
                v-if="props.table.importState.value.profileError && !props.table.importState.value.error"
                role="alert"
                data-tabula-import-profile-error
                class="mt-3 rounded-md bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:bg-rose-950/40"
            >
                {{ props.table.importState.value.profileError }}
            </p>

            <ul
                v-if="Object.keys(props.table.importState.value.validationErrors).length > 0"
                role="alert"
                class="mt-2 list-disc space-y-1 rounded-md bg-rose-50 px-6 py-2 text-xs text-tabula-danger dark:bg-rose-950/40"
            >
                <li
                    v-for="(messages, fieldKey) in props.table.importState.value.validationErrors"
                    :key="fieldKey"
                >
                    <span class="font-medium">{{ fieldKey }}:</span> {{ messages[0] }}
                </li>
            </ul>

            <!-- Step 1: Upload & Template -->
            <div v-if="props.table.importState.value.step === 'upload'" data-tabula-import-step="upload" class="mt-4 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3">
                    <div class="text-xs text-tabula-muted">
                        <p class="font-medium text-tabula-text">Start with a template</p>
                        <p v-if="props.table.schema.value.imports">
                            Accepted: {{ acceptedFormatsLabel }} · Max {{ formattedMaxRows }} rows ({{ formattedMaxFileSize }})
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            data-tabula-import-template
                            class="inline-flex min-h-8 items-center gap-1.5 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="props.table.downloadImportTemplate()"
                        >
                            <component :is="downloadIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'imports.download_template') }}</span>
                        </button>
                        <button
                            v-if="supportsXlsxImport"
                            type="button"
                            data-tabula-import-template-xlsx
                            class="inline-flex min-h-8 items-center gap-1.5 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="props.table.downloadImportTemplate('xlsx')"
                        >
                            <component :is="downloadIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'imports.download_template_xlsx') }}</span>
                        </button>
                    </div>
                </div>

                <div
                    v-if="canUseProfiles"
                    data-tabula-import-profiles
                    class="flex flex-col gap-1.5 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3"
                    :class="props.ui?.importProfiles"
                >
                    <label
                        :for="`tabula-import-profile-upload-${props.table.schema.value.name}`"
                        class="text-xs font-medium text-tabula-text"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.label') }}
                    </label>
                    <select
                        :id="`tabula-import-profile-upload-${props.table.schema.value.name}`"
                        data-tabula-import-profile-select
                        :value="props.table.importState.value.selectedProfileId ?? ''"
                        class="min-h-8 w-full rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @change="onProfileSelectChange"
                    >
                        <option value="">
                            {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.auto_detect') }}
                        </option>
                        <optgroup
                            v-if="presetProfiles.length > 0"
                            :label="translate(props.table.schema.value, plugin.t, 'imports.profiles.group_presets')"
                        >
                            <option v-for="p in presetProfiles" :key="p.id" :value="p.id">
                                {{ p.name }}
                            </option>
                        </optgroup>
                        <optgroup
                            v-if="teamProfiles.length > 0"
                            :label="translate(props.table.schema.value, plugin.t, 'imports.profiles.group_team')"
                        >
                            <option v-for="p in teamProfiles" :key="p.id" :value="p.id">
                                {{ p.name }}
                            </option>
                        </optgroup>
                        <optgroup
                            v-if="personalProfiles.length > 0"
                            :label="translate(props.table.schema.value, plugin.t, 'imports.profiles.group_personal')"
                        >
                            <option v-for="p in personalProfiles" :key="p.id" :value="p.id">
                                {{ p.name }}
                            </option>
                        </optgroup>
                    </select>
                </div>

                <div class="flex flex-col gap-1.5">
                    <label :for="`tabula-import-file-${props.table.schema.value.name}`" class="text-xs font-medium text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'imports.upload') }}
                    </label>
                    <input
                        :id="`tabula-import-file-${props.table.schema.value.name}`"
                        type="file"
                        :accept="acceptAttr"
                        data-tabula-import-file
                        class="block w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-xs text-tabula-text file:me-3 file:rounded file:border-0 file:bg-tabula-surface-subtle file:px-2.5 file:py-1 file:text-xs file:font-medium file:text-tabula-text"
                        @change="onFileChange"
                    />
                </div>

                <div class="flex items-center justify-end gap-2 border-t border-tabula-border pt-3">
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onClose"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'actions.cancel') }}
                    </button>
                    <button
                        type="button"
                        data-tabula-import-preview-btn
                        :disabled="selectedFile === null || props.table.importState.value.status === 'uploading'"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onPreview"
                    >
                        <component :is="uploadIcon" class="h-3.5 w-3.5" />
                        <span>
                            {{
                                props.table.importState.value.status === 'uploading'
                                    ? translate(props.table.schema.value, plugin.t, 'actions.processing')
                                    : translate(props.table.schema.value, plugin.t, 'imports.preview')
                            }}
                        </span>
                    </button>
                </div>
            </div>

            <!-- Step 2: Preview & Column Mapping -->
            <div
                v-else-if="props.table.importState.value.step === 'preview' && props.table.importState.value.preview"
                data-tabula-import-step="preview"
                class="mt-4 space-y-4"
            >
                <div
                    data-tabula-import-summary
                    class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3 text-xs"
                >
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="font-medium text-emerald-700 dark:text-emerald-300">
                            {{
                                translate(props.table.schema.value, plugin.t, 'imports.valid_rows', {
                                    count: String(props.table.importState.value.preview.valid_rows),
                                })
                            }}
                        </span>
                        <span
                            v-if="props.table.importState.value.preview.invalid_rows > 0"
                            class="font-medium text-tabula-danger"
                        >
                            {{
                                translate(props.table.schema.value, plugin.t, 'imports.invalid_rows', {
                                    count: String(props.table.importState.value.preview.invalid_rows),
                                })
                            }}
                        </span>
                        <span class="text-tabula-muted">
                            {{ props.table.importState.value.preview.detected_encoding }} · "{{ props.table.importState.value.preview.detected_delimiter }}"
                        </span>
                    </div>

                    <button
                        v-if="props.table.importState.value.errorReportUrl"
                        type="button"
                        data-tabula-import-error-report
                        class="inline-flex min-h-8 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 font-medium text-tabula-danger hover:bg-rose-50 dark:hover:bg-rose-950/30"
                        @click="props.table.downloadImportErrorReport()"
                    >
                        <component :is="downloadIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'imports.download_errors') }}</span>
                    </button>
                </div>

                <!-- FEAT-42 Profile Bar, Suggestions, Match Mode & Dry-Run -->
                <div
                    v-if="canUseProfiles"
                    data-tabula-import-profiles
                    class="space-y-3 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3 text-xs"
                    :class="props.ui?.importProfiles"
                >
                    <div class="flex flex-wrap items-end justify-between gap-2">
                        <div class="min-w-0 flex-1 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <label
                                    :for="`tabula-import-profile-preview-${props.table.schema.value.name}`"
                                    class="font-semibold text-tabula-text"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.label') }}
                                </label>
                                <span
                                    v-if="props.table.importState.value.profileAutoMatched"
                                    data-tabula-import-profile-auto-badge
                                    class="inline-flex items-center gap-1 rounded-full border border-tabula-accent/40 bg-tabula-accent/10 px-2 py-0.5 text-[11px] font-medium text-tabula-accent"
                                >
                                    <component :is="sparklesIcon" class="h-3 w-3" />
                                    <span>{{ translate(props.table.schema.value, plugin.t, 'imports.profiles.auto_matched') }}</span>
                                    <span v-if="props.table.importState.value.profileMatchScore !== null">
                                        · {{ formatMatchScore(props.table.importState.value.profileMatchScore) }}
                                    </span>
                                </span>
                                <span
                                    v-else-if="props.table.importState.value.selectedProfileId !== null && props.table.importState.value.profileMatchScore !== null"
                                    class="rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] text-tabula-muted"
                                >
                                    {{ formatMatchScore(props.table.importState.value.profileMatchScore) }}
                                </span>
                            </div>

                            <div class="flex flex-wrap items-center gap-2">
                                <select
                                    :id="`tabula-import-profile-preview-${props.table.schema.value.name}`"
                                    data-tabula-import-profile-select
                                    :disabled="props.table.importState.value.repreviewing"
                                    :value="props.table.importState.value.selectedProfileId ?? ''"
                                    class="min-h-8 min-w-44 flex-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @change="onProfileSelectChange"
                                >
                                    <option value="">
                                        {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.no_profile') }}
                                    </option>
                                    <optgroup
                                        v-if="presetProfiles.length > 0"
                                        :label="translate(props.table.schema.value, plugin.t, 'imports.profiles.group_presets')"
                                    >
                                        <option v-for="p in presetProfiles" :key="p.id" :value="p.id">
                                            {{ p.name }}
                                        </option>
                                    </optgroup>
                                    <optgroup
                                        v-if="teamProfiles.length > 0"
                                        :label="translate(props.table.schema.value, plugin.t, 'imports.profiles.group_team')"
                                    >
                                        <option v-for="p in teamProfiles" :key="p.id" :value="p.id">
                                            {{ p.name }}
                                        </option>
                                    </optgroup>
                                    <optgroup
                                        v-if="personalProfiles.length > 0"
                                        :label="translate(props.table.schema.value, plugin.t, 'imports.profiles.group_personal')"
                                    >
                                        <option v-for="p in personalProfiles" :key="p.id" :value="p.id">
                                            {{ p.name }}
                                        </option>
                                    </optgroup>
                                </select>

                                <button
                                    v-if="props.table.importState.value.selectedProfileId !== null"
                                    type="button"
                                    data-tabula-import-profile-clear
                                    class="inline-flex min-h-8 items-center rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="onClearProfile"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.clear') }}
                                </button>
                            </div>
                        </div>

                        <div v-if="canManageProfiles" class="flex flex-wrap items-center gap-1.5">
                            <button
                                type="button"
                                data-tabula-import-profile-save-toggle
                                class="inline-flex min-h-8 items-center rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="openProfileForm"
                            >
                                {{
                                    canEditActiveProfile
                                        ? translate(props.table.schema.value, plugin.t, 'imports.profiles.update')
                                        : translate(props.table.schema.value, plugin.t, 'imports.profiles.save')
                                }}
                            </button>
                            <button
                                v-if="canDeleteActiveProfile && activeProfile"
                                type="button"
                                data-tabula-import-profile-delete
                                :disabled="deletingProfile"
                                :aria-label="`${translate(props.table.schema.value, plugin.t, 'imports.profiles.delete')}: ${activeProfile.name}`"
                                class="inline-flex min-h-8 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-danger hover:bg-rose-50 disabled:opacity-50 dark:hover:bg-rose-950/30 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onDeleteActiveProfile"
                            >
                                <component :is="trashIcon" class="h-3.5 w-3.5" />
                                <span>{{ translate(props.table.schema.value, plugin.t, 'imports.profiles.delete') }}</span>
                            </button>
                        </div>
                    </div>

                    <p v-if="isActivePreset && canManageProfiles" class="text-[11px] text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.readonly_preset') }}
                    </p>

                    <!-- Suggested profiles list -->
                    <div
                        v-if="props.table.importState.value.suggestedProfiles.length > 0"
                        class="space-y-1.5 border-t border-tabula-border pt-2"
                    >
                        <p class="text-[11px] font-medium text-tabula-muted">
                            {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.suggestions') }}
                        </p>
                        <div class="space-y-1.5">
                            <div
                                v-for="suggestion in props.table.importState.value.suggestedProfiles"
                                :key="suggestion.profile.id"
                                :data-tabula-import-profile-suggestion="suggestion.profile.id"
                                class="flex flex-wrap items-center justify-between gap-2 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1.5"
                            >
                                <div class="space-y-0.5">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-medium text-tabula-text">{{ suggestion.profile.name }}</span>
                                        <span class="text-[11px] text-tabula-muted">
                                            {{ formatMatchScore(suggestion.score) }}
                                        </span>
                                    </div>
                                    <div class="flex flex-wrap items-center gap-2 text-[11px]">
                                        <span class="text-emerald-700 dark:text-emerald-300">
                                            {{
                                                translate(
                                                    props.table.schema.value,
                                                    plugin.t,
                                                    'imports.profiles.matched_count',
                                                    { count: String(suggestion.matched_headers.length) },
                                                )
                                            }}
                                        </span>
                                        <span
                                            v-if="suggestion.missing_headers.length > 0"
                                            class="text-amber-700 dark:text-amber-300"
                                        >
                                            {{
                                                translate(
                                                    props.table.schema.value,
                                                    plugin.t,
                                                    'imports.profiles.missing_headers',
                                                    { headers: suggestion.missing_headers.join(', ') },
                                                )
                                            }}
                                        </span>
                                    </div>
                                </div>
                                <button
                                    v-if="props.table.importState.value.selectedProfileId !== suggestion.profile.id"
                                    type="button"
                                    class="inline-flex min-h-8 items-center rounded border border-tabula-accent/40 bg-tabula-accent/10 px-2.5 py-1 text-xs font-medium text-tabula-accent hover:bg-tabula-accent/20 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="onApplySuggestedProfile(suggestion.profile.id)"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.apply') }}
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Profile warnings -->
                    <ul
                        v-if="props.table.importState.value.profileWarnings.length > 0"
                        data-tabula-import-profile-warnings
                        role="status"
                        class="list-disc space-y-1 rounded-md border border-amber-300/70 bg-amber-50/70 py-2 pe-3 ps-6 text-xs text-amber-900 dark:border-amber-700/60 dark:bg-amber-950/30 dark:text-amber-200"
                    >
                        <li
                            v-for="(warning, idx) in props.table.importState.value.profileWarnings"
                            :key="`${idx}-${warning}`"
                        >
                            {{ warning }}
                        </li>
                    </ul>

                    <!-- Inline save/update profile form -->
                    <form
                        v-if="showProfileForm && canManageProfiles"
                        data-tabula-import-profile-form
                        class="space-y-2.5 rounded-md border border-tabula-border bg-tabula-surface p-3"
                        @submit.prevent="submitProfileForm()"
                    >
                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            <label class="flex flex-col gap-1">
                                <span class="text-[11px] font-medium text-tabula-muted">
                                    {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.name_label') }}
                                </span>
                                <input
                                    v-model="profileFormName"
                                    type="text"
                                    required
                                    maxlength="100"
                                    :placeholder="translate(props.table.schema.value, plugin.t, 'imports.profiles.name_placeholder')"
                                    class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                />
                            </label>
                            <label class="flex flex-col gap-1">
                                <span class="text-[11px] font-medium text-tabula-muted">
                                    {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.visibility_label') }}
                                </span>
                                <select
                                    v-model="profileFormVisibility"
                                    data-tabula-import-profile-visibility
                                    class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                >
                                    <option value="personal">
                                        {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.visibility_personal') }}
                                    </option>
                                    <option v-if="canShareProfiles" value="team">
                                        {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.visibility_team') }}
                                    </option>
                                </select>
                            </label>
                        </div>

                        <label class="flex flex-col gap-1">
                            <span class="text-[11px] font-medium text-tabula-muted">
                                {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.description_label') }}
                            </span>
                            <input
                                v-model="profileFormDescription"
                                type="text"
                                maxlength="500"
                                :placeholder="translate(props.table.schema.value, plugin.t, 'imports.profiles.description_placeholder')"
                                class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            />
                        </label>

                        <label class="flex items-center gap-2 text-xs text-tabula-text">
                            <input
                                v-model="profileFormIsDefault"
                                type="checkbox"
                                class="h-4 w-4 rounded border-tabula-border text-tabula-accent"
                            />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'imports.profiles.is_default') }}</span>
                        </label>

                        <div class="flex flex-wrap items-center justify-end gap-2">
                            <button
                                type="button"
                                class="inline-flex min-h-8 items-center rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle"
                                @click="showProfileForm = false"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'actions.cancel') }}
                            </button>
                            <button
                                v-if="profileFormMode === 'update' && canEditActiveProfile"
                                type="button"
                                :disabled="savingProfile || profileFormName.trim() === ''"
                                class="inline-flex min-h-8 items-center rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50"
                                @click="submitProfileForm('create')"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.save_new') }}
                            </button>
                            <button
                                type="submit"
                                :disabled="savingProfile || profileFormName.trim() === ''"
                                class="inline-flex min-h-8 items-center rounded bg-tabula-accent px-3 py-1 text-xs font-medium text-white hover:opacity-90 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            >
                                {{
                                    profileFormMode === 'update' && canEditActiveProfile
                                        ? translate(props.table.schema.value, plugin.t, 'imports.profiles.update')
                                        : translate(props.table.schema.value, plugin.t, 'imports.profiles.save')
                                }}
                            </button>
                        </div>
                    </form>

                    <!-- Match Mode & Token Re-preview controls -->
                    <div class="flex flex-wrap items-end justify-between gap-2 border-t border-tabula-border pt-2">
                        <label class="flex min-w-44 flex-col gap-1">
                            <span class="text-[11px] font-medium text-tabula-muted">
                                {{ translate(props.table.schema.value, plugin.t, 'imports.match_modes.label') }}
                            </span>
                            <select
                                data-tabula-import-match-mode
                                :disabled="profileSchemaConfig?.allow_match_mode_override !== true"
                                :value="props.table.importState.value.matchMode"
                                class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @change="onMatchModeChange"
                            >
                                <option v-for="mode in availableMatchModes" :key="mode" :value="mode">
                                    {{ translate(props.table.schema.value, plugin.t, `imports.match_modes.${mode}`) }}
                                </option>
                            </select>
                        </label>

                        <button
                            type="button"
                            data-tabula-import-repreview
                            :disabled="props.table.importState.value.repreviewing"
                            class="inline-flex min-h-8 items-center gap-1.5 rounded border px-2.5 py-1 text-xs font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            :class="
                                isRepreviewDirty
                                    ? 'border-tabula-accent bg-tabula-accent text-white hover:opacity-90'
                                    : 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle'
                            "
                            @click="onRepreview"
                        >
                            <component :is="refreshIcon" class="h-3.5 w-3.5" />
                            <span>
                                {{
                                    props.table.importState.value.repreviewing
                                        ? translate(props.table.schema.value, plugin.t, 'imports.profiles.repreviewing')
                                        : translate(props.table.schema.value, plugin.t, 'imports.profiles.repreview')
                                }}
                            </span>
                        </button>
                    </div>

                    <!-- Dry-run impact breakdown -->
                    <div
                        v-if="props.table.importState.value.dryRun"
                        data-tabula-import-dry-run
                        class="flex flex-wrap items-center gap-2 border-t border-tabula-border pt-2 text-[11px]"
                    >
                        <span class="font-semibold text-tabula-text">
                            {{ translate(props.table.schema.value, plugin.t, 'imports.dry_run.label') }}:
                        </span>
                        <span class="rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-tabula-text">
                            {{
                                translate(props.table.schema.value, plugin.t, 'imports.dry_run.total', {
                                    count: String(props.table.importState.value.dryRun.total),
                                })
                            }}
                        </span>
                        <span class="rounded border border-emerald-300 bg-emerald-50 px-2 py-0.5 font-medium text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200">
                            {{
                                translate(props.table.schema.value, plugin.t, 'imports.dry_run.inserts', {
                                    count: String(props.table.importState.value.dryRun.inserts),
                                })
                            }}
                        </span>
                        <span class="rounded border border-sky-300 bg-sky-50 px-2 py-0.5 font-medium text-sky-900 dark:border-sky-800 dark:bg-sky-950/40 dark:text-sky-200">
                            {{
                                translate(props.table.schema.value, plugin.t, 'imports.dry_run.updates', {
                                    count: String(props.table.importState.value.dryRun.updates),
                                })
                            }}
                        </span>
                        <span class="rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-tabula-muted">
                            {{
                                translate(props.table.schema.value, plugin.t, 'imports.dry_run.skips', {
                                    count: String(props.table.importState.value.dryRun.skips),
                                })
                            }}
                        </span>
                        <span
                            v-if="props.table.importState.value.dryRun.invalid > 0"
                            class="rounded border border-rose-300 bg-rose-50 px-2 py-0.5 font-medium text-tabula-danger dark:border-rose-800 dark:bg-rose-950/40"
                        >
                            {{
                                translate(props.table.schema.value, plugin.t, 'imports.dry_run.invalid', {
                                    count: String(props.table.importState.value.dryRun.invalid),
                                })
                            }}
                        </span>
                        <span
                            v-if="props.table.importState.value.dryRun.approximate"
                            class="text-tabula-muted"
                        >
                            · {{ translate(props.table.schema.value, plugin.t, 'imports.dry_run.approximate') }}
                        </span>
                    </div>
                </div>

                <div
                    v-if="showDetectedSheets"
                    data-tabula-import-sheets
                    class="space-y-1.5 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3"
                >
                    <p class="text-xs font-semibold text-tabula-text">
                        {{ translate(props.table.schema.value, plugin.t, 'imports.workbook_sheets') }}
                    </p>
                    <div class="flex flex-wrap gap-1.5">
                        <span
                            v-for="sheet in detectedSheets"
                            :key="sheet.name"
                            :data-tabula-import-sheet="sheet.name"
                            class="inline-flex items-center gap-1.5 rounded-md border px-2 py-1 text-xs"
                            :class="sheetBadgeClass(sheet.role)"
                        >
                            <span class="font-medium">{{ sheet.name }}</span>
                            <span class="text-tabula-muted">
                                · {{ translate(props.table.schema.value, plugin.t, `imports.sheet_roles.${sheet.role}`) }}
                            </span>
                            <template v-if="sheet.role !== 'lookup' && sheet.role !== 'ignored'">
                                <span class="text-emerald-700 dark:text-emerald-300">
                                    · {{ translate(props.table.schema.value, plugin.t, 'imports.valid_rows', { count: String(sheet.valid_rows) }) }}
                                </span>
                                <span v-if="sheet.invalid_rows > 0" class="font-medium text-tabula-danger">
                                    · {{ translate(props.table.schema.value, plugin.t, 'imports.invalid_rows', { count: String(sheet.invalid_rows) }) }}
                                </span>
                            </template>
                        </span>
                    </div>

                    <div
                        v-if="canUseProfiles && companionSheets.length > 0"
                        class="mt-2 space-y-1.5 border-t border-tabula-border pt-2"
                    >
                        <p class="text-[11px] font-medium text-tabula-muted">
                            {{ translate(props.table.schema.value, plugin.t, 'imports.profiles.sheet_mappings_label') }}
                        </p>
                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            <label
                                v-for="sheet in detectedSheets.filter((s) => s.role !== 'primary')"
                                :key="`map-${sheet.name}`"
                                class="flex items-center justify-between gap-2 text-xs"
                            >
                                <span class="truncate font-medium text-tabula-text">{{ sheet.name }}</span>
                                <select
                                    :value="props.table.importState.value.sheetMappings[sheet.name] ?? ''"
                                    class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                                    @change="onSheetMappingChange(sheet.name, $event)"
                                >
                                    <option value="">— Default —</option>
                                    <option v-for="cs in companionSheets" :key="cs.key" :value="cs.key">
                                        {{ cs.label }}
                                    </option>
                                </select>
                            </label>
                        </div>
                    </div>
                </div>

                <p
                    v-if="showCsvCompanionNotice"
                    data-tabula-import-csv-notice
                    role="status"
                    class="rounded-md border border-amber-300/70 bg-amber-50/70 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/60 dark:bg-amber-950/30 dark:text-amber-200"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'imports.csv_child_sheet_notice') }}
                </p>

                <TableAiImportSuggestions
                    v-if="props.table.ai?.canImportAssist.value"
                    :table="props.table"
                    :ui="props.ui"
                />

                <div v-if="importColumns.length > 0" class="space-y-2">
                    <p class="text-xs font-semibold text-tabula-text">Column mapping</p>
                    <div class="space-y-2 rounded-md border border-tabula-border p-3">
                        <div
                            v-for="col in importColumns"
                            :key="col.key"
                            class="space-y-2"
                        >
                            <div class="grid grid-cols-1 items-center gap-2 sm:grid-cols-2">
                                <label
                                    :for="getActiveSlotHeaders(col.key) === null ? `tabula-import-map-${col.key}` : undefined"
                                    class="text-xs font-medium text-tabula-text"
                                >
                                    {{ col.label }}
                                    <span v-if="col.required" class="text-tabula-danger">*</span>
                                </label>
                                <div
                                    v-if="getActiveSlotHeaders(col.key) !== null"
                                    :data-tabula-import-slot-group="col.key"
                                    class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-accent/40 bg-tabula-accent/10 px-2.5 py-1 text-xs"
                                >
                                    <span class="font-medium text-tabula-text">
                                        {{ formatSlotSummary(col.key) }}
                                    </span>
                                    <button
                                        type="button"
                                        :data-tabula-import-slot-toggle="col.key"
                                        class="shrink-0 font-medium text-tabula-accent underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click="switchToSingleColumnMapping(col.key)"
                                    >
                                        {{ translate(props.table.schema.value, plugin.t, 'imports.use_single_column_mapping') }}
                                    </button>
                                </div>
                                <div v-else class="flex items-center gap-2">
                                    <select
                                        :id="`tabula-import-map-${col.key}`"
                                        :data-tabula-import-map="col.key"
                                        :value="props.table.importState.value.mapping[col.key] ?? ''"
                                        class="min-h-8 w-full rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text"
                                        @change="onMappingChange(col.key, $event)"
                                    >
                                        <option value="">— Unmapped —</option>
                                        <option
                                            v-for="header in props.table.importState.value.preview.headers"
                                            :key="header"
                                            :value="header"
                                        >
                                            {{ header }}
                                        </option>
                                    </select>
                                    <button
                                        v-if="getDetectedSlotHeaders(col.key) !== null"
                                        type="button"
                                        :data-tabula-import-slot-restore="col.key"
                                        class="shrink-0 text-xs font-medium text-tabula-accent underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click="restoreSlotMapping(col.key)"
                                    >
                                        {{ translate(props.table.schema.value, plugin.t, 'imports.use_slot_mapping') }}
                                    </button>
                                    <button
                                        v-if="showTransformControls"
                                        type="button"
                                        :data-tabula-import-transform-toggle="col.key"
                                        :aria-expanded="expandedTransformCols[col.key] === true"
                                        class="inline-flex min-h-8 shrink-0 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click="toggleColumnTransformEditor(col.key)"
                                    >
                                        <component :is="slidersIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                                        <span>{{ translate(props.table.schema.value, plugin.t, 'imports.transforms.button') }}</span>
                                        <span
                                            v-if="getColumnCustomizationCount(col.key) > 0"
                                            class="rounded-full bg-tabula-accent/15 px-1.5 text-[10px] font-semibold text-tabula-accent"
                                        >
                                            {{ getColumnCustomizationCount(col.key) }}
                                        </span>
                                    </button>
                                </div>
                            </div>

                            <div
                                v-if="showTransformControls && getActiveSlotHeaders(col.key) !== null"
                                class="flex justify-end"
                            >
                                <button
                                    type="button"
                                    :data-tabula-import-transform-toggle="col.key"
                                    :aria-expanded="expandedTransformCols[col.key] === true"
                                    class="inline-flex min-h-8 shrink-0 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="toggleColumnTransformEditor(col.key)"
                                >
                                    <component :is="slidersIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                                    <span>{{ translate(props.table.schema.value, plugin.t, 'imports.transforms.button') }}</span>
                                    <span
                                        v-if="getColumnCustomizationCount(col.key) > 0"
                                        class="rounded-full bg-tabula-accent/15 px-1.5 text-[10px] font-semibold text-tabula-accent"
                                    >
                                        {{ getColumnCustomizationCount(col.key) }}
                                    </span>
                                </button>
                            </div>

                            <TableImportTransformEditor
                                v-if="showTransformControls && expandedTransformCols[col.key] === true"
                                :schema="props.table.schema.value"
                                :column="col"
                                :rules="getColumnTransformRules(col.key)"
                                :default-value="getColumnDefaultValue(col.key)"
                                :available-transforms="availableTransforms"
                                :allow-custom-transforms="profileSchemaConfig?.allow_custom_transforms === true"
                                :allow-default-values="profileSchemaConfig?.allow_default_values === true"
                                :max-transforms-per-column="profileSchemaConfig?.max_transforms_per_column"
                                :ui-class="props.ui?.importTransformEditor"
                                @update:rules="onColumnTransformsUpdate(col.key, $event)"
                                @update:default-value="onColumnDefaultUpdate(col.key, $event)"
                            />
                        </div>
                    </div>
                </div>

                <div
                    v-if="visiblePreviewErrors.length > 0"
                    data-tabula-import-errors
                    class="max-h-48 overflow-y-auto rounded-md border border-rose-200 dark:border-rose-900/60"
                >
                    <table class="w-full border-collapse text-start text-xs">
                        <thead class="sticky top-0 bg-rose-50 text-tabula-danger dark:bg-rose-950/60">
                            <tr>
                                <th scope="col" class="px-2.5 py-1.5 text-start font-semibold">
                                    {{ translate(props.table.schema.value, plugin.t, 'imports.error_location') }}
                                </th>
                                <th scope="col" class="px-2.5 py-1.5 text-start font-semibold">
                                    {{ translate(props.table.schema.value, plugin.t, 'imports.error_field') }}
                                </th>
                                <th scope="col" class="px-2.5 py-1.5 text-start font-semibold">
                                    {{ translate(props.table.schema.value, plugin.t, 'imports.error_message') }}
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-rose-100 bg-tabula-surface dark:divide-rose-950/60">
                            <tr
                                v-for="(err, idx) in visiblePreviewErrors"
                                :key="`${idx}-${err.sheet ?? ''}-${err.row}-${err.field}`"
                            >
                                <td class="whitespace-nowrap px-2.5 py-1.5 font-mono text-[11px] text-tabula-text">
                                    {{ formatErrorLocation(err) }}
                                </td>
                                <td class="whitespace-nowrap px-2.5 py-1.5 font-medium text-tabula-text">
                                    {{ err.field }}
                                </td>
                                <td class="px-2.5 py-1.5 text-tabula-muted">
                                    {{ err.message }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <label class="flex items-center gap-2 text-xs font-medium text-tabula-text">
                    <input
                        v-model="skipInvalid"
                        type="checkbox"
                        data-tabula-import-skip-invalid
                        class="h-4 w-4 rounded border-tabula-border text-tabula-accent"
                    />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'imports.skip_invalid') }}</span>
                </label>

                <div class="flex items-center justify-between gap-2 border-t border-tabula-border pt-3">
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle"
                        @click="onReset"
                    >
                        Back
                    </button>
                    <button
                        type="button"
                        data-tabula-import-commit-btn
                        class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onCommit"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'imports.commit') }}
                    </button>
                </div>
            </div>

            <!-- Step 3: Commit & Progress / Completed / Failed -->
            <div v-else data-tabula-import-step="result" class="mt-4 space-y-4">
                <div
                    v-if="props.table.importState.value.step === 'committing'"
                    role="status"
                    class="space-y-2 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3"
                >
                    <p class="text-xs font-medium text-tabula-text">
                        {{ translate(props.table.schema.value, plugin.t, 'imports.processing') }}
                        <span v-if="props.table.importState.value.totalRows !== null">
                            ({{ props.table.importState.value.processedRows }} / {{ props.table.importState.value.totalRows }})
                        </span>
                    </p>
                    <div class="h-2 w-full overflow-hidden rounded-full bg-tabula-border">
                        <div
                            class="h-full bg-tabula-accent transition-all"
                            :style="{ width: `${progressPercent}%` }"
                        />
                    </div>
                </div>

                <div
                    v-else-if="props.table.importState.value.step === 'completed'"
                    data-tabula-import-completed
                    role="status"
                    class="space-y-2 rounded-md border border-emerald-300 bg-emerald-50 p-3 text-xs text-emerald-900 dark:border-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-100"
                >
                    <p class="font-semibold">
                        {{ translate(props.table.schema.value, plugin.t, 'imports.completed') }}
                    </p>
                    <p>
                        Imported: {{ props.table.importState.value.imported }} ·
                        Updated: {{ props.table.importState.value.updated }} ·
                        Skipped: {{ props.table.importState.value.skipped }}
                    </p>
                    <button
                        v-if="props.table.importState.value.errorReportUrl"
                        type="button"
                        data-tabula-import-error-report
                        class="inline-flex min-h-8 items-center gap-1 rounded border border-current px-2.5 py-1 font-medium"
                        @click="props.table.downloadImportErrorReport()"
                    >
                        <component :is="downloadIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'imports.download_errors') }}</span>
                    </button>
                </div>

                <div class="flex items-center justify-end gap-2 border-t border-tabula-border pt-3">
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle"
                        @click="onReset"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'quick_create.reset') }}
                    </button>
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90"
                        @click="onClose"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'actions.close') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
