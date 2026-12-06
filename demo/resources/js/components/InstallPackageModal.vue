<script setup lang="ts">
import { useDialogFocusTrap } from '@tabula/composables/useDialogFocusTrap'
import { computed, onScopeDispose, shallowRef, useTemplateRef } from 'vue'

type ComposerTransport = 'https' | 'ssh'

interface InstallSnippet {
    id: string
    step: string
    title: string
    filename: string
    description: string
    code: string
    helperText?: string
}

const CODEBERG_HTTPS_URL = 'https://codeberg.org/Resurgencebird/tabulaplus.git'
const CODEBERG_SSH_URL = 'ssh://git@codeberg.org/Resurgencebird/tabulaplus.git'

const props = defineProps<{
    open: boolean
}>()

const emit = defineEmits<{
    close: []
}>()

const dialogRef = useTemplateRef<HTMLElement>('dialogEl')
const composerTransport = shallowRef<ComposerTransport>('https')
const copiedId = shallowRef<string | null>(null)
const copyAnnouncement = shallowRef('')

let copyTimer: ReturnType<typeof setTimeout> | undefined

onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
        copyTimer = undefined
    }
})

useDialogFocusTrap(
    () => props.open,
    dialogRef,
    () => emit('close'),
)

const activeRepoUrl = computed(() =>
    composerTransport.value === 'https' ? CODEBERG_HTTPS_URL : CODEBERG_SSH_URL,
)

const alternateRepoLabel = computed(() =>
    composerTransport.value === 'https'
        ? `SSH alternative: ${CODEBERG_SSH_URL}`
        : `HTTPS alternative: ${CODEBERG_HTTPS_URL}`,
)

const snippets = computed<readonly InstallSnippet[]>(() => [
    {
        id: 'composer',
        step: 'Step 1',
        title: 'Composer VCS Repository',
        filename: 'composer.json',
        description:
            'Pull resurgencebird/tabulaplus (branch master) directly from Codeberg. The explicit "dev-master" constraint works cleanly with "minimum-stability": "stable".',
        helperText: alternateRepoLabel.value,
        code: `{
    "repositories": [
        {
            "type": "vcs",
            "url": "${activeRepoUrl.value}"
        }
    ],
    "require": {
        "resurgencebird/tabulaplus": "dev-master"
    }
}

# or via CLI:
composer require resurgencebird/tabulaplus:dev-master`,
    },
    {
        id: 'npm',
        step: 'Step 2',
        title: 'Install Frontend Peer Dependencies',
        filename: 'npm install',
        description:
            'Install Vue 3, Inertia, and TanStack Table, plus TanStack Query if you use the query transport.',
        code: `npm install vue @inertiajs/vue3 @tanstack/vue-table
npm install @tanstack/vue-query`,
    },
    {
        id: 'vite',
        step: 'Step 3',
        title: 'Register Vite Plugin',
        filename: 'vite.config.ts',
        description:
            'Resolves @tabula aliases, ejected component overrides, and virtual:tabula-env automatically.',
        code: `import inertia from '@inertiajs/vite'
import tailwindcss from '@tailwindcss/vite'
import vue from '@vitejs/plugin-vue'
import laravel from 'laravel-vite-plugin'
import { defineConfig } from 'vite'
import tabula from './vendor/resurgencebird/tabulaplus/resources/js/vite-plugin.mjs'

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts'],
            refresh: true,
        }),
        vue(),
        inertia(),
        tailwindcss(),
        tabula(),
    ],
})`,
    },
    {
        id: 'tsconfig',
        step: 'Step 4',
        title: 'Configure TypeScript Paths',
        filename: 'tsconfig.json',
        description:
            'Enable strict TypeScript resolution for @tabula imports and virtual:tabula-env declarations.',
        code: `{
    "compilerOptions": {
        "types": ["vite/client"],
        "skipLibCheck": true,
        "paths": {
            "@tabula": ["./vendor/resurgencebird/tabulaplus/resources/js/index.ts"],
            "@tabula/*": ["./vendor/resurgencebird/tabulaplus/resources/js/*"]
        }
    },
    "include": [
        "resources/js/**/*.ts",
        "resources/js/**/*.vue",
        "./vendor/resurgencebird/tabulaplus/resources/js/env.d.ts"
    ]
}`,
    },
    {
        id: 'css',
        step: 'Step 5',
        title: 'Import Tabula Stylesheet',
        filename: 'resources/css/app.css',
        description:
            'Load Tailwind CSS v4 theme tokens and default Tabula table styling.',
        code: `@import "tailwindcss";
@import "../../vendor/resurgencebird/tabulaplus/resources/css/tabula.css";`,
    },
    {
        id: 'artisan',
        step: 'Step 6',
        title: 'Publish Config & Run Installer',
        filename: 'php artisan tabula:install',
        description:
            'Publishes config/tabula.php and optionally scaffolds migrations & frontend wiring (supports --patch, --transport, and --preferences).',
        code: 'php artisan tabula:install',
    },
])

function getTransportButtonClasses(protocol: ComposerTransport): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-indigo-600'

    if (composerTransport.value === protocol) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }

    return `${base} text-slate-700 hover:bg-white hover:text-slate-950`
}

async function copySnippet(snippet: InstallSnippet): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }

    try {
        await navigator.clipboard.writeText(snippet.code)
        copiedId.value = snippet.id
        copyAnnouncement.value = `Copied ${snippet.filename} snippet`
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copiedId.value = null
            copyAnnouncement.value = ''
            copyTimer = undefined
        }, 1800)
    } catch {
        // Ignore clipboard denial gracefully.
    }
}
</script>

