import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'
import type {
    ImportMappingProfile,
    ImportMappingProfileSchemaConfig,
} from '../../resources/js/types/schema'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type {
    ImportPreviewResponse,
    ImportProfileDeleteResponse,
    ImportProfileListResponse,
    ImportProfileMutationResponse,
} from '../../resources/js/types/wire'
import tabula from '../../resources/js/vite-plugin.mjs'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function createStubHttpClient(
    handler: (
        req: TableHttpRequest,
    ) => TableHttpResponse | Promise<TableHttpResponse>,
): {
    client: TableHttpClient
    calls: TableHttpRequest[]
} {
    const calls: TableHttpRequest[] = []
    const client: TableHttpClient = {
        async request<TResponse = unknown>(
            input: TableHttpRequest,
        ): Promise<TableHttpResponse<TResponse>> {
            calls.push(input)
            const response = await handler(input)
            return response as TableHttpResponse<TResponse>
        },
    }
    return { client, calls }
}

function attachSelectedFile(
    wrapper: ReturnType<typeof mount>,
    filename: string,
): void {
    const fileInput = wrapper.find<HTMLInputElement>('[data-tabula-import-file]')
    const file = new File(['Order,Amount\nORD-1,10.00'], filename, { type: 'text/csv' })
    Object.defineProperty(fileInput.element, 'files', {
        value: [file],
        configurable: true,
    })
}

function makeProfile(
    overrides: Partial<ImportMappingProfile> = {},
): ImportMappingProfile {
    return {
        id: 'prof_eu',
        name: 'EU Bank Export',
        description: 'Normalizes EU dates and numbers',
        visibility: 'personal',
        is_preset: false,
        is_default: false,
        header_signature: 'sig_eu',
        mapping: { order_number: 'Ref', amount: 'Amount', currency: 'Currency' },
        header_aliases: {},
        slot_mappings: {},
        sheet_mappings: {},
        transforms: {
            amount: [{ type: 'trim' }],
        },
        column_defaults: { currency: 'EUR' },
        match_mode: 'upsert',
        can_edit: true,
        can_delete: true,
        owner_id: '7',
        ...overrides,
    }
}

function makeProfileSchemaConfig(
    overrides: Partial<ImportMappingProfileSchemaConfig> = {},
): ImportMappingProfileSchemaConfig {
    return {
        enabled: true,
        can_manage: true,
        can_share: true,
        store_server_backed: true,
        auto_apply_threshold: 0.85,
        max_profiles_per_table: 50,
        allow_custom_transforms: true,
        allow_default_values: true,
        allow_match_mode_override: true,
        default_match_mode: 'upsert',
        available_transforms: [
            'trim',
            'lowercase',
            'uppercase',
            'titlecase',
            'regex_replace',
            'default_if_empty',
            'parse_number',
            'parse_boolean',
            'format_date',
            'map_values',
            'split_delimiter',
        ],
        available_match_modes: ['insert_only', 'upsert', 'update_only', 'skip_duplicates'],
        upsert_by: ['order_number'],
        preset_profiles: [],
        ...overrides,
    }
}

function createProfilesTablePayload(
    profileConfigOverrides: Partial<ImportMappingProfileSchemaConfig> = {},
) {
    return createTablePayload({
        schema: {
            name: 'orders',
            capabilities: {
                imports: true,
                import_mapping_profiles: true,
            },
            imports: {
                formats: ['csv', 'xlsx'],
                max_rows: 1000,
                max_file_size_kb: 2048,
                columns: [
                    { key: 'order_number', label: 'Order #', required: true, default: null },
                    { key: 'amount', label: 'Amount', required: true, default: null },
                    { key: 'currency', label: 'Currency', required: false, default: 'USD' },
                ],
                companion_sheets: [
                    {
                        key: 'line_items',
                        sheet_name: 'Rel_LineItems',
                        label: 'Line Items',
                        role: 'child',
                        parent_key: 'order_number',
                    },
                ],
                mapping_profiles: makeProfileSchemaConfig(profileConfigOverrides),
            },
        },
        columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
        endpoints: {
            import_profiles: '/tabula/orders/import/profiles',
        },
    })
}

const tempDirs: string[] = []

