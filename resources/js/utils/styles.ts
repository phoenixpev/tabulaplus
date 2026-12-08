import type { ActionVariant, SemanticTone } from '../types/schema'

export const VALID_SEMANTIC_TONES = new Set<SemanticTone>([
    'neutral',
    'info',
    'success',
    'warning',
    'danger',
    'muted',
])

/**
 * Type guard verifying that a value is one of the 6 `SemanticTone` keys.
 */
export function isSemanticTone(value: unknown): value is SemanticTone {
    return typeof value === 'string' && VALID_SEMANTIC_TONES.has(value as SemanticTone)
}

/** Ring-bordered pill classes shared by BadgeCell, TagListCell, and SelectCell. */
export const BADGE_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral:
        'bg-slate-100 text-slate-800 ring-slate-300/80 dark:bg-slate-800 dark:text-slate-200 dark:ring-slate-600/70',
    info:
        'bg-sky-50 text-sky-800 ring-sky-200 dark:bg-sky-950/60 dark:text-sky-200 dark:ring-sky-700/60',
    success:
        'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-200 dark:ring-emerald-700/60',
    warning:
        'bg-amber-50 text-amber-800 ring-amber-200 dark:bg-amber-950/60 dark:text-amber-200 dark:ring-amber-700/60',
    danger:
        'bg-rose-50 text-rose-800 ring-rose-200 dark:bg-rose-950/60 dark:text-rose-200 dark:ring-rose-700/60',
    muted:
        'bg-slate-100/70 text-slate-700 ring-slate-200 dark:bg-slate-800/70 dark:text-slate-300 dark:ring-slate-700',
}

/** Softer badge classes used by TableTabsBar count pills. */
export const TAB_BADGE_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral: 'bg-tabula-surface-subtle text-tabula-muted',
    info: 'bg-sky-100 text-sky-800 dark:bg-sky-900/40 dark:text-sky-200',
    success: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200',
    warning: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200',
    danger: 'bg-rose-100 text-rose-800 dark:bg-rose-900/40 dark:text-rose-200',
    muted: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400',
}

/** Bordered event pill classes used by TableCalendarView. */
export const PILL_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral:
        'bg-slate-100 text-slate-800 border-slate-300 dark:bg-slate-800 dark:text-slate-200 dark:border-slate-600',
    info:
        'bg-sky-100 text-sky-900 border-sky-300 dark:bg-sky-900/50 dark:text-sky-100 dark:border-sky-700',
    success:
        'bg-emerald-100 text-emerald-900 border-emerald-300 dark:bg-emerald-900/50 dark:text-emerald-100 dark:border-emerald-700',
    warning:
        'bg-amber-100 text-amber-900 border-amber-300 dark:bg-amber-900/50 dark:text-amber-100 dark:border-amber-700',
    danger:
        'bg-rose-100 text-rose-900 border-rose-300 dark:bg-rose-900/50 dark:text-rose-100 dark:border-rose-700',
    muted:
        'bg-slate-100 text-slate-600 border-slate-200 dark:bg-slate-800 dark:text-slate-400 dark:border-slate-700',
}

/** Status dot classes shared by StatusDotCell and TableTimelineView. */
export const DOT_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral: 'bg-slate-400 dark:bg-slate-500',
    info: 'bg-sky-500 dark:bg-sky-400',
    success: 'bg-emerald-500 dark:bg-emerald-400',
    warning: 'bg-amber-500 dark:bg-amber-400',
    danger: 'bg-rose-500 dark:bg-rose-400',
    muted: 'bg-slate-300 dark:bg-slate-600',
}

/** Progress bar classes used by ProgressCell (`neutral` uses slate). */
export const BAR_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral: 'bg-slate-500 dark:bg-slate-400',
    info: 'bg-sky-500 dark:bg-sky-400',
    success: 'bg-emerald-500 dark:bg-emerald-400',
    warning: 'bg-amber-500 dark:bg-amber-400',
    danger: 'bg-rose-500 dark:bg-rose-400',
    muted: 'bg-slate-400 dark:bg-slate-500',
}

/** Horizontal bar classes used by TableTimelineView (`neutral` uses accent). */
export const TIMELINE_BAR_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral: 'bg-tabula-accent',
    info: 'bg-sky-500',
    success: 'bg-emerald-500',
    warning: 'bg-amber-500',
    danger: 'bg-rose-500',
    muted: 'bg-slate-400',
}

/** Row tone background/opacity classes shared across TableGrid, views, and mobile cards. */
export const ROW_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral: '',
    info: 'bg-sky-50/50 dark:bg-sky-950/20',
    success: 'bg-emerald-50/50 dark:bg-emerald-950/20',
    warning: 'bg-amber-50/60 dark:bg-amber-950/20',
    danger: 'bg-rose-50/60 dark:bg-rose-950/20',
    muted: 'opacity-75',
}

/** Cell highlight tone classes used by TableGrid. */
export const CELL_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral: '',
    info: 'bg-sky-50/70 text-sky-900 dark:bg-sky-950/30 dark:text-sky-200',
    success: 'bg-emerald-50/70 text-emerald-900 dark:bg-emerald-950/30 dark:text-emerald-200',
    warning: 'bg-amber-50/70 text-amber-900 dark:bg-amber-950/30 dark:text-amber-200',
    danger: 'bg-rose-50/70 text-rose-900 dark:bg-rose-950/30 dark:text-rose-200',
    muted: 'text-tabula-muted',
}

/** Outline/subtle button variant classes shared across row actions, mobile cards, and views. */
export const ACTION_VARIANT_CLASSES: Record<ActionVariant, string> = {
    default: 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    secondary:
        'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    primary: 'border-transparent bg-tabula-accent text-white hover:opacity-90',
    danger: 'border-tabula-border bg-tabula-surface text-tabula-danger hover:bg-rose-50 dark:hover:bg-rose-950/40',
}

/** Solid button variant classes shared by ActionButtonCell, TableToolbar, and TableBulkBar. */
export const SOLID_ACTION_VARIANT_CLASSES: Record<ActionVariant, string> = {
    default:
        'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    secondary:
        'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    primary: 'border-transparent bg-tabula-accent text-white hover:opacity-90',
    danger: 'border-transparent bg-tabula-danger text-white hover:opacity-90',
}

/** Modal/drawer width utility classes shared by TableSlideOverDrawer and TableManagedModal. */
export const DRAWER_WIDTH_CLASSES: Record<string, string> = {
    sm: 'max-w-sm',
    md: 'max-w-md',
    lg: 'max-w-lg',
    xl: 'max-w-2xl',
    '2xl': 'max-w-4xl',
}

export const SKELETON_BAR_WIDTH_CLASSES = ['w-3/4', 'w-2/3', 'w-1/2'] as const

/**
 * Deterministic skeleton placeholder width class for table/grid loading cells.
 */
export function getSkeletonBarWidthClass(rowIndex: number, colIndex: number): string {
    return (
        SKELETON_BAR_WIDTH_CLASSES[(rowIndex + colIndex) % SKELETON_BAR_WIDTH_CLASSES.length] ??
        'w-2/3'
    )
}
