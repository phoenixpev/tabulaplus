<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3'
import { computed } from 'vue'

const page = usePage()

const appName = computed(() => {
    const raw = page.props.appName
    return typeof raw === 'string' && raw.trim() !== '' ? raw : 'Orders Directory'
})
</script>

<template>
    <div class="min-h-screen bg-slate-50 text-slate-900">
        <a
            href="#main-content"
            class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-md focus:bg-indigo-600 focus:px-3.5 focus:py-2 focus:text-sm focus:font-medium focus:text-white focus:shadow-lg"
        >
            Skip to main content
        </a>

        <header class="border-b border-slate-200 bg-white">
            <div class="mx-auto flex max-w-7xl items-center justify-between gap-4 px-4 py-3.5 sm:px-6 lg:px-8">
                <Link
                    href="/"
                    class="inline-flex items-center gap-2.5 rounded-md text-sm font-semibold text-slate-900 transition-colors hover:text-indigo-700"
                >
                    <span
                        class="inline-flex size-8 items-center justify-center rounded-lg bg-indigo-600 text-white shadow-xs"
                        aria-hidden="true"
                    >
                        <svg
                            viewBox="0 0 20 20"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.75"
                            class="size-4"
                        >
                            <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                d="M3.75 5.25h12.5M3.75 10h12.5M3.75 14.75h8.5"
                            />
                        </svg>
                    </span>
                    <span>{{ appName }}</span>
                </Link>

                <span class="text-xs font-medium text-slate-500">
                    Order operations ledger
                </span>
            </div>
        </header>

        <main id="main-content" class="mx-auto w-full max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
            <slot />
        </main>
    </div>
</template>
