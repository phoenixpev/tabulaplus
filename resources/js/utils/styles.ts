import type {
    ActionVariant,
    CuratedPaletteToken,
    FormattingEmphasis,
    FormattingFontWeight,
    FormattingTextDecoration,
    SemanticTone,
} from '../types/schema'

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

/** Ring-bordered pill classes shared by curated formatting palette tokens (WCAG AA contrast). */
export const CURATED_PALETTE_BADGE_CLASSES: Record<CuratedPaletteToken, string> = {
    emerald:
        'bg-emerald-50 text-emerald-900 ring-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-100 dark:ring-emerald-700/60',
    sky: 'bg-sky-50 text-sky-900 ring-sky-200 dark:bg-sky-950/60 dark:text-sky-100 dark:ring-sky-700/60',
    amber:
        'bg-amber-50 text-amber-950 ring-amber-200 dark:bg-amber-950/60 dark:text-amber-100 dark:ring-amber-700/60',
    rose: 'bg-rose-50 text-rose-900 ring-rose-200 dark:bg-rose-950/60 dark:text-rose-100 dark:ring-rose-700/60',
    indigo:
        'bg-indigo-50 text-indigo-900 ring-indigo-200 dark:bg-indigo-950/60 dark:text-indigo-100 dark:ring-indigo-700/60',
    violet:
        'bg-violet-50 text-violet-900 ring-violet-200 dark:bg-violet-950/60 dark:text-violet-100 dark:ring-violet-700/60',
    teal: 'bg-teal-50 text-teal-900 ring-teal-200 dark:bg-teal-950/60 dark:text-teal-100 dark:ring-teal-700/60',
    slate:
        'bg-slate-100 text-slate-900 ring-slate-300/80 dark:bg-slate-800 dark:text-slate-100 dark:ring-slate-600/70',
}

/** Swatch dot classes for curated formatting palette tokens. */
export const CURATED_PALETTE_DOT_CLASSES: Record<CuratedPaletteToken, string> = {
    emerald: 'bg-emerald-500 dark:bg-emerald-400',
    sky: 'bg-sky-500 dark:bg-sky-400',
    amber: 'bg-amber-500 dark:bg-amber-400',
    rose: 'bg-rose-500 dark:bg-rose-400',
    indigo: 'bg-indigo-500 dark:bg-indigo-400',
    violet: 'bg-violet-500 dark:bg-violet-400',
    teal: 'bg-teal-500 dark:bg-teal-400',
    slate: 'bg-slate-500 dark:bg-slate-400',
}

export const VALID_CURATED_PALETTE_TOKENS = new Set<CuratedPaletteToken>([
    'emerald',
    'sky',
    'amber',
    'rose',
    'indigo',
    'violet',
    'teal',
    'slate',
])

/** Resolves static badge classes for a conditional formatting style's palette or semantic tone. */
export function resolveFormattingBadgeClasses(style: {
    tone?: SemanticTone | null | undefined
    palette?: CuratedPaletteToken | null | undefined
}): string {
    if (style.palette && VALID_CURATED_PALETTE_TOKENS.has(style.palette)) {
        return CURATED_PALETTE_BADGE_CLASSES[style.palette]
    }
    if (style.tone && isSemanticTone(style.tone)) {
        return BADGE_TONE_CLASSES[style.tone]
    }
    return BADGE_TONE_CLASSES.neutral
}

