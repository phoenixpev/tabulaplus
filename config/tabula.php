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
    | Hierarchical / Tree-Grid View
    |--------------------------------------------------------------------------
    */
    'tree' => [
        'max_depth_limit' => 20,
        'max_eager_nodes_limit' => 10000,
        'max_children_per_page' => 500,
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
    'formatting' => [
        'enabled' => false,
        'max_rules_per_view' => 20,
        'max_condition_depth' => 2,
        'max_predicates_per_rule' => 10,
        'max_in_values' => 50,
    ],
    'actions' => [
        'allowed_artisan_commands' => null,
        'dry_run' => [
            'token_ttl_seconds' => 300,
            'max_evaluated_rows' => 2000,
            'hard_max_evaluated_rows' => 10000,
            'default_sample_limit' => 5,
            'hard_max_sample_limit' => 25,
            'read_only_transaction' => true,
        ],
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
    | Routing Defaults
    |--------------------------------------------------------------------------
    */
    'routing' => [
        'middleware' => ['web'],
        'export_throttle' => '10,1',
        'filter_options_throttle' => '60,1',
        'action_preview_throttle' => '30,1',
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Stage Approvals, Maker-Checker & Submission Drivers (Opt-In)
    |--------------------------------------------------------------------------
    */
    'approvals' => [
        'enabled' => false,
        'store' => env('TABULA_APPROVAL_STORE', 'null'),
        'submission_driver' => env('TABULA_APPROVAL_SUBMISSION_DRIVER', 'chain'),
        'retention_days' => null,
        'role_checker' => null,
        'drivers' => [
            'database' => [
                'connection' => null,
                'requests_table' => 'tabula_approval_requests',
                'steps_table' => 'tabula_approval_steps',
                'scope_resolver' => null,
            ],
            'json_column' => [
                'column' => 'approval_state',
            ],
        ],
        'submission_drivers' => [
            'chain' => [
                'allow_resubmit' => true,
                'withdraw_to_status' => 'draft',
            ],
            'status' => [
                'from_states' => ['draft', 'rejected'],
                'to_status' => 'pending',
                'withdraw_to_status' => 'draft',
                'submitted_by_column' => null,
                'submitted_at_column' => null,
                'note_column' => null,
            ],
            'null' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Optional Tenant Custom Fields
    |--------------------------------------------------------------------------
    */
    'custom_fields' => [
        'max_fields_per_table' => 50,
        'max_options_per_field' => 200,
        'table' => 'tabula_custom_fields',
        'connection' => null,
        'cache_store' => null,
        'cache_ttl_seconds' => 0,
    ],

    /*
    |--------------------------------------------------------------------------
    | Optional Safe User-Defined Formula Columns
    |--------------------------------------------------------------------------
    */
    'formulas' => [
        'max_columns_per_table' => 10,
        'max_expression_length' => 1024,
        'max_ast_depth' => 12,
        'max_ast_nodes' => 64,
        'max_string_length' => 4096,
        'table' => 'tabula_formula_columns',
        'connection' => null,
        'cache_store' => null,
        'cache_ttl_seconds' => 0,
    ],
];
