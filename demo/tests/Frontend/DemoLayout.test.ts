import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import type { PropType } from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import { DEFAULT_DEMO_NAV, DEMO_NAV_GROUPS } from '@/types/demo'
import type { DemoNavItem, DemoPersonaRole, DemoSharedPageProps } from '@/types/demo'

interface PersonaPostOptions {
    preserveScroll?: boolean
    onFinish?: () => void
}

type PersonaPostMock = (
    url: string,
    data: { persona: DemoPersonaRole },
    options?: PersonaPostOptions,
) => void

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/',
        props: {
            appName: 'Tabula Showcase',
        } as DemoSharedPageProps,
    },
    post: vi.fn<PersonaPostMock>(),
}))

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        name: 'InertiaLinkStub',
        props: {
            href: {
                type: [String, Object] as PropType<string | { url: string }>,
                required: true,
            },
        },
        setup(props, { slots, attrs }) {
            return () =>
                h(
                    'a',
                    {
                        ...attrs,
                        href: typeof props.href === 'string' ? props.href : props.href.url,
                    },
                    slots.default?.(),
                )
        },
    }),
    usePage: () => inertiaMocks.page,
    router: {
        post: inertiaMocks.post,
    },
}))

function cloneNav(overrides: Partial<Record<string, Partial<DemoNavItem>>> = {}): DemoNavItem[] {
    return DEFAULT_DEMO_NAV.map((item) => ({
        ...item,
        ...(overrides[item.key] ?? {}),
    }))
}

function mountDemoLayout(options: { attachTo?: HTMLElement; slotHtml?: string } = {}) {
    return mount(DemoLayout, {
        ...(options.attachTo ? { attachTo: options.attachTo } : {}),
        slots: {
            default: options.slotHtml ?? '<div data-testid="page-slot">Showcase content</div>',
        },
    })
}