/** Resolves static swatch dot classes for a conditional formatting style's palette or semantic tone. */
export function resolveFormattingDotClasses(style: {
    tone?: SemanticTone | null | undefined
    palette?: CuratedPaletteToken | null | undefined
}): string {
    if (style.palette && VALID_CURATED_PALETTE_TOKENS.has(style.palette)) {
        return CURATED_PALETTE_DOT_CLASSES[style.palette]
    }
    if (style.tone && isSemanticTone(style.tone)) {
        return DOT_TONE_CLASSES[style.tone]
    }
    return DOT_TONE_CLASSES.neutral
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

/** Formatting cell classes by SemanticTone and FormattingEmphasis (WCAG-AA >= 4.5:1 light/dark, RTL-safe). */
export const FORMATTING_TONE_EMPHASIS_CELL_CLASSES: Record<
    SemanticTone,
    Record<FormattingEmphasis, string>
> = {
    neutral: {
        subtle: 'bg-slate-50/80 text-slate-900 dark:bg-slate-800/45 dark:text-slate-100',
        tinted: 'bg-slate-100/90 text-slate-950 dark:bg-slate-800/75 dark:text-slate-100',
        border_start:
            'border-s-[3px] border-s-slate-500 bg-slate-50/50 text-slate-900 dark:border-s-slate-400 dark:bg-slate-800/35 dark:text-slate-100',
    },
    info: {
        subtle: 'bg-sky-50/75 text-sky-900 dark:bg-sky-950/35 dark:text-sky-100',
        tinted: 'bg-sky-100/85 text-sky-950 dark:bg-sky-950/60 dark:text-sky-100',
        border_start:
            'border-s-[3px] border-s-sky-600 bg-sky-50/45 text-sky-950 dark:border-s-sky-400 dark:bg-sky-950/25 dark:text-sky-100',
    },
    success: {
        subtle: 'bg-emerald-50/75 text-emerald-900 dark:bg-emerald-950/35 dark:text-emerald-100',
        tinted: 'bg-emerald-100/85 text-emerald-950 dark:bg-emerald-950/60 dark:text-emerald-100',
        border_start:
            'border-s-[3px] border-s-emerald-600 bg-emerald-50/45 text-emerald-950 dark:border-s-emerald-400 dark:bg-emerald-950/25 dark:text-emerald-100',
    },
    warning: {
        subtle: 'bg-amber-50/80 text-amber-950 dark:bg-amber-950/35 dark:text-amber-100',
        tinted: 'bg-amber-100/85 text-amber-950 dark:bg-amber-950/55 dark:text-amber-100',
        border_start:
            'border-s-[3px] border-s-amber-600 bg-amber-50/45 text-amber-950 dark:border-s-amber-400 dark:bg-amber-950/25 dark:text-amber-100',
    },
    danger: {
        subtle: 'bg-rose-50/75 text-rose-900 dark:bg-rose-950/35 dark:text-rose-100',
        tinted: 'bg-rose-100/85 text-rose-950 dark:bg-rose-950/60 dark:text-rose-100',
        border_start:
            'border-s-[3px] border-s-rose-600 bg-rose-50/40 text-rose-950 dark:border-s-rose-400 dark:bg-rose-950/20 dark:text-rose-100',
    },
    muted: {
        subtle: 'bg-slate-100/60 text-slate-700 dark:bg-slate-900/50 dark:text-slate-300',
        tinted: 'bg-slate-200/70 text-slate-800 dark:bg-slate-900/75 dark:text-slate-200',
        border_start:
            'border-s-[3px] border-s-slate-400 bg-slate-100/45 text-slate-700 dark:border-s-slate-500 dark:bg-slate-900/40 dark:text-slate-300',
    },
}

/** Formatting start-accent border classes by SemanticTone (used on row first visible cell in tables and row cards). */
export const FORMATTING_TONE_BORDER_START_CLASSES: Record<SemanticTone, string> = {
    neutral: 'border-s-[3px] border-s-slate-500 dark:border-s-slate-400',
    info: 'border-s-[3px] border-s-sky-600 dark:border-s-sky-400',
    success: 'border-s-[3px] border-s-emerald-600 dark:border-s-emerald-400',
    warning: 'border-s-[3px] border-s-amber-600 dark:border-s-amber-400',
    danger: 'border-s-[3px] border-s-rose-600 dark:border-s-rose-400',
    muted: 'border-s-[3px] border-s-slate-400 dark:border-s-slate-500',
}

/** Formatting row surface classes (background + muted text) by SemanticTone and FormattingEmphasis, without border-s-*. */
export const FORMATTING_TONE_ROW_SURFACE_CLASSES: Record<
    SemanticTone,
    Record<FormattingEmphasis, string>
> = {
    neutral: {
        subtle: 'bg-slate-50/60 dark:bg-slate-800/30',
        tinted: 'bg-slate-100/80 dark:bg-slate-800/55',
        border_start: 'bg-slate-50/40 dark:bg-slate-800/25',
    },
    info: {
        subtle: 'bg-sky-50/55 dark:bg-sky-950/25',
        tinted: 'bg-sky-100/75 dark:bg-sky-950/45',
        border_start: 'bg-sky-50/40 dark:bg-sky-950/20',
    },
    success: {
        subtle: 'bg-emerald-50/55 dark:bg-emerald-950/25',
        tinted: 'bg-emerald-100/75 dark:bg-emerald-950/45',
        border_start: 'bg-emerald-50/40 dark:bg-emerald-950/20',
    },
    warning: {
        subtle: 'bg-amber-50/60 dark:bg-amber-950/25',
        tinted: 'bg-amber-100/75 dark:bg-amber-950/45',
        border_start: 'bg-amber-50/40 dark:bg-amber-950/20',
    },
    danger: {
        subtle: 'bg-rose-50/60 dark:bg-rose-950/25',
        tinted: 'bg-rose-100/75 dark:bg-rose-950/45',
        border_start: 'bg-rose-50/40 dark:bg-rose-950/20',
    },
    muted: {
        subtle: 'bg-slate-100/45 text-slate-700 dark:bg-slate-900/40 dark:text-slate-300',
        tinted: 'bg-slate-200/60 text-slate-800 dark:bg-slate-900/60 dark:text-slate-200',
        border_start: 'bg-slate-100/40 text-slate-700 dark:bg-slate-900/35 dark:text-slate-300',
    },
}

/** Formatting row classes by SemanticTone and FormattingEmphasis (WCAG-AA >= 4.5:1 light/dark, RTL-safe). */
export const FORMATTING_TONE_EMPHASIS_ROW_CLASSES: Record<
    SemanticTone,
    Record<FormattingEmphasis, string>
> = {
    neutral: {
        subtle: FORMATTING_TONE_ROW_SURFACE_CLASSES.neutral.subtle,
        tinted: FORMATTING_TONE_ROW_SURFACE_CLASSES.neutral.tinted,
        border_start: `${FORMATTING_TONE_BORDER_START_CLASSES.neutral} ${FORMATTING_TONE_ROW_SURFACE_CLASSES.neutral.border_start}`,
    },
    info: {
        subtle: FORMATTING_TONE_ROW_SURFACE_CLASSES.info.subtle,
        tinted: FORMATTING_TONE_ROW_SURFACE_CLASSES.info.tinted,
        border_start: `${FORMATTING_TONE_BORDER_START_CLASSES.info} ${FORMATTING_TONE_ROW_SURFACE_CLASSES.info.border_start}`,
    },
    success: {
        subtle: FORMATTING_TONE_ROW_SURFACE_CLASSES.success.subtle,
        tinted: FORMATTING_TONE_ROW_SURFACE_CLASSES.success.tinted,
        border_start: `${FORMATTING_TONE_BORDER_START_CLASSES.success} ${FORMATTING_TONE_ROW_SURFACE_CLASSES.success.border_start}`,
    },
    warning: {
        subtle: FORMATTING_TONE_ROW_SURFACE_CLASSES.warning.subtle,
        tinted: FORMATTING_TONE_ROW_SURFACE_CLASSES.warning.tinted,
        border_start: `${FORMATTING_TONE_BORDER_START_CLASSES.warning} ${FORMATTING_TONE_ROW_SURFACE_CLASSES.warning.border_start}`,
    },
    danger: {
        subtle: FORMATTING_TONE_ROW_SURFACE_CLASSES.danger.subtle,
        tinted: FORMATTING_TONE_ROW_SURFACE_CLASSES.danger.tinted,
        border_start: `${FORMATTING_TONE_BORDER_START_CLASSES.danger} ${FORMATTING_TONE_ROW_SURFACE_CLASSES.danger.border_start}`,
    },
    muted: {
        subtle: FORMATTING_TONE_ROW_SURFACE_CLASSES.muted.subtle,
        tinted: FORMATTING_TONE_ROW_SURFACE_CLASSES.muted.tinted,
        border_start: `${FORMATTING_TONE_BORDER_START_CLASSES.muted} ${FORMATTING_TONE_ROW_SURFACE_CLASSES.muted.border_start}`,
    },
}

/** Formatting cell classes by CuratedPaletteToken and FormattingEmphasis (WCAG-AA >= 4.5:1 light/dark, RTL-safe). */
export const FORMATTING_PALETTE_CELL_CLASSES: Record<
    CuratedPaletteToken,
    Record<FormattingEmphasis, string>
> = {
    emerald: {
        subtle: 'bg-emerald-50/75 text-emerald-900 dark:bg-emerald-950/35 dark:text-emerald-100',
        tinted: 'bg-emerald-100/85 text-emerald-950 dark:bg-emerald-950/60 dark:text-emerald-100',
        border_start:
            'border-s-[3px] border-s-emerald-600 bg-emerald-50/45 text-emerald-950 dark:border-s-emerald-400 dark:bg-emerald-950/25 dark:text-emerald-100',
    },
    sky: {
        subtle: 'bg-sky-50/75 text-sky-900 dark:bg-sky-950/35 dark:text-sky-100',
        tinted: 'bg-sky-100/85 text-sky-950 dark:bg-sky-950/60 dark:text-sky-100',
        border_start:
            'border-s-[3px] border-s-sky-600 bg-sky-50/45 text-sky-950 dark:border-s-sky-400 dark:bg-sky-950/25 dark:text-sky-100',
    },
    amber: {
        subtle: 'bg-amber-50/80 text-amber-950 dark:bg-amber-950/35 dark:text-amber-100',
        tinted: 'bg-amber-100/85 text-amber-950 dark:bg-amber-950/55 dark:text-amber-100',
        border_start:
            'border-s-[3px] border-s-amber-600 bg-amber-50/45 text-amber-950 dark:border-s-amber-400 dark:bg-amber-950/25 dark:text-amber-100',
    },
    rose: {
        subtle: 'bg-rose-50/75 text-rose-900 dark:bg-rose-950/35 dark:text-rose-100',
        tinted: 'bg-rose-100/85 text-rose-950 dark:bg-rose-950/60 dark:text-rose-100',
        border_start:
            'border-s-[3px] border-s-rose-600 bg-rose-50/40 text-rose-950 dark:border-s-rose-400 dark:bg-rose-950/20 dark:text-rose-100',
    },
    indigo: {
        subtle: 'bg-indigo-50/75 text-indigo-900 dark:bg-indigo-950/35 dark:text-indigo-100',
        tinted: 'bg-indigo-100/85 text-indigo-950 dark:bg-indigo-950/60 dark:text-indigo-100',
        border_start:
            'border-s-[3px] border-s-indigo-600 bg-indigo-50/45 text-indigo-950 dark:border-s-indigo-400 dark:bg-indigo-950/25 dark:text-indigo-100',
    },
    violet: {
        subtle: 'bg-violet-50/75 text-violet-900 dark:bg-violet-950/35 dark:text-violet-100',
        tinted: 'bg-violet-100/85 text-violet-950 dark:bg-violet-950/60 dark:text-violet-100',
        border_start:
            'border-s-[3px] border-s-violet-600 bg-violet-50/45 text-violet-950 dark:border-s-violet-400 dark:bg-violet-950/25 dark:text-violet-100',
    },
    teal: {
        subtle: 'bg-teal-50/75 text-teal-900 dark:bg-teal-950/35 dark:text-teal-100',
        tinted: 'bg-teal-100/85 text-teal-950 dark:bg-teal-950/60 dark:text-teal-100',
        border_start:
            'border-s-[3px] border-s-teal-600 bg-teal-50/45 text-teal-950 dark:border-s-teal-400 dark:bg-teal-950/25 dark:text-teal-100',
    },
    slate: {
        subtle: 'bg-slate-100/80 text-slate-900 dark:bg-slate-800/50 dark:text-slate-100',
        tinted: 'bg-slate-200/85 text-slate-950 dark:bg-slate-800/75 dark:text-slate-100',
        border_start:
            'border-s-[3px] border-s-slate-600 bg-slate-100/50 text-slate-950 dark:border-s-slate-400 dark:bg-slate-800/35 dark:text-slate-100',
    },
}

/** Formatting start-accent border classes by CuratedPaletteToken (used on row first visible cell in tables and row cards). */
export const FORMATTING_PALETTE_BORDER_START_CLASSES: Record<CuratedPaletteToken, string> = {
    emerald: 'border-s-[3px] border-s-emerald-600 dark:border-s-emerald-400',
    sky: 'border-s-[3px] border-s-sky-600 dark:border-s-sky-400',
    amber: 'border-s-[3px] border-s-amber-600 dark:border-s-amber-400',
    rose: 'border-s-[3px] border-s-rose-600 dark:border-s-rose-400',
    indigo: 'border-s-[3px] border-s-indigo-600 dark:border-s-indigo-400',
    violet: 'border-s-[3px] border-s-violet-600 dark:border-s-violet-400',
    teal: 'border-s-[3px] border-s-teal-600 dark:border-s-teal-400',
    slate: 'border-s-[3px] border-s-slate-600 dark:border-s-slate-400',
}

/** Formatting row surface classes (background only) by CuratedPaletteToken and FormattingEmphasis, without border-s-*. */
export const FORMATTING_PALETTE_ROW_SURFACE_CLASSES: Record<
    CuratedPaletteToken,
    Record<FormattingEmphasis, string>
> = {
    emerald: {
        subtle: 'bg-emerald-50/55 dark:bg-emerald-950/25',
        tinted: 'bg-emerald-100/75 dark:bg-emerald-950/45',
        border_start: 'bg-emerald-50/40 dark:bg-emerald-950/20',
    },
    sky: {
        subtle: 'bg-sky-50/55 dark:bg-sky-950/25',
        tinted: 'bg-sky-100/75 dark:bg-sky-950/45',
        border_start: 'bg-sky-50/40 dark:bg-sky-950/20',
    },
    amber: {
        subtle: 'bg-amber-50/60 dark:bg-amber-950/25',
        tinted: 'bg-amber-100/75 dark:bg-amber-950/45',
        border_start: 'bg-amber-50/40 dark:bg-amber-950/20',
    },
    rose: {
        subtle: 'bg-rose-50/60 dark:bg-rose-950/25',
        tinted: 'bg-rose-100/75 dark:bg-rose-950/45',
        border_start: 'bg-rose-50/40 dark:bg-rose-950/20',
    },
    indigo: {
        subtle: 'bg-indigo-50/55 dark:bg-indigo-950/25',
        tinted: 'bg-indigo-100/75 dark:bg-indigo-950/45',
        border_start: 'bg-indigo-50/40 dark:bg-indigo-950/20',
    },
    violet: {
        subtle: 'bg-violet-50/55 dark:bg-violet-950/25',
        tinted: 'bg-violet-100/75 dark:bg-violet-950/45',
        border_start: 'bg-violet-50/40 dark:bg-violet-950/20',
    },
    teal: {
        subtle: 'bg-teal-50/55 dark:bg-teal-950/25',
        tinted: 'bg-teal-100/75 dark:bg-teal-950/45',
        border_start: 'bg-teal-50/40 dark:bg-teal-950/20',
    },
    slate: {
        subtle: 'bg-slate-100/60 dark:bg-slate-800/35',
        tinted: 'bg-slate-200/75 dark:bg-slate-800/60',
        border_start: 'bg-slate-100/40 dark:bg-slate-800/25',
    },
}

/** Formatting row classes by CuratedPaletteToken and FormattingEmphasis (WCAG-AA >= 4.5:1 light/dark, RTL-safe). */
export const FORMATTING_PALETTE_ROW_CLASSES: Record<
    CuratedPaletteToken,
    Record<FormattingEmphasis, string>
> = {
    emerald: {
        subtle: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.emerald.subtle,
        tinted: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.emerald.tinted,
        border_start: `${FORMATTING_PALETTE_BORDER_START_CLASSES.emerald} ${FORMATTING_PALETTE_ROW_SURFACE_CLASSES.emerald.border_start}`,
    },
    sky: {
        subtle: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.sky.subtle,
        tinted: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.sky.tinted,
        border_start: `${FORMATTING_PALETTE_BORDER_START_CLASSES.sky} ${FORMATTING_PALETTE_ROW_SURFACE_CLASSES.sky.border_start}`,
    },
    amber: {
        subtle: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.amber.subtle,
        tinted: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.amber.tinted,
        border_start: `${FORMATTING_PALETTE_BORDER_START_CLASSES.amber} ${FORMATTING_PALETTE_ROW_SURFACE_CLASSES.amber.border_start}`,
    },
    rose: {
        subtle: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.rose.subtle,
        tinted: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.rose.tinted,
        border_start: `${FORMATTING_PALETTE_BORDER_START_CLASSES.rose} ${FORMATTING_PALETTE_ROW_SURFACE_CLASSES.rose.border_start}`,
    },
    indigo: {
        subtle: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.indigo.subtle,
        tinted: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.indigo.tinted,
        border_start: `${FORMATTING_PALETTE_BORDER_START_CLASSES.indigo} ${FORMATTING_PALETTE_ROW_SURFACE_CLASSES.indigo.border_start}`,
    },
    violet: {
        subtle: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.violet.subtle,
        tinted: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.violet.tinted,
        border_start: `${FORMATTING_PALETTE_BORDER_START_CLASSES.violet} ${FORMATTING_PALETTE_ROW_SURFACE_CLASSES.violet.border_start}`,
    },
    teal: {
        subtle: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.teal.subtle,
        tinted: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.teal.tinted,
        border_start: `${FORMATTING_PALETTE_BORDER_START_CLASSES.teal} ${FORMATTING_PALETTE_ROW_SURFACE_CLASSES.teal.border_start}`,
    },
    slate: {
        subtle: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.slate.subtle,
        tinted: FORMATTING_PALETTE_ROW_SURFACE_CLASSES.slate.tinted,
        border_start: `${FORMATTING_PALETTE_BORDER_START_CLASSES.slate} ${FORMATTING_PALETTE_ROW_SURFACE_CLASSES.slate.border_start}`,
    },
}

/** Ring-bordered badge classes for CuratedPaletteToken formatting indicators. */
export const FORMATTING_PALETTE_BADGE_CLASSES: Record<CuratedPaletteToken, string> = {
    emerald:
        'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-200 dark:ring-emerald-700/60',
    sky: 'bg-sky-50 text-sky-800 ring-sky-200 dark:bg-sky-950/60 dark:text-sky-200 dark:ring-sky-700/60',
    amber:
        'bg-amber-50 text-amber-800 ring-amber-200 dark:bg-amber-950/60 dark:text-amber-200 dark:ring-amber-700/60',
    rose: 'bg-rose-50 text-rose-800 ring-rose-200 dark:bg-rose-950/60 dark:text-rose-200 dark:ring-rose-700/60',
    indigo:
        'bg-indigo-50 text-indigo-800 ring-indigo-200 dark:bg-indigo-950/60 dark:text-indigo-200 dark:ring-indigo-700/60',
    violet:
        'bg-violet-50 text-violet-800 ring-violet-200 dark:bg-violet-950/60 dark:text-violet-200 dark:ring-violet-700/60',
    teal: 'bg-teal-50 text-teal-800 ring-teal-200 dark:bg-teal-950/60 dark:text-teal-200 dark:ring-teal-700/60',
    slate: 'bg-slate-100 text-slate-800 ring-slate-300/80 dark:bg-slate-800 dark:text-slate-200 dark:ring-slate-600/70',
}

/** Status dot classes for CuratedPaletteToken formatting indicators. */
export const FORMATTING_PALETTE_DOT_CLASSES: Record<CuratedPaletteToken, string> = {
    emerald: 'bg-emerald-500 dark:bg-emerald-400',
    sky: 'bg-sky-500 dark:bg-sky-400',
    amber: 'bg-amber-500 dark:bg-amber-400',
    rose: 'bg-rose-500 dark:bg-rose-400',
    indigo: 'bg-indigo-500 dark:bg-indigo-400',
    violet: 'bg-violet-500 dark:bg-violet-400',
    teal: 'bg-teal-500 dark:bg-teal-400',
    slate: 'bg-slate-500 dark:bg-slate-400',
}

/** Static typography weight classes for conditional formatting. */
export const FORMATTING_WEIGHT_CLASSES: Record<FormattingFontWeight, string> = {
    normal: 'font-normal',
    medium: 'font-medium',
    semibold: 'font-semibold',
    bold: 'font-bold',
}

/** Static text-decoration classes for conditional formatting. */
export const FORMATTING_DECORATION_CLASSES: Record<FormattingTextDecoration, string> = {
    none: '',
    line_through: 'line-through',
    underline: 'underline',
}

export interface FormattingStyleInput {
    tone?: SemanticTone | null | undefined
    palette?: CuratedPaletteToken | null | undefined
    emphasis?: FormattingEmphasis | undefined
    fontWeight?: FormattingFontWeight | null | undefined
    font_weight?: FormattingFontWeight | null | undefined
    textDecoration?: FormattingTextDecoration | null | undefined
    text_decoration?: FormattingTextDecoration | null | undefined
}

export interface ResolveFormattingSurfaceOptions {
    includeBorderStart?: boolean | undefined
    includeBackground?: boolean | undefined
    includeTypography?: boolean | undefined
}

/** Resolves combined static Tailwind classes for a conditional formatting surface (cell or row). */
export function resolveFormattingSurfaceClasses(
    style: FormattingStyleInput,
    target: 'cell' | 'row',
    options: ResolveFormattingSurfaceOptions = {},
): string {
    const {
        includeBorderStart = true,
        includeBackground = true,
        includeTypography = true,
    } = options
    const parts: string[] = []
    const emphasis = style.emphasis ?? 'subtle'

    if (includeBackground) {
        if (style.palette) {
            const map =
                target === 'row'
                    ? includeBorderStart
                        ? FORMATTING_PALETTE_ROW_CLASSES
                        : FORMATTING_PALETTE_ROW_SURFACE_CLASSES
                    : FORMATTING_PALETTE_CELL_CLASSES
            const cls = map[style.palette]?.[emphasis]
            if (cls) {
                parts.push(cls)
            }
        } else if (style.tone) {
            const map =
                target === 'row'
                    ? includeBorderStart
                        ? FORMATTING_TONE_EMPHASIS_ROW_CLASSES
                        : FORMATTING_TONE_ROW_SURFACE_CLASSES
                    : FORMATTING_TONE_EMPHASIS_CELL_CLASSES
            const cls = map[style.tone]?.[emphasis]
            if (cls) {
                parts.push(cls)
            }
        }
    }

    if (includeTypography) {
        const weight = style.fontWeight ?? style.font_weight
        if (weight && FORMATTING_WEIGHT_CLASSES[weight]) {
            parts.push(FORMATTING_WEIGHT_CLASSES[weight])
        }

        const decoration = style.textDecoration ?? style.text_decoration
        if (decoration && FORMATTING_DECORATION_CLASSES[decoration]) {
            parts.push(FORMATTING_DECORATION_CLASSES[decoration])
        }
    }

    return parts.join(' ')
}

/** Resolves the start accent border class for row-scoped `border_start` emphasis. */
export function resolveFormattingRowBorderStartClass(style: {
    tone?: SemanticTone | null | undefined
    palette?: CuratedPaletteToken | null | undefined
    emphasis?: FormattingEmphasis | undefined
}): string {
    if ((style.emphasis ?? 'subtle') !== 'border_start') {
        return ''
    }
    if (style.palette) {
        return FORMATTING_PALETTE_BORDER_START_CLASSES[style.palette] ?? ''
    }
    if (style.tone) {
        return FORMATTING_TONE_BORDER_START_CLASSES[style.tone] ?? ''
    }
    return ''
}

export interface CellFormattingPresentation {
    hasColor: boolean
    fontWeight: FormattingFontWeight | null
    textDecoration: FormattingTextDecoration | null
    contentClasses: string
}

export const EMPTY_CELL_FORMATTING_PRESENTATION: CellFormattingPresentation = {
    hasColor: false,
    fontWeight: null,
    textDecoration: null,
    contentClasses: '',
}

/** Resolves cell content propagation attributes and typography classes from row + cell formatting. */
export function resolveCellFormattingPresentation(
    rowFmt: FormattingStyleInput | null,
    cellFmt: FormattingStyleInput | null,
    phpCellTone?: SemanticTone | null | undefined,
): CellFormattingPresentation {
    if (rowFmt === null && cellFmt === null && (!phpCellTone || phpCellTone === 'neutral')) {
        return EMPTY_CELL_FORMATTING_PRESENTATION
    }

    const hasCellFmtColor =
        cellFmt !== null &&
        ((cellFmt.palette !== null && cellFmt.palette !== undefined) ||
            (cellFmt.tone !== null && cellFmt.tone !== undefined))
    const hasPhpCellColor = Boolean(phpCellTone && phpCellTone !== 'neutral')
    const hasRowMutedColor = !hasCellFmtColor && !hasPhpCellColor && rowFmt?.tone === 'muted'
    const hasColor = hasCellFmtColor || hasPhpCellColor || hasRowMutedColor

    const fontWeight = cellFmt?.fontWeight ?? cellFmt?.font_weight ?? rowFmt?.fontWeight ?? rowFmt?.font_weight ?? null
    const rawDecoration =
        cellFmt?.textDecoration ??
        cellFmt?.text_decoration ??
        rowFmt?.textDecoration ??
        rowFmt?.text_decoration ??
        null
    const textDecoration = rawDecoration && rawDecoration !== 'none' ? rawDecoration : null

    if (!hasRowMutedColor && fontWeight === null && textDecoration === null) {
        if (!hasColor) {
            return EMPTY_CELL_FORMATTING_PRESENTATION
        }
        return {
            hasColor: true,
            fontWeight: null,
            textDecoration: null,
            contentClasses: '',
        }
    }

    const parts: string[] = []
    if (hasRowMutedColor) {
        parts.push(
            (rowFmt?.emphasis ?? 'subtle') === 'tinted'
                ? 'text-slate-800 dark:text-slate-200'
                : 'text-slate-700 dark:text-slate-300',
        )
    }
    if (fontWeight && FORMATTING_WEIGHT_CLASSES[fontWeight]) {
        parts.push(FORMATTING_WEIGHT_CLASSES[fontWeight])
    }
    if (textDecoration && FORMATTING_DECORATION_CLASSES[textDecoration]) {
        parts.push(FORMATTING_DECORATION_CLASSES[textDecoration])
    }

    return {
        hasColor,
        fontWeight,
        textDecoration,
        contentClasses: parts.join(' '),
    }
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
