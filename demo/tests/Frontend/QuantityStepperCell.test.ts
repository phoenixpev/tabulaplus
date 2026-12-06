import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import type { ComponentInteractionResponse } from '@tabula'
import { createColumnSchema, createTableRow } from '@tabula/testing'
import QuantityStepperCell from '@/components/tabula/QuantityStepperCell.vue'
import type { QuantityStepperComponentProps } from '@/components/tabula/QuantityStepperCell.vue'

type InvokeMock = (
    interaction: string,
    payload?: Record<string, unknown>,
) => Promise<ComponentInteractionResponse<Record<string, unknown>>>

function mountStepper(overrides: {
    value?: number | string | null
    componentProps?: QuantityStepperComponentProps
    allowedInteractions?: readonly string[]
    isBusy?: boolean
    error?: string | null
    invoke?: InvokeMock
} = {}) {
    const invoke =
        overrides.invoke ??
        vi.fn<InvokeMock>().mockResolvedValue({
            ok: true,
            status: 'success',
            refresh: 'row',
            meta: {},
        })

    const column = createColumnSchema({
        key: 'items_count',
        label: 'Qty Stepper',
        component: {
            name: 'demo:quantity-stepper',
            props: { min: 1, max: 999, decimals: 0 },
            interactions: [{ name: 'decrement' }, { name: 'increment' }],
        },
    })

    const row = createTableRow({
        _key: '10',
        cells: {
            items_count: overrides.value ?? 5,
        },
    })

    const wrapper = mount(QuantityStepperCell, {
        props: {
            value: overrides.value !== undefined ? overrides.value : 5,
            row,
            column,
            componentProps: overrides.componentProps ?? { min: 1, max: 999, decimals: 0 },
            allowedInteractions: overrides.allowedInteractions ?? ['decrement', 'increment'],
            isBusy: overrides.isBusy ?? false,
            error: overrides.error ?? null,
            invoke,
        },
    })

    return { wrapper, invoke }
}

describe('QuantityStepperCell.vue', () => {
    it('renders formatted numeric value and -/+ buttons with data-tabula-stop-row-click', () => {
        const { wrapper } = mountStepper({ value: 12 })

        try {
            expect(wrapper.attributes('data-tabula-stop-row-click')).toBeDefined()
            expect(wrapper.get('[data-stepper-value]').text()).toBe('12')

            const decrementBtn = wrapper.get('button[data-stepper-action="decrement"]')
            const incrementBtn = wrapper.get('button[data-stepper-action="increment"]')

            expect(decrementBtn.text()).toBe('-')
            expect(decrementBtn.attributes('data-tabula-stop-row-click')).toBeDefined()
            expect(decrementBtn.attributes('disabled')).toBeUndefined()

            expect(incrementBtn.text()).toBe('+')
            expect(incrementBtn.attributes('data-tabula-stop-row-click')).toBeDefined()
            expect(incrementBtn.attributes('disabled')).toBeUndefined()
        } finally {
            wrapper.unmount()
        }
    })

    it('invokes decrement and increment with empty payload on click', async () => {
        const { wrapper, invoke } = mountStepper({ value: 5 })

        try {
            await wrapper.get('button[data-stepper-action="decrement"]').trigger('click')
            await flushPromises()
            expect(invoke).toHaveBeenNthCalledWith(1, 'decrement', {})

            await wrapper.get('button[data-stepper-action="increment"]').trigger('click')
            await flushPromises()
            expect(invoke).toHaveBeenNthCalledWith(2, 'increment', {})
        } finally {
            wrapper.unmount()
        }
    })

    it('disables both buttons and blocks invocation when isBusy is true', async () => {
        const { wrapper, invoke } = mountStepper({ isBusy: true })

        try {
            const decrementBtn = wrapper.get('button[data-stepper-action="decrement"]')
            const incrementBtn = wrapper.get('button[data-stepper-action="increment"]')

            expect(decrementBtn.attributes('disabled')).toBeDefined()
            expect(incrementBtn.attributes('disabled')).toBeDefined()

            await decrementBtn.trigger('click')
            await incrementBtn.trigger('click')
            await flushPromises()

            expect(invoke).not.toHaveBeenCalled()
        } finally {
            wrapper.unmount()
        }
    })

    it('disables decrement or increment individually when omitted from allowedInteractions', async () => {
        const onlyIncrement = mountStepper({ allowedInteractions: ['increment'] })
        try {
            expect(
                onlyIncrement.wrapper
                    .get('button[data-stepper-action="decrement"]')
                    .attributes('disabled'),
            ).toBeDefined()
            expect(
                onlyIncrement.wrapper
                    .get('button[data-stepper-action="increment"]')
                    .attributes('disabled'),
            ).toBeUndefined()

            await onlyIncrement.wrapper.get('button[data-stepper-action="decrement"]').trigger('click')
            expect(onlyIncrement.invoke).not.toHaveBeenCalled()
        } finally {
            onlyIncrement.wrapper.unmount()
        }

        const onlyDecrement = mountStepper({ allowedInteractions: ['decrement'] })
        try {
            expect(
                onlyDecrement.wrapper
                    .get('button[data-stepper-action="decrement"]')
                    .attributes('disabled'),
            ).toBeUndefined()
            expect(
                onlyDecrement.wrapper
                    .get('button[data-stepper-action="increment"]')
                    .attributes('disabled'),
            ).toBeDefined()

            await onlyDecrement.wrapper.get('button[data-stepper-action="increment"]').trigger('click')
            expect(onlyDecrement.invoke).not.toHaveBeenCalled()
        } finally {
            onlyDecrement.wrapper.unmount()
        }
    })

    it('displays inline role="alert" error when error prop is non-null and catches invoke rejection', async () => {
        const invoke = vi.fn<InvokeMock>().mockRejectedValue(new Error('Network error'))
        const { wrapper } = mountStepper({
            error: 'Quantity cannot be reduced below 1.',
            invoke,
        })

        try {
            const alert = wrapper.get('[role="alert"]')
            expect(alert.text()).toBe('Quantity cannot be reduced below 1.')

            await wrapper.get('button[data-stepper-action="increment"]').trigger('click')
            await flushPromises()
            expect(invoke).toHaveBeenCalledWith('increment', {})
        } finally {
            wrapper.unmount()
        }
    })
})
