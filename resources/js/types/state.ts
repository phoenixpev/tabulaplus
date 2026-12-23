import type { ComparisonMode, DatePeriod } from './schema'

export type SortDirection = 'asc' | 'desc'

export interface SortClause {
    column: string
    direction: SortDirection
}

export type DatePreset =
    | 'today'
    | 'yesterday'
    | 'last_7_days'
    | 'last_30_days'
    | 'this_month'
    | 'last_month'
    | 'this_quarter'
    | 'year_to_date'

export type DateRangeFilterValue =
    | {
          from?: string | undefined
          to?: string | undefined
      }
    | {
          preset: DatePreset
      }

export interface NumberRangeFilterValue {
    min?: number | undefined
    max?: number | undefined
}

export type HasRelationFilterValue =
    | 'has'
    | 'doesnt_have'
    | {
          op: 'gte' | 'lte' | 'eq'
          count: number
      }

export type TrashedFilterValue = 'with' | 'only'

export interface QueryBuilderRuleLeaf {
    field: string
    operator: string
    value?:
        | string
        | number
        | boolean
        | readonly string[]
        | readonly [string | number, string | number]
        | { min?: number | undefined; max?: number | undefined }
        | { from?: string | undefined; to?: string | undefined }
        | null
        | undefined
}

export interface QueryBuilderRuleGroup {
    combinator: 'and' | 'or'
    rules: Array<QueryBuilderRuleLeaf | QueryBuilderRuleGroup>
}

export type FilterValue =
    | string
    | number
    | boolean
    | readonly string[]
    | DateRangeFilterValue
    | NumberRangeFilterValue
    | HasRelationFilterValue
    | TrashedFilterValue
    | QueryBuilderRuleGroup
    | Record<string, unknown>
    | null

export type ViewOptionValue = string | number | boolean | readonly string[] | null

export interface TableQueryState {
    page: number
    cursor: string | null
    per_page: number
    sort: SortClause[]
    search: string
    filters: Record<string, FilterValue>
    tab: string | null
    filter_presets: string[]
    group_by: string | null
    group_by_levels?: readonly string[] | undefined
    view: string | null
    mode: string
    now: string
    timezone: string
    date_start?: string | null | undefined
    date_end?: string | null | undefined
    date_period?: DatePeriod | null | undefined
    view_options?: Record<string, ViewOptionValue> | undefined
    compare?: ComparisonMode | null | undefined
    compare_start?: string | null | undefined
    compare_end?: string | null | undefined
    currency?: string | null | undefined
}

export type NonPaginatedTableQueryState = Omit<TableQueryState, 'page' | 'cursor' | 'per_page'>

export interface ActiveFilterChip {
    key: string
    label: string
    valueLabel: string
    type: 'search' | 'tab' | 'preset' | 'filter'
    clear: () => void
}
