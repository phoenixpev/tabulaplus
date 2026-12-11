<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3'
import {
    computed,
    onBeforeUnmount,
    onMounted,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue'
import InstallPackageModal from '@/components/InstallPackageModal.vue'
import { DEFAULT_DEMO_NAV, DEMO_NAV_GROUPS, DEMO_PERSONA_OPTIONS } from '@/types/demo'
import type {
    DemoNavGroupKey,
    DemoNavItem,
    DemoPersona,
    DemoPersonaRole,
    DemoSharedPageProps,
} from '@/types/demo'

const PERSONA_BADGE_CLASSES: Record<DemoPersonaRole, { container: string; dot: string }> = {
    admin: {
        container: 'bg-indigo-50 text-indigo-800 ring-indigo-200/80',
        dot: 'bg-indigo-600',
    },
    manager: {
        container: 'bg-emerald-50 text-emerald-800 ring-emerald-200/80',
        dot: 'bg-emerald-600',
    },
    viewer: {
        container: 'bg-sky-50 text-sky-800 ring-sky-200/80',
        dot: 'bg-sky-600',
    },
    guest: {
        container: 'bg-slate-100 text-slate-700 ring-slate-200',
        dot: 'bg-slate-500',
    },
}

const VALID_PERSONA_ROLES = new Set<DemoPersonaRole>(['admin', 'manager', 'viewer', 'guest'])

const page = usePage<DemoSharedPageProps>()

const mobileMenuOpen = shallowRef(false)
const installModalOpen = shallowRef(false)
const switchingPersona = shallowRef<DemoPersonaRole | null>(null)
const menuToggleButton = useTemplateRef<HTMLButtonElement>('menuToggleButton')
const installPackageButton = useTemplateRef<HTMLButtonElement>('installPackageButton')

const isSwitchingPersona = computed(() => switchingPersona.value !== null)

const appName = computed(() => {
    const raw = page.props?.appName
    return typeof raw === 'string' && raw.trim() !== '' ? raw : 'Tabula Showcase'
})

const currentPath = computed(() => {
    const rawUrl = typeof page.url === 'string' ? page.url : '/'
    const pathOnly = rawUrl.split('?')[0]?.split('#')[0] ?? '/'
    const normalized = pathOnly.replace(/\/+$/, '')

    return normalized === '' ? '/' : normalized
})

const activePersona = computed<DemoPersona>(() => {
    const raw = page.props?.demoPersona
    if (typeof raw !== 'object' || raw === null) {
        return {
            role: 'guest',
            name: 'Guest Visitor',
            email: null,
        }
    }

    const candidate = raw as Partial<DemoPersona>
    const role: DemoPersonaRole = isDemoPersonaRole(candidate.role) ? candidate.role : 'guest'
    const fallbackName =
        role === 'guest'
            ? 'Guest Visitor'
            : `${role.charAt(0).toUpperCase()}${role.slice(1)} User`

    return {
        role,
        name:
            typeof candidate.name === 'string' && candidate.name.trim() !== ''
                ? candidate.name
                : fallbackName,
        email:
            typeof candidate.email === 'string' && candidate.email.trim() !== ''
                ? candidate.email
                : null,
    }
})

const activePersonaRoleLabel = computed(
    () =>
        DEMO_PERSONA_OPTIONS.find((option) => option.role === activePersona.value.role)?.label ??
        'Guest',
)

const activePersonaBadgeStyle = computed(() => PERSONA_BADGE_CLASSES[activePersona.value.role])

const VALID_NAV_GROUPS = new Set<DemoNavGroupKey>(DEMO_NAV_GROUPS.map((group) => group.key))

const navItems = computed<DemoNavItem[]>(() => {
    const rawNav = page.props?.demoNav
    if (!Array.isArray(rawNav) || rawNav.length === 0) {
        return DEFAULT_DEMO_NAV
    }

    const normalized = rawNav
        .map(normalizeNavItem)
        .filter((item): item is DemoNavItem => item !== null)

    return normalized.length > 0 ? normalized : DEFAULT_DEMO_NAV
})

const groupedNav = computed(() =>
    DEMO_NAV_GROUPS.map((group) => ({
        ...group,
        items: navItems.value.filter((item) => item.group === group.key),
    })),
)

const activeGroupKey = computed<DemoNavGroupKey>(() => {
    const activeItem = navItems.value.find((item) => isNavItemActive(item))
    return activeItem?.group ?? 'core'
})

const expandedGroupKeys = shallowRef<Set<DemoNavGroupKey>>(new Set([activeGroupKey.value]))

watch(activeGroupKey, (nextKey) => {
    if (!expandedGroupKeys.value.has(nextKey)) {
        expandedGroupKeys.value = new Set([...expandedGroupKeys.value, nextKey])
    }
})

function isGroupExpanded(key: DemoNavGroupKey): boolean {
    return expandedGroupKeys.value.has(key)
}

function toggleGroup(key: DemoNavGroupKey): void {
    const next = new Set(expandedGroupKeys.value)
    if (next.has(key)) {
        next.delete(key)
    } else {
        next.add(key)
    }
    expandedGroupKeys.value = next
}

const sidebarClasses = computed(() => [
    'fixed inset-y-0 left-0 z-40 flex w-72 max-w-[85vw] flex-col border-r border-slate-200 bg-white transition-transform duration-200 ease-out lg:sticky lg:top-0 lg:z-auto lg:h-screen lg:w-72 lg:shrink-0 lg:translate-x-0',
    mobileMenuOpen.value
        ? 'translate-x-0 visible shadow-xl lg:shadow-none'
        : '-translate-x-full invisible lg:visible',
])

function isDemoPersonaRole(value: unknown): value is DemoPersonaRole {
    return typeof value === 'string' && VALID_PERSONA_ROLES.has(value as DemoPersonaRole)
}

function isDemoNavGroupKey(value: unknown): value is DemoNavGroupKey {
    return typeof value === 'string' && VALID_NAV_GROUPS.has(value as DemoNavGroupKey)
}

function normalizeNavItem(raw: unknown): DemoNavItem | null {
    if (typeof raw !== 'object' || raw === null) {
        return null
    }

    const candidate = raw as Partial<DemoNavItem>
    if (
        typeof candidate.key !== 'string' ||
        typeof candidate.label !== 'string' ||
        typeof candidate.href !== 'string'
    ) {
        return null
    }

    const fallbackGroup =
        DEFAULT_DEMO_NAV.find((entry) => entry.key === candidate.key)?.group ?? 'core'

    return {
        key: candidate.key,
        group: isDemoNavGroupKey(candidate.group) ? candidate.group : fallbackGroup,
        label: candidate.label,
        href: candidate.href,
        description: typeof candidate.description === 'string' ? candidate.description : '',
        active: candidate.active === true,
    }
}

function isNavItemActive(item: DemoNavItem): boolean {
    if (item.active) {
        return true
    }

    if (item.key === 'details' && currentPath.value.startsWith('/demo/teams/')) {
        return true
    }

    const normalizedHref = item.href.replace(/\/+$/, '') || '/'
    return (
        currentPath.value === normalizedHref ||
        currentPath.value.startsWith(`${normalizedHref}/`)
    )
}

function formatGroupPageCount(count: number): string {
    return `${count} ${count === 1 ? 'page' : 'pages'}`
}

function getNavItemClasses(active: boolean): string {
    const base =
        'group flex min-h-8 items-center gap-2 rounded-md border px-2.5 py-1.5 text-[13px] transition-colors focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-indigo-600'

    if (active) {
        return `${base} border-indigo-200 bg-indigo-50/90 font-semibold text-indigo-950 shadow-2xs ring-1 ring-indigo-200/70`
    }

    return `${base} border-transparent bg-transparent font-medium text-slate-700 hover:border-slate-200 hover:bg-slate-50 hover:text-slate-950`
}

function getPersonaButtonClasses(role: DemoPersonaRole): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors disabled:cursor-wait disabled:opacity-60'

    if (activePersona.value.role === role) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }

    return `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}

function toggleMobileMenu(): void {
    mobileMenuOpen.value = !mobileMenuOpen.value
}

function closeMobileMenu(restoreFocus = false): void {
    if (!mobileMenuOpen.value) {
        return
    }

    mobileMenuOpen.value = false
    if (restoreFocus) {
        menuToggleButton.value?.focus()
    }
}

function openInstallModal(): void {
    if (
        typeof document !== 'undefined' &&
        installPackageButton.value?.isConnected &&
        document.activeElement !== installPackageButton.value
    ) {
        installPackageButton.value.focus()
    }

    installModalOpen.value = true
}

function closeInstallModal(): void {
    if (!installModalOpen.value) {
        return
    }

    installModalOpen.value = false
}

function handleWindowKeydown(event: KeyboardEvent): void {
    if (event.key !== 'Escape' || event.defaultPrevented) {
        return
    }

    if (installModalOpen.value) {
        closeInstallModal()
        return
    }

    if (mobileMenuOpen.value) {
        closeMobileMenu(true)
    }
}

function switchPersona(persona: DemoPersonaRole): void {
    if (isSwitchingPersona.value) {
        return
    }

    switchingPersona.value = persona
    router.post(
        '/demo/persona',
        { persona },
        {
            preserveScroll: true,
            onFinish: () => {
                switchingPersona.value = null
            },
        },
    )
}

onMounted(() => {
    window.addEventListener('keydown', handleWindowKeydown)
})

onBeforeUnmount(() => {
    window.removeEventListener('keydown', handleWindowKeydown)
})
</script>

<template>
    <div class="min-h-screen bg-slate-50 text-slate-900 lg:flex">
        <a
            href="#demo-main-content"
            class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-md focus:bg-indigo-600 focus:px-3.5 focus:py-2 focus:text-sm focus:font-medium focus:text-white focus:shadow-lg"
        >
            Skip to main content
        </a>

        <div
            v-if="mobileMenuOpen"
            data-testid="demo-sidebar-backdrop"
            class="fixed inset-0 z-30 bg-slate-900/40 backdrop-blur-xs lg:hidden"
            aria-hidden="true"
            @click="closeMobileMenu()"
        />

        <aside
            id="demo-sidebar"
            :class="sidebarClasses"
        >
            <div class="flex items-center justify-between gap-3 border-b border-slate-200 px-4 py-4">
                <Link
                    href="/demo/orders"
                    class="inline-flex min-w-0 items-center gap-2.5 rounded-md text-sm font-semibold text-slate-900 transition-colors hover:text-indigo-700"
                    @click="closeMobileMenu()"
                >
                    <span
                        class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg bg-indigo-600 text-white shadow-xs"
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
                    <span class="min-w-0 truncate">
                        <span class="block truncate text-sm font-semibold text-slate-900">
                            {{ appName }}
                        </span>
                        <span class="block truncate text-xs font-normal text-slate-600">
                            Tabula showcase suite
                        </span>
                    </span>
                </Link>

                <button
                    type="button"
                    aria-label="Close showcase navigation"
                    class="inline-flex min-h-9 min-w-9 shrink-0 items-center justify-center rounded-md border border-slate-200 bg-white text-slate-600 transition-colors hover:bg-slate-50 hover:text-slate-900 lg:hidden"
                    @click="closeMobileMenu(true)"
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

            <nav aria-label="Showcase navigation" class="flex-1 space-y-3 overflow-y-auto px-3 py-3">
                <div
                    v-for="group in groupedNav"
                    :key="group.key"
                    class="border-b border-slate-100 pb-2.5 last:border-b-0 last:pb-0"
                >
                    <button
                        :id="`demo-nav-group-toggle-${group.key}`"
                        type="button"
                        :aria-expanded="isGroupExpanded(group.key)"
                        :aria-controls="`demo-nav-group-${group.key}`"
                        :data-testid="`demo-nav-group-toggle-${group.key}`"
                        class="flex min-h-8 w-full items-center justify-between gap-2 rounded-md px-2 py-1.5 text-left text-[11px] font-semibold uppercase tracking-wider text-slate-600 transition-colors hover:bg-slate-50 hover:text-slate-900 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-indigo-600"
                        @click="toggleGroup(group.key)"
                    >
                        <span class="truncate">{{ group.label }}</span>
                        <span class="flex shrink-0 items-center gap-1.5">
                            <span
                                :data-testid="`demo-nav-group-count-${group.key}`"
                                class="font-mono text-[10px] font-normal text-slate-600"
                                aria-hidden="true"
                            >
                                {{ group.items.length }}
                            </span>
                            <span class="sr-only">
                                ({{ formatGroupPageCount(group.items.length) }})
                            </span>
                            <svg
                                viewBox="0 0 20 20"
                                fill="currentColor"
                                class="size-3.5 text-slate-500 transition-transform duration-150"
                                :class="{ 'rotate-180': isGroupExpanded(group.key) }"
                                aria-hidden="true"
                            >
                                <path
                                    fill-rule="evenodd"
                                    d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z"
                                    clip-rule="evenodd"
                                />
                            </svg>
                        </span>
                    </button>

                    <ul
                        v-show="isGroupExpanded(group.key)"
                        :id="`demo-nav-group-${group.key}`"
                        :data-testid="`demo-nav-group-${group.key}`"
                        :aria-labelledby="`demo-nav-group-toggle-${group.key}`"
                        class="mt-1 space-y-0.5"
                    >
                        <li v-for="item in group.items" :key="item.key">
                            <Link
                                :href="item.href"
                                :title="item.description || item.label"
                                :aria-current="isNavItemActive(item) ? 'page' : undefined"
                                :class="getNavItemClasses(isNavItemActive(item))"
                                @click="closeMobileMenu()"
                            >
                                <span
                                    v-if="isNavItemActive(item)"
                                    class="size-1.5 shrink-0 rounded-full bg-indigo-600"
                                    aria-hidden="true"
                                />
                                <span class="truncate">{{ item.label }}</span>
                            </Link>
                        </li>
                    </ul>
                </div>
            </nav>

            <div class="border-t border-slate-200 px-3 py-3">
                <Link
                    href="/orders"
                    class="flex min-h-9 items-center justify-between rounded-lg px-3 py-2 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-100 hover:text-slate-900"
                    @click="closeMobileMenu()"
                >
                    <span class="inline-flex items-center gap-2">
                        <svg
                            viewBox="0 0 20 20"
                            fill="currentColor"
                            class="size-4 text-slate-500"
                            aria-hidden="true"
                        >
                            <path
                                fill-rule="evenodd"
                                d="M17 10a.75.75 0 0 1-.75.75H5.612l4.158 3.96a.75.75 0 1 1-1.04 1.08l-5.5-5.25a.75.75 0 0 1 0-1.08l5.5-5.25a.75.75 0 1 1 1.04 1.08L5.612 9.25H16.25A.75.75 0 0 1 17 10Z"
                                clip-rule="evenodd"
                            />
                        </svg>
                        <span>Orders Directory</span>
                    </span>
                    <span class="font-mono text-xs text-slate-500">/orders</span>
                </Link>
            </div>
        </aside>

        <div class="flex min-w-0 flex-1 flex-col">
            <header
                class="sticky top-0 z-20 border-b border-slate-200 bg-white/95 backdrop-blur-xs"
            >
                <div
                    class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-6 lg:px-8"
                >
                    <div class="flex min-w-0 items-center gap-3">
                        <button
                            ref="menuToggleButton"
                            type="button"
                            :aria-expanded="mobileMenuOpen"
                            aria-controls="demo-sidebar"
                            :aria-label="
                                mobileMenuOpen
                                    ? 'Close showcase navigation'
                                    : 'Open showcase navigation'
                            "
                            class="inline-flex min-h-9 min-w-9 shrink-0 items-center justify-center rounded-md border border-slate-300 bg-white text-slate-700 shadow-2xs transition-colors hover:bg-slate-50 hover:text-slate-900 lg:hidden"
                            @click="toggleMobileMenu"
                        >
                            <svg
                                viewBox="0 0 20 20"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.75"
                                class="size-4"
                                aria-hidden="true"
                            >
                                <path
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    d="M3.75 5.75h12.5M3.75 10h12.5M3.75 14.25h12.5"
                                />
                            </svg>
                        </button>

                        <div
                            data-testid="active-persona-summary"
                            class="flex min-w-0 flex-wrap items-center gap-x-2.5 gap-y-1"
                        >
                            <span
                                class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset"
                                :class="activePersonaBadgeStyle.container"
                            >
                                <span
                                    class="size-1.5 rounded-full"
                                    :class="activePersonaBadgeStyle.dot"
                                    aria-hidden="true"
                                />
                                <span>{{ activePersonaRoleLabel }}</span>
                            </span>

                            <span class="truncate text-sm font-medium text-slate-900">
                                {{ activePersona.name }}
                            </span>

                            <span
                                v-if="activePersona.email"
                                class="hidden truncate text-xs text-slate-600 sm:inline"
                            >
                                {{ activePersona.email }}
                            </span>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 sm:gap-3">
                        <button
                            ref="installPackageButton"
                            type="button"
                            data-testid="install-package-button"
                            :aria-expanded="installModalOpen"
                            aria-haspopup="dialog"
                            :aria-controls="installModalOpen ? 'install-package-dialog' : undefined"
                            class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-700 shadow-2xs transition-colors hover:border-indigo-300 hover:bg-indigo-100 hover:text-indigo-900 focus-visible:outline-2 focus-visible:outline-indigo-600"
                            @click="openInstallModal"
                        >
                            <svg
                                viewBox="0 0 20 20"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.75"
                                class="size-3.5 shrink-0"
                                aria-hidden="true"
                            >
                                <path
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    d="M6.75 7.5 4.25 10l2.5 2.5m6.5-5L15.75 10l-2.5 2.5M11.25 5.5l-2.5 9"
                                />
                            </svg>
                            <span>Install Package</span>
                        </button>

                        <span class="hidden text-xs font-medium text-slate-600 md:inline">
                            Persona
                        </span>
                        <div
                            role="group"
                            aria-label="Demo persona switcher"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                        >
                            <button
                                v-for="option in DEMO_PERSONA_OPTIONS"
                                :key="option.role"
                                type="button"
                                :data-persona-role="option.role"
                                :aria-pressed="activePersona.role === option.role"
                                :disabled="isSwitchingPersona"
                                :class="getPersonaButtonClasses(option.role)"
                                @click="switchPersona(option.role)"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                    </div>
                </div>
            </header>

            <main
                id="demo-main-content"
                tabindex="-1"
                class="flex-1 px-4 py-6 focus:outline-none sm:px-6 lg:px-8"
            >
                <div class="mx-auto w-full max-w-7xl">
                    <slot />
                </div>
            </main>
        </div>

        <InstallPackageModal :open="installModalOpen" @close="closeInstallModal" />
    </div>
</template>
