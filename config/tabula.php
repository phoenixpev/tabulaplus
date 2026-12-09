<?php

declare(strict_types=1);
use Tabula\Automations\Channels\MailDeliveryChannel;
use Tabula\Automations\Channels\NotificationDeliveryChannel;
use Tabula\Automations\Mail\ScheduledExportReadyMail;
use Tabula\Automations\Mail\TableAlertTriggeredMail;
use Tabula\Automations\Notifications\ScheduledExportReadyNotification;
use Tabula\Automations\Notifications\TableAlertTriggeredNotification;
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
        'require_scoped_auto_lookups' => false,
        'xlsx' => [
            'max_sheets' => 20,
            'max_child_rows' => 100000,
            'max_matrix_cells' => 500000,
            'max_uncompressed_xml_bytes' => 52428800,
        ],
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
        'tenancy_finalizer' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Automations (Scheduled Reports & Threshold Alerts)
    |--------------------------------------------------------------------------
    */
    'automations' => [
        'owner_active_resolver' => null,
        'max_consecutive_failures' => 5,
        'test_throttle_per_minute' => 5,
        'channels' => [
            'mail' => [
                'driver' => MailDeliveryChannel::class,
                'attach_under_bytes' => 5 * 1024 * 1024,
                'mailable' => ScheduledExportReadyMail::class,
                'alert_mailable' => TableAlertTriggeredMail::class,
            ],
            'notification' => [
                'driver' => NotificationDeliveryChannel::class,
                'notification' => ScheduledExportReadyNotification::class,
                'alert_notification' => TableAlertTriggeredNotification::class,
            ],
        ],
    ],

    'scheduled_reports' => [
        'driver' => env('TABULA_SCHEDULED_REPORTS_DRIVER', 'null'),
        'max_per_user_per_table' => 5,
        'max_per_tenant' => null,
        'min_interval_minutes' => 60,
        'max_recipients' => 5,
        'allow_run_now' => true,
        'drivers' => [
            'database' => [
                'connection' => null,
                'table' => 'tabula_scheduled_exports',
                'scope_resolver' => null,
            ],
        ],
    ],

    'alerts' => [
        'driver' => env('TABULA_ALERTS_DRIVER', 'null'),
        'definitions' => [],
        'max_per_user_per_table' => 10,
        'max_per_tenant' => null,
        'min_interval_minutes' => 60,
        'default_cooldown_minutes' => 60,
        'min_cooldown_minutes' => 15,
        'max_recipients' => 5,
        'max_execution_ms' => 5000,
        'run_history_retention_days' => 30,
        'queue' => [
            'connection' => null,
            'queue' => 'default',
        ],
        'drivers' => [
            'database' => [
                'connection' => null,
                'alerts_table' => 'tabula_table_alerts',
                'runs_table' => 'tabula_alert_runs',
                'scope_resolver' => null,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | TypeScript Codegen, Schema Generator & Dev Telemetry
    |--------------------------------------------------------------------------
    */
    'typegen' => [
        'paths' => [app_path('Tables')],
        'output' => resource_path('js/types/tabula.d.ts'),
    ],
    'generator' => [
        'table_namespace' => 'App\\Tables',
        'table_path' => null, // Defaults to app_path('Tables') at runtime
        'model_paths' => null, // Defaults to [app_path('Models')] at runtime
        'extra_sensitive_patterns' => [],
        'async_options_row_threshold' => 50,
        'default_per_page' => 25,
        'per_page_options' => [10, 25, 50, 100],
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
        'xlsx' => [
            'max_slots' => 50,
            'max_matrix_options' => 100,
            'default_lookup_limit' => 500,
            'max_validation_rows' => 1000,
        ],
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
        'governance' => [
            'enabled' => env('TABULA_EXPORT_GOVERNANCE', false),
            'hash_salt' => env('TABULA_EXPORT_HASH_SALT'),
            'tenant_resolver' => null,
            'quota_store' => env('TABULA_EXPORT_QUOTA_STORE', 'cache'),
            'quota_cache_store' => null,
            'quota_database_connection' => null,
            'quota_table' => 'tabula_export_quota_events',
            'quota_fail_closed' => true,
            'approval_store' => env('TABULA_EXPORT_APPROVAL_STORE', 'cache'),
            'approval_cache_store' => null,
            'approval_database_connection' => null,
            'approval_table' => 'tabula_export_approvals',
            'approval_ttl_minutes' => 1440,
            'audit_store' => env('TABULA_EXPORT_AUDIT_STORE', 'event_only'),
            'audit_database_connection' => null,
            'audit_table' => 'tabula_export_audits',
            'audit_retention_days' => null,
            'defaults' => [
                'reason' => null,
                'quota' => null,
                'approval' => null,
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
    ],
];
