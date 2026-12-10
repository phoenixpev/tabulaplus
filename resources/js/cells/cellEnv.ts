import {
    computed,
    hasInjectionContext,
    inject,
    provide,
    shallowRef,
    type ComputedRef,
    type InjectionKey,
    type Ref,
} from 'vue'
import { useTabulaContext } from '../plugin'
import type {
    DataTableUiClasses,
    DirtyCellChange,
    StageCellChangeOptions,
    TableIconName,
    TabulaFormatters,
    TabulaIconEntry,
    UseBreakGlassRevealReturn,
} from '../types/components'
import type {
    AttachmentUploadResponse,
    TableRow,
} from '../types/wire'
import type { TableSchema } from '../types/schema'

export interface SearchHighlightSpec {
    pattern: RegExp
    tokenSet: ReadonlySet<string>
}

export function buildSearchHighlightSpec(
    searchTerm: string,
    highlightSearch: boolean,
): SearchHighlightSpec | null {
    if (!highlightSearch) {
        return null
    }
    const search = searchTerm.trim()
    if (search === '') {
        return null
    }
    const rawTokens = search.split(/\s+/).filter(Boolean)
    if (rawTokens.length === 0) {
        return null
    }
    const escapedTokens: string[] = []
    const tokenSet = new Set<string>()
    for (const token of rawTokens) {
        tokenSet.add(token.toLowerCase())
        escapedTokens.push(token.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
    }
    return {
        pattern: new RegExp(`(${escapedTokens.join('|')})`, 'gi'),
        tokenSet,
    }
}

export interface TabulaCellEnvironment {
    searchTerm: ComputedRef<string>
    highlightSearch: ComputedRef<boolean>
    searchHighlightSpec: ComputedRef<SearchHighlightSpec | null>
    locale: ComputedRef<string>
    timezone: ComputedRef<string>
    precognitionEnabled: ComputedRef<boolean>
    formatters: TabulaFormatters
    icons: Partial<Record<TableIconName, TabulaIconEntry>>
    ui?: ComputedRef<DataTableUiClasses | undefined> | undefined
    schema?: ComputedRef<TableSchema> | undefined
    isBatchEditMode: Readonly<Ref<boolean>>
    dirtyCells: Readonly<Ref<ReadonlyMap<string, DirtyCellChange>>>
    stageCellChange?:
        | ((
              rowKey: string,
              columnKey: string,
              value: unknown,
              options?: StageCellChangeOptions,
          ) => void)
        | undefined
    revertCellChange?: ((rowKey: string, columnKey: string) => void) | undefined
    validateCellInteraction?:
        | ((
              rowKey: string,
              colKey: string | null,
              interaction: string,
              payload?: Record<string, unknown>,
              validateOnly?: string[],
          ) => Promise<boolean>)
        | undefined
    breakGlass?: UseBreakGlassRevealReturn | undefined
    openAttachmentDrawer?:
        | ((rowKey: string, columnKey: string, initialIndex?: number) => Promise<void>)
        | undefined
    uploadAttachments?:
        | ((
              rowKey: string,
              columnKey: string,
              files: FileList | File[],
          ) => Promise<AttachmentUploadResponse | null>)
        | undefined
    uploadingAttachmentKeys?: Readonly<Ref<ReadonlySet<string>>> | undefined
    attachmentErrors?: Readonly<Ref<Record<string, string>>> | undefined
    isRowLockedByOther?: ((row: TableRow<Record<string, unknown>>) => boolean) | undefined
}

export type TabulaCellEnvironmentInput = Omit<
    TabulaCellEnvironment,
    'isBatchEditMode' | 'dirtyCells' | 'searchHighlightSpec'
> & {
    isBatchEditMode?: Readonly<Ref<boolean>> | undefined
    dirtyCells?: Readonly<Ref<ReadonlyMap<string, DirtyCellChange>>> | undefined
    searchHighlightSpec?: ComputedRef<SearchHighlightSpec | null> | undefined
}

const CELL_ENV_KEY: InjectionKey<TabulaCellEnvironment> = Symbol('tabula-cell-env')
const EMPTY_BATCH_MODE = shallowRef(false)
const EMPTY_DIRTY_CELLS = shallowRef<ReadonlyMap<string, DirtyCellChange>>(new Map())
const EMPTY_SEARCH_HIGHLIGHT: ComputedRef<SearchHighlightSpec | null> = computed(() => null)

export function provideTabulaCellEnv(env: TabulaCellEnvironmentInput): void {
    const searchHighlightSpec =
        env.searchHighlightSpec ??
        computed(() => buildSearchHighlightSpec(env.searchTerm.value, env.highlightSearch.value))

    provide(CELL_ENV_KEY, {
        ...env,
        searchHighlightSpec,
        isBatchEditMode: env.isBatchEditMode ?? EMPTY_BATCH_MODE,
        dirtyCells: env.dirtyCells ?? EMPTY_DIRTY_CELLS,
    })
}

export function useTabulaCellEnv(): TabulaCellEnvironment {
    const injected = hasInjectionContext() ? inject(CELL_ENV_KEY, null) : null
    if (injected !== null) {
        return injected
    }

    const plugin = useTabulaContext()
    return {
        searchTerm: computed(() => ''),
        highlightSearch: computed(() => false),
        searchHighlightSpec: EMPTY_SEARCH_HIGHLIGHT,
        locale: computed(() => 'en'),
        timezone: computed(() => 'UTC'),
        precognitionEnabled: computed(() => false),
        formatters: plugin.formatters,
        icons: plugin.icons,
        isBatchEditMode: EMPTY_BATCH_MODE,
        dirtyCells: EMPTY_DIRTY_CELLS,
    }
}
