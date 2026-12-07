<script setup lang="ts">
import { markRaw, provide, shallowReactive, watch } from 'vue'
import {
    TABULA_INJECTION_KEY,
    useTabulaContext,
    type DataTableUiClasses,
    type TableIconName,
    type TabulaContext,
    type TabulaFormatters,
    type TabulaIconEntry,
    type TabulaTranslator,
} from '@tabula'

const props = defineProps<{
    icons?: Partial<Record<TableIconName, TabulaIconEntry>> | undefined
    formatters?: TabulaFormatters | undefined
    themes?: Record<string, DataTableUiClasses> | undefined
    t?: TabulaTranslator | undefined
}>()

const parent = useTabulaContext()

function mergeIcons(
    overrides: Partial<Record<TableIconName, TabulaIconEntry>> | undefined,
): Partial<Record<TableIconName, TabulaIconEntry>> {
    const merged: Partial<Record<TableIconName, TabulaIconEntry>> = { ...parent.icons }
    if (!overrides) {
        return merged
    }

    for (const [name, entry] of Object.entries(overrides)) {
        if (entry) {
            merged[name as TableIconName] = markRaw(entry)
        }
    }

    return merged
}

const scopedContext = shallowReactive<TabulaContext>({
    transport: parent.transport,
    httpClient: parent.httpClient,
    icons: mergeIcons(props.icons),
    formatters: { ...parent.formatters, ...(props.formatters ?? {}) },
    components: parent.components,
    views: parent.views,
    themes: { ...parent.themes, ...(props.themes ?? {}) },
    mapAdapter: parent.mapAdapter,
    echo: parent.echo,
    t: props.t ?? parent.t,
})

watch(
    () => [props.icons, props.formatters, props.themes, props.t] as const,
    ([nextIcons, nextFormatters, nextThemes, nextT]) => {
        scopedContext.icons = mergeIcons(nextIcons)
        scopedContext.formatters = { ...parent.formatters, ...(nextFormatters ?? {}) }
        scopedContext.themes = { ...parent.themes, ...(nextThemes ?? {}) }
        scopedContext.t = nextT ?? parent.t
    },
)

provide(TABULA_INJECTION_KEY, scopedContext)
</script>

<template>
    <slot />
</template>
