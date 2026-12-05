import type { OrderCategory, OrderStatus } from '@/types/orders'

const currencyFormatter = new Intl.NumberFormat('en-US', {
    style: 'currency',
    currency: 'USD',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
})

const integerFormatter = new Intl.NumberFormat('en-US')

const dateFormatter = new Intl.DateTimeFormat('en-US', {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
    timeZone: 'UTC',
})

const dateTimeFormatter = new Intl.DateTimeFormat('en-US', {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: 'UTC',
    timeZoneName: 'short',
})

const CATEGORY_LABELS: Record<OrderCategory, string> = {
    electronics: 'Electronics',
    software: 'Software',
    furniture: 'Furniture',
    services: 'Services',
}

const STATUS_LABELS: Record<OrderStatus, string> = {
    pending: 'Pending',
    processing: 'Processing',
    completed: 'Completed',
    cancelled: 'Cancelled',
}

/**
 * Format an integer USD cents value into a localized dollar currency string.
 */
export function formatCurrencyCents(amountCents: number): string {
    return currencyFormatter.format(amountCents / 100)
}

/**
 * Format an integer count with US grouping separators.
 */
export function formatInteger(value: number): string {
    return integerFormatter.format(value)
}

/**
 * Format an ISO-8601 timestamp into a concise UTC date label.
 */
export function formatOrderDate(isoDate: string): string {
    const parsed = new Date(isoDate)

    if (Number.isNaN(parsed.getTime())) {
        return isoDate
    }

    return dateFormatter.format(parsed)
}

/**
 * Format an ISO-8601 timestamp into a full UTC date-time tooltip string.
 */
export function formatOrderDateTime(isoDate: string): string {
    const parsed = new Date(isoDate)

    if (Number.isNaN(parsed.getTime())) {
        return isoDate
    }

    return dateTimeFormatter.format(parsed)
}

/**
 * Resolve human-readable label for an order category value.
 */
export function formatOrderCategory(category: OrderCategory): string {
    return CATEGORY_LABELS[category]
}

/**
 * Resolve human-readable label for an order status value.
 */
export function formatOrderStatus(status: OrderStatus): string {
    return STATUS_LABELS[status]
}