describe('DemoLayout.vue', () => {
    beforeEach(() => {
        inertiaMocks.page.url = '/'
        inertiaMocks.page.props = {
            appName: 'Tabula Showcase',
        }
        inertiaMocks.post.mockReset()
        inertiaMocks.post.mockImplementation((_url, _data, options) => {
            options?.onFinish?.()
        })
    })

    afterEach(() => {
        document.body.innerHTML = ''
    })

    it('renders all 7 collapsible topical groups with 43 compact 1-line showcase links, brand link /demo/orders, and Orders Directory link /orders', async () => {
        const wrapper = mountDemoLayout({ attachTo: document.body })

        try {
            const nav = wrapper.get('nav[aria-label="Showcase navigation"]')
            for (const group of DEMO_NAV_GROUPS) {
                const toggle = nav.get(`[data-testid="demo-nav-group-toggle-${group.key}"]`)
                expect(toggle.text()).toContain(group.label)
                expect(nav.find(`[data-testid="demo-nav-group-${group.key}"]`).exists()).toBe(true)
            }

            const items = nav.findAll('li')
            expect(items).toHaveLength(43)

            for (const expected of DEFAULT_DEMO_NAV) {
                expect(nav.text()).toContain(expected.label)
            }

            const liveLinks = nav.findAll('a')
            expect(liveLinks).toHaveLength(43)
            const hrefs = liveLinks.map((link) => link.attributes('href'))
            expect(hrefs).toEqual(DEFAULT_DEMO_NAV.map((item) => item.href))
            expect(hrefs).toContain('/demo/paginated-pages')
            expect(hrefs).toContain('/demo/extending')
            expect(hrefs).toContain('/demo/relationships')
            expect(hrefs).toContain('/demo/security')
            expect(hrefs).toContain('/demo/saved-views')
            expect(hrefs).toContain('/demo/details')
            expect(hrefs).toContain('/demo/querying')
            expect(hrefs).toContain('/demo/inline-editing')
            expect(hrefs).toContain('/demo/bulk-workflows')
            expect(hrefs).toContain('/demo/batch-editing')
            expect(hrefs).toContain('/demo/import-export')
            expect(hrefs).toContain('/demo/theming')
            expect(hrefs).toContain('/demo/plugin-customization')
            expect(hrefs).toContain('/demo/ejecting')
            expect(hrefs).toContain('/demo/realtime-and-hooks')
            expect(hrefs).toContain('/demo/extensions')
            expect(hrefs).toContain('/demo/public-embed')
            expect(hrefs).toContain('/demo/scheduled-exports')
            expect(hrefs).toContain('/demo/cli-reference')
            expect(hrefs).toContain('/demo/governance')
            expect(hrefs).toContain('/demo/approvals')
            expect(hrefs).toContain('/demo/audit')
            expect(hrefs).toContain('/demo/collaboration')
            expect(hrefs).toContain('/demo/automation')
            expect(hrefs).toContain('/demo/dynamic-schema')
            expect(hrefs).toContain('/demo/analytics')
            expect(hrefs).toContain('/demo/ai-assistant')
            expect(hrefs).toContain('/demo/ai-observability')
            expect(hrefs).toContain('/demo/stress-test')
            expect(hrefs).toContain('/demo/scale/wide-matrix')
            expect(hrefs).toContain('/demo/scale/chaos-lab')
            expect(hrefs).toContain('/demo/scale/virtualized')

            for (const link of liveLinks) {
                expect(link.text()).not.toContain('Live')
                expect(link.text()).not.toContain('Upcoming')
            }

            // Clicking a group toggle expands and collapses its <ul v-show> list
            const scaleToggle = nav.get('[data-testid="demo-nav-group-toggle-scale"]')
            const scaleList = nav.get('[data-testid="demo-nav-group-scale"]')
            expect(scaleToggle.attributes('aria-expanded')).toBe('false')
            expect(scaleList.isVisible()).toBe(false)
            await scaleToggle.trigger('click')
            expect(scaleToggle.attributes('aria-expanded')).toBe('true')
            expect(scaleList.isVisible()).toBe(true)

            expect(nav.findAll('[aria-disabled="true"]')).toHaveLength(0)

            const brandLink = wrapper.find('a[href="/demo/orders"]')
            expect(brandLink.exists()).toBe(true)

            const backLink = wrapper
                .findAll('a[href="/orders"]')
                .find((el) => el.text().includes('Orders Directory'))
            expect(backLink).toBeDefined()
            expect(backLink?.text()).toContain('/orders')
            expect(wrapper.get('#demo-main-content').text()).toContain('Showcase content')
        } finally {
            wrapper.unmount()
        }
    })

    it('highlights active route via item.active or page.url with aria-current="page" and auto-expands active group', () => {
        inertiaMocks.page.url = '/'
        inertiaMocks.page.props = {
            appName: 'Tabula Showcase',
            demoNav: cloneNav({
                orders: { active: true },
            }),
        }

        const activeByPropWrapper = mountDemoLayout()
        try {
            const currentEls = activeByPropWrapper.findAll('[aria-current="page"]')
            expect(currentEls).toHaveLength(1)
            expect(currentEls[0].text()).toContain('Core Orders')
            expect(
                activeByPropWrapper
                    .get('[data-testid="demo-nav-group-toggle-core"]')
                    .attributes('aria-expanded'),
            ).toBe('true')
        } finally {
            activeByPropWrapper.unmount()
        }

        inertiaMocks.page.url = '/demo/saved-views?snapshot=01JTEST123'
        inertiaMocks.page.props = {
            appName: 'Tabula Showcase',
            demoNav: cloneNav(),
        }

        const activeByUrlWrapper = mountDemoLayout()
        try {
            const currentEls = activeByUrlWrapper.findAll('[aria-current="page"]')
            expect(currentEls).toHaveLength(1)
            expect(currentEls[0].text()).toContain('Saved Views & Snapshots')
            expect(
                activeByUrlWrapper
                    .get('[data-testid="demo-nav-group-toggle-cells-views"]')
                    .attributes('aria-expanded'),
            ).toBe('true')
        } finally {
            activeByUrlWrapper.unmount()
        }

        inertiaMocks.page.url = '/demo/orders/42'
        inertiaMocks.page.props = {
            appName: 'Tabula Showcase',
            demoNav: cloneNav({
                orders: { label: 'Core Orders & Pagination' },
            }),
        }

        const nestedRouteWrapper = mountDemoLayout()
        try {
            const currentEls = nestedRouteWrapper.findAll('[aria-current="page"]')
            expect(currentEls).toHaveLength(1)
            expect(currentEls[0].attributes('href')).toBe('/demo/orders')
        } finally {
            nestedRouteWrapper.unmount()
        }

        inertiaMocks.page.url = '/demo/teams/north-america/orders'
        inertiaMocks.page.props = {
            appName: 'Tabula Showcase',
            demoNav: cloneNav(),
        }

        const teamScopedRouteWrapper = mountDemoLayout()
        try {
            const currentEls = teamScopedRouteWrapper.findAll('[aria-current="page"]')
            expect(currentEls).toHaveLength(1)
            expect(currentEls[0].attributes('href')).toBe('/demo/details')
            expect(
                teamScopedRouteWrapper
                    .get('[data-testid="demo-nav-group-toggle-core"]')
                    .attributes('aria-expanded'),
            ).toBe('true')
        } finally {
            teamScopedRouteWrapper.unmount()
        }

        inertiaMocks.page.url = '/demo/ai-assistant'
        inertiaMocks.page.props = {
            appName: 'Tabula Showcase',
            demoNav: cloneNav(),
        }

        const aiRouteWrapper = mountDemoLayout()
        try {
            const currentEls = aiRouteWrapper.findAll('[aria-current="page"]')
            expect(currentEls).toHaveLength(1)
            expect(currentEls[0].attributes('href')).toBe('/demo/ai-assistant')
            expect(currentEls[0].text()).toContain('AI Assistant')
            expect(
                aiRouteWrapper
                    .get('[data-testid="demo-nav-group-toggle-automation-ai"]')
                    .attributes('aria-expanded'),
            ).toBe('true')
        } finally {
            aiRouteWrapper.unmount()
        }

        inertiaMocks.page.url = '/demo/governance'
        inertiaMocks.page.props = {
            appName: 'Tabula Showcase',
            demoNav: cloneNav(),
        }

        const governanceRouteWrapper = mountDemoLayout()
        try {
            const currentEls = governanceRouteWrapper.findAll('[aria-current="page"]')
            expect(currentEls).toHaveLength(1)
            expect(currentEls[0].attributes('href')).toBe('/demo/governance')
            expect(currentEls[0].text()).toContain('Export Governance & Dry-Run')
            expect(
                governanceRouteWrapper
                    .get('[data-testid="demo-nav-group-toggle-enterprise-gov"]')
                    .attributes('aria-expanded'),
            ).toBe('true')
        } finally {
            governanceRouteWrapper.unmount()
        }
    })

    it('renders Inertia Link for all 43 showcase routes and normalizes items missing explicit group metadata', () => {
        inertiaMocks.page.url = '/demo/orders'
        inertiaMocks.page.props = {
            appName: 'Tabula Showcase',
            demoNav: cloneNav({
                orders: { active: true },
                components: { active: false },
            }),
        }

        const wrapper = mountDemoLayout()

        try {
            const nav = wrapper.get('nav[aria-label="Showcase navigation"]')
            const ordersLink = nav.find('a[href="/demo/orders"]')
            const componentsLink = nav.find('a[href="/demo/components"]')

            expect(ordersLink.exists()).toBe(true)
            expect(ordersLink.attributes('aria-current')).toBe('page')
            expect(componentsLink.exists()).toBe(true)
            expect(componentsLink.attributes('aria-current')).toBeUndefined()
            expect(nav.findAll('a')).toHaveLength(43)
            expect(nav.findAll('[aria-disabled="true"]')).toHaveLength(0)
        } finally {
            wrapper.unmount()
        }
    })

    it('renders active persona summary and posts to /demo/persona when switching personas', async () => {
        inertiaMocks.page.props = {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'admin',
                name: 'Admin User',
                email: 'admin@tabula.test',
            },
        }

        const wrapper = mountDemoLayout()

        try {
            const summary = wrapper.get('[data-testid="active-persona-summary"]')
            expect(summary.text()).toContain('Admin')
            expect(summary.text()).toContain('Admin User')
            expect(summary.text()).toContain('admin@tabula.test')

            const switcher = wrapper.get('[role="group"][aria-label="Demo persona switcher"]')
            expect(switcher.get('button[data-persona-role="admin"]').attributes('aria-pressed')).toBe('true')
            expect(switcher.get('button[data-persona-role="manager"]').attributes('aria-pressed')).toBe('false')
            expect(switcher.get('button[data-persona-role="viewer"]').attributes('aria-pressed')).toBe('false')
            expect(switcher.get('button[data-persona-role="guest"]').attributes('aria-pressed')).toBe('false')

            const roles: DemoPersonaRole[] = ['admin', 'manager', 'viewer', 'guest']
            for (const role of roles) {
                const button = switcher.get(`button[data-persona-role="${role}"]`)
                await button.trigger('click')

                expect(inertiaMocks.post).toHaveBeenCalledWith(
                    '/demo/persona',
                    { persona: role },
                    expect.objectContaining({
                        preserveScroll: true,
                    }),
                )
            }

            expect(inertiaMocks.post).toHaveBeenCalledTimes(4)
        } finally {
            wrapper.unmount()
        }
    })

    it('defaults to Guest Visitor and disables persona buttons while a switch request is in flight', async () => {
        let pendingFinish: (() => void) | undefined
        inertiaMocks.post.mockImplementation((_url, _data, options) => {
            pendingFinish = options?.onFinish
        })

        const wrapper = mountDemoLayout()

        try {
            const summary = wrapper.get('[data-testid="active-persona-summary"]')
            expect(summary.text()).toContain('Guest')
            expect(summary.text()).toContain('Guest Visitor')

            const switcher = wrapper.get('[role="group"][aria-label="Demo persona switcher"]')
            expect(switcher.get('button[data-persona-role="guest"]').attributes('aria-pressed')).toBe('true')

            await switcher.get('button[data-persona-role="manager"]').trigger('click')
            expect(inertiaMocks.post).toHaveBeenCalledTimes(1)

            for (const button of switcher.findAll('button')) {
                expect(button.attributes('disabled')).toBeDefined()
            }

            await switcher.get('button[data-persona-role="viewer"]').trigger('click')
            expect(inertiaMocks.post).toHaveBeenCalledTimes(1)

            pendingFinish?.()
            await wrapper.vm.$nextTick()

            for (const button of switcher.findAll('button')) {
                expect(button.attributes('disabled')).toBeUndefined()
            }
        } finally {
            wrapper.unmount()
        }
    })

    it('toggles mobile navigation drawer and restores focus on Escape', async () => {
        const wrapper = mountDemoLayout({ attachTo: document.body })

        try {
            const toggleButton = wrapper.get('button[aria-controls="demo-sidebar"]')
            expect(toggleButton.attributes('aria-expanded')).toBe('false')
            expect(wrapper.find('[data-testid="demo-sidebar-backdrop"]').exists()).toBe(false)

            await toggleButton.trigger('click')
            expect(toggleButton.attributes('aria-expanded')).toBe('true')
            expect(wrapper.find('[data-testid="demo-sidebar-backdrop"]').exists()).toBe(true)

            window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
            await wrapper.vm.$nextTick()

            expect(toggleButton.attributes('aria-expanded')).toBe('false')
            expect(wrapper.find('[data-testid="demo-sidebar-backdrop"]').exists()).toBe(false)
            expect(document.activeElement).toBe(toggleButton.element)
        } finally {
            wrapper.unmount()
        }
    })

    it('opens Install Package modal with Codeberg snippets, transport toggle, copy feedback, focus trap, and Escape close', async () => {
        const originalClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard')
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })
        vi.useFakeTimers()

        const wrapper = mountDemoLayout({ attachTo: document.body })

        try {
            const trigger = wrapper.get('[data-testid="install-package-button"]')
            expect(trigger.text()).toContain('Install Package')
            expect(trigger.attributes('aria-haspopup')).toBe('dialog')
            expect(trigger.attributes('aria-expanded')).toBe('false')
            expect(trigger.attributes('aria-controls')).toBeUndefined()
            expect(wrapper.find('[role="dialog"]').exists()).toBe(false)

            await trigger.trigger('click')
            await flushPromises()
            await nextTick()

            expect(trigger.attributes('aria-expanded')).toBe('true')
            expect(trigger.attributes('aria-controls')).toBe('install-package-dialog')

            const dialog = wrapper.get('#install-package-dialog[role="dialog"][aria-modal="true"]')
            expect(dialog.attributes('aria-labelledby')).toBe('install-package-title')

            const dialogText = dialog.text()
            expect(dialogText).toContain('https://codeberg.org/Resurgencebird/tabulaplus.git')
            expect(dialogText).toContain('ssh://git@codeberg.org/Resurgencebird/tabulaplus.git')
            expect(dialogText).toContain('resurgencebird/tabulaplus')
            expect(dialogText).toContain('dev-master')
            expect(dialogText).toContain('composer require resurgencebird/tabulaplus:dev-master')
            expect(dialogText).toContain('npm install vue @inertiajs/vue3 @tanstack/vue-table')
            expect(dialogText).toContain('npm install @tanstack/vue-query')
            expect(dialogText).toContain('inertia()')
            expect(dialogText).toContain('./vendor/resurgencebird/tabulaplus/resources/js/vite-plugin.mjs')
            expect(dialogText).toContain('"skipLibCheck": true')
            expect(dialogText).toContain('"types": ["vite/client"]')
            expect(dialogText).toContain('@tabula')
            expect(dialogText).toContain('@tabula/*')
            expect(dialogText).toContain('env.d.ts')
            expect(dialogText).toContain('tabula.css')
            expect(dialogText).toContain('php artisan tabula:install')

            for (const id of ['composer', 'npm', 'vite', 'tsconfig', 'css', 'artisan']) {
                expect(dialog.find(`[data-testid="install-snippet-${id}"]`).exists()).toBe(true)
            }

            // Focus trap moves focus inside dialog and cycles Tab / Shift+Tab
            expect(dialog.element.contains(document.activeElement)).toBe(true)
            const focusableButtons = dialog.findAll('button:not([disabled])')
            const firstButton = focusableButtons[0]!.element as HTMLElement
            const lastButton = focusableButtons[focusableButtons.length - 1]!.element as HTMLElement
            expect(document.activeElement).toBe(firstButton)

            document.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true }),
            )
            expect(document.activeElement).toBe(lastButton)

            document.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true }),
            )
            expect(document.activeElement).toBe(firstButton)

            // Toggle composer transport between HTTPS and SSH
            const sshBtn = dialog.get('[data-testid="composer-transport-ssh"]')
            const httpsBtn = dialog.get('[data-testid="composer-transport-https"]')
            const composerCard = dialog.get('[data-testid="install-snippet-composer"]')

            expect(httpsBtn.attributes('aria-pressed')).toBe('true')
            expect(sshBtn.attributes('aria-pressed')).toBe('false')
            expect(composerCard.get('pre').text()).toContain(
                'https://codeberg.org/Resurgencebird/tabulaplus.git',
            )

            await sshBtn.trigger('click')
            expect(sshBtn.attributes('aria-pressed')).toBe('true')
            expect(httpsBtn.attributes('aria-pressed')).toBe('false')
            expect(composerCard.get('pre').text()).toContain(
                'ssh://git@codeberg.org/Resurgencebird/tabulaplus.git',
            )
            expect(composerCard.text()).toContain(
                'https://codeberg.org/Resurgencebird/tabulaplus.git',
            )

            await httpsBtn.trigger('click')
            expect(composerCard.get('pre').text()).toContain(
                'https://codeberg.org/Resurgencebird/tabulaplus.git',
            )

            // One-click Copy copies snippet and resets after timer
            const copyComposerBtn = dialog.get('[data-testid="copy-snippet-composer"]')
            expect(copyComposerBtn.text()).toBe('Copy')

            await copyComposerBtn.trigger('click')
            await flushPromises()

            expect(writeText).toHaveBeenCalledTimes(1)
            expect(writeText).toHaveBeenCalledWith(
                expect.stringContaining('https://codeberg.org/Resurgencebird/tabulaplus.git'),
            )
            expect(writeText).toHaveBeenCalledWith(
                expect.stringContaining('composer require resurgencebird/tabulaplus:dev-master'),
            )
            expect(copyComposerBtn.text()).toBe('Copied')

            vi.advanceTimersByTime(1800)
            await nextTick()
            expect(copyComposerBtn.text()).toBe('Copy')

            // Window Escape closes dialog and restores focus to trigger button
            window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
            await wrapper.vm.$nextTick()

            expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
            expect(trigger.attributes('aria-expanded')).toBe('false')
            expect(trigger.attributes('aria-controls')).toBeUndefined()
            expect(document.activeElement).toBe(trigger.element)
        } finally {
            vi.useRealTimers()
            if (originalClipboard) {
                Object.defineProperty(navigator, 'clipboard', originalClipboard)
            } else {
                Reflect.deleteProperty(navigator, 'clipboard')
            }
            wrapper.unmount()
        }
    })

    it('closes Install Package modal on backdrop click or document Escape without closing mobile drawer behind it', async () => {
        const originalClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard')
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: undefined,
        })

        const wrapper = mountDemoLayout({ attachTo: document.body })

        try {
            const mobileToggle = wrapper.get('button[aria-controls="demo-sidebar"]')
            const installTrigger = wrapper.get('[data-testid="install-package-button"]')

            await mobileToggle.trigger('click')
            expect(wrapper.find('[data-testid="demo-sidebar-backdrop"]').exists()).toBe(true)

            await installTrigger.trigger('click')
            await flushPromises()
            await nextTick()
            expect(wrapper.find('#install-package-dialog').exists()).toBe(true)

            // Document-level Escape handled by useDialogFocusTrap closes modal without dismissing sidebar
            document.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
            )
            await wrapper.vm.$nextTick()

            expect(wrapper.find('#install-package-dialog').exists()).toBe(false)
            expect(wrapper.find('[data-testid="demo-sidebar-backdrop"]').exists()).toBe(true)
            expect(document.activeElement).toBe(installTrigger.element)

            // Re-open, verify missing navigator.clipboard no-ops cleanly, and close via backdrop click
            await installTrigger.trigger('click')
            await flushPromises()
            await nextTick()

            const copyArtisanBtn = wrapper.get('[data-testid="copy-snippet-artisan"]')
            await copyArtisanBtn.trigger('click')
            await flushPromises()
            expect(copyArtisanBtn.text()).toBe('Copy')

            await wrapper.get('[data-testid="install-package-backdrop"]').trigger('click')
            await wrapper.vm.$nextTick()

            expect(wrapper.find('#install-package-dialog').exists()).toBe(false)
            expect(installTrigger.attributes('aria-expanded')).toBe('false')
            expect(document.activeElement).toBe(installTrigger.element)
        } finally {
            if (originalClipboard) {
                Object.defineProperty(navigator, 'clipboard', originalClipboard)
            } else {
                Reflect.deleteProperty(navigator, 'clipboard')
            }
            wrapper.unmount()
        }
    })
})
