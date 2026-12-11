import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import type { PropType } from 'vue'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import { DEFAULT_DEMO_NAV, DEMO_NAV_GROUPS } from '@/types/demo'
import type { DemoSharedPageProps } from '@/types/demo'

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/demo/orders',
        props: {
            appName: 'Tabula Showcase',
        } as DemoSharedPageProps,
    },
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
        post: vi.fn(),
    },
}))

function readSource(relativePath: string): string {
    return readFileSync(resolve(process.cwd(), relativePath), 'utf8')
}

describe('DemoLayout sidebar group toggles (WCAG 2.2)', () => {
    beforeEach(() => {
        inertiaMocks.page.url = '/demo/orders'
        inertiaMocks.page.props = { appName: 'Tabula Showcase' }
    })

    afterEach(() => {
        document.body.innerHTML = ''
    })

    it('exposes item counts as "N pages" in the accessible name instead of a bare number, and wires aria-controls/labelledby', () => {
        const wrapper = mount(DemoLayout, {
            attachTo: document.body,
            slots: { default: '<div>content</div>' },
        })

        try {
            const nav = wrapper.get('nav[aria-label="Showcase navigation"]')
            for (const group of DEMO_NAV_GROUPS) {
                const expectedCount = DEFAULT_DEMO_NAV.filter((item) => item.group === group.key).length
                const toggle = nav.get(`[data-testid="demo-nav-group-toggle-${group.key}"]`)
                const list = nav.get(`[data-testid="demo-nav-group-${group.key}"]`)

                expect(toggle.element.tagName).toBe('BUTTON')
                expect(toggle.attributes('type')).toBe('button')
                expect(toggle.attributes('id')).toBe(`demo-nav-group-toggle-${group.key}`)
                expect(toggle.attributes('aria-controls')).toBe(list.attributes('id'))
                expect(list.attributes('aria-labelledby')).toBe(toggle.attributes('id'))
                expect(list.findAll('li')).toHaveLength(expectedCount)

                // Visible numeric badge is hidden from AT; a visually-hidden phrase replaces it.
                const badge = toggle.get(`[data-testid="demo-nav-group-count-${group.key}"]`)
                expect(badge.attributes('aria-hidden')).toBe('true')
                expect(badge.text()).toBe(String(expectedCount))
                expect(badge.classes()).not.toContain('text-slate-400')

                const srOnly = toggle.get('.sr-only')
                const noun = expectedCount === 1 ? 'page' : 'pages'
                expect(srOnly.text()).toBe(`(${expectedCount} ${noun})`)

                // Visible focus indicator on the toggle.
                expect(toggle.classes()).toContain('focus-visible:outline-2')

                // No interactive descendants inside the toggle button.
                expect(toggle.findAll('button, a, input, select, textarea')).toHaveLength(0)
            }

            // Active group (core for /demo/orders) is auto-expanded; others start collapsed.
            expect(
                nav.get('[data-testid="demo-nav-group-toggle-core"]').attributes('aria-expanded'),
            ).toBe('true')
            expect(
                nav.get('[data-testid="demo-nav-group-toggle-scale"]').attributes('aria-expanded'),
            ).toBe('false')

            // Group wrappers are plain containers, not unnamed <section> regions.
            expect(nav.findAll('section')).toHaveLength(0)
        } finally {
            wrapper.unmount()
        }
    })

    it('gives every sidebar nav link a visible focus indicator', () => {
        const wrapper = mount(DemoLayout, {
            attachTo: document.body,
            slots: { default: '<div>content</div>' },
        })

        try {
            const links = wrapper.get('nav[aria-label="Showcase navigation"]').findAll('a')
            expect(links).toHaveLength(DEFAULT_DEMO_NAV.length)
            for (const link of links) {
                expect(link.classes()).toContain('focus-visible:outline-2')
            }
        } finally {
            wrapper.unmount()
        }
    })
})

describe('Unpaginated.vue render purity', () => {
    it('does not invoke side-effecting handlers or DOM scans from template interpolation', () => {
        const source = readSource('resources/js/Pages/Demo/Unpaginated.vue')
        const template = source.slice(source.indexOf('<template>'))

        expect(template).not.toContain('handleTableSlotUpdate')
        expect(template).not.toMatch(/\{\{\s*formatNumber\(/)
        expect(template).not.toContain('querySelectorAll')
        expect(template).toContain('<StressTableBridge')

        // The DOM node scan only runs from lifecycle/event code, never at setup time.
        const script = source.slice(0, source.indexOf('</script>'))
        expect(script).not.toMatch(/shallowRef<number>\(\s*typeof document/)
        expect(script).not.toContain('new Intl.NumberFormat(\'en-US\').format')
    })
})

describe('Live regions never wrap interactive controls', () => {
    it('keeps the StressTest unseeded banner out of role="status" and announces copy feedback separately', () => {
        const source = readSource('resources/js/Pages/Demo/StressTest.vue')
        const bannerStart = source.indexOf('data-testid="stress-unseeded-banner"')
        const bannerTagStart = source.lastIndexOf('<section', bannerStart)
        const bannerOpenTag = source.slice(bannerTagStart, source.indexOf('>', bannerStart) + 1)

        expect(bannerStart).toBeGreaterThan(-1)
        expect(bannerOpenTag).not.toContain('role="status"')
        expect(bannerOpenTag).not.toContain('aria-live')
        expect(source).toContain('data-testid="copy-seed-command-status"')
    })

    it('uses the global Window augmentation instead of unsafe casts in Scale/Virtualized.vue', () => {
        const source = readSource('resources/js/Pages/Demo/Scale/Virtualized.vue')
        expect(source).not.toContain('as unknown as')
        expect(source).toContain('window.__tabulaVirtualTable = table')
        expect(readSource('resources/js/types/window.d.ts')).toContain('__tabulaVirtualTable?: unknown')
    })
})

describe('Table-first layout on audited pages', () => {
    const cases: Array<{ file: string; secondaryMarker: string }> = [
        { file: 'resources/js/Pages/Demo/Prefill.vue', secondaryMarker: 'data-testid="prefill-status-strip"' },
        { file: 'resources/js/Pages/Demo/Planning.vue', secondaryMarker: 'FEAT-05 · TreeGrid Highlights' },
        { file: 'resources/js/Pages/Demo/Scale/WideMatrix.vue', secondaryMarker: '<StressTelemetryHud' },
    ]

    for (const { file, secondaryMarker } of cases) {
        it(`renders <DataTable> before secondary telemetry in ${file}`, () => {
            const template = readSource(file)
            const templateBody = template.slice(template.indexOf('<template>'))
            const tableIndex = templateBody.indexOf('<DataTable')
            const secondaryIndex = templateBody.indexOf(secondaryMarker)

            expect(tableIndex).toBeGreaterThan(-1)
            expect(secondaryIndex).toBeGreaterThan(tableIndex)
        })
    }
})
