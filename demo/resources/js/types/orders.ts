export type OrderStatus = 'pending' | 'processing' | 'completed' | 'cancelled'
export type OrderCategory = 'electronics' | 'software' | 'furniture' | 'services'
export type OrderSortColumn =
  | 'order_number'
  | 'customer_name'
  | 'category'
  | 'status'
  | 'items_count'
  | 'amount_cents'
  | 'ordered_at'
export type SortDirection = 'asc' | 'desc'
export type AllowedPerPage = 10 | 25 | 50

export interface OrderRecord {
  id: number
  order_number: string
  customer_name: string
  customer_email: string
  category: OrderCategory
  status: OrderStatus
  items_count: number
  amount_cents: number
  ordered_at: string // ISO-8601 string, e.g. 2026-11-15T14:30:00+00:00
}

export interface OrdersPaginationMeta {
  current_page: number
  per_page: AllowedPerPage
  total: number
  last_page: number
  from: number | null
  to: number | null
}

export interface OrdersQueryState {
  page: number
  per_page: AllowedPerPage
  sort: OrderSortColumn
  direction: SortDirection
  search: string
  status: OrderStatus | ''
  category: OrderCategory | ''
}

export interface OrdersQueryResponse {
  data: OrderRecord[]
  meta: OrdersPaginationMeta
  query: OrdersQueryState
}

export interface SelectOption<T extends string = string> {
  value: T
  label: string
}

export interface OrderFilterOptions {
  statuses: SelectOption<OrderStatus>[]
  categories: SelectOption<OrderCategory>[]
  per_page_options: AllowedPerPage[]
}

export interface OrdersIndexPageProps {
  initialData: OrdersQueryResponse
  filterOptions: OrderFilterOptions
}
