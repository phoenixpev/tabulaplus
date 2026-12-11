<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { onScopeDispose, shallowRef } from 'vue'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'

defineOptions({
    layout: DemoLayout,
})

const props = defineProps<{
    embedUrl: string
}>()

const copiedUrl = shallowRef(false)
let copyTimer: ReturnType<typeof setTimeout> | undefined
onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
        copyTimer = undefined
    }
})

async function copyEmbedUrl(): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }
    try {
        await navigator.clipboard.writeText(props.embedUrl)
        copiedUrl.value = true
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copiedUrl.value = false
            copyTimer = undefined
        }, 1800)
    } catch {
        // Ignore gracefully.
    }
}
</script>

<template>
    <Head title="Signed Public Embed — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Signed Public Embed
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Tamper-proof HMAC-signed embed URL powered by <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">EmbedController</code> and strict CSP frame-ancestors policy.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.publicEmbed" />

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <code
                data-testid="signed-embed-url"
                class="min-w-0 flex-1 truncate rounded bg-slate-50 px-2.5 py-1.5 font-mono text-xs text-slate-800"
            >
                {{ props.embedUrl }}
            </code>

            <div class="flex items-center gap-2">
                <button
                    type="button"
                    data-testid="copy-embed-url"
                    class="inline-flex min-h-8 items-center rounded-md border border-slate-300 bg-white px-3 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                    @click="copyEmbedUrl"
                >
                    {{ copiedUrl ? 'Copied' : 'Copy URL' }}
                </button>
                <a
                    :href="props.embedUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    data-testid="open-embed-new-tab"
                    class="inline-flex min-h-8 items-center rounded-md border border-indigo-200 bg-indigo-50 px-3 py-1 text-xs font-semibold text-indigo-900 hover:bg-indigo-100"
                >
                    Open Embed
                </a>
            </div>
        </div>

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
            <iframe
                :src="props.embedUrl"
                title="Tabula signed public embed preview"
                class="h-[460px] w-full border-0"
            />
        </div>
    </section>
</template>
