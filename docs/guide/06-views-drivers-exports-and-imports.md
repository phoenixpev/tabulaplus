# Views, Drivers, Exports & Imports

Server tables rarely live in isolation: users expect saved presets, team-locked views, shareable deep links, multi-table synchronization, compliant CSV/XLSX exports, and validated bulk imports without leaking records across tenants or unauthenticated guests. Tabula centralizes all persistence drivers, saved views, exports, imports, and database schemas behind swappable contracts and `config/tabula.php`.

---

## Configuration Reference (`config/tabula.php`)

Publish the config file via `php artisan vendor:publish --tag=tabula-config`:

<details>
<summary>Complete config/tabula.php top-level keys and defaults</summary>

| Key Path | Default | Purpose |
| --- | --- | --- |
| `tabula.transport` | `'tanstack-query'` (`TABULA_TRANSPORT`) | `'tanstack-query'`, `'inertia'`, or `'fetch'` |
| `tabula.defaults.*` | `offset`, `exact`, `per_page: 10`, `[10,25,50]`, `max_page: null`, `clamp_out_of_range_page: false`, `comfortable`, `replace`, `date_window_max_rows: 500`, `top_scrollbar: false`, `max_height: null`, `virtualize: false`, `virtual_chunk_size: 200`, `virtual_row_height: null` | Baseline defaults inherited by every `TableConfig` |
| `tabula.expandable.max_nesting_depth` | `2` | Maximum recursive sub-table depth |
| `tabula.tree.*` | `max_depth_limit: 20`, `max_eager_nodes_limit: 10000`, `max_children_per_page: 500` | Global `TreeGridView` depth, eager node, and child page caps |
| `tabula.preferences.*` | `driver: 'client'` (`TABULA_PREFERENCE_DRIVER`), `allow_saved_views: true`, `allow_shared_views: false`, `max_views_per_user_per_table: 25` | `PreferenceStore` driver + per-user saved view caps |
| `tabula.state.*` | `driver: 'url'` (`TABULA_STATE_DRIVER`), `session.persist_page: false` | `StateStore` driver (`url`, `session`, `database`, or custom) |
| `tabula.exports.*` | `csv`, `mode: 'auto'`, `auto_queue_threshold: 2000`, `chunk_size: 1000`, `max_rows: 100000`, `sanitize_formulas: true`, `xlsx` (`max_slots: 50`, `max_matrix_options: 100`, `default_lookup_limit: 500`, `max_validation_rows: 1000`), `drivers.pdf` (`driver: PdfExportDriver::class` (`TABULA_PDF_DRIVER`), `renderer: 'pure_php'` (`TABULA_PDF_RENDERER`), `paper: 'a4'` (`TABULA_PDF_PAPER`), `orientation: 'auto'` (`TABULA_PDF_ORIENTATION`), `max_rows: 5000` (`TABULA_PDF_MAX_ROWS`), `hard_max_rows: 25000`, `brand_color: '#1e293b'`, `accent_color: '#3b82f6'`, `logo_path: null`, `allowed_logo_directories: null`, `max_logo_bytes: 524288`, `footer_text: null`, `include_active_filters: true`, `include_summaries: true`, `repeat_headers: true`, `page_numbers: true`, `gotenberg.*`), `schedules: []` | Streaming CSV/XLSX/PDF drivers, branded PDF defaults (`pure_php`, `dompdf`, `gotenberg`), multi-sheet XLSX limits, queue disk/TTL/status store, scheduled cron exports |
| `tabula.exports.governance.*` | `enabled: false` (`TABULA_EXPORT_GOVERNANCE`), `quota_store: 'cache'`, `quota_fail_closed: true`, `approval_store: 'cache'`, `approval_ttl_minutes: 1440`, `audit_store: 'event_only'`, `audit_retention_days: null`, `defaults.*` | Opt-in export DLP/governance: reason capture, redaction profiles, quotas, dual-control approvals, audit ledger |
| `tabula.imports.*` | `disk: 'local'` (`TABULA_IMPORT_DISK`), `path: 'tabula/imports'`, `max_file_size_kb: 10240`, `max_rows: 25000`, `auto_queue_threshold: 1000`, `ttl_minutes: 60`, `require_scoped_auto_lookups: false`, `xlsx` (`max_sheets: 20`, `max_child_rows: 100000`, `max_matrix_cells: 500000`, `max_uncompressed_xml_bytes: 52428800`) | Temporary upload/preview/error storage, scoped lookup enforcement, and XLSX workbook zip-bomb/row limits |
| `tabula.imports.profiles.*` | `driver: 'null'` (`TABULA_IMPORT_PROFILES_DRIVER`), `allow_team_sharing: false`, `auto_apply_threshold: 0.85`, `max_profiles_per_table: 50`, `max_per_user_per_table: 25`, `max_team_per_table: 50`, `max_default_value_length: 255`, `table: 'tabula_import_mapping_profiles'`, `connection: null`, `cache_store: null`, `ttl_days: 365`, `scope_resolver: null` | Opt-in saved import mapping profile store (`'null'`, `'array'`, `'cache'`, `'database'`, or custom), auto-match threshold, and per-table/actor quotas |
| `tabula.imports.transforms.*` | `max_transforms_per_column: 5`, `max_total_transforms_per_profile: 50`, `max_regex_pattern_length: 512`, `max_value_map_entries: 200`, `max_split_items: 250`, `max_default_value_length: 255` | Complexity and ReDoS-prevention limits for `ImportTransformPipeline` cell transform chains |
| `tabula.imports.ingestion.*` | `driver: 'null'` (`TABULA_IMPORT_INGESTION_DRIVER`), `allowed_disks: null`, `stale_processing_minutes: 60`, `dedup_cache_store: null`, `dedup_window_hours: 168`, `retention_days: null`, `queue` (`connection: null`, `queue: 'default'`), `pipelines: []` | Opt-in automated drop-in file ingestion source (`'null'`, `'filesystem'`, or custom), deduplication, stale-claim recovery, retention, and pipeline definitions |
| `tabula.snapshots.*` | `driver: 'cache'`, `table: 'tabula_shareable_snapshots'`, `default_ttl_days: 30` | Shareable URL snapshot storage (`cache` or `database`) |
| `tabula.frozen_snapshots.*` | `driver: 'null'` (`TABULA_FROZEN_SNAPSHOTS_DRIVER`), `mode: 'auto'`, `sync_row_threshold: 2000`, `chunk_size: 500`, `max_rows: 50000`, `hard_max_rows: 250000`, `max_diff_rows: 5000`, `max_sortable_offset: 10000`, `default_retention_days: null`, `failed_capture_ttl_hours: 24`, `block_tampered_reads: false`, `pdf_fallback: null`, `blob.*` (`filesystem`, `gzip`, S3 Object Lock WORM options), `signing.*` (keyring + `active_key_id`), `queue.*` | Opt-in immutable period-close / sign-off frozen dataset snapshots (`'null'`, `'database'`, `'array'`, or custom store & blob drivers) |
| `tabula.undo.default_ttl_seconds` | `30` | Default undo token TTL |
| `tabula.locking.*` | `default_ttl_seconds: 60`, `default_heartbeat_seconds: 20` | Presence row lock lease timings |
| `tabula.localization.*` | `rtl_locales: ['ar', 'he', 'fa', 'ur']`, `timezone_resolver: null` | Auto RTL list and app-wide timezone callback |
| `tabula.charts.max_buckets` | `60` | Safety bucket limit per chart series |
| `tabula.formatting.*` | `enabled: false`, `max_rules_per_view: 20`, `max_condition_depth: 2`, `max_predicates_per_rule: 10`, `max_in_values: 50` | Global defaults and complexity caps for user-configurable conditional formatting rules |
| `tabula.period_comparison.*` | `max_window_days: 366`, `hard_max_window_days: 1096`, `max_sparkline_buckets: 14`, `max_group_comparison_groups: 100`, `max_row_matcher_keys: 250`, `default_infinity_cap_percent: 999.9` | Guardrails and query/bucket bounds for opt-in period-over-period comparison overlays |
| `tabula.grouping.*` | `max_levels: 3`, `hard_max_levels: 5`, `max_groups: 500`, `max_custom_summary_nodes: 50` | Multi-level `RowGroup` depth limits, leaf group truncation cap, and custom summary node budget |
| `tabula.pivot.*` | `max_row_dimensions: 3`, `hard_max_row_dimensions: 3`, `max_col_dimensions: 2`, `hard_max_col_dimensions: 2`, `max_measures: 4`, `hard_max_measures: 6`, `max_rows: 200`, `hard_max_rows: 500`, `max_columns: 50`, `hard_max_columns: 100`, `max_cells: 10000`, `hard_max_cells: 25000` | Dimension, measure, row, column, and cell bounds for `PivotView` cross-tab queries |
| `tabula.fx.*` | `driver: 'null'` (`TABULA_FX_DRIVER`), `default_reporting_currency: null` (`TABULA_FX_REPORTING_CURRENCY`), `cache.*` (`enabled: true`, `store: null`, `prefix: 'tabula:fx'`, `ttl_seconds: 3600`, `stale_while_error: true`, `stale_ttl_seconds: 86400`, `vary_by_tenant: false`), `max_distinct_currencies: 200`, `max_distinct_rate_pairs: 500`, `sql_case_pair_threshold: 100`, `max_in_memory_rows: 50000`, `drivers.static.*` | Opt-in multi-currency FX rate provider (`null`, `static`, custom), caching with stale-while-error fallback, and SQL `CASE` vs chunked PHP thresholds |
| `tabula.datasources.*` | `http` (`ssrf_protection: true`, `allow_insecure_http: false`, `allowed_hosts: null`, `allowed_ports: [443]`, `default_timeout_seconds: 10`, `default_connect_timeout_seconds: 5`, `hard_max_timeout_seconds: 60`, `max_response_bytes: 5242880`, `hard_max_response_bytes: 20971520`, `max_redirects: 0`, `cache_store: null`), `connections: []` | Shared HTTP/SSRF guardrails and named external API / analytical warehouse `DataSource` connections (`DataSourceManager`) |
| `tabula.feeds.*` | `driver: 'cache'` (`TABULA_FEEDS_DRIVER`), `default_max_rows: 1000`, `hard_max_rows: 5000`, `default_ttl_days: 90`, `max_ttl_days: 365`, `max_feeds_per_user_per_table: 10`, `default_cache_ttl_seconds: 300`, `prune_after_days: 30`, `middleware: []`, `excluded_middleware: [...]`, `drivers.{cache,database}.*` | Opt-in live read-only `.ics`/`.csv`/`.json` data feeds store (`cache` default, `database`, `array`, `null`, custom), caps, and stateless route middleware exclusions |
| `tabula.partner_portals.*` | `driver: 'cache'` (`TABULA_PARTNER_PORTALS_DRIVER`), `cookie_name: 'tabula_portal_session'` (`TABULA_PORTAL_COOKIE_NAME`), `cookie_same_site: 'lax'`, `default_ttl_days: 14`, `max_ttl_days: 90`, `default_session_ttl_minutes: 60`, `otp_ttl_seconds: 600`, `otp_max_attempts: 5`, `otp_resend_cooldown_seconds: 60`, `otp_mail_class`, `prune_after_days: 30`, `middleware: []`, `excluded_middleware: [...]`, `drivers.{cache,database}.*` | Opt-in scoped interactive partner portal grants & sessions (`cache` default, `database`, `array`, `null`, custom), cookie policy, and OTP timings |
| `tabula.row_triggers.*` | `enabled: true` (`TABULA_ROW_TRIGGERS_ENABLED`), `store: 'cache'` (`TABULA_ROW_TRIGGERS_STORE`), `cache_store: null`, `max_depth: 3`, `hard_max_depth: 5`, `max_consecutive_failures: 5`, `run_history_retention_days: 30`, `sla_default_max_scan_rows: 1000`, `sla_hard_max_scan_rows: 5000`, `queue.*`, `drivers.database.*` | Opt-in row-trigger automations store (`cache` default, `database`, `array`, `null`, custom), recursion depth cap, circuit breaker, and SLA scan caps |
| `tabula.hygiene.*` | `store: 'cache'` (`TABULA_HYGIENE_STORE`), `mode: 'auto'`, `sync_row_threshold: 1000`, `max_scan_rows: 2000`, `hard_max_scan_rows: 10000`, `max_clusters: 50`, `hard_max_clusters: 200`, `max_cluster_size: 6`, `max_block_size: 50`, `sorted_neighborhood_window: 20`, `max_execution_ms: 3000`, `cache_store: null`, `cache_ttl_seconds: 300`, `scan_status_ttl_minutes: 60`, `retention_days: 30`, `queue.*`, `drivers.database.*` | Opt-in data-hygiene & duplicate-detection store (`cache` default, `database`, `array`, `null`, custom), blocking window, cluster caps, and retention |
| `tabula.actions.allowed_artisan_commands` | `null` | Global allowlist for `ArtisanAction` |
| `tabula.actions.dry_run.*` | `token_ttl_seconds: 300`, `max_evaluated_rows: 2000`, `hard_max_evaluated_rows: 10000`, `default_sample_limit: 5`, `hard_max_sample_limit: 25`, `read_only_transaction: true` | Bulk-action dry-run token TTL, row/sample caps, and read-only DB transaction guard |
| `tabula.cache.*` | `prefix: 'tabula:cache'`, `default_ttl_seconds: 60` | Default cache store & TTL for `TableConfig::cache()` |
| `tabula.theme` | `'default'` | Default UI theme (`'default'`, `'minimal'`, or custom registered theme) |
| `tabula.plugins` | `[]` | Global `TablePlugin` instances applied to every table |
| `tabula.guardrails.*` | `max_execution_ms: null`, `max_filter_count: 20`, `max_search_terms: 10` | Query DoS and execution timeout limits |
| `tabula.custom_fields.*` | `max_fields_per_table: 50`, `max_options_per_field: 200`, `table: 'tabula_custom_fields'`, `connection: null`, `cache_store: null`, `cache_ttl_seconds: 0` | Opt-in tenant custom fields limits and DB provider storage |
| `tabula.formulas.*` | `max_columns_per_table: 10`, `max_expression_length: 1024`, `max_ast_depth: 12`, `max_ast_nodes: 64`, `max_string_length: 4096`, `table: 'tabula_formula_columns'`, `connection: null`, `cache_store: null`, `cache_ttl_seconds: 0` | Formula AST anti-DoS caps and DB provider storage |
| `tabula.attachments.*` | `enabled: false`, `disk: 'local'` (`TABULA_ATTACHMENT_DISK`), `directory: 'tabula/attachments'`, `visibility: 'private'`, `default_provider: 'json_column'`, `url_strategy: 'proxy'`, `allowed_mimes: [...]`, `max_file_size_kb: 10240`, `max_files_per_row: 20`, `signed_url_ttl_seconds: 300`, `max_image_pixels: 25000000`, `max_zip_entries: 1000`, `max_zip_uncompressed_bytes: 52428800`, `throttle_upload/delete: '30,1'`, `throttle_download: '120,1'`, `scan` (`driver: 'null'`, `strict: true`, `timeout_ms: 5000`, `clamav.*`), `thumbnails` (`enabled: true`, `width: 128`, `height: 128`, `cache_ttl_seconds: 300`) | Opt-in inline document preview, signed streaming, upload caps, ClamAV/scanner defaults, and GD thumbnails |
| `tabula.idempotency.*` | `enabled: true`, `ttl_seconds: 600`, `lock_seconds: 30` | `Idempotency-Key` deduplication & atomic cache locks |
| `tabula.observability.*` | `events: true`, `slow_threshold_ms: 500`, `log_channel: null`, `pulse: false` | Slow table logging and Laravel Pulse integration |
| `tabula.queue.tenancy_initializer` | `null` | Callback rehydrating tenant context inside queued jobs and multi-tenant console commands |
| `tabula.queue.tenancy_finalizer` | `null` | Optional teardown callback run in `finally` after queued exports, alert evaluations, and multi-tenant trigger sweeps |
| `tabula.queue.tenant_list_resolver` | `null` | Optional callback/invokable class returning tenant scopes iterated by `tabula:run-triggers` and `tabula:scan-hygiene` when `--tenant` is omitted |
| `tabula.automations.*` | `max_consecutive_failures: 5`, `test_throttle_per_minute: 5`, `channels: ['mail', 'notification', 'slack', 'teams', 'webhook', 'storage_drop']` (enterprise channels disabled by default via `TABULA_CHANNEL_*_ENABLED=false`) | Owner active-account resolver, auto-pause failure threshold, built-in `mail`/`notification`, and opt-in named-target enterprise delivery channels |
| `tabula.scheduled_reports.*` | `driver: 'null'` (`TABULA_SCHEDULED_REPORTS_DRIVER`), `max_per_user_per_table: 5`, `min_interval_minutes: 60`, `max_recipients: 5` | Opt-in UI-managed scheduled reports store (`'null'` \| `'database'` \| custom) and quotas |
| `tabula.alerts.*` | `driver: 'null'` (`TABULA_ALERTS_DRIVER`), `max_per_user_per_table: 10`, `min_interval_minutes: 60`, `default_cooldown_minutes: 60`, `min_cooldown_minutes: 15`, `max_execution_ms: 5000`, `run_history_retention_days: 30` | Opt-in threshold & delta alert store (`'null'` \| `'database'` \| custom), quotas, queue, and retention |
| `tabula.typegen.*` | `paths: [app_path('Tables')]`, `output: resource_path('js/types/tabula.d.ts')` | `php artisan tabula:types` defaults |
| `tabula.generator.*` | `table_namespace: 'App\\Tables'`, `table_path: null` (`app_path('Tables')`), `model_paths: null` (`[app_path('Models')]`), `extra_sensitive_patterns: []`, `async_options_row_threshold: 50`, `default_per_page: 25`, `per_page_options: [10, 25, 50, 100]` | `tabula:generate` / `make:table --table=` schema scaffolder defaults |
| `tabula.debug` | `false` (`TABULA_DEBUG`) | Emits `TableDebugFooter` query/timing telemetry |
| `tabula.security.*` | `row_key_encoder: 'encrypted'`, `bind_row_keys_to_table: true`, `bind_row_keys_to_route_scope: true`, `bind_row_keys_to_user: false`, `encrypt_inertia_history: 'auto'`, `strict_batch_cell_editing_gate: false` (`TABULA_STRICT_BATCH_CELL_EDITING_GATE`), `outbound` (`require_https: true`, `allow_private_networks: false`, `connect_timeout_seconds: 5`, `timeout_seconds: 10`, `max_timeout_seconds: 30`, `max_response_bytes: 4096`), `break_glass` (`default_ttl_seconds: 30`, `max_ttl_seconds: 300`, `reason_required: true`, `reason_min_length: 10`, `reason_max_length: 500`, `reason_codes`, `audit_store: 'log'` (`TABULA_BREAK_GLASS_AUDIT_STORE`), `audit_table: 'tabula_pii_reveal_audits'`, `retention_days: 365`, `store_ip: true`, `store_user_agent_hash: true`, `record_denied: true`, `rate_limit.*`, `step_up.*`) | HMAC-SIV row key scoping, Inertia history encryption, optional strict batch-editing gate, shared outbound SSRF/timeout/byte-cap guardrails, and break-glass PII unmasking defaults (see [09](09-security-datasources-cli-and-testing.md#break-glass-pii-unmasking-audit-trail--rate-limiting)) |
| `tabula.routing.*` | `middleware: ['web']`, `export_throttle: '10,1'`, `filter_options_throttle: '60,1'`, `action_preview_throttle: '30,1'`, `reveal_throttle: '30,1'` (`TABULA_REVEAL_THROTTLE`), `reveal_copy_throttle: '60,1'` (`TABULA_REVEAL_COPY_THROTTLE`), `frozen_snapshot_capture_throttle: '10,1'`, `frozen_snapshot_read_throttle: '60,1'`, `ai_throttle: '20,1'`, `ai_action_propose_throttle: 20`, `ai_action_items_throttle: 60`, `ai_approval_triage_throttle: null`, `ai_feedback_throttle: '60,1'`, `history_throttle: '60,1'`, `history_revert_throttle: '30,1'`, `comments_mentions_throttle: '60,1'`, `feeds_read_throttle: '30,1'`, `feeds_manage_throttle: '20,1'`, `portal_read_throttle: '60,1'`, `portal_write_throttle: '30,1'`, `portal_otp_throttle: '5,15'`, `hygiene_throttle: '60,1'`, `hygiene_scan_throttle: '10,1'` | Base route middleware and built-in rate limits |
| `tabula.approvals.*` | `enabled: false`, `store: 'null'` (`TABULA_APPROVAL_STORE`), `submission_driver: 'chain'` (`TABULA_APPROVAL_SUBMISSION_DRIVER`), `retention_days: null`, `role_checker: null` | Multi-stage approval store (`null`, `database`, `json_column`), submission driver (`chain`, `status`, `callback`, `null`), retention, and custom role checker |
| `tabula.change_history.*` | `enabled: false` (`TABULA_CHANGE_HISTORY_ENABLED`), `driver: 'null'` (`TABULA_CHANGE_HISTORY_DRIVER`), `per_page: 20`, `retention_days: null`, `store_ip: true`, `store_user_agent: false`, `show_ip: false`, `show_user_agent: false`, `anonymize_ip: false`, `store_redacted_for_sensitive: true`, `max_snapshot_walk_entries: 500`, `default_excluded_attributes`, `drivers.database` (`table: 'tabula_change_history'`), `drivers.spatie`, `drivers.owen_it` | Opt-in field-level change history drivers (`'null'`, `'array'`, `'database'`, `'spatie'`, `'owen_it'`, or custom), redaction/privacy defaults, snapshot walk bounds, and retention |
| `tabula.comments.*` | `driver: 'null'` (`TABULA_COMMENTS_DRIVER`), `mention_resolver: null`, `actor_profile_resolver: null`, `max_body_length: 2000`, `max_mentions_per_comment: 10`, `max_comments_per_row: 500`, `max_replies_per_thread: 100`, `edit_window_minutes: 15`, `prune_deleted_after_days: null`, `drivers.database` (`connection: null`, `comments_table: 'tabula_comments'`, `mentions_table: 'tabula_comment_mentions'`, `reads_table: 'tabula_comment_reads'`, `scope_resolver: null`) | Opt-in contextual row & cell comments driver (`'null'`, `'database'`, `'array'`, or custom via `Tabula::extendCommentStore()`), limits, actor/mention resolvers, and DB retention |
| `tabula.ai.*` | `driver: 'null'` (`TABULA_AI_DRIVER`), `expose_error_details: false` (`TABULA_AI_EXPOSE_ERROR_DETAILS`), `max_prompt_length: 500`, `max_quick_create_snippet_length: 2000`, `max_output_tokens: 1024`, `multi_turn_max_turns: 5`, `max_pin_rows: 10`, `max_compare_rows: 4`, `batch_edit_max_changes: null`, `cache_store: null`, `cache_ttl_seconds: 300`, `summary_cache_ttl_seconds: 120`, `quick_create_cache_ttl_seconds: 0`, `outlier_cache_ttl_seconds: 120`, `outlier_max_execution_ms: 3000`, `what_if_cache_ttl_seconds: 120`, `what_if_max_rows: 25000`, `formula_preview_rows: 5` (`TABULA_AI_FORMULA_PREVIEW_ROWS`), `diagnostics_cache_ttl_seconds: 60`, `diagnostics_max_execution_ms: 3000`, `daily_limit: null`, `multi_language: false`, `response_locale_mode: 'table_locale'`, `allowed_response_locales: []`, `actions.*` (`ttl_seconds: 300`, `default_per_page: 25`, `max_per_page: 100`, `max_affected_rows: 2000`, `hard_max_affected_rows: 10000`, `max_preview_columns: 6`, `max_row_candidates: 200`, `require_typed_confirm_for_danger: true`, `read_only_transaction: true`), `row_drill_down_candidate_limit: 10`, `approval_triage` (`cache_ttl_seconds: 60`, `handoff_ttl_seconds: 300`, `due_soon_hours: 24`, `max_scan_rows: 2000`, `hard_max_scan_rows: 10000`, `read_only_transaction: true`), `voice_max_duration_seconds: 30`, `prompt_library` (`driver: 'null'`, `allow_shared_prompts: false`, `max_prompts_per_user_per_table: 25`, `max_shared_prompts_per_table: 50`), `drivers.null`, `drivers.array`, `drivers.gemini` (`GEMINI_API_KEY`, `GEMINI_MODEL: 'gemini-3.5-flash-lite'`, `GEMINI_BASE_URL`, `GEMINI_NAME`, `GEMINI_PROJECT_NAME`, `GEMINI_PROJECT_NUMBER`, `TABULA_AI_GEMINI_TIMEOUT: 20`, `TABULA_AI_GEMINI_CONNECT_TIMEOUT: 5`, `TABULA_AI_GEMINI_TEMPERATURE: 0.1`, `TABULA_AI_GEMINI_MAX_OUTPUT_TOKENS: 2048`) | Opt-in schema-constrained AI assistant adapter (`'null'`, `'array'`, `'gemini'`, or custom via `Tabula::extendAiDriver()`), column visibility/layout, row pinning & comparison, confirmed actions, batch cell edit staging, conditional formatting, safe formula columns, multi-turn context bounds, quick-create/outlier/what-if caps, multi-language reply policy, row drill-down, approval triage, diagnostics, voice duration, and prompt library defaults |
| `tabula.ai.token_budgets.*` | `enabled: false` (`TABULA_AI_TOKEN_BUDGETS_ENABLED`), `store: 'cache'` (`TABULA_AI_TOKEN_BUDGET_STORE`), `timezone: 'UTC'` (`TABULA_AI_TOKEN_BUDGET_TIMEZONE`), `limits` (`TABULA_AI_USER_DAILY_TOKENS`, `TABULA_AI_USER_MONTHLY_TOKENS`, `TABULA_AI_TENANT_DAILY_TOKENS`, `TABULA_AI_TENANT_MONTHLY_TOKENS` — all `null`), `warning_threshold_percent: 80`, `reserve_estimated_tokens: true`, `min_reserve_tokens: 256`, `reservation_ttl_seconds: 120`, `chars_per_token: 4`, `weighting` (`mode: 'total'`, `input_weight: 1.0`, `output_weight: 1.0`, `thought_weight: 1.0`, `cached_weight: 0.25`), `missing_tenant_behavior: 'reject'`, `tenant_resolver: null`, `stores.cache` (`prefix: 'tabula:ai:budget'`, `lock_seconds: 10`, `lock_wait_seconds: 3`), `stores.database` (`table: 'tabula_ai_token_usage'`, `retention_days: 90`) | Opt-in per-user & per-tenant AI token budget caps, pre-flight reservations, weighting, and usage metering stores (`'cache'`, `'database'`, `'array'`, `'null'`, or custom via `Tabula::extendAiTokenBudgetStore()`) |

</details>

---

## `PreferenceStore` & `StateStore` Drivers (and Guest Safeguards)

### Built-In Drivers & Custom Extensions

- **Preferences & Saved Views (`PreferenceStore`):** `'client'` *(localStorage)*, `'null'`, `'session'`, `'database'`. Register custom drivers with `Tabula::extendPreferenceDriver('redis', fn ($app, $cfg) => new RedisPreferenceStore(...))`.
- **Query State Persistence (`StateStore`):** `'url'` *(default, bookmarkable query string)*, `'session'`, `'database'`. Register custom drivers with `Tabula::extendStateDriver('redis', fn ($app, $cfg) => ...)`.

### `ApprovalStore` Drivers & Migrations

- **Built-in `ApprovalStore` drivers:** `'null'` *(default opt-in)*, `'database'` (`DatabaseApprovalStore`, normalized request/step tables with `lockForUpdate()`, unique vote constraint, and `scope_resolver` tenant isolation), and `'json_column'` (`JsonColumnApprovalStore`, zero-migration JSON column `'approval_state'` on the subject model). Register custom stores via `Tabula::extendApprovalStore('redis', fn ($app, $cfg) => ...)` and select per chain with `$chain->store('database')`.
- **Opt-in approval migrations:** Publish the two approval tables separately via `php artisan vendor:publish --tag=tabula-approvals-migrations` (`tabula_approval_requests` and `tabula_approval_steps`).

### `ChangeHistoryDriver` & Migrations

- **Built-in `ChangeHistoryDriver`s:** `'null'` *(default opt-in)*, `'array'` *(in-memory via `ArrayChangeHistoryDriver` / `Tabula::fakeChangeHistory()`)*, `'database'` (`DatabaseChangeHistoryDriver`, ULID primary key, `O(1)` keyset pagination, and `scope_resolver` tenant isolation), plus zero-hard-dependency `class_exists()` adapters `'spatie'` (`SpatieActivityLogHistoryDriver`) and `'owen_it'` (`OwenItAuditingHistoryDriver`). Register custom drivers via `Tabula::extendChangeHistoryDriver('clickhouse', fn ($app, $cfg) => ...)`.
- **Opt-in migration:** Publish `tabula_change_history` separately via `php artisan vendor:publish --tag=tabula-change-history-migrations` only when using `'database'`.

### `CommentStore` Drivers & Migrations

- **Built-in `CommentStore` drivers:** `'null'` *(default opt-in)*, `'database'` (`DatabaseCommentStore`, storing threads, `@mentions`, and per-actor read watermarks with `scope_resolver` tenant isolation falling back to `PreferenceManager` tenant scope), and `'array'` (`ArrayCommentStore`, ideal for unit/feature tests via `Tabula::fakeComments()`). Register custom backends via `Tabula::extendCommentStore('custom', fn ($app, $cfg) => ...)` and override per table via `CommentsConfig::driver(...)`.
- **Opt-in comments migrations:** Publish the three comment tables separately via `php artisan vendor:publish --tag=tabula-comments-migrations` (`tabula_comments`, `tabula_comment_mentions`, and `tabula_comment_reads`).

### `AttachmentProvider` & `AttachmentScanner` Drivers

- **Built-in `AttachmentProvider` drivers (zero mandatory migrations):** `'json_column'` *(default `JsonColumnAttachmentProvider`)*, `'relation'` (`RelationAttachmentProvider`), `'spatie'` (zero-hard-dependency `SpatieMediaLibraryAttachmentProvider`), and `'array'` (`ArrayAttachmentProvider`). Register custom providers with `Tabula::extendAttachmentProvider('s3_meta', fn ($app, $cfg) => ...)`.
- **Built-in `AttachmentScanner` drivers:** `'null'` *(default `NullAttachmentScanner`)*, `'closure'` (`ClosureAttachmentScanner`), `'clamav'` (`ClamAvSocketAttachmentScanner` speaking clamd `zINSTREAM`), and `'fake'` (`ArrayFakeAttachmentScanner`). Register custom scanners with `Tabula::extendAttachmentScanner('virustotal', fn ($app, $cfg) => ...)`.

Use `$config->preferenceDriver('database')` and `$config->stateDriver('session')` to override drivers per table. When `'database'` is enabled globally, supply `tabula.preferences.drivers.database.scope_resolver` (`fn (?Request $req): ?string => ...`) to isolate records by tenant/team ID.

### Guest / Unauthenticated Table Safeguards

- `PreferenceManager::resolveEffectiveDriverName()` automatically downgrades `'database'` to `'client'` whenever `$request->user() === null` so public/guest tables never attempt orphan database writes.
- `TableSetController` explicitly returns HTTP `401`/`403` (`unauthorized`) on `save_preferences`, `reset_preferences`, `save_view`, `update_view`, `delete_view`, and `duplicate_view` when the table configures `'database'` without an authenticated user, and row lock operations (`acquire_lock`, `heartbeat_lock`, `release_lock`) always require an authenticated user.
- `$config->allowGuestMutations(bool)` (`false` by default) controls only the `php artisan tabula:doctor` static audit warning and is NOT a runtime block inside `PolicyResolver`. Runtime write protection on mutation endpoints (`component_interaction`, `create_row`, `action`, `reorder`, etc.) requires overriding `AbstractTable::authorize()`, enabling `$config->usePolicy()`, defining per-action/per-cell `authorize()` callbacks, or attaching `auth` middleware on `Route::table()`.

---

## Preset Views, Personal Views, Team-Locked Views & Snapshots

### 1. Code-Defined `PresetView`

Define read-only views directly in `presetViews()`:

```php
public function presetViews(): array
{
    return [
        PresetView::make('high_priority', 'High Priority Queue')
            ->group('Operations')
            ->filters(['status' => 'pending'])
            ->sort([['column' => 'amount_cents', 'direction' => 'desc']])
            ->visibleColumns(['order_number', 'customer_name', 'amount_cents', 'status'])
            ->pinnedColumns(left: ['order_number'])
            ->default()
            ->authorize(fn (Request $req) => $req->user() !== null),
    ];
}
```

Or return a default view key dynamically from `defaultView(Request $request): ?string`.

### 2. Personal & Shared/Locked Team Views

Enable saving views in `configure(TableConfig $config)`:

```php
$config
    ->allowSavedViews(enabled: true, allowShared: true)
    ->manageLockedViews(fn (Request $req): bool => $req->user()?->role === 'admin');
```

- Users create/update/delete personal views up to `max_views_per_user_per_table` (`25` by default).
- Admins (where `manageLockedViews` returns `true`) can share views (`is_shared: true`), restrict visibility (`visible_to_roles`, `shared_with_users`, `shared_with_teams`), or lock them (`is_locked: true`).
- Non-owners viewing a shared/locked view can trigger `duplicate_view` (`POST {uri}/set`) to fork an editable personal copy.
- **Schema evolution:** Bump `schemaVersion()` on `AbstractTable` and override `migrateSavedState(array $state, int $fromVersion): array`; `SavedViewData::migrateAndSanitize()` and `ColumnPreferences::reconcile()` upgrade older saved views and user preferences, pruning deleted or unauthorized columns, sorts, pinnable keys, filters, and per-page options while preserving newly added columns. When conditional formatting is enabled, `PresetView::formattingRules()`, `SavedViewData`, `ColumnPreferences`, and `ShareableSnapshot` persist and re-sanitize `formatting_rules` per viewer without additional database migrations (see [User-Configurable Conditional Formatting Rules](07-details-view-modes-and-power-ux.md#user-configurable-conditional-formatting-rules)).

### 3. Shareable Snapshots (`ShareableSnapshot`)

Enable `$config->shareableSnapshots(enabled: true, ttlDays: 30, authorize: fn (Request $req): bool => ...)` to let users mint short `?snapshot=<ulid>` URLs via `create_snapshot` (`POST {uri}/set`, supporting `source: 'views_bar' | 'ai_brief'` and returning `snapshot_id`, `url`, `expires_at`, and `ttl_days`), stored in cache or `tabula_shareable_snapshots` (`tabula.snapshots.driver`).

- **Gating & Authorization:** `TablePayloadSerializer` enables `capabilities.shareable_snapshots` only when `$config->allowsShareableSnapshots()`, `PolicyResolver::authorizeShareableSnapshot()` passes (explicit `$authorize` closure, or `createSnapshot` policy/Gate ability when `$config->usesPolicy()`), and `SnapshotManager::isStoreAvailable()` confirms the configured driver is usable.
- **State Preservation & Audit:** `SavedViewData::sanitizeState()` preserves validated `date_start`, `date_end` (with `date_end >= date_start`), and `date_period` alongside columns, filters, search, tabs, presets, grouping, and view mode. When `tabula.observability.events` is `true`, creating a snapshot dispatches `Tabula\Events\TableSnapshotCreated` (`snapshotId`, `source`, `expiresAt`, `tenantScope`, `actorId`).

### 4. Immutable Period-Close Frozen Snapshots (`FrozenSnapshotConfig`)

Frozen snapshots are **100% opt-in and zero-overhead when disabled** (`TableConfig::frozenSnapshots(...)` defaults to `null`, and `config('tabula.frozen_snapshots.driver')` defaults to `'null'` via `NullFrozenSnapshotStore`). Enable `$config->frozenSnapshots(...)` alongside `TABULA_FROZEN_SNAPSHOTS_DRIVER=database` (and the `tabula-frozen-snapshots-migrations` table) to capture point-in-time, cryptographically sealed, read-only ledger archives with multi-signer sign-off quorums, retention holds, and live-vs-frozen diffs:

```php
use Tabula\Approvals\MakerCheckerGuard;
use Tabula\FrozenSnapshots\Enums\MaskedColumnPolicy;
use Tabula\FrozenSnapshots\FrozenSnapshotConfig;
use Tabula\TableConfig;

public function configure(TableConfig $config): void
{
    $config->frozenSnapshots(
        FrozenSnapshotConfig::make()
            ->retainForDays(2555)
            ->requiredSignOffs(2, ['controller', 'cfo'], distinctRoles: true)
            ->requireAttestationNote(true)
            ->disallowCreatorSignOff(true)
            ->makerChecker(MakerCheckerGuard::make()->creatorColumn('created_by'))
            ->maskedColumnPolicy(MaskedColumnPolicy::Redacted)
            ->allowExport(true, ['csv', 'xlsx'])
            ->allowLiveDiff(true, maxDiffRows: 5000),
    );
}
```

- **Streaming Capture & Sync/Queued Execution:** `FrozenSnapshotCaptureService` streams matched rows in O(`chunk_size`) chunks (via Eloquent keyset/PK chunks or custom `DataSource::cursor()`), evaluates full-dataset `summary_totals`, incrementally computes uncompressed NDJSON `row_stream_hash` and `blob_sha256`, compresses with gzip when configured, and runs synchronously below `syncRowThreshold()` (`201 Created`) or via `CaptureFrozenSnapshotJob` (`202 Accepted` with `/status` polling and `TableExecutionContext` tenancy hooks).
- **Cryptographic Sealing & Key Rotation (`FrozenSnapshotSigner`):** Canonicalizes envelopes with recursive key-sorted JSON (`canonicalJson()`), derives HKDF-SHA256 subkeys for envelope MACs, HMAC-chained sign-off attestations, and row diff fingerprints (`_row_fp`), and supports explicit `signing.keys` + `active_key_id` rotation (falling back to `app.key` / `app.previous_keys`). Runtime `verify()` uses request-scoped `WeakMap` memoization returning `verified`, `tampered` (dispatching `FrozenSnapshotTamperDetected`), or `unverifiable`, and fails closed (`409`) on export, sign-off, and live diff (plus optional `blockTamperedReads()`).
- **PII Protection & Retention Holds:** `MaskedColumnPolicy::Redacted` (default) strips `reveal` and freezes masked text; `Omit` drops masked/sensitive columns; `AllowUnmaskedIfAuthorized` re-masks on read/export/diff unless the active viewer passes `MaskedTextCell::allowsExportUnmasked()`. Active `retainForDays()` / `immutableForever()` locks return `423 Locked` (`frozen_snapshot_locked`) on `DELETE`, attach optional S3 Object Lock WORM headers (`worm_object_lock`), and are unconditionally skipped by `tabula:prune`.
- **Pluggable Storage Drivers & PDF Exports:** Register custom metadata stores via `Tabula::extendFrozenSnapshotStore(...)` and custom blob storage via `Tabula::extendFrozenSnapshotBlobStorage(...)`. Because `tabula.exports.drivers.pdf.driver` now defaults to `PdfExportDriver::class`, `FrozenSnapshotExporter::hasPdfDriver()` returns `true` out of the box and streams real PDFs (via `pure_php` by default) instead of throwing or falling back to `tabula.frozen_snapshots.pdf_fallback = 'html_print'`. To preserve legacy `html_print` fallback behavior, set `tabula.exports.drivers.pdf.driver` to `null`.

---

## Database Driver Migrations

Run `php artisan vendor:publish --tag=tabula-migrations` to publish these 4 migrations:

| Migration Table | Key Columns |
| --- | --- |
| `tabula_user_preferences` | `ulid('id')`, `table_name`, `owner_type`, `owner_id`, `tenant_scope`, `schema_version`, `json('preferences')`; unique index on `(table_name, owner_type, owner_id, tenant_scope)` |
| `tabula_saved_views` | `ulid('id')`, `table_name`, `owner_type`, `owner_id`, `tenant_scope`, `schema_version`, `name`, `group`, `is_shared`, `is_locked`, `json('visible_to_roles')`, `json('shared_with_users')`, `json('shared_with_teams')`, `is_default`, `json('state')` |
| `tabula_user_states` | `ulid('id')`, `table_name`, `owner_type`, `owner_id`, `tenant_scope`, `json('state')`; unique index on `(table_name, owner_type, owner_id, tenant_scope)` |
| `tabula_shareable_snapshots` | `ulid('id')`, `table_name`, `owner_type`, `owner_id`, `tenant_scope`, `json('state')`, `timestamp('expires_at')` |

<details>
<summary>Optional custom fields &amp; formula columns migrations (<code>--tag=tabula-custom-fields-migrations</code>)</summary>

Run `php artisan vendor:publish --tag=tabula-custom-fields-migrations` only if using `DatabaseCustomFieldProvider` or `DatabaseFormulaColumnProvider`:

| Migration Table | Key Columns |
| --- | --- |
| `tabula_custom_fields` | `ulid('id')`, `table_name`, `tenant_scope`, `key`, `label`, `type`, `storage_mode`, `storage_target`, capability flags (`sortable`, `searchable`, `filterable`, `editable`, `exportable`, `importable`, `hidden_by_default`, `required`), `json('default_value')`, `json('validation_rules')`, `json('options')`, `json('settings')`, `position`, `is_active` |
| `tabula_formula_columns` | `ulid('id')`, `table_name`, `tenant_scope`, `owner_type`, `owner_id`, `is_shared`, `key`, `label`, `expression`, `format`, `json('format_options')`, `sql_sortable`, `position`, `is_active` |

</details>

<details>
<summary>Optional database tables for queued export tracking &amp; export governance</summary>

- **Queued export status tracking:** When setting `config('tabula.exports.queue.status_store')` to `'database'` (default is `'cache'`), `DatabaseExportStatusStore` reads/writes `tabula_exports` (`id`, `table_name`, `owner_id`, `status`, `format`, `disk`, `path`, `filename`, `processed_rows`, `total_rows`, `download_url`, `error`, `expires_at`, timestamps). Create this table in your app migration if you choose database status tracking instead of cache.
- **Export governance &amp; DLP (`tabula-governance-migrations`):** Run `php artisan vendor:publish --tag=tabula-governance-migrations` to publish 3 optional `.php.stub` migrations used when enabling `'database'` drivers for export audits, approvals, or quotas:
  - `tabula_export_audits` (`ulid('id')`, `fingerprint`, `table_class`, `table_name`, `tenant_scope`, `actor_id`, `actor_type`, `actor_identifier`, `ip_address`, `user_agent_hash`, `format`, `scope`, `mode`, `status`, `row_count`, `json('columns')`, `redaction_profile`, `json('redacted_columns')`, `json('filter_snapshot')`, `reason_code`, `reason_note`, `approval_status`, `approved_by`, `approved_at`, `rejection_reason`, `download_count`, `last_downloaded_at`, `completed_at`)
  - `tabula_export_approvals` (`ulid('id')`, `table_name`, `tenant_scope`, `owner_id`, `status`, `row_count`, `format`, `reason_code`, `reason_note`, `longText('payload')`, `decided_by`, `decision_note`, `decided_at`, `expires_at`)
  - `tabula_export_quota_events` (`ulid('id')`, `table_name`, `actor_id`, `tenant_scope`, `row_count`, `status`, `expires_at`)

</details>

<details>
<summary>Optional automation migrations (<code>--tag=tabula-automations-migrations</code>)</summary>

Self-service scheduled reports and threshold alerts are opt-in (`'null'` drivers by default) and never require database tables when unused. To persist UI-managed schedules and alerts in SQL, run `php artisan vendor:publish --tag=tabula-automations-migrations` to publish 3 migrations:

| Migration Table | Key Columns |
| --- | --- |
| `tabula_scheduled_exports` | `ulid('id')`, `table_name`, `table_class`, `owner_type`, `owner_id`, `tenant_scope`, `saved_view_id`, `name`, `format`, `json('columns')`, `json('state')`, `cadence_preset`, `json('cadence_config')`, `cron_expression`, `timezone`, `channel`, `json('recipients')`, `is_enabled`, `status`, `paused_reason`, `consecutive_failures`, `last_run_at`, `next_run_at` |
| `tabula_table_alerts` | `ulid('id')`, `table_name`, `table_class`, `owner_type`, `owner_id`, `tenant_scope`, `saved_view_id`, `name`, `json('state')`, `metric_key`, `operator`, `threshold`, `only_on_state_change`, `notify_on_recovery`, `cooldown_minutes`, `cadence_preset`, `json('cadence_config')`, `cron_expression`, `timezone`, `channel`, `json('recipients')`, `is_enabled`, `status`, `is_in_alert_state`, `last_value`, `last_evaluated_at`, `last_triggered_at`, `next_run_at` |
| `tabula_alert_runs` | `ulid('id')`, `alert_id`, `table_name`, `tenant_scope`, `outcome`, `value`, `previous_value`, `error`, `evaluated_at` |

</details>

<details>
<summary>Optional contextual comments migrations (<code>--tag=tabula-comments-migrations</code>)</summary>

Run `php artisan vendor:publish --tag=tabula-comments-migrations` only when using the `'database'` `CommentStore` driver (`TABULA_COMMENTS_DRIVER=database` or `$comments->driver('database')`):

| Migration Table | Key Columns |
| --- | --- |
| `tabula_comments` | `ulid('id')`, `table_name`, `subject_type`, `subject_id`, `tenant_scope`, `column_key`, `ulid('parent_id')`, `author_type`, `author_id`, `author_label`, `author_handle`, `author_avatar_url`, `text('body')`, `json('mentions')`, `is_resolved`, `resolved_at`, `resolved_by_id`, `resolved_by_label`, `edited_at`, `softDeletes()`, timestamps; indexes on `(tenant_scope, table_name, subject_type, subject_id, deleted_at, parent_id, is_resolved)`, `(tenant_scope, table_name, subject_type, subject_id, column_key, deleted_at, created_at)`, `(parent_id, deleted_at, created_at)`, and `(deleted_at, updated_at)` |
| `tabula_comment_mentions` | `ulid('id')`, `ulid('comment_id')`, `tenant_scope`, `table_name`, `subject_type`, `subject_id`, `column_key`, `mentioned_actor_id`, `mentioned_handle`, `mentioned_label`, `created_at`; unique index on `(comment_id, mentioned_actor_id)` and filter index on `(tenant_scope, table_name, subject_type, mentioned_actor_id, subject_id)` |
| `tabula_comment_reads` | `ulid('id')`, `tenant_scope`, `table_name`, `subject_type`, `subject_id`, `actor_id`, `last_read_at`; unique index on `(tenant_scope, table_name, subject_type, subject_id, actor_id)` and actor index on `(tenant_scope, table_name, subject_type, actor_id, last_read_at)` |

</details>

<details>
<summary>Optional database tables for saved AI prompt templates, durable AI token budgets &amp; import mapping profiles</summary>

- **AI Prompt Library (`tabula_ai_prompt_templates`):** Code-defined `AiConfig::prompts([...])` and the `'array'`/`'cache'` `AiPromptLibraryStore` drivers require zero migrations. If you opt into `tabula.ai.prompt_library.driver = 'database'` (or `$ai->promptLibraryStore('database')`), publish the optional migration separately via `php artisan vendor:publish --tag=tabula-ai-prompt-library-migrations`.
- **AI token usage & budgets (`tabula_ai_token_usage`):** The default `'cache'` store requires zero migrations. If you choose `'database'` (`TABULA_AI_TOKEN_BUDGET_STORE=database` or `$budget->store('database')`), publish the optional migration separately with `php artisan vendor:publish --tag=tabula-ai-token-budgets-migration` and migrate `tabula_ai_token_usage` (`ulid('id')`, `scope_type`, `subject_key`, `tenant_id`, `actor_id`, `window_type`, `window_key`, `window_resets_at`, `billable_tokens`, `reserved_tokens`, `prompt_tokens`, `completion_tokens`, `total_tokens`, `thought_tokens`, `cached_tokens`, `request_count`, `json('active_reservations')`, `threshold_notified_percent`, `threshold_notified_at`; unique index on `(scope_type, subject_key, window_type, window_key)`).
- **Field-level change history (`tabula_change_history`):** Disabled by default (`driver: 'null'`). When opting into `'database'` (`TABULA_CHANGE_HISTORY_DRIVER=database` or `$ch->driver('database')`), publish via `php artisan vendor:publish --tag=tabula-change-history-migrations` (`ulid('id')`, `table_name`, `subject_type`, `subject_id`, `tenant_scope`, `event`, `json('changes')`, `json('changed_fields')`, `actor_type`, `actor_id`, `actor_label`, `ip_address`, `user_agent`, `reason`, `ticket_id`, `approval_request_id`, `approval_chain_key`, `batch_id`, `reverted_from_entry_id`, `json('meta')`, `occurred_at`; indexed on `(subject_type, subject_id, tenant_scope, occurred_at, id)`, `(table_name, tenant_scope, occurred_at)`, `(actor_id, occurred_at)`, `(approval_request_id)`, `(occurred_at)`).
- **Break-glass PII reveal audit ledger (`tabula_pii_reveal_audits`):** The default `'log'` store requires zero migrations. If you enable `tabula.security.break_glass.audit_store = 'database'` (`TABULA_BREAK_GLASS_AUDIT_STORE=database`) or `$bg->auditStore('database')`, publish the optional migration with `php artisan vendor:publish --tag=tabula-break-glass-migrations && php artisan migrate` (see [Break-Glass PII Unmasking](09-security-datasources-cli-and-testing.md#break-glass-pii-unmasking-audit-trail--rate-limiting)).
- **Saved import mapping profiles (`tabula_import_mapping_profiles`):** Code-defined `ImportMappingProfilePreset`s and `'array'`/`'cache'` `ImportMappingProfileStore` drivers require zero migrations. When using `tabula.imports.profiles.driver = 'database'` (or `ImportMappingProfileConfig::make()->driver('database')`), publish the optional migration via `php artisan vendor:publish --tag=tabula-import-profiles-migrations` (`string('id', 36)` primary key, `table_name`, `tenant_scope`, `owner_id`, `visibility`, `name`, `description`, `header_signature`, `json('mapping')`, `json('header_aliases')`, `json('slot_mappings')`, `json('sheet_mappings')`, `json('transforms')`, `json('column_defaults')`, `match_mode`, `is_default`, timestamps, and scope/signature indexes).

</details>

<details>
<summary>Optional frozen snapshot migration (<code>--tag=tabula-frozen-snapshots-migrations</code>)</summary>

Frozen dataset snapshots default to `driver: 'null'` and require zero database tables when unused. When using `TABULA_FROZEN_SNAPSHOTS_DRIVER=database`, run `php artisan vendor:publish --tag=tabula-frozen-snapshots-migrations` to publish the `tabula_frozen_snapshots` migration (`ulid('id')`, `table_name`, `tenant_scope`, `scope_fingerprint`, `period_label`, `description`, `status`, `frozen_at`, `json('query_state')`, `schema_hash`, `columns_fingerprint`, `json('columns_manifest')`, `json('summary_totals')`, `row_count`, `masked_mode`, `storage_disk`, `storage_path`, `compression`, `blob_size_bytes`, `blob_sha256`, `format_version`, `row_stream_hash`, `content_hash`, `signing_key_id`, `signature`, `created_by_*`, `required_sign_offs`, `json('sign_offs')`, `signed_off_at`, `is_permanently_locked`, `locked_until`, `expires_at`, `error_message`, timestamps, and composite tenant/retention indexes).

</details>

<details>
<summary>Optional live feeds, partner portals, row triggers &amp; data-hygiene migrations (5 stubs / 6 tables / 4 publish tags)</summary>

Live feeds, partner portals, row triggers, and data hygiene all default to `'cache'` stores so they work out of the box with zero migrations. For durable production persistence (immune to Redis eviction or `cache:clear`), switch the relevant config driver/store to `'database'` and publish its tag (see [Operational Quick Reference & Upgrade Notes](10-fx-feeds-portals-triggers-and-hygiene.md#operational-quick-reference--upgrade-notes)):

| Publish Tag | Migration Stub(s) | Table(s) Created |
| --- | --- | --- |
| `tabula-feeds-migrations` | `create_tabula_data_feeds_table.php.stub` | `tabula_data_feeds` |
| `tabula-partner-portals-migrations` | `create_tabula_partner_portals_table.php.stub` | `tabula_partner_portals`, `tabula_partner_portal_sessions` |
| `tabula-triggers-migrations` | `create_tabula_trigger_runs_table.php.stub` | `tabula_trigger_runs` |
| `tabula-hygiene-migrations` | `create_tabula_hygiene_issues_table.php.stub`, `create_tabula_duplicate_clusters_table.php.stub` | `tabula_hygiene_issues`, `tabula_duplicate_clusters` |

</details>

---

## Multi-Table Namespacing & Linked Tables

When rendering multiple tables on one page, namespace URL query keys and coordinate search or master-detail selection:

- **URL Namespacing:** Set `$config->urlParamPrefix('orders')` (or chain `$ordersTable->withUrlPrefix('orders')`). `UrlStateCoordinator` reads/writes `?orders[page]=2&orders[filters][status]=pending` without colliding across sibling `<DataTable>` instances.
- **Federated Search:** Use `useFederatedTableSearch(['orders', 'invoices'])` (backed by `tableSearchCoordinator`) to broadcast a single global search input across registered tables and display per-table hit counts.
- **Master-Detail Linking (`tableLinkBus`):** `useServerTable()` automatically publishes the active selected/focused row on any table to `tableLinkBus.publish(tableName, row)`. Configure `linked_from` (`LinkedFromSchema`) on a child table schema (`{ source_table: 'orders', target_filter: 'order_id', source_key: 'id', empty_behavior: 'show_empty' }`), or subscribe directly with `useTableLinkBus().getSelection('orders')`, so selecting an Order filters the child Invoices table automatically. `tableLinkBus` also exposes `getLinkedTargets(sourceTable)`, `getCurrentSelection(tableName)`, and `restoreSelection(tableName, selection)` for automatic target discovery and undo in AI `rowDrillDown()`.

---

## Streaming Exports & Scheduled Exports

Configure exports on `AbstractTable::export()`:

```php
use Tabula\Enums\ExecutionMode;
use Tabula\Exports\ExportConfig;

public function export(): ?ExportConfig
{
    return ExportConfig::make()
        ->formats(['csv', 'xlsx'])
        ->filename('orders-report')
        ->mode(ExecutionMode::Auto)
        ->queueThreshold(2000)
        ->maxRows(100000)
        ->authorize(fn (Request $req) => $req->user() !== null)
        ->allowColumnSelection(true)
        ->allowScopeSelection(true) // filtered, selected, page
        ->withMetadataHeader(true)
        ->watermark(fn (Request $req) => 'Generated by ' . $req->user()?->email)
        ->sanitizeFormulas(true); // Neutralizes =, +, -, @ prefixes in CSV/XLSX
}
```

- **Sync vs Queued:** `ExecutionMode::Auto` streams immediately below `queueThreshold()`, or dispatches a background job that writes to `tabula.exports.queue.disk` and serves a time-limited signed URL (`GET {uri}/export/{exportId}/download`), firing `TableExportRequested`, `TableExportCompleted` / `TableExportFailed`, and `TableExportDownloaded`.
- **Optional XLSX conditional formatting styling:** When both `$config->allowConditionalFormatting(allowExportStyling: true)` and a matching active rule set are present, `ExportRunner` passes an `ExportFormattingContext` to `OpenSpoutXlsxDriver` and maps winning row/cell styles via `ExportStylePalette` (while `CsvExportDriver` ignores styling and `MaskedTextCell` columns remain strictly excluded).
- **Period-over-period comparison columns (`includePeriodComparison(true)`):** When an exported table configures `$config->periodComparison(...)`, an active comparison window is selected in `query` (`compare`, `compare_start`, `compare_end`), and `ExportConfig::includePeriodComparison(true)` is enabled, `ExportRunner` prepends a `Comparison Period` line to `metadata_header` (when `withMetadataHeader(true)` is enabled) and appends `Prior`, `Delta` (`Δ`), and `Delta %` (`Δ%`) columns for each DLP-safe comparable column cleanly excluded from `MaskedTextCell` / redacted fields, sanitizing leading `+`/`-` characters when `sanitizeFormulas(true)` is active.
- **Custom format drivers:** Register via `Tabula::extendExportDriver('json', fn () => new JsonExportDriver)`.
- **Scheduled recurring exports:** Declare `ScheduledExport::make('daily_orders', OrdersTable::class)->dailyAt('06:00')->timezone('UTC')->format('xlsx')->store('s3', 'reports')->mail(['ops@example.com'])` in `config('tabula.exports.schedules')` (or via `Tabula::scheduleExport(...)`) and schedule `php artisan tabula:run-scheduled-exports` every minute in Laravel's scheduler.

### Branded PDF Report Export Driver (`PdfExportDriver`)

`tabula.exports.drivers.pdf.driver` defaults to `Tabula\Exports\Drivers\PdfExportDriver::class` (`TABULA_PDF_DRIVER`), backed by `PdfRendererManager` (`tabula.exports.drivers.pdf.renderer`, default `'pure_php'`). Opt a table into branded PDF exports by including `'pdf'` in `ExportConfig::formats(...)` and configuring `ExportConfig::pdf(...)` with `PdfBrandConfig`:

```php
use Tabula\Exports\ExportConfig;
use Tabula\Exports\Pdf\PdfBrandConfig;

public function export(): ?ExportConfig
{
    return ExportConfig::make()
        ->formats(['csv', 'xlsx', 'pdf'])
        ->pdf(
            PdfBrandConfig::make()
                ->paper('a4')                       // 'a4' | 'letter' | 'legal'
                ->orientation('auto')               // 'auto' (>= 7 cols -> landscape) | 'portrait' | 'landscape'
                ->allowOrientationSelection(true)   // Exposes paper/orientation selectors in TableExportModal
                ->brandName('Acme Corp')
                ->brandColor('#1e293b')
                ->accentColor('#3b82f6')
                ->logoPath(public_path('images/logo.png'))
                ->footerText('Confidential — Internal Use Only')
                ->includeActiveFilters(true)
                ->includeSummaries(true)
                ->repeatHeaders(true)
                ->pageNumbers(true)
                ->maxRows(5000),                    // Clamped to tabula.exports.drivers.pdf.hard_max_rows (25000)
        );
}
```

- **Three built-in renderers + custom extensions (`Tabula::extendPdfRenderer()`):**
  - `pure_php` (`PurePhpPdfRenderer`, default): zero-dependency `%PDF-1.4` tabular report generator supporting exact xref offsets, brand header, logos, repeating headers, active-filter metadata, summaries, watermarks, and `Page X of Y` footers without Chromium or extra PHP packages.
  - `dompdf` (`DompdfRenderer`): optional HTML-to-PDF renderer enabled by installing the `suggest`-only package `dompdf/dompdf` (`composer require dompdf/dompdf`; throws `MissingExportDependencyException` if selected without it). Hardens Dompdf with `isRemoteEnabled=false`, `isPhpEnabled=false`, `isJavascriptEnabled=false`, and a restricted `chroot` (defaulting to `sys_get_temp_dir()`).
  - `gotenberg` (`GotenbergRenderer`): posts HTML to `{base_url}/forms/chromium/convert/html` (`TABULA_GOTENBERG_URL`, `TABULA_GOTENBERG_TOKEN`, `TABULA_GOTENBERG_TIMEOUT=30`, `TABULA_GOTENBERG_ALLOW_HTTP=false`). Enforces [`OutboundUrlGuard`](09-security-datasources-cli-and-testing.md#outbound-ssrf-protection-outboundurlguard) (IP pinning, host/port allowlists, disabled redirects), `max_response_bytes` (`52,428,800` / 50 MiB), `%PDF-` magic-byte checks, retry on `429`/`5xx`, and `__debugInfo()` token redaction.
- **Logo validation (`PdfLogoValidator`):** Accepts only local PNG/JPEG files within `allowed_logo_directories` (defaults to `public_path()`, `resource_path()`, and `storage_path('app')`) or base64 `data:image/(png|jpeg)` URIs, blocking URLs/stream wrappers, `..` traversal, SVG/HTML/PHP files, files over `max_logo_bytes` (default `524,288` / 512 KiB), and decompression bombs (`> 4096px` per side or `> 4,000,000` total pixels).
- **Rolling-deploy compatibility (`GenerateTableExportJob`):** `$pdfPaper` and `$pdfOrientation` are trailing nullable constructor parameters (`?string $pdfPaper = null, ?string $pdfOrientation = null`) on `GenerateTableExportJob`, so in-flight serialized jobs queued before upgrading continue deserializing without errors.
- **`FrozenSnapshotExporter` impact:** Because `tabula.exports.drivers.pdf.driver` now defaults to `PdfExportDriver::class`, `FrozenSnapshotExporter::hasPdfDriver()` returns `true` out of the box and exports frozen snapshots as real PDFs rather than invoking `tabula.frozen_snapshots.pdf_fallback = 'html_print'`. Set `tabula.exports.drivers.pdf.driver` to `null` if you want to retain the `html_print` fallback.

### First-Party Enterprise Delivery Channels (`slack`, `teams`, `webhook`, `storage_drop`)

Alongside `mail` and `notification`, Tabula ships four opt-in enterprise channels under `config('tabula.automations.channels.*')`, all disabled by default (`TABULA_CHANNEL_SLACK_ENABLED`, `TABULA_CHANNEL_TEAMS_ENABLED`, `TABULA_CHANNEL_WEBHOOK_ENABLED`, `TABULA_CHANNEL_STORAGE_DROP_ENABLED` = `false`) and extending `AbstractNamedTargetChannel`:

| Channel Key | Class (`Tabula\Automations\Channels\...`) | Payload & Default Host/Disk Rules |
| --- | --- | --- |
| `slack` | `SlackDeliveryChannel` | Escaped Block Kit messages; `allowed_hosts: ['hooks.slack.com', 'hooks.slack-gov.com']`, `include_links: true` |
| `teams` | `TeamsDeliveryChannel` | Adaptive Card v1.4 payloads; `allowed_hosts: ['*.webhook.office.com', '*.logic.azure.com', '*.powerplatform.com', '*.environment.api.powerplatform.com']`, `include_links: true` |
| `webhook` | `WebhookDeliveryChannel` | Canonical JSON envelopes (`scheduled_export.ready`, `alert.triggered`, `alert.resolved`, `row_trigger.fired`) with `X-Tabula-Timestamp`, `X-Tabula-Signature: sha256=HMAC(timestamp.body, secret)` (`require_signing: true`), and `allowed_hosts: []` (configure per-channel or per-target hosts) |
| `storage_drop` | `StorageDropDeliveryChannel` | Streams export files (or JSON payloads for alerts/triggers) to allowlisted Laravel `Storage::disk()` targets (`allowed_disks: null` = any configured disk, or restrict with a list); renders paths through `StoragePathSanitizer` (`ALLOWED_TOKENS`: `table`, `date`, `datetime`, `timestamp`, `tenant`, `export_id`, `schedule_id`, `alert_id`, `trigger_key`, `delivery_id`, `ext`) rejecting `..`, backslashes, leading/trailing slashes, and control characters |

- **Server-configured named targets & policy contracts:** Users pick from server-approved target keys (`targets` array entries with `label`, `tenant_scope`, and optional `authorize` closure) rather than entering arbitrary webhook URLs or storage paths. Every channel implements both `PolicyAwareDeliveryChannel` (`targetSchemaForPolicy()` and `countResolvedTargets()`) and `RowTriggerDeliveryChannel` (`supportsRowTriggers()` and `deliverRowTrigger()`), so the same targets work across scheduled reports, threshold alerts, and [Row-Trigger Automations](10-fx-feeds-portals-triggers-and-hygiene.md#4-row-trigger-automations-abstracttablerowtriggers).
- **SSRF, byte-cap & secret redaction guarantees:** HTTP channels (`slack`, `teams`, `webhook`) validate every target URL through [`OutboundUrlGuard`](09-security-datasources-cli-and-testing.md#outbound-ssrf-protection-outboundurlguard) (HTTPS required by default, IP pinning via `CURLOPT_RESOLVE`, redirects disabled), cap responses to `tabula.security.outbound.max_response_bytes` (default `4096`, hard max `65536`), retry only on network/429/5xx up to `max_retries` (`<= 3`), sanitize error messages to scrub URLs and secret header values, and dispatch `DeliveryChannelDispatched`. Action-level webhooks (`WebhookAction`) enforce the same outbound hardening (see [05 · Actions](05-actions-selection-and-prefill.md#built-in-presets-crud-ops-workflow--utilities)).

### Self-Service Scheduled Reports (`ScheduledReportConfig`)

Enable UI-managed recurring exports per table via `ExportConfig::selfServiceSchedules()` alongside `TABULA_SCHEDULED_REPORTS_DRIVER=database` (and the `tabula-automations-migrations` tables):

```php
use App\Services\SlackDeliveryChannel;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\Tabula;

// Register optional custom delivery channels in AppServiceProvider::boot()
Tabula::extendDeliveryChannel('slack', fn () => new SlackDeliveryChannel());

public function export(): ?ExportConfig
{
    return ExportConfig::make()
        ->formats(['csv' => 'CSV', 'xlsx' => 'Excel (.xlsx)'])
        ->selfServiceSchedules(
            ScheduledReportConfig::make()
                ->presets(['daily', 'weekdays', 'weekly', 'monthly'])
                ->minIntervalMinutes(60)
                ->maxPerUser(5)
                ->channels(['mail', 'slack'])
                ->allowTeamRecipients(true)
                ->allowedRecipientDomains(['acme.com'])
                ->maxRecipients(5)
                ->allowRunNow(true)
                ->authorize(fn (Request $req) => $req->user()?->can('schedule-reports') ?? false),
        );
}
```

- **Safe cadences & quotas:** Users select allowlisted `ScheduleCadencePreset` values (`hourly`, `daily`, `weekdays`, `weekly`, `monthly`, with `day_of_month` capped at `1..28`) compiled by `ScheduleCadence` rather than raw cron strings, enforcing `minIntervalMinutes`, `max_per_user_per_table`, and optional `max_per_tenant`.
- **Anti-spam & SSRF protection:** Defaults to `'self'`-only delivery using the freshly loaded owner's email at run time. Team delivery requires `allowTeamRecipients(true)`, domain allowlisting (`allowedRecipientDomains()`), or a tenant-scoped `RecipientResolver` (`user:<id>`). External channels implement `Tabula\Contracts\DeliveryChannelDriver` and expose server-approved `targetSchema()` options instead of arbitrary client webhook URLs.
- **Merged execution & tenant teardown:** `php artisan tabula:run-scheduled-exports` evaluates both code-defined `ScheduledExport` items and due database schedules (`--source=all|code|database`), acquires distributed `Cache::lock` overlap guards, re-authorizes the owner and Saved View visibility before running, strips newly hidden/restricted columns, and calls `tabula.queue.tenancy_finalizer` in `finally`.
- **Pluggable store:** Swap `'database'` (`DatabaseScheduledExportStore`) with `Tabula::extendScheduledExportDriver('custom', fn ($app, $cfg) => ...)`.

### Threshold & Delta Alerts (`AlertConfig` & `TableAlert`)

Enable UI-managed metric alerts by overriding `AbstractTable::alerts(): ?AlertConfig` alongside `TABULA_ALERTS_DRIVER=database`:

```php
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\AlertMetric;

public function alerts(): ?AlertConfig
{
    return AlertConfig::make()
        ->metrics([
            AlertMetric::rowCount('Matching orders'),
            AlertMetric::sum('amount_cents', 'Total overdue')->format('money', currency: 'USD', divisor: 100),
            ...AlertMetric::fromColumns(['amount_cents']),
        ])
        ->presets(['hourly', 'daily', 'weekdays', 'weekly'])
        ->defaultCooldownMinutes(120)
        ->minCooldownMinutes(15)
        ->allowDeltaConditions(true)
        ->allowRecoveryNotification(true)
        ->channels(['mail', 'notification'])
        ->authorize(fn (Request $req) => $req->user()?->can('manage-table-alerts') ?? false);
}
```

- **Metrics & operators:** `AlertMetric` supports `rowCount()`, `sum()`, `avg()`, `min()`, `max()`, `fromColumns()` (auto-expanding `Sum`/`Average`/`Min`/`Max`/`Count` summarizers; `CustomSummary` requires `AlertMetric::custom()`), and `AlertOperator` covers scalar (`gt`, `gte`, `lt`, `lte`, `eq`, `neq`) plus delta vs. previous check (`delta_gt`, `delta_lt`, `delta_pct_gt`, `delta_pct_lt`; first run records a `baseline` without notifying).
- **Deduplication, cooldown & testing:** `AlertEvaluator` enforces `only_on_state_change`, `notify_on_recovery`, and `cooldown_minutes`, records audit rows in `tabula_alert_runs`, and supports non-mutating live previews via `test_alert` (`POST {uri}/set`).
- **Scheduler & code-defined alerts:** Register code-defined alerts with `Tabula::registerAlert(TableAlert::make(...))` or `config('tabula.alerts.definitions')`, swap storage via `Tabula::extendAlertDriver(...)`, and schedule `php artisan tabula:run-alerts` every minute.

### Multi-Sheet XLSX Lookup Sheets & Dropdown Validation (`XlsxLookupSheet`)

When `openspout/openspout` is installed, `.xlsx` exports and `.xlsx` import templates can include extra reference worksheets (`Ref_*`) and native Excel `<dataValidations>` dropdown lists:

- **Automatic relation lookups:** `includeRelationLookups(bool $enabled = true)` *(default `true` on `ExportConfig` and `ImportConfig`)* auto-generates `Ref_*` sheets from `SelectCell`, `TagListCell`, and `EnumCell` columns, plus `ImportColumn` relation/lookup definitions (`belongsTo`, `belongsToMany`, `morphTo`, `lookupOptions`).
- **Explicit lookup sheets:** Attach custom sheets via `lookupSheet(XlsxLookupSheet|Closure $sheet)` or `lookupSheets([...])` using:
  - `XlsxLookupSheet::make(columnKey, sheetName, options)` for static value lists or `value => label` maps,
  - `XlsxLookupSheet::fromQuery(columnKey, sheetName, $query, valueColumn, ?labelColumn)` for compact SQL lookups,
  - `XlsxLookupSheet::fromNestedQuery(columnKey, sheetName, $parentQuery, childRelation, parentColumn, childColumn, pathDelimiter: ' > ')` for 2-level hierarchy tokens, and
  - `XlsxLookupSheet::makeToggleSheet(checkedValue: 'Yes', uncheckedValue: 'No')` for `Ref_Toggle` dropdowns used by matrix sheets.
- `XlsxLookupSheet::sanitizeSheetName()` enforces valid Excel `Ref_*` names capped at `31` characters. `OpenSpoutXlsxDriver` invokes `XlsxDropdownInjector::injectWorkbook()` to apply OOXML `<sheetViews>` (via `freezeHeaderRow()`), `<autoFilter>` (via `autoFilter()`), and `<dataValidations>` across Sheet 1 and companion sheets in a single O(1)-memory `ZipArchive` pass on unencrypted workbooks.

### Macro-Free XLSX Multi-Selection & 1:N Companion Sheets (`XlsxMultiSelectMode`)

Excel does not allow native multi-select dropdowns without VBA macros. Tabula provides four macro-free `Tabula\Enums\XlsxMultiSelectMode` strategies configurable at the table level (`$exportConfig->multiSelectMode(...)`, `$importConfig->multiSelectMode(...)`, `$exportConfig->allowMultiSelectModeSelection([...])`) or per column, with O(1) NDJSON disk-spooled streaming (`XlsxSpoolBuffer`) and full `GenerateTableExportJob` / `ImportTableRowsJob` queued parity:

| Mode | Strategy & Key API | Round-Trip Behavior |
| --- | --- | --- |
| `XlsxMultiSelectMode::Delimited` *(default)* | Joins multiple values in a single primary cell using `Column::exportSeparator()`. | Normalizes `TagListCell`, `SelectCell::multiple()`, nested arrays, and hierarchy tokens cleanly on export and splits tokens on import. |
| `XlsxMultiSelectMode::Slots` | `Column::exportSlots(minSlots: 3, maxSlots: null, autoExpand: true, headerPattern: '{label} [{n}]', allowDuplicates: false, overflow: 'join_last')` and `ImportColumn::slots(...)` (`XlsxSlotConfig`). | Expands each multi-value column into `{label} [1]..[n]` columns (capped by `tabula.exports.xlsx.max_slots`, default `50`) with single-select `Ref_*` dropdowns; `ImportSlotCoalescer` merges slot groups back into lists during preview/commit. |
| `XlsxMultiSelectMode::ChildSheet` | `Column::exportChildSheet($relation, $attr)` or `$exportConfig->childSheet(...)` / `$importConfig->childSheet(...)` with `XlsxChildSheet::make()` & `XlsxChildColumn` (or `XlsxChildSheet::fromValues()`). | Exports 1:N child records onto dedicated `Rel_*` worksheets linked by `parentKey()`. Supports simple 2-column sheets or multi-attribute child rows with `XlsxChildColumn::belongsTo()` `Ref_*` dropdowns, `syncMode('replace' \| 'append' \| 'upsert')`, `upsertBy()`, `pruneMissing()`, `parentLinkMode('workbook' \| 'workbook_or_scoped_db')`, `exportQuery()`, `createDefaults()`, and `fillScope()`. Use `csvChildSheetFallback('delimited' \| 'omit' \| 'reject')` to control CSV exports when child sheets are defined. |
| `XlsxMultiSelectMode::Matrix` | `Column::exportMatrix()`, `ImportColumn::matrix()`, or `ImportConfig::matrixSheet()` (`XlsxMatrixConfig`). | Exports a `Matrix_*` companion worksheet with one column per option (`Yes`/blank with `Ref_Toggle` dropdown, capped by `tabula.exports.xlsx.max_matrix_options`, default `100`, with `onMatrixOverflow('fallback' \| 'throw')`). On import, `Matrix_*` selections authoritatively override Sheet 1 values. |

```php
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\XlsxChildColumn;
use Tabula\Exports\XlsxChildSheet;

public function export(): ?ExportConfig
{
    return ExportConfig::make()
        ->formats(['csv', 'xlsx'])
        ->multiSelectMode(XlsxMultiSelectMode::Slots)
        ->allowMultiSelectModeSelection([
            XlsxMultiSelectMode::Delimited,
            XlsxMultiSelectMode::Slots,
            XlsxMultiSelectMode::ChildSheet,
            XlsxMultiSelectMode::Matrix,
        ])
        ->freezeHeaderRow()
        ->autoFilter()
        ->childSheet(
            XlsxChildSheet::make('line_items', 'items', 'Rel_LineItems')
                ->parentKey('order_number')
                ->syncMode('upsert')
                ->upsertBy(['sku'])
                ->pruneMissing()
                ->columns([
                    XlsxChildColumn::make('sku', 'SKU')->required()->belongsTo(Product::class, lookupColumn: 'sku'),
                    XlsxChildColumn::make('qty', 'Qty')->required()->rules(['integer', 'min:1']),
                ]),
        );
}
```

- **Progressive-disclosure UI:** `TableExportModal` renders the Excel layout picker only when `format === 'xlsx'` and `allowMultiSelectModeSelection()` exposes more than one mode. `TableImportModal` adds a **Download XLSX template** action (when `xlsx` is enabled, honoring `?format=xlsx&layout=...`), displays detected workbook sheets with role badges (`Primary`, `Child`, `Matrix`, `Lookup (ignored)`), lets users toggle auto-merged slot columns back to single-column mapping, surfaces sheet-qualified preview errors (`Sheet!Row N`), and warns when uploading CSV for a table with companion child/matrix sheets.

### Export Governance & Data-Loss Prevention (DLP)

Export governance is **opt-in and zero-overhead when disabled** (`tabula.exports.governance.enabled` defaults to `false`). Attach `ExportGovernanceConfig` per table via `$exportConfig->governance(...)` (or opt out of global `tabula.exports.governance.defaults` with `$exportConfig->withoutGovernance()`):

```php
use App\Models\User;
use App\Notifications\ExportApprovalNeeded;
use App\Notifications\ExportDecisionReady;
use Illuminate\Http\Request;
use Tabula\Columns\TextColumn;
use Tabula\Enums\RedactionStrategy;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\Governance\ExportApprovalConfig;
use Tabula\Exports\Governance\ExportGovernanceConfig;
use Tabula\Exports\Governance\ExportQuotaConfig;
use Tabula\Exports\Governance\ExportReasonConfig;
use Tabula\Exports\Governance\ExportRedactionProfile;

public function columns(): array
{
    return [
        TextColumn::make('customer_email', 'Email')->sensitive('pii'),
        TextColumn::make('ssn_last4', 'SSN')->sensitive('pii')->exportRedaction(RedactionStrategy::Mask),
    ];
}

public function export(): ?ExportConfig
{
    return ExportConfig::make()
        ->formats(['csv', 'xlsx'])
        ->withMetadataHeader(true)
        ->governance(
            ExportGovernanceConfig::make()
                ->reason(
                    ExportReasonConfig::make()
                        ->presets([
                            'audit' => 'Compliance Audit',
                            'support' => ['label' => 'Customer Support', 'requires_note' => true],
                        ])
                        ->minLength(8)
                        ->maxLength(500)
                        ->allowCustomReason(true),
                )
                ->redactionProfiles([
                    ExportRedactionProfile::make('analyst')
                        ->label('Analyst (Masked PII)')
                        ->authorize(fn (Request $req): bool => $req->user() !== null)
                        ->defaultForSensitive(RedactionStrategy::PartialMask)
                        ->column('ssn_last4', RedactionStrategy::Hash)
                        ->maskMaskedCells(true),
                    ExportRedactionProfile::make('compliance')
                        ->label('Compliance (Unmasked)')
                        ->authorize(fn (Request $req): bool => $req->user()?->hasRole('compliance') === true)
                        ->allowUnmaskingMaskedCells(true),
                ])
                ->resolveRedactionProfile(fn (Request $req): string => $req->user()?->hasRole('compliance') ? 'compliance' : 'analyst')
                ->quota(
                    ExportQuotaConfig::make()
                        ->perActor(maxRowsPerHour: 10000, maxRowsPerDay: 50000, maxJobsPerDay: 20)
                        ->perTenant(maxRowsPerDay: 250000, maxJobsPerDay: 100)
                        ->exemptWhen(fn (Request $req): bool => $req->user()?->hasRole('compliance') === true)
                        ->showInModal(true),
                )
                ->approval(
                    ExportApprovalConfig::make()
                        ->rowThreshold(5000)
                        ->whenUnmaskedSensitiveColumns(true)
                        ->authorizeApprover('approve-exports')
                        ->disallowSelfApproval(true)
                        ->requireRejectionReason(true)
                        ->ttlMinutes(1440)
                        ->notifyApprovers(fn ($table, $record) => User::role('compliance')->get(), ExportApprovalNeeded::class)
                        ->notifyRequester(ExportDecisionReady::class),
                )
                ->audit(enabled: true, store: 'database', includeFilterSnapshot: true),
        );
}
```

- **Justification Reasons (`ExportReasonConfig`):** Captures `reason_code` and `reason_note` on `POST {uri}/export`, enforces `minLength()` / `maxLength()` and `requireNoteWhenPreset()`, and optionally appends the reason and export fingerprint to spreadsheet metadata headers (`includeInMetadataHeader(true)`).
- **Redaction Profiles (`ExportRedactionProfile`, `RedactionStrategy`):** Columns marked via `Column::sensitive(bool|string)` or `Column::exportRedaction(RedactionStrategy|Closure)` (and `MaskedTextCell` columns) resolve an active profile per request using `RedactionStrategy::Allow`, `Mask`, `PartialMask`, `Hash` (keyed HMAC-SHA256 using `tabula.exports.governance.hash_salt` or `app.key`), `Omit`, or `StaticPlaceholder`. Omitted columns are excluded from export headers and UI column pickers; if no profile is authorized, the request fails closed with HTTP `403`.
- **Volume Quotas (`ExportQuotaConfig`, `QuotaScope`):** Enforces rolling hourly/daily row and job limits per `QuotaScope::Actor` and `QuotaScope::Tenant` using atomic reserve/commit/release across `'cache'`, `'database'`, or custom `Tabula::extendExportQuotaStore()` drivers. Exceeded limits dispatch `TableExportQuotaExceeded` and return HTTP `429` with `Retry-After` and `code: 'export_quota_exceeded'`. Set `tabula.exports.governance.quota_fail_closed` (`true` by default) to return HTTP `503` if the quota store is unavailable.
- **Dual-Control Approvals (`ExportApprovalConfig`, `ExportApprovalStatus`):** Exports exceeding `rowThreshold()`, touching `whenSensitiveColumns()` / `whenUnmaskedSensitiveColumns()`, or matching `requireWhen()` pause in `pending_approval` (`mode: 'pending_approval'`), dispatch `TableExportApprovalRequested`, and await an authorized approver (`POST {uri}/export/{exportId}/approve` or `/reject`) with separation-of-duties (`disallowSelfApproval(true)`), optional `requireRejectionReason()`, and atomic resolution across `'cache'`, `'database'`, or `Tabula::extendExportApprovalStore()` (stale transitions throw `ExportApprovalConflictException` with HTTP `409`).
- **Compliance Audit Context & Ledger (`ExportAuditContext`, `ExportAuditLogger`):** Computes a deterministic SHA-256 `fingerprint` and attaches immutable `ExportAuditContext` metadata (actor, IP, hashed user agent, redacted columns, sanitized filters, reason, approval status) to `TableExportRequested`, `TableExportCompleted`, `TableExportFailed`, and `TableExportDownloaded`. Set `audit_store` to `'event_only'` *(default)*, `'database'` (`tabula_export_audits`), or register a custom driver via `Tabula::extendExportAuditStore()`.
- **Lazy Frontend UI (`TableExportGovernancePanel`):** `TableExportModal` dynamically imports `TableExportGovernancePanel.vue` via `defineAsyncComponent` only when `schema.exports.governance` is present, rendering reason selectors, per-column redaction badges, optional quota usage bars, live `429` retry countdowns, and `pending_approval` / `rejected` / `expired` status views.

---

## Tenant-Scoped Imports (`ImportConfig`)

```php
use App\Models\Customer;
use App\Models\Order;
use App\Models\Tag;
use Illuminate\Http\Request;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;

public function import(): ?ImportConfig
{
    return ImportConfig::make()
        ->formats(['csv', 'xlsx'])
        ->authorize(fn (Request $req) => $req->user()?->can('create', Order::class) === true)
        ->fillScope(fn (Request $req) => ['team_id' => $req->user()?->current_team_id])
        ->withTemplateExampleRow(true)
        ->columns([
            ImportColumn::make('order_number', 'Order #')->required()->unique('orders')->aliases(['order_no']),
            ImportColumn::make('customer_email', 'Email')->required()->rules(['email'])->example('ops@acme.test'),
            ImportColumn::make('customer_id', 'Customer')->belongsTo(Customer::class, lookupColumn: 'email'),
            ImportColumn::make('tag_ids', 'Tags')->belongsToMany('tags', Tag::class, lookupColumn: 'name')->nullable(),
            ImportColumn::make('amount_cents', 'Amount')->required()->transform(fn ($v) => (int) $v),
        ])
        ->upsertBy('order_number')
        ->afterRow(static function (Order $order, array $validatedRow, Request $request, bool $wasUpdated): void {
            // Optional post-save hook with created vs updated status
        });
}
```

- **Zero-boilerplate model persistence:** `handleRow()` is optional. When omitted, `ImportExecutor` instantiates or updates `$table->query()->getModel()`, merges `fillScope()`, matches `upsertBy()` keys strictly through `$table->query()`, and executes any post-save relation sync inside `DB::transaction()` chunks (`persistChunk()` prefetches relation targets and single-column `upsertBy()` keys in `500`-ID batches). Pass `->handleRow(...)` whenever custom persistence is needed.
- **Relational & validation helpers on `ImportColumn` & `ImportConfig`:** `ImportColumn` supports `nullable()`, `unique(string $table, ?string $column = null)` *(automatically stripped by `buildRules()` for `upsertBy()` key columns so updates do not fail self-uniqueness)*, `example()`, `slots()`, `matrix()`, `lookupOptions()`, `clearOnEmpty(bool)`, `lookupLabelColumn:` on `belongsTo()` / `belongsToMany()`, `jsonPath(string $path)` / `targetAttribute()` *(routes imported values to nested Eloquent JSON attributes)*, `afterSaveOnly()` *(skips parent `forceFill` for post-save relation/EAV hooks)*, and **10 Eloquent relation mappers**: `belongsTo()`, `hasOne()`, `morphOne()`, `belongsToMany()`, `morphToMany()`, `morphedByMany()`, `hasMany()`, `morphMany()`, `morphTo()`, and `nestedRelation()`. Adding `importable: true` in `CustomFieldsPlugin` automatically appends custom-field `ImportColumn`s and EAV post-save hooks via `TableBuilder::resolveImportConfig()`. `ImportConfig` adds `parentKey()`, `multiSelectMode()`, `childSheet()` / `childSheets()`, `matrixSheet()`, and `requireScopedAutoLookups(bool)` *(or global `tabula.imports.require_scoped_auto_lookups`)* to suppress unscoped auto-generated lookup dropdowns on multi-tenant tables.
- **Multi-stage workflow & XLSX security guardrails:** Users download CSV or multi-sheet XLSX templates (`GET {uri}/import/template?format=xlsx&layout=...`, populated with an optional sample row, `Rel_*` / `Matrix_*` companion sheets, and `Ref_*` lookup tabs), upload a file for delimiter/encoding auto-detection & dry-run validation (`POST {uri}/import/preview`) or multi-sheet XLSX parsing (`XlsxWorkbookReader` skips `Ref_*` tabs and enforces `tabula.imports.xlsx.max_sheets`, `max_child_rows`, `max_matrix_cells`, `max_uncompressed_xml_bytes`, and zip compression-ratio limits), optionally download rejected rows with sheet-qualified error coordinates (`GET {uri}/import/{importId}/errors`), and commit idempotently (`POST {uri}/import`, dispatching `ImportTableRowsJob` for queued chunks and companion child sheets).

### Saved Mapping Profiles, Safe Cell Transforms & Dry-Run Match Modes

Enable repeatable imports on any `ImportConfig` with `$import->mappingProfiles(...)` and/or code-defined `$import->presetMappingProfiles([...])`:

- **Profile Stores & Scoping (`ImportMappingProfileStore`):** Built-in drivers are `'null'` *(default)*, `'array'`, `'cache'`, and `'database'` (`tabula_import_mapping_profiles`), plus custom stores via `Tabula::extendImportProfileStore()`. `ImportMappingProfileResolver` caches visible profiles per `Request` in a `WeakMap` (flushed on Laravel Octane `RequestTerminated`), filters personal/team profiles by tenant scope and `ActorResolver`, and enforces per-table/actor/team quotas (`ImportMappingProfileQuotaException`).
- **Header Fingerprinting & Auto-Matching (`ImportProfileMatcher`):** Scores visible presets and stored profiles against uploaded headers, `headerAliases()`, and `slotMappings()`, automatically applying the highest match when its score meets `autoApplyThreshold` (default `0.85`) and dispatching `ImportMappingProfileAutoMatched` (pass an explicit `profile_id` or `""` to bypass auto-match). CRUD endpoints (`GET/POST {uri}/import/profiles`, `PATCH/DELETE {uri}/import/profiles/{profileId}`) are mounted automatically by `Route::table()` and sanitized through `ImportProfileSanitizer` so dropped/unauthorized columns never leak.
- **Safe Cell Transform Pipeline (`ImportTransform`, `ImportTransformPipeline`):** Declare deterministic, zero-`eval` column transform chains using the closed 11-type `ImportTransformType` allowlist (`trim`, `lowercase`, `uppercase`, `titlecase`, `regex_replace` with ReDoS safety validation, `default_if_empty`, `parse_number`, `parse_boolean`, `format_date`, `map_values`, and `split_delimiter`) plus per-column fallback defaults (`column_defaults`). Per-table `ImportMappingProfileConfig::allowedTransforms([...])` and `tabula.imports.transforms.*` bounds reject invalid rules with `InvalidImportTransformException`.
- **Match Modes & Dry-Run Impact Analysis (`ImportMatchMode`, `ImportDryRunAnalyzer`):** Control upsert behavior with `ImportMatchMode::InsertOnly`, `Upsert`, `UpdateOnly`, or `SkipDuplicates` (validated against `upsertBy()`). `POST {uri}/import/preview` returns read-only `inserts`, `updates`, `skips`, and `invalid` counts via `ImportDryRunAnalyzer` (dispatching `ImportDryRunCompleted`) without modifying the database.

### Automated Drop-In Ingestion Pipelines (`ImportIngestionConfig`)

Automate recurring CSV/XLSX drops from local or remote Laravel disks (`s3`, `sftp`, `local`) into any `ImportConfig` using the same `ImportPreviewService`, `ImportMappingProfileResolver`, `ImportTransformPipeline`, and `ImportExecutor` pipeline:

```php
use Tabula\Imports\Ingestion\ImportIngestionConfig;

public function import(): ?ImportConfig
{
    return ImportConfig::make()
        ->formats(['csv', 'xlsx'])
        ->columns([...])
        ->upsertBy('order_number')
        ->mappingProfiles()
        ->automatedIngestion(
            ImportIngestionConfig::make('orders-drop')
                ->disk('local')
                ->prefixes(inbox: 'drops/orders/inbox', processed: 'drops/orders/processed', failed: 'drops/orders/failed')
                ->patterns(['*.csv', '*.xlsx'])
                ->minFileAgeSeconds(10)
                ->asSystemActor('system:orders-drop')
        );
}
```

- **Declarative Registration:** Declare pipelines directly via `$import->automatedIngestion(...)`, `Tabula::registerImportIngestion(ImportIngestionPipeline::make(...))`, or `tabula.imports.ingestion.pipelines` in `config/tabula.php`, and run them on demand or on a schedule with `php artisan tabula:run-import-ingestion` (`--table=`, `--pipeline=`, `--tenant=`, `--max-files=50`, `--dry-run`, `--sync`, `--recover-stale`).
- **Atomic Claims, Deduplication & Quarantine (`FilesystemDiskIngestionSource`):** Uses `Cache::lock()` to atomically move eligible files (ignoring `.tmp`/`.part`/`.crdownload`/`.uploading` partials newer than `minFileAgeSeconds`) from `inbox/` to `processing/`, enforces `max_file_size_kb` byte limits (`IngestionFileTooLargeException`) while streaming to temp storage, deduplicates by SHA-256 checksum over `dedup_window_hours`, resolves profiles automatically, executes via `IngestImportFileJob` as `runAsUser()` or `asSystemActor()`, and archives completed files to `processed/YYYY-MM-DD/` or quarantines failures (with optional error CSVs) to `failed/YYYY-MM-DD/` while dispatching `ImportIngestionStarted` and `ImportIngestionCompleted`. Register custom sources (e.g., SFTP/HTTP) via `Tabula::extendImportIngestionSource()`.

## Pruning Temporary Artifacts (`tabula:prune`)

Schedule daily cleanup of expired snapshots, unlocked expired or aged failed frozen snapshots plus their orphaned blobs (preserving locked and permanently locked snapshots), temporary import previews/error CSVs, expired `'cache'` import mapping profiles, aged automated ingestion `processed/` & `failed/` artifacts (when `tabula.imports.ingestion.retention_days` is set), queued export files, completed bulk batch status records, export governance artifacts (expired approvals, quota event windows, and audit records older than `tabula.exports.governance.audit_retention_days`), aged `tabula_pii_reveal_audits` break-glass records (older than `tabula.security.break_glass.retention_days`, default `365`), aged `tabula_alert_runs` entries (older than `tabula.alerts.run_history_retention_days`, default `30` days), aged terminal approval requests (when `tabula.approvals.retention_days` is set), soft-deleted comments older than `tabula.comments.prune_deleted_after_days` (when set to `>= 1`), expired `tabula_ai_token_usage` rows (older than `tabula.ai.token_budgets.stores.database.retention_days`, default `90`, when using the `'database'` store; missing optional tables are skipped safely), aged `tabula_change_history` entries (when `tabula.change_history.retention_days` is set and the table exists), plus expired/revoked live data feeds (`tabula.feeds.prune_after_days`, default `30`), expired/revoked partner portal grants and sessions (`tabula.partner_portals.prune_after_days`, default `30`), aged row-trigger runs (`tabula.row_triggers.run_history_retention_days`, default `30`), and aged hygiene issues & duplicate clusters (`tabula.hygiene.retention_days`, default `30`):

```bash
php artisan tabula:prune
php artisan tabula:prune --dry-run
```

> **Note on `--dry-run` with `'cache'` stores:** `tabula:prune --dry-run` counts rows across database tables for feeds, partner portals, row-trigger runs, and hygiene records (skipping legacy prune targets in dry-run mode). Because cache-backed stores (`'cache'` default) cannot be enumerated cleanly for dry-run counts, `--dry-run` skips non-database store counting for feeds and partner portals, emits a warning noting which stores were skipped, and reports database-table counts only. Running `tabula:prune` without `--dry-run` prunes both active cache/custom stores and any existing database tables.

---

**Next:** [07 · Details, View Modes & Power UX](07-details-view-modes-and-power-ux.md) · [CLI & Testing](09-security-datasources-cli-and-testing.md)