<template>
    <div
        v-if="open"
        data-testid="install-package-backdrop"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4 backdrop-blur-xs"
        @click.self="emit('close')"
    >
        <div
            id="install-package-dialog"
            ref="dialogEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="install-package-title"
            tabindex="-1"
            class="flex max-h-[90vh] w-full max-w-3xl flex-col overflow-hidden rounded-xl border border-slate-200 bg-white text-slate-900 shadow-2xl focus:outline-none"
        >
            <div class="flex items-start justify-between gap-4 border-b border-slate-200 px-6 py-4">
                <div>
                    <p class="font-mono text-xs font-medium text-indigo-700">
                        resurgencebird/tabulaplus · dev-master
                    </p>
                    <h2
                        id="install-package-title"
                        class="mt-0.5 text-lg font-semibold text-slate-900"
                    >
                        Install resurgencebird/tabulaplus from Codeberg
                    </h2>
                    <p class="mt-1 text-sm text-slate-600">
                        Wire Composer directly to the Codeberg VCS repository and configure Vite,
                        TypeScript, Tailwind CSS v4, and the Laravel installer.
                    </p>
                </div>

                <button
                    type="button"
                    aria-label="Close install package guide"
                    class="inline-flex min-h-9 min-w-9 shrink-0 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-600 transition-colors hover:bg-slate-100 hover:text-slate-900 focus-visible:outline-2 focus-visible:outline-indigo-600"
                    @click="emit('close')"
                >
                    <svg
                        viewBox="0 0 20 20"
                        fill="currentColor"
                        class="size-4"
                        aria-hidden="true"
                    >
                        <path
                            d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z"
                        />
                    </svg>
                </button>
            </div>

            <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
                <span class="sr-only" role="status" aria-live="polite">
                    {{ copyAnnouncement }}
                </span>

                <section
                    v-for="snippet in snippets"
                    :key="snippet.id"
                    :data-testid="`install-snippet-${snippet.id}`"
                    class="rounded-lg border border-slate-200 bg-slate-50/70 p-4"
                >
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span
                                    class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-700 ring-1 ring-inset ring-indigo-200"
                                >
                                    {{ snippet.step }}
                                </span>
                                <h3 class="text-sm font-semibold text-slate-900">
                                    {{ snippet.title }}
                                </h3>
                                <code
                                    class="rounded bg-slate-200/80 px-1.5 py-0.5 font-mono text-xs text-slate-800"
                                >
                                    {{ snippet.filename }}
                                </code>
                            </div>
                            <p class="mt-1.5 text-xs leading-relaxed text-slate-600">
                                {{ snippet.description }}
                            </p>
                            <p
                                v-if="snippet.helperText"
                                class="mt-1 font-mono text-[11px] text-slate-600"
                            >
                                {{ snippet.helperText }}
                            </p>
                        </div>

                        <div class="flex shrink-0 items-center gap-2">
                            <div
                                v-if="snippet.id === 'composer'"
                                role="group"
                                aria-label="Codeberg repository transport"
                                class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100 p-0.5"
                            >
                                <button
                                    type="button"
                                    data-testid="composer-transport-https"
                                    :aria-pressed="composerTransport === 'https'"
                                    :class="getTransportButtonClasses('https')"
                                    @click="composerTransport = 'https'"
                                >
                                    HTTPS
                                </button>
                                <button
                                    type="button"
                                    data-testid="composer-transport-ssh"
                                    :aria-pressed="composerTransport === 'ssh'"
                                    :class="getTransportButtonClasses('ssh')"
                                    @click="composerTransport = 'ssh'"
                                >
                                    SSH
                                </button>
                            </div>

                            <button
                                type="button"
                                :data-testid="`copy-snippet-${snippet.id}`"
                                :aria-label="
                                    copiedId === snippet.id
                                        ? `Copied ${snippet.filename}`
                                        : `Copy ${snippet.filename}`
                                "
                                class="inline-flex min-h-8 items-center rounded-md border px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-indigo-600"
                                :class="
                                    copiedId === snippet.id
                                        ? 'border-emerald-300 bg-emerald-50 text-emerald-800'
                                        : 'border-slate-300 bg-white text-slate-800 hover:bg-slate-100 hover:text-slate-950'
                                "
                                @click="copySnippet(snippet)"
                            >
                                {{ copiedId === snippet.id ? 'Copied' : 'Copy' }}
                            </button>
                        </div>
                    </div>

                    <pre
                        class="mt-3 overflow-x-auto rounded-lg border border-slate-800 bg-slate-950 p-3.5 font-mono text-xs leading-relaxed text-slate-100"
                    ><code>{{ snippet.code }}</code></pre>
                </section>
            </div>

            <div class="flex items-center justify-end border-t border-slate-200 bg-slate-50 px-6 py-3">
                <button
                    type="button"
                    data-testid="install-package-close"
                    class="inline-flex min-h-9 items-center rounded-lg border border-slate-300 bg-white px-4 py-1.5 text-xs font-semibold text-slate-800 shadow-2xs transition-colors hover:bg-slate-100 hover:text-slate-950 focus-visible:outline-2 focus-visible:outline-indigo-600"
                    @click="emit('close')"
                >
                    Close
                </button>
            </div>
        </div>
    </div>
</template>
