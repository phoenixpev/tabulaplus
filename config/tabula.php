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
use Tabula\Exports\Drivers\PdfExportDriver;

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
        'require_scoped_auto_lookups' => false,
        'xlsx' => [
            'max_sheets' => 20,
            'max_child_rows' => 100000,
            'max_matrix_cells' => 500000,
            'max_uncompressed_xml_bytes' => 52428800,
        ],
        'profiles' => [
            'driver' => env('TABULA_IMPORT_PROFILES_DRIVER', 'null'), // 'null' | 'array' | 'cache' | 'database' | custom
            'allow_team_sharing' => false,
            'auto_apply_threshold' => 0.85,
            'max_profiles_per_table' => 50,
            'max_per_user_per_table' => 25,
            'max_team_per_table' => 50,
            'max_default_value_length' => 255,
            'table' => 'tabula_import_mapping_profiles',
            'connection' => null,
            'cache_store' => null,
            'ttl_days' => 365,
            'scope_resolver' => null,
        ],
        'transforms' => [
            'max_transforms_per_column' => 5,
            'max_total_transforms_per_profile' => 50,
            'max_regex_pattern_length' => 512,
            'max_value_map_entries' => 200,
            'max_split_items' => 250,
            'max_default_value_length' => 255,
        ],
        'ingestion' => [
            'driver' => env('TABULA_IMPORT_INGESTION_DRIVER', 'null'), // 'null' | 'filesystem' | custom
            'allowed_disks' => null, // null = allow configured Laravel disks, or list<string>
            'stale_processing_minutes' => 60,
            'dedup_cache_store' => null,
            'dedup_window_hours' => 168,
            'retention_days' => null,
            'queue' => [
                'connection' => null,
                'queue' => 'default',
            ],
            'pipelines' => [],
        ],
    ],
    'snapshots' => [
        'driver' => 'cache',
        'cache_store' => null,
        'table' => 'tabula_shareable_snapshots',
        'default_ttl_days' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Immutable Period-Close / Sign-Off Frozen Dataset Snapshots (Opt-In)
    |--------------------------------------------------------------------------
    | Store drivers: "null" (default), "database", "array", or custom driver
    */
    'frozen_snapshots' => [
        'driver' => env('TABULA_FROZEN_SNAPSHOTS_DRIVER', 'null'),
        'mode' => 'auto', // auto | sync | queued
        'sync_row_threshold' => 2000,
        'chunk_size' => 500,
        'max_rows' => 50000,
        'hard_max_rows' => 250000,
        'max_snapshots_per_table' => null,
        'max_diff_rows' => 5000,
        'max_sortable_offset' => 10000,
        'default_retention_days' => null,
        'failed_capture_ttl_hours' => 24,
        'block_tampered_reads' => false,
        'pdf_fallback' => null,
        'blob' => [
            'driver' => env('TABULA_FROZEN_SNAPSHOTS_BLOB_DRIVER', 'filesystem'),
            'disk' => env('TABULA_FROZEN_SNAPSHOTS_DISK', 'local'),
            'path' => 'tabula/frozen-snapshots',
            'compression' => 'gzip', // gzip | none
            'worm_object_lock' => false,
            'worm_lock_mode' => 'GOVERNANCE', // GOVERNANCE | COMPLIANCE
        ],
        'signing' => [
            'active_key_id' => env('TABULA_FROZEN_SNAPSHOTS_KEY_ID', 'app-primary'),
            'keys' => [],
        ],
        'queue' => [
            'connection' => null,
            'queue' => 'default',
        ],
        'drivers' => [
            'database' => [
                'connection' => null,
                'table' => 'tabula_frozen_snapshots',
                'scope_resolver' => null,
            ],
        ],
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
        'tenancy_finalizer' => null,
        'tenant_list_resolver' => null,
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
            'slack' => [
                'enabled' => (bool) env('TABULA_CHANNEL_SLACK_ENABLED', false),
                'driver' => 'Tabula\Automations\Channels\SlackDeliveryChannel',
                'allowed_hosts' => ['hooks.slack.com', 'hooks.slack-gov.com'],
                'include_links' => true,
                'timeout_seconds' => 10,
                'max_retries' => 2,
                'targets' => [],
            ],
            'teams' => [
                'enabled' => (bool) env('TABULA_CHANNEL_TEAMS_ENABLED', false),
                'driver' => 'Tabula\Automations\Channels\TeamsDeliveryChannel',
                'allowed_hosts' => [
                    '*.webhook.office.com',
                    '*.logic.azure.com',
                    '*.powerplatform.com',
                    '*.environment.api.powerplatform.com',
                ],
                'include_links' => true,
                'timeout_seconds' => 10,
                'max_retries' => 2,
                'targets' => [],
            ],
            'webhook' => [
                'enabled' => (bool) env('TABULA_CHANNEL_WEBHOOK_ENABLED', false),
                'driver' => 'Tabula\Automations\Channels\WebhookDeliveryChannel',
                'allowed_hosts' => [],
                'require_signing' => true,
                'timeout_seconds' => 10,
                'max_retries' => 3,
                'targets' => [],
            ],
            'storage_drop' => [
                'enabled' => (bool) env('TABULA_CHANNEL_STORAGE_DROP_ENABLED', false),
                'driver' => 'Tabula\Automations\Channels\StorageDropDeliveryChannel',
                'allowed_disks' => null,
                'targets' => [],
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
            'pdf' => [
                'driver' => env('TABULA_PDF_DRIVER', PdfExportDriver::class),
                'renderer' => env('TABULA_PDF_RENDERER', 'pure_php'),
                'paper' => env('TABULA_PDF_PAPER', 'a4'),
                'orientation' => env('TABULA_PDF_ORIENTATION', 'auto'),
                'max_rows' => (int) env('TABULA_PDF_MAX_ROWS', 5000),
                'hard_max_rows' => 25000,
                'brand_color' => '#1e293b',
                'accent_color' => '#3b82f6',
                'logo_path' => null,
                'allowed_logo_directories' => null,
                'max_logo_bytes' => 524_288,
                'footer_text' => null,
                'include_active_filters' => true,
                'include_summaries' => true,
                'repeat_headers' => true,
                'page_numbers' => true,
                'gotenberg' => [
                    'base_url' => env('TABULA_GOTENBERG_URL'),
                    'timeout_seconds' => (int) env('TABULA_GOTENBERG_TIMEOUT', 30),
                    'auth_token' => env('TABULA_GOTENBERG_TOKEN'),
                    'allow_insecure_http' => (bool) env('TABULA_GOTENBERG_ALLOW_HTTP', false),
                    'allowed_hosts' => null,
                    'max_response_bytes' => 52_428_800,
                ],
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
        'strict_batch_cell_editing_gate' => (bool) env('TABULA_STRICT_BATCH_CELL_EDITING_GATE', false),
        'outbound' => [
            'require_https' => (bool) env('TABULA_OUTBOUND_REQUIRE_HTTPS', true),
            'allow_private_networks' => (bool) env('TABULA_OUTBOUND_ALLOW_PRIVATE_NETWORKS', false),
            'connect_timeout_seconds' => (int) env('TABULA_OUTBOUND_CONNECT_TIMEOUT', 5),
            'timeout_seconds' => (int) env('TABULA_OUTBOUND_TIMEOUT', 10),
            'max_timeout_seconds' => 30,
            'max_response_bytes' => 4096,
        ],
        'break_glass' => [
            'default_ttl_seconds' => 30,
            'max_ttl_seconds' => 300,
            'reason_required' => true,
            'reason_min_length' => 10,
            'reason_max_length' => 500,
            'reason_codes' => [
                'support_ticket' => ['label' => 'Customer support / incident ticket', 'requires_note' => true],
                'fraud_review' => ['label' => 'Fraud or compliance investigation', 'requires_note' => true],
                'billing_dispute' => ['label' => 'Billing verification', 'requires_note' => true],
                'other' => ['label' => 'Other (specify)', 'requires_note' => true],
            ],
            'audit_store' => env('TABULA_BREAK_GLASS_AUDIT_STORE', 'log'),
            'log_channel' => env('TABULA_BREAK_GLASS_LOG_CHANNEL'),
            'database_connection' => env('TABULA_BREAK_GLASS_DB_CONNECTION'),
            'audit_table' => 'tabula_pii_reveal_audits',
            'retention_days' => 365,
            'store_ip' => true,
            'store_user_agent_hash' => true,
            'record_denied' => true,
            'rate_limit' => [
                'driver' => env('TABULA_BREAK_GLASS_RATE_LIMITER', 'cache'),
                'cache_store' => null,
                'fail_closed' => true,
                'max_reveals' => 20,
                'decay_seconds' => 3600,
                'scope' => 'user_table',
            ],
            'step_up' => [
                'enabled' => false,
                'max_age_seconds' => 900,
                'reauth_url' => null,
                'confirmed_at_resolver' => null,
            ],
            'tenant_resolver' => null,
        ],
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
        'value_hints' => [
            'max_values' => 12,
            'ttl_seconds' => 900,
            'min_occurrences' => 2,
        ],
        'clarification_chips' => [
            'confidence_threshold' => 0.6,
        ],
        'dry_run_preview' => [
            'max_scan_rows' => env('TABULA_AI_DRY_RUN_MAX_SCAN_ROWS', 5000),
            'max_execution_ms' => env('TABULA_AI_DRY_RUN_MAX_EXECUTION_MS'), // null ⇒ inherit guardrails
            'cache_ttl_seconds' => env('TABULA_AI_DRY_RUN_CACHE_TTL', 0),
        ],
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
        /*
        |----------------------------------------------------------------------
        | Per-Capability Model Tiering (FEAT-48) — inert when all null/[]
        |----------------------------------------------------------------------
        | Resolution order: AiConfig::modelTier() -> capabilities.<capability>
        | -> tiers.<default tier for capability> -> default -> null (driver default).
        */
        'model_tiers' => [
            'default' => env('TABULA_AI_MODEL_DEFAULT'), // null = use drivers.<driver>.model

            'tiers' => [
                'routing' => env('TABULA_AI_MODEL_ROUTING'),     // cheap, small structured JSON
                'fast' => env('TABULA_AI_MODEL_FAST'),           // bulk / summarization
                'reasoning' => env('TABULA_AI_MODEL_REASONING'), // simulation / investigation
            ],

            // Per-capability override. Value is a tier name ('fast') or a literal model id.
            'capabilities' => [
                // 'query' => 'routing',
                // 'what_if_simulation' => 'reasoning',
                // 'summarize' => 'gemini-3.5-flash',
            ],
        ],
        /*
        |----------------------------------------------------------------------
        | Telemetry Events & Optional Outcome Feedback (FEAT-48)
        |----------------------------------------------------------------------
        */
        'telemetry' => [
            // Dispatches TableAiProposalGenerated + TableAiSchemaFallbackTriggered.
            'enabled' => (bool) env('TABULA_AI_TELEMETRY_ENABLED', false),

            // Enables POST .../ai/feedback (applied | undone | discarded).
            'feedback' => (bool) env('TABULA_AI_FEEDBACK_ENABLED', false),

            // How long a proposal_id stays pingable. Bounded 5..1440.
            'feedback_ttl_minutes' => 30,

            // Registry cache store; null inherits tabula.ai.cache_store -> tabula.cache.store.
            'cache_store' => null,

            // Reserved: no raw-prompt persistence code path exists in v1.
            'redact_prompts' => true,
        ],
        /*
        |----------------------------------------------------------------------
        | Golden Prompt Eval Harness (FEAT-48) — console only
        |----------------------------------------------------------------------
        */
        'eval' => [
            'path' => base_path('tabula/ai-evals'),
            'default_dataset' => 'golden',
            'max_cases' => 200,
            'fail_on_regression' => true,
            'thresholds' => [
                'min_accuracy' => null,                // 0.0..1.0
                'max_schema_fallback_rate' => null,    // 0.0..1.0
                'max_p95_latency_ms' => null,
                'max_total_tokens' => null,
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
        'action_preview_throttle' => '30,1',
        'reveal_throttle' => env('TABULA_REVEAL_THROTTLE', '30,1'),
        'reveal_copy_throttle' => env('TABULA_REVEAL_COPY_THROTTLE', '60,1'),
        'ai_throttle' => '20,1',
        'ai_action_propose_throttle' => 20,
        'ai_action_items_throttle' => 60,
        'ai_approval_triage_throttle' => null,
        'ai_feedback_throttle' => '60,1',
        'history_throttle' => '60,1',
        'history_revert_throttle' => '30,1',
        'frozen_snapshot_capture_throttle' => '10,1',
        'frozen_snapshot_read_throttle' => '60,1',
        'comments_mentions_throttle' => '60,1',
        'feeds_read_throttle' => '30,1',
        'feeds_manage_throttle' => '20,1',
        'portal_read_throttle' => '60,1',
        'portal_write_throttle' => '30,1',
        'portal_otp_throttle' => '5,15',
        'hygiene_throttle' => '60,1',
        'hygiene_scan_throttle' => '10,1',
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

    /*
    |--------------------------------------------------------------------------
    | Field-Level Change History, Row Diff & Optional Field Revert (Opt-In)
    |--------------------------------------------------------------------------
    | Supported drivers: "null", "array", "database", "spatie", "owen_it", or custom
    */
    'change_history' => [
        'enabled' => env('TABULA_CHANGE_HISTORY_ENABLED', false),
        'driver' => env('TABULA_CHANGE_HISTORY_DRIVER', 'null'),
        'per_page' => 20,
        'retention_days' => null, // null = retain indefinitely; integer >= 1 pruned by tabula:prune
        'store_ip' => true,
        'store_user_agent' => false,
        'show_ip' => false,
        'show_user_agent' => false,
        'anonymize_ip' => false,
        'store_redacted_for_sensitive' => true,
        'max_snapshot_walk_entries' => 500,
        'default_excluded_attributes' => [
            'password',
            'remember_token',
            'two_factor_secret',
            'two_factor_recovery_codes',
            'api_token',
            'secret',
            'created_at',
            'updated_at',
            'deleted_at',
        ],
        'drivers' => [
            'database' => [
                'connection' => null,
                'table' => 'tabula_change_history',
                'scope_resolver' => null,
            ],
            'spatie' => [
                'log_name' => null,
                'model' => null,
                'record_tabula_writes' => false,
            ],
            'owen_it' => [
                'model' => null,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Contextual Row & Cell Comments (Opt-In)
    |--------------------------------------------------------------------------
    | Supported drivers: "null" (disabled), "database", "array", or custom via Tabula::extendCommentStore()
    */
    'comments' => [
        'driver' => env('TABULA_COMMENTS_DRIVER', 'null'),
        'mention_resolver' => null, // class-string<MentionCandidateResolver> or null
        'actor_profile_resolver' => null, // invokable class-string returning array|object|null
        'max_body_length' => 2000,
        'max_mentions_per_comment' => 10,
        'max_comments_per_row' => 500,
        'max_replies_per_thread' => 100,
        'edit_window_minutes' => 15,
        'prune_deleted_after_days' => null, // null = keep soft-deleted rows indefinitely; int >= 1 = purge in tabula:prune
        'drivers' => [
            'database' => [
                'connection' => null,
                'comments_table' => 'tabula_comments',
                'mentions_table' => 'tabula_comment_mentions',
                'reads_table' => 'tabula_comment_reads',
                'scope_resolver' => null, // Closure|class-string|null; falls back to PreferenceManager tenant scope
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Inline Document / Attachment Preview & Row Uploads (Opt-In)
    |--------------------------------------------------------------------------
    */
    'attachments' => [
        'enabled' => false,
        'disk' => env('TABULA_ATTACHMENT_DISK', 'local'),
        'directory' => 'tabula/attachments',
        'visibility' => 'private',
        'default_provider' => 'json_column',
        'url_strategy' => 'proxy',
        'allowed_mimes' => [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'image/avif',
            'application/pdf',
            'text/plain',
            'text/csv',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/msword',
            'application/vnd.ms-excel',
            'application/vnd.ms-powerpoint',
            'application/zip',
        ],
        'max_file_size_kb' => 10240,
        'hard_max_file_size_kb' => 51200,
        'max_files_per_row' => 20,
        'signed_url_ttl_seconds' => 300,
        'max_image_pixels' => 25000000,
        'max_zip_entries' => 1000,
        'max_zip_uncompressed_bytes' => 52428800,
        'max_text_preview_bytes' => 524288,
        'throttle_upload' => '30,1',
        'throttle_delete' => '30,1',
        'throttle_download' => '120,1',
        'scan' => [
            'driver' => env('TABULA_ATTACHMENT_SCAN_DRIVER', 'null'),
            'strict' => true,
            'timeout_ms' => 5000,
            'clamav' => [
                'socket' => env('TABULA_CLAMAV_SOCKET', 'unix:///var/run/clamav/clamd.ctl'),
                'host' => env('TABULA_CLAMAV_HOST', '127.0.0.1'),
                'port' => (int) env('TABULA_CLAMAV_PORT', 3310),
                'chunk_bytes' => 8192,
            ],
        ],
        'thumbnails' => [
            'enabled' => true,
            'width' => 128,
            'height' => 128,
            'max_source_bytes' => 10485760,
            'cache_ttl_seconds' => 300,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Optional Period-over-Period Comparison Overlay
    |--------------------------------------------------------------------------
    */
    'period_comparison' => [
        'max_window_days' => 366,
        'hard_max_window_days' => 1096,
        'max_sparkline_buckets' => 14,
        'max_group_comparison_groups' => 100,
        'max_row_matcher_keys' => 250,
        'default_infinity_cap_percent' => 999.9,
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Level Row Grouping
    |--------------------------------------------------------------------------
    */
    'grouping' => [
        'max_levels' => 3,
        'hard_max_levels' => 5,
        'max_groups' => 500,
        'max_custom_summary_nodes' => 50,
    ],

    /*
    |--------------------------------------------------------------------------
    | Interactive Pivot / Cross-Tab View
    |--------------------------------------------------------------------------
    */
    'pivot' => [
        'max_row_dimensions' => 3,
        'hard_max_row_dimensions' => 3,
        'max_col_dimensions' => 2,
        'hard_max_col_dimensions' => 2,
        'max_measures' => 4,
        'hard_max_measures' => 6,
        'max_rows' => 200,
        'hard_max_rows' => 500,
        'max_columns' => 50,
        'hard_max_columns' => 100,
        'max_cells' => 10000,
        'hard_max_cells' => 25000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Currency FX Normalization (Opt-In)
    |--------------------------------------------------------------------------
    | Supported drivers: "null", "static", or custom via Tabula::extendFxRateProvider()
    */
    'fx' => [
        'driver' => env('TABULA_FX_DRIVER', 'null'),
        'default_reporting_currency' => env('TABULA_FX_REPORTING_CURRENCY'),
        'cache' => [
            'enabled' => (bool) env('TABULA_FX_CACHE_ENABLED', true),
            'store' => env('TABULA_FX_CACHE_STORE'),
            'prefix' => 'tabula:fx',
            'ttl_seconds' => (int) env('TABULA_FX_CACHE_TTL', 3600),
            'stale_while_error' => (bool) env('TABULA_FX_STALE_WHILE_ERROR', true),
            'stale_ttl_seconds' => (int) env('TABULA_FX_STALE_TTL', 86400),
            'vary_by_tenant' => false,
        ],
        'max_distinct_currencies' => 200,
        'max_distinct_rate_pairs' => 500,
        'sql_case_pair_threshold' => 100,
        'max_in_memory_rows' => 50000,
        'drivers' => [
            'null' => [],
            'static' => [
                'rates' => [],
                'base_currency' => null,
                'allow_inverse' => true,
                'source' => 'static',
                'as_of' => null,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | External API & Analytical Warehouse DataSources
    |--------------------------------------------------------------------------
    */
    'datasources' => [
        'http' => [
            'ssrf_protection' => (bool) env('TABULA_HTTP_DS_SSRF_PROTECTION', true),
            'allow_insecure_http' => (bool) env('TABULA_HTTP_DS_ALLOW_INSECURE_HTTP', false),
            'allowed_hosts' => null,
            'allowed_ports' => [443],
            'default_timeout_seconds' => (int) env('TABULA_HTTP_DS_TIMEOUT', 10),
            'default_connect_timeout_seconds' => (int) env('TABULA_HTTP_DS_CONNECT_TIMEOUT', 5),
            'hard_max_timeout_seconds' => 60,
            'max_response_bytes' => (int) env('TABULA_HTTP_DS_MAX_BYTES', 5_242_880),
            'hard_max_response_bytes' => 20_971_520,
            'max_redirects' => 0,
            'cache_store' => null,
        ],
        'connections' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Live Read-Only Data Feeds (Opt-In)
    |--------------------------------------------------------------------------
    | Store drivers: "cache" (default), "null", "array", "database", or custom
    */
    'feeds' => [
        'driver' => env('TABULA_FEEDS_DRIVER', 'cache'),
        'default_max_rows' => 1000,
        'hard_max_rows' => 5000,
        'default_ttl_days' => 90,
        'max_ttl_days' => 365,
        'max_feeds_per_user_per_table' => 10,
        'default_cache_ttl_seconds' => 300,
        'prune_after_days' => 30,
        'middleware' => [],
        'excluded_middleware' => [
            'auth',
            'auth:web',
            'auth:sanctum',
            'verified',
            'Illuminate\Auth\Middleware\Authenticate',
            'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
            'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
            'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
            'Illuminate\Cookie\Middleware\EncryptCookies',
            'Illuminate\Session\Middleware\StartSession',
            'Illuminate\View\Middleware\ShareErrorsFromSession',
        ],
        'drivers' => [
            'cache' => [
                'cache_store' => null,
                'prefix' => 'tabula:feeds',
            ],
            'database' => [
                'connection' => null,
                'table' => 'tabula_data_feeds',
                'scope_resolver' => null,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Scoped Interactive Partner Portals (Opt-In)
    |--------------------------------------------------------------------------
    | Store drivers: "cache" (default), "null", "array", "database", or custom
    */
    'partner_portals' => [
        'driver' => env('TABULA_PARTNER_PORTALS_DRIVER', 'cache'),
        'cookie_name' => env('TABULA_PORTAL_COOKIE_NAME', 'tabula_portal_session'),
        'cookie_same_site' => 'lax',
        'default_ttl_days' => 14,
        'max_ttl_days' => 90,
        'default_session_ttl_minutes' => 60,
        'otp_ttl_seconds' => 600,
        'otp_max_attempts' => 5,
        'otp_resend_cooldown_seconds' => 60,
        'otp_mail_class' => 'Tabula\Portals\Mail\PartnerPortalOtpMail',
        'prune_after_days' => 30,
        'middleware' => [],
        'excluded_middleware' => [
            'auth',
            'auth:web',
            'auth:sanctum',
            'verified',
            'Illuminate\Auth\Middleware\Authenticate',
            'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
            'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
            'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
            'Illuminate\Cookie\Middleware\EncryptCookies',
        ],
        'drivers' => [
            'cache' => [
                'cache_store' => null,
                'prefix' => 'tabula:portals',
            ],
            'database' => [
                'connection' => null,
                'grants_table' => 'tabula_partner_portals',
                'sessions_table' => 'tabula_partner_portal_sessions',
                'scope_resolver' => null,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Row-Trigger Automations (Opt-In)
    |--------------------------------------------------------------------------
    | Store drivers: "cache" (default), "database", "array", "null"
    */
    'row_triggers' => [
        'enabled' => (bool) env('TABULA_ROW_TRIGGERS_ENABLED', true),
        'store' => env('TABULA_ROW_TRIGGERS_STORE', 'cache'),
        'cache_store' => null,
        'max_depth' => 3,
        'hard_max_depth' => 5,
        'max_consecutive_failures' => 5,
        'run_history_retention_days' => 30,
        'sla_default_max_scan_rows' => 1000,
        'sla_hard_max_scan_rows' => 5000,
        'queue' => [
            'connection' => null,
            'queue' => 'default',
        ],
        'drivers' => [
            'database' => [
                'connection' => null,
                'runs_table' => 'tabula_trigger_runs',
                'scope_resolver' => null,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Duplicate Detection & Data-Hygiene Rules (Opt-In)
    |--------------------------------------------------------------------------
    | Store drivers: "cache" (default), "database", "array", "null"
    */
    'hygiene' => [
        'store' => env('TABULA_HYGIENE_STORE', 'cache'),
        'mode' => 'auto',
        'sync_row_threshold' => 1000,
        'max_scan_rows' => 2000,
        'hard_max_scan_rows' => 10000,
        'max_clusters' => 50,
        'hard_max_clusters' => 200,
        'max_cluster_size' => 6,
        'max_block_size' => 50,
        'sorted_neighborhood_window' => 20,
        'max_execution_ms' => 3000,
        'cache_store' => null,
        'cache_ttl_seconds' => 300,
        'scan_status_ttl_minutes' => 60,
        'retention_days' => 30,
        'queue' => [
            'connection' => null,
            'queue' => 'default',
        ],
        'drivers' => [
            'database' => [
                'connection' => null,
                'issues_table' => 'tabula_hygiene_issues',
                'clusters_table' => 'tabula_duplicate_clusters',
                'scope_resolver' => null,
            ],
        ],
    ],
];
