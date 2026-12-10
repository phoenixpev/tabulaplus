import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, effectScope, ref } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { useTableImport } from '../../resources/js/composables/useTableImport'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'
import { createFetchTransport } from '../../resources/js/transports/fetchTransport'
import { createInertiaTransport } from '../../resources/js/transports/inertiaTransport'
import { createTanStackQueryTransport } from '../../resources/js/transports/tanstackQueryTransport'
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

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: true,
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

function makeProfile(
    overrides: Partial<ImportMappingProfile> = {},
): ImportMappingProfile {
    return {
        id: 'prof_1',
        name: 'EU Bank CSV',
        description: 'Normalized European bank export',
        visibility: 'personal',
        is_preset: false,
        is_default: false,
        header_signature: 'sig_abc',
        mapping: { order_number: 'Ref', amount: 'Betrag', currency: 'Curr' },
        header_aliases: { Referencia: 'order_number' },
        slot_mappings: {},
        sheet_mappings: {},
        transforms: {
            order_number: [{ type: 'trim' }, { type: 'uppercase' }],
            amount: [
                {
                    type: 'parse_number',
                    params: { decimal_separator: ',', thousands_separator: '.' },
                },
            ],
        },
        column_defaults: { currency: 'EUR' },
        match_mode: 'upsert',
        can_edit: true,
        can_delete: true,
        owner_id: '42',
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

function makeEnabledPayload(
    profileConfigOverrides: Partial<ImportMappingProfileSchemaConfig> = {},
    endpointOverride?: string | null,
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
                mapping_profiles: makeProfileSchemaConfig(profileConfigOverrides),
            },
        },
        columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
        endpoints: {
            import_profiles:
                endpointOverride === undefined
                    ? '/tabula/orders/import/profiles'
                    : endpointOverride,
        },
    })
}

