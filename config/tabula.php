<?php

declare(strict_types=1);
use Tabula\Exports\Drivers\CsvExportDriver;
use Tabula\Exports\Drivers\OpenSpoutXlsxDriver;

return [
    /*
    |--------------------------------------------------------------------------
    | Default Frontend Transport
    |--------------------------------------------------------------------------
    | Supported: "tanstack-query", "inertia", "fetch"
    */
    'transport' => env('TABULA_TRANSPORT', 'tanstack-query'),

    /*
    |--------------------------------------------------------------------------
    | Default Query & Pagination Settings
    |--------------------------------------------------------------------------
    */
    'defaults' => [
        'pagination_mode' => 'offset',
        'count_strategy' => 'exact',
        'count_cap' => 10000,
        'count_cache_ttl' => 60,
        'read_connection' => null,
        'force_write_after_mutation' => true,
        'per_page' => 10,
        'per_page_options' => [10, 25, 50],
        'max_page' => null, // null = unlimited pages, or integer >= 1 to cap maximum offset page
        'clamp_out_of_range_page' => false,
        'multi_sort' => false,
        'max_sort_columns' => 3,
        'search_debounce_ms' => 250,
        'search_max_length' => 100,
        'density' => 'comfortable',
        'column_resizing' => true,
        'keyboard_navigation' => false,
        'tab_counts' => 'auto',
        'strict_api_validation' => true,
        'invalid_web_query_behavior' => 'fallback',
        'url_history_mode' => 'replace',
        'pin_selected_rows' => true,
        'date_window_max_rows' => 500,
        'top_scrollbar' => false,
        'max_height' => null,
        'virtualize' => false,
        'virtual_chunk_size' => 200,
        'virtual_row_height' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Expandable Rows & Nested Sub-Tables
    |--------------------------------------------------------------------------
    */
    'expandable' => [
        'max_nesting_depth' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Imports, Snapshots, Undo, Locking & Localization
    |--------------------------------------------------------------------------
    */
    'imports' => [
        'disk' => env('TABULA_IMPORT_DISK', 'local'),
        'path' => 'tabula/imports',
        'max_file_size_kb' => 10240,
        'max_rows' => 25000,
        'auto_queue_threshold' => 1000,
        'ttl_minutes' => 60,
    ],
    'snapshots' => [
        'driver' => 'cache',
        'cache_store' => null,
        'table' => 'tabula_shareable_snapshots',
        'default_ttl_days' => 30,
    ],
    'undo' => [
        'cache_store' => null,
        'default_ttl_seconds' => 30,
    ],
    'locking' => [
        'cache_store' => null,
        'default_ttl_seconds' => 60,
        'default_heartbeat_seconds' => 20,
    ],
    'localization' => [
        'rtl_locales' => ['ar', 'he', 'fa', 'ur'],
        'timezone_resolver' => null,
    ],
    'charts' => [
        'max_buckets' => 60,
    ],
    'actions' => [
        'allowed_artisan_commands' => null,
    ],
    'cache' => [
        'store' => null,
        'prefix' => 'tabula:cache',
        'default_ttl_seconds' => 60,
    ],
    'theme' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Global Table Plugins
    |--------------------------------------------------------------------------
    */
    'plugins' => [],

    /*
    |--------------------------------------------------------------------------
    | Production Guardrails, Idempotency, Observability & Queues
    |--------------------------------------------------------------------------
    */
    'guardrails' => [
        'max_execution_ms' => null,
        'max_filter_count' => 20,
        'max_search_terms' => 10,
    ],
    'idempotency' => [
        'enabled' => true,
        'cache_store' => null,
        'ttl_seconds' => 600,
        'lock_seconds' => 30,
    ],
    'observability' => [
        'events' => true,
        'slow_threshold_ms' => 500,
        'log_channel' => null,
        'pulse' => false,
    ],
    'queue' => [
        'tenancy_initializer' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | TypeScript Codegen & Dev Telemetry
    |--------------------------------------------------------------------------
    */
    'typegen' => [
        'paths' => [app_path('Tables')],
        'output' => resource_path('js/types/tabula.d.ts'),
    ],
    'debug' => env('TABULA_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Preferences & Saved Views Store Driver
    |--------------------------------------------------------------------------
    | Supported: "null", "client", "session", "database", or custom driver name
    */
    'preferences' => [
        'driver' => env('TABULA_PREFERENCE_DRIVER', 'client'),
        'allow_saved_views' => true,
        'allow_shared_views' => false,
        'max_views_per_user_per_table' => 25,
        'drivers' => [
            'client' => [
                'storage_prefix' => 'tabula',
            ],
            'session' => [
                'key_prefix' => 'tabula.prefs',
            ],
            'database' => [
                'connection' => null,
                'preferences_table' => 'tabula_user_preferences',
                'views_table' => 'tabula_saved_views',
                'scope_resolver' => null,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Query State Persistence Driver (Filters / Sort / Page Memory)
    |--------------------------------------------------------------------------
    | Supported: "url", "session", "database", or custom driver name
    */
    'state' => [
        'driver' => env('TABULA_STATE_DRIVER', 'url'),
        'drivers' => [
            'session' => [
                'key_prefix' => 'tabula.state',
                'persist_page' => false,
            ],
            'database' => [
                'connection' => null,
                'table' => 'tabula_user_states',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Export Configuration & Drivers
    |--------------------------------------------------------------------------
    */
    'exports' => [
        'default_format' => 'csv',
        'mode' => 'auto',
        'auto_queue_threshold' => 2000,
        'chunk_size' => 1000,
        'max_rows' => 100000,
        'sanitize_formulas' => true,
        'schedules' => [],
        'queue' => [
            'connection' => null,
            'queue' => 'default',
            'disk' => env('TABULA_EXPORT_DISK', 'local'),
            'path' => 'tabula/exports',
            'ttl_minutes' => 60,
            'status_store' => 'cache',
            'cache_store' => null,
        ],
        'drivers' => [
            'csv' => [
                'driver' => CsvExportDriver::class,
                'delimiter' => ',',
                'enclosure' => '"',
                'include_bom' => true,
            ],
            'xlsx' => [
                'driver' => OpenSpoutXlsxDriver::class,
                'sheet_name' => 'Export',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Security & Row Key Encryption
    |--------------------------------------------------------------------------
    | Supported drivers: "encrypted", "laravel_crypt", "plain", or custom driver
    */
    'security' => [
        'row_key_encoder' => env('TABULA_ROW_KEY_ENCODER', 'encrypted'),
        'bind_row_keys_to_table' => true,
        'bind_row_keys_to_route_scope' => true,
        'bind_row_keys_to_user' => false,
        'encrypt_inertia_history' => 'auto',
    ],

    /*
    |--------------------------------------------------------------------------
    | Schema-Constrained AI Assistant Adapter (Opt-In)
    |--------------------------------------------------------------------------
    | Supported drivers: "null", "array", "gemini", or custom via Tabula::extendAiDriver()
    */
    'ai' => [
        'driver' => env('TABULA_AI_DRIVER', 'null'),
        'expose_error_details' => (bool) env('TABULA_AI_EXPOSE_ERROR_DETAILS', false),
        'max_prompt_length' => 500,
        'max_quick_create_snippet_length' => 2000,
        'max_output_tokens' => 1024,
        'multi_turn_max_turns' => 5,
        'max_pin_rows' => 10,
        'max_compare_rows' => 4,
        'batch_edit_max_changes' => null,
        'cache_store' => null,
        'cache_ttl_seconds' => 300,
        'summary_cache_ttl_seconds' => 120,
        'quick_create_cache_ttl_seconds' => 0,
        'outlier_cache_ttl_seconds' => 120,
        'outlier_max_execution_ms' => 3000,
        'what_if_cache_ttl_seconds' => 120,
        'what_if_max_rows' => 25000,
        'formula_preview_rows' => (int) env('TABULA_AI_FORMULA_PREVIEW_ROWS', 5),
        'diagnostics_cache_ttl_seconds' => 60,
        'diagnostics_max_execution_ms' => 3000,
        'daily_limit' => null,
        'multi_language' => false,
        'response_locale_mode' => 'table_locale',
        'allowed_response_locales' => [],
        'actions' => [
            'ttl_seconds' => 300,
            'default_per_page' => 25,
            'max_per_page' => 100,
            'max_affected_rows' => 2000,
            'hard_max_affected_rows' => 10000,
            'max_preview_columns' => 6,
            'max_row_candidates' => 200,
            'require_typed_confirm_for_danger' => true,
            'read_only_transaction' => true,
        ],
        'row_drill_down_candidate_limit' => 10, // bounded candidate scan window for policy-filtered top-row resolution (hard ceiling 20)
        'approval_triage' => [
            'cache_ttl_seconds' => 60,
            'handoff_ttl_seconds' => 300,
            'due_soon_hours' => 24,
            'max_scan_rows' => 2000,
            'hard_max_scan_rows' => 10000,
            'read_only_transaction' => true,
        ],
        'voice_max_duration_seconds' => 30,
        'prompt_library' => [
            'driver' => env('TABULA_AI_PROMPT_LIBRARY_DRIVER', 'null'),
            'allow_shared_prompts' => false,
            'max_prompts_per_user_per_table' => 25,
            'max_shared_prompts_per_table' => 50,
            'drivers' => [
                'null' => [],
                'array' => [],
                'cache' => [
                    'cache_store' => null,
                    'ttl_days' => 365,
                ],
                'database' => [
                    'connection' => null,
                    'table' => 'tabula_ai_prompt_templates',
                    'scope_resolver' => null,
                ],
            ],
        ],
        'token_budgets' => [
            // Strictly opt-in: false by default (zero store reads/writes when disabled)
            'enabled' => (bool) env('TABULA_AI_TOKEN_BUDGETS_ENABLED', false),

            // Supported: "cache" (zero migrations, default when enabled), "database" (optional migration),
            // "array" (testing), "null", or custom via Tabula::extendAiTokenBudgetStore()
            'store' => env('TABULA_AI_TOKEN_BUDGET_STORE', 'cache'),

            // Calendar timezone for daily/monthly window resets (UTC recommended for billing consistency)
            'timezone' => env('TABULA_AI_TOKEN_BUDGET_TIMEZONE', 'UTC'),

            // Global default token limits (null = unlimited for that scope)
            'limits' => [
                'user_daily' => env('TABULA_AI_USER_DAILY_TOKENS') !== null
                    ? (int) env('TABULA_AI_USER_DAILY_TOKENS')
                    : null,
                'user_monthly' => env('TABULA_AI_USER_MONTHLY_TOKENS') !== null
                    ? (int) env('TABULA_AI_USER_MONTHLY_TOKENS')
                    : null,
                'tenant_daily' => env('TABULA_AI_TENANT_DAILY_TOKENS') !== null
                    ? (int) env('TABULA_AI_TENANT_DAILY_TOKENS')
                    : null,
                'tenant_monthly' => env('TABULA_AI_TENANT_MONTHLY_TOKENS') !== null
                    ? (int) env('TABULA_AI_TENANT_MONTHLY_TOKENS')
                    : null,
            ],

            // Soft-warning threshold percentage (1–99, or null to disable threshold alerts)
            'warning_threshold_percent' => 80,

            // Pre-flight reservation settings to prevent concurrent Octane/worker burst overspend
            'reserve_estimated_tokens' => true,
            'min_reserve_tokens' => 256,
            'reservation_ttl_seconds' => 120,
            'chars_per_token' => 4,

            // Token weighting mode: "total" (1x total_tokens) or "weighted" (custom multipliers)
            'weighting' => [
                'mode' => 'total', // 'total' | 'weighted'
                'input_weight' => 1.0,
                'output_weight' => 1.0,
                'thought_weight' => 1.0,
                'cached_weight' => 0.25,
            ],

            // Behavior when a tenant limit is configured but tenant resolver returns null: 'reject' | 'skip'
            'missing_tenant_behavior' => 'reject',

            // Optional invokable class-string or Closure(Request): string|int|null
            // Falls back to Tabula::resolveTenantUsing() and PreferenceManager::resolveTenantScope()
            'tenant_resolver' => null,

            'stores' => [
                'cache' => [
                    'cache_store' => null, // falls back to tabula.ai.cache_store -> tabula.cache.store -> default
                    'prefix' => 'tabula:ai:budget',
                    'lock_seconds' => 10,
                    'lock_wait_seconds' => 3,
                ],
                'database' => [
                    'connection' => null,
                    'table' => 'tabula_ai_token_usage',
                    'retention_days' => 90, // used by php artisan tabula:prune
                ],
            ],
        ],
        'drivers' => [
            'null' => [],
            'array' => [],
            'gemini' => [
                'api_key' => env('GEMINI_API_KEY'),
                'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
                'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
                'name' => env('GEMINI_NAME'),
                'project_name' => env('GEMINI_PROJECT_NAME'),
                'project_number' => env('GEMINI_PROJECT_NUMBER'),
                'timeout_seconds' => (int) env('TABULA_AI_GEMINI_TIMEOUT', 20),
                'connect_timeout_seconds' => (int) env('TABULA_AI_GEMINI_CONNECT_TIMEOUT', 5),
                'temperature' => (float) env('TABULA_AI_GEMINI_TEMPERATURE', 0.1),
                'max_output_tokens' => (int) env('TABULA_AI_GEMINI_MAX_OUTPUT_TOKENS', 2048),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Routing Defaults
    |--------------------------------------------------------------------------
    */
    'routing' => [
        'middleware' => ['web'],
        'export_throttle' => '10,1',
        'filter_options_throttle' => '60,1',
        'ai_throttle' => '20,1',
        'ai_action_propose_throttle' => 20,
        'ai_action_items_throttle' => 60,
        'ai_approval_triage_throttle' => null,
    ],
];
