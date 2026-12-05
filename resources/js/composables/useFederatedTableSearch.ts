import {
    computed,
    onScopeDispose,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue'

export interface FederatedTableRegistration {
    searchInput: Readonly<Ref<string>>
    setSearch: (value: string) => void
    count: ComputedRef<number | null>
    isFetching: ComputedRef<boolean>
}

export interface FederatedTableStatus {
    tableName: string
    registered: boolean
    count: number | null
    isFetching: boolean
}

export interface UseFederatedTableSearchOptions {
    debounceMs?: number | undefined
    initialQuery?: string | undefined
}

export interface UseFederatedTableSearchReturn {
    query: Readonly<Ref<string>>
    setQuery: (value: string) => void
    clear: () => void
    submitNow: () => void
    tableCounts: ComputedRef<readonly FederatedTableStatus[]>
    totalMatches: ComputedRef<number>
}

export class TableSearchCoordinator {
    private readonly registry = new Map<string, FederatedTableRegistration>()
    private readonly version = shallowRef(0)

    register(tableName: string, registration: FederatedTableRegistration): () => void {
        this.registry.set(tableName, registration)
        this.version.value++

        return () => {
            if (this.registry.get(tableName) === registration) {
                this.registry.delete(tableName)
                this.version.value++
            }
        }
    }

    dispatchSearch(tableNames: readonly string[], query: string): void {
        for (const name of tableNames) {
            this.registry.get(name)?.setSearch(query)
        }
    }

    getSnapshot(tableNames: readonly string[]): readonly FederatedTableStatus[] {
        void this.version.value
        return tableNames.map((tableName) => {
            const entry = this.registry.get(tableName)
            if (!entry) {
                return {
                    tableName,
                    registered: false,
                    count: null,
                    isFetching: false,
                }
            }
            return {
                tableName,
                registered: true,
                count: entry.count.value,
                isFetching: entry.isFetching.value,
            }
        })
    }

    hasTable(tableName: string): boolean {
        void this.version.value
        return this.registry.has(tableName)
    }
}

export const tableSearchCoordinator = new TableSearchCoordinator()

export function useFederatedTableSearch(
    tableNames: MaybeRefOrGetter<readonly string[]>,
    options: UseFederatedTableSearchOptions = {},
): UseFederatedTableSearchReturn {
    const query = shallowRef(options.initialQuery ?? '')
    const debounceMs = options.debounceMs ?? 250
    let debounceTimer: ReturnType<typeof setTimeout> | undefined

    function clearPendingTimer(): void {
        if (debounceTimer !== undefined) {
            clearTimeout(debounceTimer)
            debounceTimer = undefined
        }
    }

    onScopeDispose(clearPendingTimer)

    function dispatchNow(nextValue: string): void {
        tableSearchCoordinator.dispatchSearch(toValue(tableNames), nextValue)
    }

    function setQuery(value: string): void {
        query.value = value
        clearPendingTimer()
        if (debounceMs <= 0) {
            dispatchNow(value)
            return
        }
        debounceTimer = setTimeout(() => {
            debounceTimer = undefined
            dispatchNow(value)
        }, debounceMs)
    }

    function clear(): void {
        clearPendingTimer()
        query.value = ''
        dispatchNow('')
    }

    function submitNow(): void {
        clearPendingTimer()
        dispatchNow(query.value)
    }

    const tableCounts = computed<readonly FederatedTableStatus[]>(() =>
        tableSearchCoordinator.getSnapshot(toValue(tableNames)),
    )

    const totalMatches = computed<number>(() =>
        tableCounts.value.reduce((total, entry) => total + (entry.count ?? 0), 0),
    )

    return {
        query: query as Readonly<Ref<string>>,
        setQuery,
        clear,
        submitNow,
        tableCounts,
        totalMatches,
    }
}