afterEach(() => {
    while (tempDirs.length > 0) {
        const dir = tempDirs.pop()
        if (dir) {
            fs.rmSync(dir, { recursive: true, force: true })
        }
    }
})

describe('TableImportModal & TableImportTransformEditor FEAT-42 UI', () => {
    it('emits TableImportModal and TableImportTransformEditor strictly as lazy async chunks (0 KB initial entry overhead)', async () => {
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-fe42-vite-'))
        tempDirs.push(projectRoot)
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')

        const vendorPkgParent = path.join(projectRoot, 'vendor', 'resurgencebird')
        fs.mkdirSync(vendorPkgParent, { recursive: true })
        fs.symlinkSync(packageRoot, path.join(vendorPkgParent, 'tabulaplus'), 'dir')
        fs.symlinkSync(
            path.join(packageRoot, 'node_modules'),
            path.join(projectRoot, 'node_modules'),
            'dir',
        )

        const entryPath = path.join(projectRoot, 'entry.ts')
        fs.writeFileSync(
            entryPath,
            `import { DataTable } from '@tabula'\nexport { DataTable }\n`,
            'utf8',
        )

        const result = await build({
            root: projectRoot,
            logLevel: 'silent',
            plugins: [tabula({ hasTanStackQuery: false }), vue()],
            build: {
                write: false,
                minify: true,
                rollupOptions: { input: entryPath },
            },
        })

        const rawOutputs = Array.isArray(result) ? result : [result]
        const chunks = rawOutputs
            .flatMap((item) => ('output' in item ? item.output : []))
            .filter(
                (chunk): chunk is Extract<typeof chunk, { type: 'chunk' }> =>
                    chunk.type === 'chunk',
            )

        const entryChunk = chunks.find((c) => c.isEntry)
        expect(entryChunk).toBeDefined()
        const entryModules = entryChunk?.moduleIds ?? []
        const asyncModules = chunks.filter((c) => !c.isEntry).flatMap((c) => c.moduleIds)

        for (const lazySfc of ['TableImportModal.vue', 'TableImportTransformEditor.vue']) {
            expect(entryModules.some((id) => id.endsWith(`/${lazySfc}`))).toBe(false)
            expect(asyncModules.some((id) => id.endsWith(`/${lazySfc}`))).toBe(true)
        }
    }, 30_000)

    it('renders zero profile/transform UI and executes zero profile GET requests when import_mapping_profiles is false', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {},
        }))
        const legacyPayload = createTablePayload({
            schema: {
                capabilities: { imports: true, import_mapping_profiles: false },
                imports: {
                    formats: ['csv'],
                    max_rows: 100,
                    max_file_size_kb: 512,
                    columns: [{ key: 'name', label: 'Name', required: true, default: null }],
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: legacyPayload, transport, options: { syncUrl: false, httpClient: client } },
        })

        await wrapper.find('[data-tabula-import-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(calls).toHaveLength(0)
        expect(wrapper.find('[data-tabula-import-profiles]').exists()).toBe(false)

        transport.enqueueImportPreviewResponse({
            import_token: 'tok_no_prof',
            headers: ['Name'],
            detected_mapping: { name: 'Name' },
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            total_rows: 1,
            valid_rows: 1,
            invalid_rows: 0,
            sample_rows: [{ name: 'Alice' }],
            errors: [],
        })
        attachSelectedFile(wrapper, 'names.csv')
        await wrapper.find('[data-tabula-import-file]').trigger('change')
        await wrapper.find('[data-tabula-import-preview-btn]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-import-profiles]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-import-dry-run]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-import-match-mode]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-import-transform-toggle="name"]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('renders auto-matched profile banner, suggestions, warnings, dry-run diff, match-mode selector, lazy transform editor, and token re-preview', async () => {
        const transport = createMockTransport()
        const presetProfile = makeProfile({
            id: 'preset:stripe',
            name: 'Stripe Payouts',
            visibility: 'preset',
            is_preset: true,
            can_edit: false,
            can_delete: false,
        })
        const altProfile = makeProfile({
            id: 'prof_custom',
            name: 'Custom Orders',
            visibility: 'personal',
        })

        const { client, calls } = createStubHttpClient((req) => {
            if (req.method === 'GET' && req.url.endsWith('/import/profiles')) {
                const res: ImportProfileListResponse = {
                    profiles: [presetProfile, altProfile],
                    can_manage: true,
                    can_share: true,
                }
                return { status: 200, headers: {}, data: res }
            }
            return { status: 200, headers: {}, data: {} }
        })

        const payload = createProfilesTablePayload({ preset_profiles: [presetProfile] })
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
        })

        await wrapper.find('[data-tabula-import-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(calls.filter((c) => c.method === 'GET' && c.url.endsWith('/import/profiles'))).toHaveLength(1)
        expect(wrapper.find('[data-tabula-import-profile-select]').exists()).toBe(true)

        const previewResponse: ImportPreviewResponse = {
            import_token: 'tok_ui_1',
            headers: ['Ref', 'Amount', 'Currency'],
            detected_mapping: {
                order_number: 'Ref',
                amount: 'Amount',
                currency: 'Currency',
            },
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            detected_sheets: [
                {
                    name: 'Orders',
                    role: 'primary',
                    total_rows: 13,
                    valid_rows: 12,
                    invalid_rows: 1,
                },
                {
                    name: 'Rel_LineItems',
                    role: 'child',
                    total_rows: 24,
                    valid_rows: 24,
                    invalid_rows: 0,
                },
            ],
            total_rows: 12,
            valid_rows: 11,
            invalid_rows: 1,
            sample_rows: [{ order_number: 'ORD-1', amount: '1234.50', currency: 'EUR' }],
            errors: [],
            active_profile_id: 'preset:stripe',
            profile_auto_matched: true,
            profile_match_reason: 'header_fingerprint',
            profile_match_score: 0.94,
            active_match_mode: 'upsert',
            active_transforms: { amount: [{ type: 'trim' }] },
            active_column_defaults: { currency: 'EUR' },
            active_sheet_mappings: { Rel_LineItems: 'line_items' },
            suggested_profiles: [
                {
                    profile: presetProfile,
                    score: 0.94,
                    matched_headers: ['Ref', 'Amount', 'Currency'],
                    missing_headers: [],
                    reason: 'header_fingerprint',
                },
                {
                    profile: altProfile,
                    score: 0.62,
                    matched_headers: ['Ref', 'Amount'],
                    missing_headers: ['CustomerCode'],
                    reason: 'header_fingerprint',
                },
            ],
            dry_run: {
                total: 12,
                inserts: 8,
                updates: 3,
                skips: 0,
                invalid: 1,
                computed_at: '2026-12-09T12:00:00Z',
                approximate: true,
            },
            profile_warnings: ['Target match mode normalized for workspace policy.'],
        }
        transport.enqueueImportPreviewResponse(previewResponse)

        attachSelectedFile(wrapper, 'stripe.xlsx')
        await wrapper.find('[data-tabula-import-file]').trigger('change')
        await wrapper.find('[data-tabula-import-preview-btn]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Badges, warnings, suggestions & dry-run breakdown render cleanly
        expect(wrapper.find('[data-tabula-import-profile-auto-badge]').text()).toContain('94%')
        expect(wrapper.find('[data-tabula-import-profile-warnings]').text()).toContain(
            'Target match mode normalized',
        )
        const dryRunText = wrapper.find('[data-tabula-import-dry-run]').text()
        expect(dryRunText).toContain('Total: 12')
        expect(dryRunText).toContain('Create: 8')
        expect(dryRunText).toContain('Update: 3')
        expect(dryRunText).toContain('Skip: 0')
        expect(dryRunText).toContain('Invalid: 1')
        expect(dryRunText).toContain('Estimated on sample')

        // Read-only preset disables delete button
        expect(wrapper.find('[data-tabula-import-profile-delete]').exists()).toBe(false)

        // Expand lazy TableImportTransformEditor for amount
        expect(wrapper.find('[data-tabula-import-transform-editor]').exists()).toBe(false)
        await wrapper.find('[data-tabula-import-transform-toggle="amount"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const editor = wrapper.find('[data-tabula-import-transform-editor]')
        expect(editor.exists()).toBe(true)
        expect(editor.findAll('[data-tabula-import-transform-rule]')).toHaveLength(1)

        // Add transform step, reorder, and set column default
        await editor.find('[data-tabula-import-transform-add="amount"]').trigger('click')
        await flushPromises()
        expect(editor.findAll('[data-tabula-import-transform-rule]')).toHaveLength(2)

        const secondSelect = editor.findAll('[data-tabula-import-transform-rule] select')[1]!
        await secondSelect.setValue('parse_number')
        await flushPromises()

        await editor.find('[data-tabula-import-transform-up="amount:1"]').trigger('click')
        await flushPromises()
        const reorderedFirst = editor.findAll('[data-tabula-import-transform-rule] select')[0]!
        expect((reorderedFirst.element as HTMLSelectElement).value).toBe('parse_number')

        await editor.find('[data-tabula-import-column-default="amount"]').setValue('0.00')
        await flushPromises()

        // Change match mode and run token re-preview
        await wrapper.find('[data-tabula-import-match-mode]').setValue('skip_duplicates')
        await flushPromises()

        transport.enqueueImportPreviewResponse({
            ...previewResponse,
            valid_rows: 12,
            invalid_rows: 0,
            active_match_mode: 'skip_duplicates',
            active_transforms: {
                amount: [
                    { type: 'parse_number', params: { decimal_separator: '.', thousands_separator: ',' } },
                    { type: 'trim' },
                ],
            },
            active_column_defaults: { currency: 'EUR', amount: '0.00' },
            dry_run: {
                total: 12,
                inserts: 9,
                updates: 0,
                skips: 3,
                invalid: 0,
                computed_at: '2026-12-09T12:01:00Z',
            },
        })

        await wrapper.find('[data-tabula-import-repreview]').trigger('click')
        await flushPromises()

        const repCall = transport.importPreviewCalls[1]
        expect(repCall?.formData).toBeUndefined()
        expect(repCall?.payload).toMatchObject({
            import_token: 'tok_ui_1',
            match_mode: 'skip_duplicates',
            column_defaults: { currency: 'EUR', amount: '0.00' },
        })
        expect(repCall?.payload?.transforms?.['amount']?.[0]?.type).toBe('parse_number')
        expect(wrapper.find('[data-tabula-import-dry-run]').text()).toContain('Skip: 3')

        wrapper.unmount()
    })

    it('gates Save/Share/Delete actions cleanly and escapes malicious HTML in profile names & warnings (XSS safety)', async () => {
        const transport = createMockTransport()
        const xssName = '<img src=x onerror="window.__tabulaXss=1">'
        const xssWarning = '<script>window.__tabulaXss=2</script>'
        let storedProfiles: ImportMappingProfile[] = [
            makeProfile({
                id: 'prof_owned',
                name: xssName,
                visibility: 'personal',
                can_edit: true,
                can_delete: true,
            }),
        ]

        const { client, calls } = createStubHttpClient((req) => {
            if (req.method === 'GET' && req.url.endsWith('/import/profiles')) {
                return {
                    status: 200,
                    headers: {},
                    data: { profiles: storedProfiles, can_manage: true, can_share: false },
                }
            }
            if (req.method === 'POST' && req.url.endsWith('/import/profiles')) {
                const body = req.body as Record<string, unknown>
                const created = makeProfile({
                    id: 'prof_created',
                    name: String(body['name']),
                    visibility: 'personal',
                    can_edit: true,
                    can_delete: true,
                })
                storedProfiles = [...storedProfiles, created]
                const res: ImportProfileMutationResponse = {
                    profile: created,
                    stripped_column_count: 0,
                }
                return { status: 201, headers: {}, data: res }
            }
            if (req.method === 'DELETE') {
                const res: ImportProfileDeleteResponse = { deleted: true, id: 'prof_created' }
                return { status: 200, headers: {}, data: res }
            }
            return { status: 200, headers: {}, data: {} }
        })

        // can_share: false hides Team Shared option
        const payload = createProfilesTablePayload({ can_manage: true, can_share: false })
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
        })

        await wrapper.find('[data-tabula-import-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        transport.enqueueImportPreviewResponse({
            import_token: 'tok_save_del',
            headers: ['Ref', 'Amount'],
            detected_mapping: { order_number: 'Ref', amount: 'Amount' },
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            total_rows: 2,
            valid_rows: 2,
            invalid_rows: 0,
            sample_rows: [],
            errors: [],
            active_profile_id: 'prof_owned',
            profile_auto_matched: true,
            profile_match_reason: 'default',
            profile_match_score: 0.9,
            suggested_profiles: [
                {
                    profile: storedProfiles[0]!,
                    score: 0.9,
                    matched_headers: ['Ref', 'Amount'],
                    missing_headers: ['<b>Missing</b>'],
                    reason: 'default',
                },
            ],
            profile_warnings: [xssWarning],
        })

        attachSelectedFile(wrapper, 'xss.csv')
        await wrapper.find('[data-tabula-import-file]').trigger('change')
        await wrapper.find('[data-tabula-import-preview-btn]').trigger('click')
        await flushPromises()

        // Ensure raw tags are escaped as text, never rendered as HTML DOM nodes
        const modalEl = wrapper.find('[data-tabula-import-modal]')
        expect(modalEl.find('img').exists()).toBe(false)
        expect(modalEl.find('script').exists()).toBe(false)
        expect(modalEl.text()).toContain(xssName)
        expect(wrapper.find('[data-tabula-import-profile-warnings]').text()).toContain(xssWarning)

        // Open Save Profile form -> team visibility option MUST be hidden when can_share === false
        await wrapper.find('[data-tabula-import-profile-save-toggle]').trigger('click')
        await flushPromises()
        const form = wrapper.find('[data-tabula-import-profile-form]')
        expect(form.exists()).toBe(true)
        const visOptions = form
            .find('[data-tabula-import-profile-visibility]')
            .findAll('option')
            .map((opt) => (opt.element as HTMLOptionElement).value)
        expect(visOptions).toEqual(['personal'])

        // Click "Save as new" to create a new profile
        await form.find('input[type="text"]').setValue('My Saved Profile')
        const saveNewBtn = form.findAll('button[type="button"]').find((b) =>
            b.text().includes('Save as new'),
        )!
        await saveNewBtn.trigger('click')
        await flushPromises()

        const createCall = calls.find(
            (c) => c.method === 'POST' && c.url.endsWith('/import/profiles'),
        )
        expect(createCall?.body).toMatchObject({
            name: 'My Saved Profile',
            visibility: 'personal',
        })
        expect(createCall?.headers?.['Idempotency-Key']).toBeTruthy()
        expect(wrapper.find('[data-tabula-import-profile-form]').exists()).toBe(false)

        // Delete newly active profile
        await wrapper.find('[data-tabula-import-profile-delete]').trigger('click')
        await flushPromises()
        const deleteCall = calls.find((c) => c.method === 'DELETE')
        expect(deleteCall?.url).toBe('/tabula/orders/import/profiles/prof_created')

        wrapper.unmount()
    })

    it('hides Save & Delete controls in read-only preset mode (can_manage: false)', async () => {
        const transport = createMockTransport()
        const preset = makeProfile({
            id: 'preset:read_only',
            name: 'Preset Only',
            visibility: 'preset',
            is_preset: true,
            can_edit: false,
            can_delete: false,
        })
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: { profiles: [preset], can_manage: false, can_share: false },
        }))

        const payload = createProfilesTablePayload({
            can_manage: false,
            can_share: false,
            store_server_backed: false,
            preset_profiles: [preset],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
        })

        await wrapper.find('[data-tabula-import-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        transport.enqueueImportPreviewResponse({
            import_token: 'tok_ro',
            headers: ['Ref', 'Amount'],
            detected_mapping: { order_number: 'Ref', amount: 'Amount' },
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            total_rows: 1,
            valid_rows: 1,
            invalid_rows: 0,
            sample_rows: [],
            errors: [],
            active_profile_id: 'preset:read_only',
            profile_auto_matched: true,
            profile_match_reason: 'header_fingerprint',
            profile_match_score: 1,
        })

        attachSelectedFile(wrapper, 'ro.csv')
        await wrapper.find('[data-tabula-import-file]').trigger('change')
        await wrapper.find('[data-tabula-import-preview-btn]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-import-profile-select]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-import-profile-save-toggle]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-import-profile-delete]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-import-profile-form]').exists()).toBe(false)

        wrapper.unmount()
    })
})