describe('useTableImport FEAT-42 saved mapping profiles & token re-preview', () => {
    it('preserves zero overhead & exact legacy payloads when import_mapping_profiles is false', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {},
        }))
        const payload = createTablePayload({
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

        const scope = effectScope()
        const importer = scope.run(() =>
            useTableImport({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                transport,
                httpClient: client,
            }),
        )!

        try {
            const profiles = await importer.loadImportProfiles()
            expect(profiles).toEqual([])
            expect(calls).toHaveLength(0)

            transport.enqueueImportPreviewResponse({
                import_token: 'tok_legacy',
                headers: ['NameCol'],
                detected_mapping: { name: 'NameCol' },
                detected_encoding: 'UTF-8',
                detected_delimiter: ',',
                total_rows: 1,
                valid_rows: 1,
                invalid_rows: 0,
                sample_rows: [{ name: 'Alice' }],
                errors: [],
            })

            await importer.uploadImportPreview(new File(['NameCol\nAlice'], 'users.csv'))
            const fd = transport.importPreviewCalls[0]?.formData
            expect(fd).toBeInstanceOf(FormData)
            expect(fd?.get('profile_id')).toBeNull()
            expect(fd?.get('match_mode')).toBeNull()
            expect(fd?.get('transforms')).toBeNull()

            await importer.commitImport(false)
            expect(transport.importCommitCalls[0]?.payload).toEqual({
                import_token: 'tok_legacy',
                mapping: { name: 'NameCol' },
                skip_invalid_rows: false,
            })
        } finally {
            scope.stop()
        }
    })

    it('lazily loads & deduplicates profile list, invalidates on scope change, normalizes empty maps, and preserves query strings on PATCH/DELETE', async () => {
        const transport = createMockTransport()
        const presetFallback = makeProfile({
            id: 'preset:bank',
            name: 'Built-in Bank',
            visibility: 'preset',
            is_preset: true,
            can_edit: false,
            can_delete: false,
        })
        const storedProfile = makeProfile({
            id: '01PROFILE+SPECIAL',
            // Simulate PHP [] JSON fallback on empty maps
            slot_mappings: [] as unknown as Record<string, string[]>,
            sheet_mappings: [] as unknown as Record<string, string>,
            header_aliases: [] as unknown as Record<string, string>,
        })

        const initial = makeEnabledPayload(
            { preset_profiles: [presetFallback] },
            '/tabula/orders/scoped/sub/import/profiles?signature=sig123',
        )
        const schemaRef = ref(initial.schema)
        const endpointsRef = ref(initial.endpoints)

        let listRequests = 0
        const { client, calls } = createStubHttpClient(async (req) => {
            if (req.method === 'GET') {
                listRequests++
                const res: ImportProfileListResponse = {
                    profiles: [presetFallback, storedProfile],
                    can_manage: true,
                    can_share: true,
                }
                return { status: 200, headers: {}, data: res }
            }
            if (req.method === 'PATCH') {
                const res: ImportProfileMutationResponse = {
                    profile: makeProfile({ id: '01PROFILE+SPECIAL', name: 'Renamed' }),
                    stripped_column_count: 0,
                }
                return { status: 200, headers: {}, data: res }
            }
            if (req.method === 'DELETE') {
                const res: ImportProfileDeleteResponse = {
                    deleted: true,
                    id: '01PROFILE+SPECIAL',
                }
                return { status: 200, headers: {}, data: res }
            }
            throw new Error(`Unexpected request: ${req.method} ${req.url}`)
        })

        const scope = effectScope()
        const importer = scope.run(() =>
            useTableImport({
                schema: computed(() => schemaRef.value),
                endpoints: computed(() => endpointsRef.value),
                transport,
                httpClient: client,
            }),
        )!

        try {
            // Concurrent loadImportProfiles() calls coalesce into 1 GET
            const [p1, p2] = await Promise.all([
                importer.loadImportProfiles(),
                importer.loadImportProfiles(),
            ])
            expect(listRequests).toBe(1)
            expect(p1).toHaveLength(2)
            expect(p2).toHaveLength(2)
            expect(p1[1]?.slot_mappings).toEqual({})
            expect(p1[1]?.sheet_mappings).toEqual({})
            expect(p1[1]?.header_aliases).toEqual({})

            // Cached subsequent call makes 0 extra GETs
            await importer.loadImportProfiles()
            expect(listRequests).toBe(1)

            // Force reload triggers a second GET
            await importer.loadImportProfiles(true)
            expect(listRequests).toBe(2)

            // PATCH and DELETE preserve query string and encode profileId cleanly
            const updated = await importer.updateImportProfile('01PROFILE+SPECIAL', {
                name: 'Renamed',
            })
            expect(updated?.name).toBe('Renamed')
            const patchCall = calls.find((c) => c.method === 'PATCH')
            expect(patchCall?.url).toBe(
                '/tabula/orders/scoped/sub/import/profiles/01PROFILE%2BSPECIAL?signature=sig123',
            )

            const deleted = await importer.deleteImportProfile('01PROFILE+SPECIAL')
            expect(deleted).toBe(true)
            const deleteCall = calls.find((c) => c.method === 'DELETE')
            expect(deleteCall?.url).toBe(
                '/tabula/orders/scoped/sub/import/profiles/01PROFILE%2BSPECIAL?signature=sig123',
            )

            // Scope change invalidates cached profiles
            const nextPayload = makeEnabledPayload({}, '/tabula/invoices/import/profiles')
            nextPayload.schema.name = 'invoices'
            schemaRef.value = nextPayload.schema
            endpointsRef.value = nextPayload.endpoints
            await flushPromises()

            expect(importer.importState.value.profilesLoaded).toBe(false)
            expect(importer.importState.value.profiles).toEqual([])
            await importer.loadImportProfiles()
            expect(listRequests).toBe(3)
        } finally {
            scope.stop()
        }
    })

    it('hydrates auto-matched upload preview, disables auto-match with profile_id="" on clear, and re-previews via JSON token without FormData', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {},
        }))
        const payload = makeEnabledPayload()
        const prof = makeProfile({ id: 'prof_eu', name: 'EU Bank', match_mode: 'upsert' })

        const scope = effectScope()
        const importer = scope.run(() =>
            useTableImport({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                transport,
                httpClient: client,
            }),
        )!

        try {
            const initialPreview: ImportPreviewResponse = {
                import_token: 'tok_fe42',
                headers: ['Ref', 'Betrag', 'Curr'],
                detected_mapping: {
                    order_number: 'Ref',
                    amount: 'Betrag',
                    currency: 'Curr',
                },
                detected_encoding: 'UTF-8',
                detected_delimiter: ';',
                total_rows: 10,
                valid_rows: 8,
                invalid_rows: 2,
                sample_rows: [{ order_number: 'ORD-1', amount: '120.50', currency: 'EUR' }],
                errors: [],
                active_profile_id: 'prof_eu',
                profile_auto_matched: true,
                profile_match_reason: 'header_fingerprint',
                profile_match_score: 0.96,
                active_match_mode: 'upsert',
                active_transforms: prof.transforms,
                active_column_defaults: { currency: 'EUR' },
                active_sheet_mappings: {},
                suggested_profiles: [
                    {
                        profile: prof,
                        score: 0.96,
                        matched_headers: ['Ref', 'Betrag', 'Curr'],
                        missing_headers: [],
                        reason: 'header_fingerprint',
                    },
                ],
                dry_run: {
                    total: 10,
                    inserts: 6,
                    updates: 2,
                    skips: 0,
                    invalid: 2,
                    computed_at: '2026-12-09T12:00:00Z',
                },
                profile_warnings: ['Skipped deprecated column cost_center'],
            }
            // Pre-selecting a profile in Step 1 then returning to "" restores auto-detect (omits profile_id)
            await importer.applyImportProfile('prof_eu')
            expect(importer.importState.value.selectedProfileId).toBe('prof_eu')
            await importer.applyImportProfile(null)
            expect(importer.importState.value.selectedProfileId).toBeNull()

            transport.enqueueImportPreviewResponse(initialPreview)

            await importer.uploadImportPreview(new File(['csv'], 'eu.csv'))
            expect(transport.importPreviewCalls[0]?.formData?.get('profile_id')).toBeNull()

            expect(importer.importState.value.selectedProfileId).toBe('prof_eu')
            expect(importer.importState.value.profileAutoMatched).toBe(true)
            expect(importer.importState.value.profileMatchReason).toBe('header_fingerprint')
            expect(importer.importState.value.profileMatchScore).toBe(0.96)
            expect(importer.importState.value.transforms).toEqual(prof.transforms)
            expect(importer.importState.value.columnDefaults).toEqual({ currency: 'EUR' })
            expect(importer.importState.value.dryRun?.inserts).toBe(6)
            expect(importer.importState.value.profileWarnings).toEqual([
                'Skipped deprecated column cost_center',
            ])

            // Edit transforms, defaults, sheet mappings, and match mode -> re-preview via JSON
            importer.setImportTransforms({
                amount: [{ type: 'trim' }, { type: 'parse_number', params: { decimal_separator: '.' } }],
            })
            importer.setImportColumnDefaults({ currency: 'USD' })
            importer.setImportSheetMappings({ 'Line Items': 'line_items' })
            importer.setImportMatchMode('skip_duplicates')

            transport.enqueueImportPreviewResponse({
                ...initialPreview,
                valid_rows: 10,
                invalid_rows: 0,
                active_match_mode: 'skip_duplicates',
                active_transforms: {
                    amount: [
                        { type: 'trim' },
                        { type: 'parse_number', params: { decimal_separator: '.' } },
                    ],
                },
                active_column_defaults: { currency: 'USD' },
                active_sheet_mappings: { 'Line Items': 'line_items' },
                dry_run: {
                    total: 10,
                    inserts: 7,
                    updates: 0,
                    skips: 3,
                    invalid: 0,
                    computed_at: '2026-12-09T12:01:00Z',
                },
                profile_warnings: [],
            })

            const rep = await importer.repreviewImport()
            expect(rep?.valid_rows).toBe(10)

            const secondCall = transport.importPreviewCalls[1]
            expect(secondCall?.formData).toBeUndefined()
            expect(secondCall?.payload).toEqual({
                import_token: 'tok_fe42',
                profile_id: 'prof_eu',
                mapping: { order_number: 'Ref', amount: 'Betrag', currency: 'Curr' },
                slot_mappings: {},
                sheet_mappings: { 'Line Items': 'line_items' },
                transforms: {
                    amount: [
                        { type: 'trim' },
                        { type: 'parse_number', params: { decimal_separator: '.' } },
                    ],
                },
                column_defaults: { currency: 'USD' },
                match_mode: 'skip_duplicates',
            })
            expect(importer.importState.value.dryRun?.skips).toBe(3)

            // Clear profile with keepDraft: false sends profile_id: "" and resets custom draft
            transport.enqueueImportPreviewResponse({
                ...initialPreview,
                active_profile_id: null,
                profile_auto_matched: false,
                profile_match_reason: null,
                profile_match_score: null,
                active_match_mode: 'upsert',
                active_transforms: {},
                active_column_defaults: {},
                active_sheet_mappings: {},
                dry_run: {
                    total: 10,
                    inserts: 10,
                    updates: 0,
                    skips: 0,
                    invalid: 0,
                    computed_at: '2026-12-09T12:02:00Z',
                },
            })

            await importer.clearImportProfile()
            const thirdCall = transport.importPreviewCalls[2]
            expect(thirdCall?.payload?.profile_id).toBe('')
            expect(thirdCall?.payload?.transforms).toEqual({})
            expect(importer.importState.value.selectedProfileId).toBeNull()
            expect(importer.importState.value.transforms).toEqual({})

            // Re-uploading afterwards keeps profile_id="" so auto-match stays disabled
            transport.enqueueImportPreviewResponse({
                ...initialPreview,
                active_profile_id: null,
                profile_auto_matched: false,
                profile_match_reason: null,
                profile_match_score: null,
                active_transforms: {},
                active_column_defaults: {},
            })
            await importer.uploadImportPreview(new File(['csv'], 'eu.csv'))
            expect(transport.importPreviewCalls[3]?.formData?.get('profile_id')).toBe('')
        } finally {
            scope.stop()
        }
    })

    it('preserves draft edits & existing preview when repreviewImport rejects with 422 validation error', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {},
        }))
        const payload = makeEnabledPayload()

        const scope = effectScope()
        const importer = scope.run(() =>
            useTableImport({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                transport,
                httpClient: client,
            }),
        )!

        try {
            transport.enqueueImportPreviewResponse({
                import_token: 'tok_keep',
                headers: ['Ref', 'Betrag'],
                detected_mapping: { order_number: 'Ref', amount: 'Betrag' },
                detected_encoding: 'UTF-8',
                detected_delimiter: ',',
                total_rows: 2,
                valid_rows: 2,
                invalid_rows: 0,
                sample_rows: [],
                errors: [],
            })

            await importer.uploadImportPreview(new File(['csv'], 'a.csv'))

            const badRegexRule = {
                type: 'regex_replace' as const,
                params: { pattern: '[unclosed', replacement: '' },
            }
            importer.setImportTransforms({ amount: [badRegexRule] })

            transport.enqueueImportPreviewResponse(
                new TableHttpError({
                    message: 'Invalid regex pattern.',
                    status: 422,
                    errors: { 'transforms.amount.0.params.pattern': ['Invalid PCRE pattern.'] },
                }),
            )

            const res = await importer.repreviewImport()
            expect(res).toBeNull()
            expect(importer.importState.value.step).toBe('preview')
            expect(importer.importState.value.repreviewing).toBe(false)
            expect(importer.importState.value.transforms.amount).toEqual([badRegexRule])
            expect(importer.importState.value.profileError).toBe('Invalid regex pattern.')
            expect(importer.importState.value.validationErrors).toEqual({
                'transforms.amount.0.params.pattern': ['Invalid PCRE pattern.'],
            })
        } finally {
            scope.stop()
        }
    })

    it('supports saveImportProfile (with Idempotency-Key & default scope exclusivity) and forwards active overrides on commitImport', async () => {
        const transport = createMockTransport()
        const initialProfiles: ImportMappingProfile[] = [
            makeProfile({
                id: 'prof_old_default',
                name: 'Old Personal Default',
                visibility: 'personal',
                is_default: true,
                owner_id: '42',
            }),
            makeProfile({
                id: 'prof_team',
                name: 'Team Default',
                visibility: 'team',
                is_default: true,
                owner_id: '99',
            }),
        ]

        const { client, calls } = createStubHttpClient((req) => {
            if (req.method === 'GET') {
                return {
                    status: 200,
                    headers: {},
                    data: { profiles: initialProfiles, can_manage: true, can_share: true },
                }
            }
            if (req.method === 'POST') {
                const body = req.body as Record<string, unknown>
                const res: ImportProfileMutationResponse = {
                    profile: makeProfile({
                        id: 'prof_new_default',
                        name: String(body['name']),
                        visibility: 'personal',
                        is_default: true,
                        owner_id: '42',
                    }),
                    stripped_column_count: 0,
                }
                return { status: 201, headers: {}, data: res }
            }
            return { status: 200, headers: {}, data: {} }
        })

        const payload = makeEnabledPayload()
        const scope = effectScope()
        const importer = scope.run(() =>
            useTableImport({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                transport,
                httpClient: client,
            }),
        )!

        try {
            await importer.loadImportProfiles()
            transport.enqueueImportPreviewResponse({
                import_token: 'tok_commit_42',
                headers: ['Ref', 'Betrag'],
                detected_mapping: { order_number: 'Ref', amount: 'Betrag' },
                detected_encoding: 'UTF-8',
                detected_delimiter: ',',
                total_rows: 3,
                valid_rows: 3,
                invalid_rows: 0,
                sample_rows: [],
                errors: [],
            })
            await importer.uploadImportPreview(new File(['csv'], 'orders.csv'))

            importer.setImportTransforms({ order_number: [{ type: 'trim' }] })
            importer.setImportColumnDefaults({ currency: 'GBP' })
            importer.setImportMatchMode('update_only')

            const saved = await importer.saveImportProfile({
                name: 'UK Orders',
                visibility: 'personal',
                is_default: true,
                mapping: importer.importState.value.mapping,
                transforms: importer.importState.value.transforms,
                column_defaults: importer.importState.value.columnDefaults,
                match_mode: 'update_only',
            })

            expect(saved?.id).toBe('prof_new_default')
            const postCall = calls.find((c) => c.method === 'POST')
            expect(postCall?.headers?.['Idempotency-Key']).toBeTruthy()
            expect(importer.importState.value.selectedProfileId).toBe('prof_new_default')

            const oldPersonal = importer.importState.value.profiles.find(
                (p) => p.id === 'prof_old_default',
            )
            const teamDefault = importer.importState.value.profiles.find(
                (p) => p.id === 'prof_team',
            )
            // Personal default cleared, unrelated team default untouched
            expect(oldPersonal?.is_default).toBe(false)
            expect(teamDefault?.is_default).toBe(true)

            // User clears transforms locally while keeping prof_new_default active -> {} sent explicitly
            importer.setImportTransforms({})
            await importer.commitImport(true)

            expect(transport.importCommitCalls[0]?.payload).toEqual({
                import_token: 'tok_commit_42',
                profile_id: 'prof_new_default',
                match_mode: 'update_only',
                mapping: { order_number: 'Ref', amount: 'Betrag' },
                transforms: {},
                column_defaults: { currency: 'GBP' },
                sheet_mappings: {},
                skip_invalid_rows: true,
            })
        } finally {
            scope.stop()
        }
    })

    it('routes JSON re-preview & profile CRUD through useServerTable across fetch, inertia, and tanstack-query transports', async () => {
        const payload = makeEnabledPayload()
        const responsePreview: ImportPreviewResponse = {
            import_token: 'tok_tr',
            headers: ['Ref', 'Betrag'],
            detected_mapping: { order_number: 'Ref', amount: 'Betrag' },
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            total_rows: 1,
            valid_rows: 1,
            invalid_rows: 0,
            sample_rows: [{ order_number: 'ORD-1', amount: '10' }],
            errors: [],
            dry_run: {
                total: 1,
                inserts: 1,
                updates: 0,
                skips: 0,
                invalid: 0,
                computed_at: '2026-12-09T12:00:00Z',
            },
        }

        const makeHttpForTransport = () =>
            createStubHttpClient((req) => {
                if (req.method === 'GET' && req.url.endsWith('/import/profiles')) {
                    return {
                        status: 200,
                        headers: {},
                        data: { profiles: [makeProfile()], can_manage: true, can_share: true },
                    }
                }
                if (req.method === 'POST' && req.url.endsWith('/import/preview')) {
                    return {
                        status: 200,
                        headers: {},
                        data: responsePreview,
                    }
                }
                return { status: 200, headers: {}, data: payload }
            })

        const fetchStub = makeHttpForTransport()
        const inertiaStub = makeHttpForTransport()
        const tqStub = makeHttpForTransport()

        const transportCases = [
            {
                name: 'fetch',
                transport: createFetchTransport({ httpClient: fetchStub.client }),
                stub: fetchStub,
            },
            {
                name: 'inertia',
                transport: createInertiaTransport({ httpClient: inertiaStub.client }),
                stub: inertiaStub,
            },
            {
                name: 'tanstack-query',
                transport: createTanStackQueryTransport({
                    httpClient: tqStub.client,
                    staleTime: 60_000,
                }),
                stub: tqStub,
            },
        ] as const

        for (const entry of transportCases) {
            const queryClient = new QueryClient({
                defaultOptions: { queries: { retry: false } },
            })
            let table!: ReturnType<typeof useServerTable>
            const Host = defineComponent({
                setup() {
                    table = useServerTable(payload, {
                        transport: entry.transport,
                        httpClient: entry.stub.client,
                        syncUrl: false,
                    })
                    return () => null
                },
            })
            const wrapper = mount(Host, {
                global:
                    entry.name === 'tanstack-query'
                        ? { plugins: [[VueQueryPlugin, { queryClient }]] }
                        : {},
            })

            try {
                const profiles = await table.loadImportProfiles()
                expect(profiles).toHaveLength(1)

                await table.uploadImportPreview(new File(['csv'], 'orders.csv'))
                await table.repreviewImport({ match_mode: 'insert_only' })

                const previewReqs = entry.stub.calls.filter((c) =>
                    c.url.endsWith('/import/preview'),
                )
                expect(previewReqs).toHaveLength(2)
                expect(previewReqs[0]?.body).toBeInstanceOf(FormData)
                expect(previewReqs[1]?.body).toMatchObject({
                    import_token: 'tok_tr',
                    match_mode: 'insert_only',
                })
                expect(previewReqs[1]?.body instanceof FormData).toBe(false)
            } finally {
                wrapper.unmount()
            }
        }
    })
})
