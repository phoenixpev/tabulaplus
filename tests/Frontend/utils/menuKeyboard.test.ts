// @vitest-environment node
import { describe, expect, it, vi } from 'vitest'
import type { GroupActionSchema } from '../../../resources/js/types/schema'
import {
    computeRovingIndex,
    getFocusableMenuItems,
    handleMenuKeydown,
    handleMenuTriggerKeydown,
    isEllipsisGroup,
} from '../../../resources/js/utils/menuKeyboard'

function makeGroupAction(overrides: Partial<GroupActionSchema> = {}): GroupActionSchema {
    return {
        key: 'more',
        label: 'More',
        type: 'group',
        icon: null,
        confirm: null,
        variant: 'secondary',
        fields: [],
        actions: [],
        ...overrides,
    }
}

describe('utils/menuKeyboard', () => {
    it('detects ellipsis group triggers consistently', () => {
        expect(isEllipsisGroup(makeGroupAction({ trigger_style: 'ellipsis', icon_only: false }))).toBe(true)
        expect(isEllipsisGroup(makeGroupAction({ trigger_style: 'button', icon_only: true }))).toBe(true)
        expect(isEllipsisGroup(makeGroupAction({ trigger_style: 'button', icon_only: false }))).toBe(false)
        expect(isEllipsisGroup(makeGroupAction())).toBe(false)
    })

    it('computes roving indices with vertical, horizontal, RTL, Home, and End navigation', () => {
        expect(computeRovingIndex('ArrowDown', 0, 3)).toBe(1)
        expect(computeRovingIndex('ArrowDown', 2, 3)).toBe(0)
        expect(computeRovingIndex('ArrowUp', 0, 3)).toBe(2)
        expect(computeRovingIndex('Home', 1, 4)).toBe(0)
        expect(computeRovingIndex('End', 1, 4)).toBe(3)
        expect(computeRovingIndex('Enter', 1, 4)).toBeNull()
        expect(computeRovingIndex('ArrowDown', 0, 0)).toBeNull()

        expect(
            computeRovingIndex('ArrowRight', 0, 3, { orientation: 'horizontal', rtl: false }),
        ).toBe(1)
        expect(
            computeRovingIndex('ArrowLeft', 0, 3, { orientation: 'horizontal', rtl: false }),
        ).toBe(2)
        expect(
            computeRovingIndex('ArrowLeft', 0, 3, { orientation: 'horizontal', rtl: true }),
        ).toBe(1)
        expect(
            computeRovingIndex('ArrowRight', 0, 3, { orientation: 'horizontal', rtl: true }),
        ).toBe(2)
    })

    it('queries focusable items from a container and drives handleMenuKeydown cleanly', () => {
        const focusedCounts = [0, 0, 0]
        const items = [0, 1, 2].map((idx) => ({
            focus: () => {
                focusedCounts[idx] = (focusedCounts[idx] ?? 0) + 1
            },
            hasAttribute: () => false,
            getAttribute: () => null,
        })) as unknown as HTMLElement[]

        const triggerFocus = vi.fn()
        const triggerEl = { focus: triggerFocus } as unknown as HTMLElement
        const container = {
            parentElement: {
                querySelector: () => triggerEl,
            },
            querySelectorAll: () => items,
        } as unknown as HTMLElement

        expect(getFocusableMenuItems(container)).toHaveLength(3)

        const closeMenu = vi.fn()
        const arrowEvent = {
            key: 'ArrowDown',
            target: items[0],
            currentTarget: container,
            preventDefault: vi.fn(),
            stopPropagation: vi.fn(),
        } as unknown as KeyboardEvent

        handleMenuKeydown(arrowEvent, {
            closeMenu,
            container,
            fallbackIndex: 0,
            stopPropagationOnNav: true,
        })
        expect(arrowEvent.preventDefault).toHaveBeenCalledTimes(1)
        expect(arrowEvent.stopPropagation).toHaveBeenCalledTimes(1)
        expect(focusedCounts[1]).toBe(1)

        const escEvent = {
            key: 'Escape',
            target: items[1],
            currentTarget: container,
            preventDefault: vi.fn(),
            stopPropagation: vi.fn(),
        } as unknown as KeyboardEvent

        handleMenuKeydown(escEvent, { closeMenu, container })
        expect(closeMenu).toHaveBeenCalledTimes(1)
        expect(triggerFocus).toHaveBeenCalledTimes(1)

        const tabEvent = {
            key: 'Tab',
            target: items[1],
            currentTarget: container,
            preventDefault: vi.fn(),
            stopPropagation: vi.fn(),
        } as unknown as KeyboardEvent
        handleMenuKeydown(tabEvent, { closeMenu, container })
        expect(closeMenu).toHaveBeenCalledTimes(2)
        expect(tabEvent.preventDefault).not.toHaveBeenCalled()
    })

    it('handles trigger keydown via resolveMenu + waitForRender when menu lives outside parentElement', async () => {
        let isOpen = false
        let lastFocused = -1
        const items = [0, 1].map((idx) => ({
            focus: () => {
                lastFocused = idx
            },
            hasAttribute: () => false,
            getAttribute: () => null,
        })) as unknown as HTMLElement[]

        const customListbox = {
            querySelectorAll: () => items,
        } as unknown as HTMLElement

        const triggerEl = {
            parentElement: { querySelector: () => null },
        } as unknown as HTMLElement

        const openArrowUp = {
            key: 'ArrowUp',
            currentTarget: triggerEl,
            preventDefault: vi.fn(),
            stopPropagation: vi.fn(),
        } as unknown as KeyboardEvent

        await handleMenuTriggerKeydown(openArrowUp, {
            isOpen,
            open: () => {
                isOpen = true
            },
            close: () => {
                isOpen = false
            },
            waitForRender: async () => {},
            resolveMenu: () => (isOpen ? customListbox : null),
            stopPropagationOnNav: true,
        })

        expect(isOpen).toBe(true)
        expect(lastFocused).toBe(1)
        expect(openArrowUp.stopPropagation).toHaveBeenCalledTimes(1)

        const escClose = {
            key: 'Escape',
            currentTarget: triggerEl,
            preventDefault: vi.fn(),
            stopPropagation: vi.fn(),
        } as unknown as KeyboardEvent
        await handleMenuTriggerKeydown(escClose, {
            isOpen,
            open: () => {
                isOpen = true
            },
            close: () => {
                isOpen = false
            },
        })
        expect(isOpen).toBe(false)
    })
})
