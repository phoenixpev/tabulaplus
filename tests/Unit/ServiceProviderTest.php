<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Traits\Macroable;
use stdClass;
use Tabula\AbstractTable;
use Tabula\Ai\TokenBudgets\ArrayAiTokenBudgetStore;
use Tabula\Alerts\TableAlert;
use Tabula\Console\Generator\TableGenerationOrchestrator;
use Tabula\Console\Generator\TableSchemaIntrospector;
use Tabula\Contracts\DataSourceCapabilities;
use Tabula\Contracts\DataSourceResult;
use Tabula\Enums\ActionType;
use Tabula\Enums\ActionVariant;
use Tabula\Enums\Alignment;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\DatePreset;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\PinPosition;
use Tabula\Enums\RouteDispatch;
use Tabula\Enums\SearchMode;
use Tabula\Enums\SummaryScope;
use Tabula\Enums\TabCountMode;
use Tabula\Enums\TableDensity;
use Tabula\Enums\TransportMode;
use Tabula\Enums\WrapMode;
use Tabula\Exceptions\AmbiguousTableRouteException;
use Tabula\FrozenSnapshots\Stores\ArrayFrozenSnapshotStore;
use Tabula\Imports\Ingestion\ImportIngestionConfig;
use Tabula\Imports\Ingestion\ImportIngestionPipeline;
use Tabula\Imports\Profiles\ImportMappingProfileData;
use Tabula\Imports\Profiles\Stores\ArrayImportMappingProfileStore;
use Tabula\TableConfig;
use Tabula\TableContext;
use Tabula\Tabula;
use Tabula\TabulaManager;
use Tabula\TabulaServiceProvider;
use Tabula\Tests\TestCase;

final class ServiceProviderTest extends TestCase
{
    public function test_registers_singleton_manager_alias_and_facade(): void
    {
        $manager = $this->app->make(TabulaManager::class);
        $aliased = $this->app->make('tabula');

        $this->assertInstanceOf(TabulaManager::class, $manager);
        $this->assertSame($manager, $aliased);
        $this->assertSame($manager, Tabula::getFacadeRoot());
        $this->assertSame(1, Tabula::contractVersion());
    }

    public function test_merges_complete_default_configuration(): void
    {
        $config = Tabula::config();

        $this->assertIsArray($config);

        foreach ([
            'transport',
            'defaults',
            'expandable',
            'imports',
            'snapshots',
            'undo',
            'locking',
            'localization',
            'charts',
            'theme',
            'plugins',
            'guardrails',
            'idempotency',
            'observability',
            'queue',
            'typegen',
            'generator',
            'debug',
            'preferences',
            'state',
            'exports',
            'security',
            'routing',
            'automations',
            'scheduled_reports',
            'alerts',
            'change_history',
            'frozen_snapshots',
            'comments',
            'attachments',
        ] as $topLevelKey) {
            $this->assertArrayHasKey($topLevelKey, $config);
        }

        $this->assertSame('tanstack-query', Tabula::config('transport'));
        $this->assertSame([], Tabula::config('plugins'));
        $this->assertSame('encrypted', Tabula::config('security.row_key_encoder'));
        $this->assertSame('fallback', Tabula::config('defaults.invalid_web_query_behavior'));
        $this->assertSame('fallback_default', Tabula::config('missing.key', 'fallback_default'));
        $this->assertNull(Tabula::config('queue.tenancy_finalizer'));
        $this->assertSame('null', Tabula::config('scheduled_reports.driver'));
        $this->assertSame('null', Tabula::config('alerts.driver'));
        $this->assertSame(5, Tabula::config('automations.max_consecutive_failures'));
        $this->assertSame(5, Tabula::config('automations.test_throttle_per_minute'));
        $this->assertFalse(Tabula::config('change_history.enabled'));
        $this->assertSame('null', Tabula::config('change_history.driver'));
        $this->assertSame('60,1', Tabula::config('routing.history_throttle'));
        $this->assertSame('30,1', Tabula::config('routing.history_revert_throttle'));
        $this->assertSame('null', Tabula::config('frozen_snapshots.driver'));
        $this->assertSame('filesystem', Tabula::config('frozen_snapshots.blob.driver'));
        $this->assertSame(2000, Tabula::config('frozen_snapshots.sync_row_threshold'));
        $this->assertSame(50000, Tabula::config('frozen_snapshots.max_rows'));
        $this->assertSame('30,1', Tabula::config('routing.reveal_throttle'));
        $this->assertSame('60,1', Tabula::config('routing.reveal_copy_throttle'));
        $this->assertSame(30, Tabula::config('security.break_glass.default_ttl_seconds'));
        $this->assertSame(300, Tabula::config('security.break_glass.max_ttl_seconds'));
        $this->assertSame('log', Tabula::config('security.break_glass.audit_store'));
        $this->assertSame('tabula_pii_reveal_audits', Tabula::config('security.break_glass.audit_table'));
        $this->assertSame('cache', Tabula::config('security.break_glass.rate_limit.driver'));
        $this->assertSame('null', Tabula::config('comments.driver'));
        $this->assertSame('60,1', Tabula::config('routing.comments_mentions_throttle'));
        $this->assertFalse(Tabula::config('attachments.enabled'));
        $this->assertSame('json_column', Tabula::config('attachments.default_provider'));
        $this->assertSame('null', Tabula::config('attachments.scan.driver'));
        $this->assertSame('null', Tabula::config('imports.profiles.driver'));
        $this->assertFalse(Tabula::config('imports.profiles.allow_team_sharing'));
        $this->assertSame(0.85, Tabula::config('imports.profiles.auto_apply_threshold'));
        $this->assertSame(25, Tabula::config('imports.profiles.max_per_user_per_table'));
        $this->assertSame('null', Tabula::config('imports.ingestion.driver'));
        $this->assertSame(60, Tabula::config('imports.ingestion.stale_processing_minutes'));
        $this->assertSame(168, Tabula::config('imports.ingestion.dedup_window_hours'));
        $this->assertNull(Tabula::config('imports.ingestion.retention_days'));
    }

    public function test_registers_generate_table_command_without_eager_generator_bindings(): void
    {
        $this->assertFalse($this->app->bound(TableGenerationOrchestrator::class));
        $this->assertFalse($this->app->bound(TableSchemaIntrospector::class));

        $commands = Artisan::all();
        $this->assertArrayHasKey('tabula:generate', $commands);
        $this->assertArrayHasKey('tabula:ai-eval', $commands);
        $this->assertArrayHasKey('make:table', $commands);
        $this->assertArrayHasKey('tabula:run-import-ingestion', $commands);
        $this->assertArrayHasKey('tabula:run-triggers', $commands);
        $this->assertArrayHasKey('tabula:scan-hygiene', $commands);

        $tabulaCommands = array_filter(
            array_keys($commands),
            static fn (string $name): bool => str_starts_with($name, 'tabula:') || str_starts_with($name, 'make:table'),
        );
        $this->assertCount(19, $tabulaCommands);
    }

    public function test_registers_driver_extensions_on_tabula_manager(): void
    {
        $prefCallback = static fn (): string => 'pref';
        $stateCallback = static fn (): string => 'state';
        $exportCallback = static fn (): string => 'export';
        $encoderCallback = static fn (): string => 'encoder';
        $schedCallback = static fn (): string => 'sched';
        $alertCallback = static fn (): string => 'alert';
        $channelCallback = static fn (): string => 'channel';
        $historyCallback = static fn (): string => 'history';
        $frozenStoreCallback = static fn (): string => 'frozen_store';
        $frozenBlobCallback = static fn (): string => 'frozen_blob';
        $attProviderCallback = static fn (): string => 'att_provider';
        $attScannerCallback = static fn (): string => 'att_scanner';
        $profileStoreCallback = static fn (): string => 'profile_store';
        $ingestionSourceCallback = static fn (): string => 'ingestion_source';

        Tabula::extendPreferenceDriver('redis', $prefCallback);
        Tabula::extendStateDriver('cookie', $stateCallback);
        Tabula::extendExportDriver('pdf', $exportCallback);
        Tabula::extendRowKeyEncoder('custom', $encoderCallback);
        Tabula::extendScheduledExportDriver('custom_sched', $schedCallback);
        Tabula::extendAlertDriver('custom_alert', $alertCallback);
        Tabula::extendDeliveryChannel('slack', $channelCallback);
        Tabula::extendChangeHistoryDriver('custom_history', $historyCallback);
        Tabula::extendFrozenSnapshotStore('custom_fs_store', $frozenStoreCallback);
        Tabula::extendFrozenSnapshotBlobStorage('custom_fs_blob', $frozenBlobCallback);
        Tabula::extendAttachmentProvider('custom_att_provider', $attProviderCallback);
        Tabula::extendAttachmentScanner('custom_att_scanner', $attScannerCallback);
        Tabula::extendImportProfileStore('custom_profiles', $profileStoreCallback);
        Tabula::extendImportIngestionSource('custom_sftp', $ingestionSourceCallback);

        $this->assertSame(['redis' => $prefCallback], Tabula::preferenceDriverExtensions());
        $this->assertSame(['cookie' => $stateCallback], Tabula::stateDriverExtensions());
        $this->assertSame(['pdf' => $exportCallback], Tabula::exportDriverExtensions());
        $this->assertSame(['custom' => $encoderCallback], Tabula::rowKeyEncoderExtensions());
        $this->assertSame(['custom_sched' => $schedCallback], Tabula::scheduledExportDriverExtensions());
        $this->assertSame(['custom_alert' => $alertCallback], Tabula::alertDriverExtensions());
        $this->assertSame(['slack' => $channelCallback], Tabula::deliveryChannelExtensions());
        $this->assertSame(['custom_history' => $historyCallback], Tabula::changeHistoryDriverExtensions());
        $this->assertSame(['custom_fs_store' => $frozenStoreCallback], Tabula::frozenSnapshotStoreExtensions());
        $this->assertSame(['custom_fs_blob' => $frozenBlobCallback], Tabula::frozenSnapshotBlobStorageExtensions());
        $this->assertSame(['custom_att_provider' => $attProviderCallback], Tabula::attachmentProviderExtensions());
        $this->assertSame(['custom_att_scanner' => $attScannerCallback], Tabula::attachmentScannerExtensions());
        $this->assertSame(['custom_profiles' => $profileStoreCallback], Tabula::importProfileStoreExtensions());
        $this->assertSame(['custom_sftp' => $ingestionSourceCallback], Tabula::importIngestionSourceExtensions());

        $fakeStore = Tabula::fakeImportProfiles([
            new ImportMappingProfileData(id: 'p1', tableName: 'orders', name: 'Seed', mapping: ['order_number' => 'Order']),
        ]);
        $this->assertInstanceOf(ArrayImportMappingProfileStore::class, $fakeStore);
        $this->assertSame($fakeStore, Tabula::fakeImportProfileStore());
        Tabula::clearFakeImportProfiles();
        $this->assertNull(Tabula::fakeImportProfileStore());

        $dummyTableClass = (new class extends AbstractTable
        {
            public function columns(): array
            {
                return [];
            }
        })::class;
        $pipeline = ImportIngestionPipeline::make(
            'orders_drop',
            $dummyTableClass,
            ImportIngestionConfig::make('orders_drop')->disk('local'),
        );
        Tabula::registerImportIngestion($pipeline);
        $this->assertArrayHasKey('orders_drop', Tabula::registeredImportIngestions());
        Tabula::clearRegisteredImportIngestions();
        $this->assertSame([], Tabula::registeredImportIngestions());
    }

    public function test_loads_english_translations_under_tabula_namespace(): void
    {
        $this->assertSame(
            'Showing 1 to 10 of 50 results',
            trans('tabula::tabula.pagination.showing', ['from' => 1, 'to' => 10, 'total' => 50]),
        );
        $this->assertSame('Last 30 days', trans('tabula::tabula.filters.presets.last_30_days'));
        $this->assertSame('Equals', trans('tabula::tabula.filters.operators.equals'));
        $this->assertSame('Data table', trans('tabula::tabula.accessibility.table_label'));
    }

    public function test_loads_complete_ai_translations_without_removed_draft_keys(): void
    {
        $ai = trans('tabula::tabula.ai');
        $this->assertIsArray($ai);

        $expectedKeys = [
            // FEAT-09 core AI keys (29)
            'ask_label',
            'ask_placeholder',
            'summarize_label',
            'apply',
            'refine',
            'undo',
            'dismiss',
            'submit',
            'cancel',
            'confidence',
            'aggregates_only_badge',
            'row_sample_badge',
            'dropped_fields_notice',
            'applied_notice',
            'proposal_empty',
            'import_suggest_mappings',
            'import_apply_high_confidence',
            'import_normalizations',
            'unavailable',
            'rate_limited',
            'driver_error',
            // Token budgets (10)
            'token_budget_exceeded',
            'token_budget_exceeded_no_reset',
            'token_budget_exceeded_user_daily',
            'token_budget_exceeded_user_daily_no_reset',
            'token_budget_exceeded_user_monthly',
            'token_budget_exceeded_user_monthly_no_reset',
            'token_budget_exceeded_tenant_daily',
            'token_budget_exceeded_tenant_daily_no_reset',
            'token_budget_exceeded_tenant_monthly',
            'token_budget_exceeded_tenant_monthly_no_reset',
            'summary_title',
            'summary_regenerate',
            'summary_focus_placeholder',
            'summary_anomalies',
            'summary_follow_ups',
            'loading_query',
            'loading_summary',
            'loading_import',
            // Charts (12)
            'ask_placeholder_charts',
            'chip_chart',
            'chart_other_bucket',
            'chart_preview_title',
            'chart_truncated_notice',
            'chart_mixed_currencies_split',
            'chart_mixed_currencies_blocked',
            'chart_mixed_currencies_per_bucket',
            'chart_filter_currency',
            'chart_switch_bar_split',
            'chart_remove',
            'chart_badge',
            // Drill-down (23)
            'drill_down_fallback_label',
            'drill_down_action_open_inline',
            'drill_down_action_open_drawer',
            'drill_down_action_focus_link',
            'drill_down_action_both',
            'drill_down_cta_open',
            'drill_down_cta_focus',
            'drill_down_cta_both',
            'drill_down_cta_apply_and_open',
            'drill_down_cta_apply_and_focus',
            'drill_down_cta_apply_and_both',
            'drill_down_more_matches',
            'drill_down_empty',
            'drill_down_tab_badge',
            'drill_down_sub_table_badge',
            'drill_down_linked_badge',
            'drill_down_off_page_drawer_note',
            'drill_down_applied_opened',
            'drill_down_applied_focused',
            'drill_down_applied_both',
            'drill_down_undo_close',
            'drill_down_undone',
            'drill_down_command_label',
            // Approval Triage (44)
            'triage_label',
            'triage_title',
            'triage_tab_summary',
            'triage_tab_approvals',
            'triage_command_label',
            'triage_privacy_badge',
            'triage_focus_placeholder',
            'triage_refresh',
            'triage_loading',
            'triage_waiting_on_me',
            'triage_overdue_sla',
            'triage_due_soon_sla',
            'triage_maker_blocked',
            'triage_already_voted',
            'triage_delegated',
            'triage_quorum_in_progress',
            'triage_break_glass',
            'triage_max_overdue',
            'triage_oldest_pending',
            'triage_truncated_notice',
            'triage_currency_totals_heading',
            'triage_currency_overdue',
            'triage_currency_high_value',
            'triage_prompt_threshold',
            'triage_callouts_heading',
            'triage_apply_filter',
            'triage_filter_chips_heading',
            'triage_chip_applied_notice',
            'triage_stages_heading',
            'triage_stage_actionable',
            'triage_stage_overdue',
            'triage_stage_due_soon',
            'triage_stage_maker_blocked',
            'triage_stage_already_voted',
            'triage_handoff_heading',
            'triage_handoff_partial_failures',
            'triage_compliance_notice',
            'triage_handoff_filter_notice',
            'triage_handoff_modal_notice',
            'triage_severity_critical',
            'triage_severity_warning',
            'triage_severity_info',
            'triage_dropped_fields',
            'triage_empty',
            // Diagnostics (31)
            'diagnose_open',
            'diagnose_trigger',
            'diagnose_placeholder',
            'diagnose_command_label',
            'diagnose_action_label',
            'diagnose_row_selection_label',
            'diagnose_empty_link',
            'diagnostics_title',
            'diagnostics_privacy_badge',
            'loading_diagnostics',
            'diagnostics_timeout',
            'diagnostics_redacted',
            'diagnostics_verified',
            'diagnostics_expected',
            'diagnostics_actual',
            'diagnostics_rows_heading',
            'diagnostics_eligible',
            'diagnostics_blocked',
            'diagnostics_not_found_headline',
            'diagnostics_not_found_summary',
            'diagnostics_ambiguous_headline',
            'diagnostics_ambiguous_summary',
            'diagnostics_lookup_unresolved_headline',
            'diagnostics_lookup_unresolved_summary',
            'diagnostics_action_unresolved_headline',
            'diagnostics_action_unresolved_summary',
            'diagnostics_unselectable_default',
            'diagnostics_unauthorized_action_default',
            'diagnostics_unauthorized_schema_default',
            'diagnostics_another_user',
            'diagnostics_record_not_in_scope',
            // Copyable brief (23)
            'brief_share_heading',
            'brief_copy_slack',
            'brief_copy_email',
            'brief_copy_markdown',
            'brief_copied',
            'brief_copied_announcement',
            'brief_copied_with_snapshot_announcement',
            'brief_include_snapshot',
            'brief_snapshot_creating',
            'brief_snapshot_ready',
            'brief_snapshot_ready_ttl',
            'brief_snapshot_error',
            'brief_snapshot_retry',
            'brief_snapshot_link_label',
            'brief_snapshot_expires_note',
            'brief_clipboard_blocked',
            'brief_retry_copy',
            'brief_section_headline',
            'brief_section_takeaways',
            'brief_section_callouts',
            'brief_scope_label',
            'brief_rows_count',
            'brief_generated_prefix',
            // Voice input (16)
            'voice_start',
            'voice_stop',
            'voice_listening',
            'voice_listening_status',
            'voice_ready',
            'voice_privacy_notice',
            'voice_mode_append',
            'voice_mode_replace',
            'voice_timeout',
            'voice_truncated',
            'voice_error_permission',
            'voice_error_no_speech',
            'voice_error_no_mic',
            'voice_error_network',
            'voice_error_language',
            'voice_error_generic',
            // Prompt library (20)
            'prompts_label',
            'prompts_title',
            'prompts_search_placeholder',
            'prompts_empty',
            'prompts_scope_all',
            'prompts_scope_code',
            'prompts_scope_team',
            'prompts_scope_personal',
            'prompts_save',
            'prompts_new',
            'prompts_edit',
            'prompts_delete',
            'prompts_delete_confirm',
            'prompts_run',
            'prompts_insert_text',
            'prompts_preview',
            'prompts_inputs_count',
            'prompts_share_with_team',
            'prompts_saved_notice',
            'prompts_deleted_notice',
            // L4-AI-16 merged AI features (195): column visibility/layout, pin/compare rows, actions, batch edits, formatting, formulas, saved views, quick-create, prefill, view nav, multi-turn, multi-language, outlier investigation, what-if
            'ask_placeholder_columns',
            'ask_placeholder_layout',
            'chip_hide',
            'chip_show',
            'chip_column_set',
            'chip_visible_columns',
            'min_visible_column_ambiguity',
            'chip_layout',
            'chip_reset_layout_value',
            'chip_order',
            'chip_move_first',
            'chip_move_last',
            'chip_pin_left',
            'chip_pin_right',
            'chip_unpin',
            'chip_density',
            'chip_wrap',
            'wrap_modes',
            'pin_rows_top_heading',
            'pin_rows_bottom_heading',
            'unpin_rows_heading',
            'pin_rows_cap_notice',
            'pin_rows_empty',
            'pin_rows_select_all',
            'pin_rows_deselect_all',
            'pin_rows_currently_top',
            'pin_rows_currently_bottom',
            'pin_rows_applied_top',
            'pin_rows_applied_bottom',
            'pin_rows_unpinned',
            'pin_rows_undone',
            'pin_rows_command_label',
            'compare_rows_heading',
            'compare_rows_apply',
            'compare_rows_apply_combined',
            'compare_rows_reopen',
            'compare_rows_focus_label',
            'compare_rows_cap_notice',
            'compare_rows_min_required',
            'compare_rows_insufficient',
            'compare_rows_insufficient_plural',
            'compare_rows_insufficient_zero',
            'compare_rows_insufficient_generic',
            'compare_rows_command_label',
            'compare_rows_differences_only',
            'compare_rows_row_fallback',
            'actions',
            'mode_query',
            'mode_formatting',
            'mode_batch_edits',
            'batch_edit_label',
            'batch_edit_placeholder',
            'batch_edit_safety_note',
            'batch_edit_submit',
            'batch_edit_loading',
            'batch_edit_limit_selection',
            'batch_edit_staged_notice',
            'batch_edit_empty_notice',
            'batch_edit_review_diffs',
            'batch_edit_hide_diffs',
            'batch_edit_filter_affected',
            'batch_edit_discard_ai',
            'batch_edit_truncated_notice',
            'batch_edit_skipped_summary',
            'batch_edit_dropped_edits',
            'batch_edit_off_page_notice',
            'batch_edit_revert_cell',
            'batch_edit_changed_sr',
            'batch_edit_source_ai',
            'batch_edit_source_manual',
            'no_editable_columns',
            'batch_edit_target_required',
            'formatting',
            'route',
            'capability',
            'mode_formula',
            'formula_label',
            'formula_placeholder',
            'formula_generate',
            'formula_refine',
            'formula_refine_placeholder',
            'formula_modal_title',
            'formula_explanation',
            'formula_preview',
            'formula_preview_empty',
            'formula_ready_announcement',
            'formula_manually_modified',
            'formula_sql_disabled',
            'loading_formula',
            'no_referenceable_columns',
            'formula_invalid',
            'loading_saved_view',
            'saved_view_label',
            'saved_view_save_as_with_ai',
            'saved_view_title',
            'saved_view_placeholder',
            'saved_view_generate',
            'saved_view_save',
            'saved_view_update',
            'saved_view_save_copy',
            'saved_view_apply_after',
            'saved_view_locked_notice',
            'saved_view_preset_notice',
            'saved_view_not_owner_notice',
            'saved_view_quota_exceeded',
            'saved_view_share_downgraded',
            'saved_view_lock_downgraded',
            'saved_view_column_changes',
            'saved_view_filter_changes',
            'saved_view_refine',
            'saved_view_discard',
            'saved_view_saved',
            'quick_create_trigger',
            'quick_create_mode_label',
            'query_mode_label',
            'quick_create_placeholder',
            'quick_create_submit',
            'quick_create_loading',
            'quick_create_review_notice',
            'quick_create_merge_fill_empty',
            'quick_create_merge_overwrite',
            'quick_create_filled_badge',
            'quick_create_missing_badge',
            'quick_create_undo',
            'quick_create_missing_summary',
            'quick_create_ready_summary',
            'quick_create_review_cta',
            'prefill_kind_export',
            'prefill_kind_schedule',
            'prefill_kind_alert',
            'prefill_review_notice',
            'prefill_modal_banner',
            'prefill_modal_banner_dlp_reason',
            'prefill_reset',
            'apply_and_review_export',
            'apply_and_review_schedule',
            'apply_and_review_alert',
            'review_export',
            'review_schedule',
            'review_alert',
            'apply_filters_only',
            'prefill_selected_scope_fallback',
            'view_chip_label',
            'date_window_chip_label',
            'undone_notice',
            'refine_placeholder',
            'thread_turn_single',
            'thread_turns_count',
            'reset_conversation',
            'new_conversation',
            'step_back_turn',
            'thread_limit_notice',
            'conversation_reset_notice',
            'turn_undone_notice',
            'chip_search',
            'chip_cleared',
            'chip_sort_asc',
            'chip_sort_desc',
            'chip_tab',
            'chip_preset',
            'chip_group_by',
            'chip_view',
            'chip_date_window',
            'chip_date_range_to',
            'chip_rule_singular',
            'chip_rule_plural',
            'response_locale_badge',
            'summary_based_on_rows',
            'import_rationale',
            'investigate_outliers_label',
            'investigate_outliers_title',
            'investigate_outliers_loading',
            'investigate_outliers_privacy_badge',
            'investigate_outliers_inspect',
            'investigate_outliers_active',
            'investigate_outliers_inspecting_notice',
            'investigate_outliers_clean',
            'investigate_outliers_empty_dataset',
            'investigate_outliers_truncated_notice',
            'investigate_outliers_approx_rows',
            'investigate_outliers_exact_rows',
            'what_if_label',
            'what_if_title',
            'what_if_placeholder',
            'what_if_readonly_badge',
            'what_if_recalculate',
            'what_if_loading',
            'what_if_before',
            'what_if_after',
            'what_if_delta',
            'what_if_overall',
            'what_if_affected_subset',
            'what_if_multi_currency_notice',
            'what_if_truncated_warning',
            'what_if_other_group',
            'what_if_filter_affected',
            'what_if_handoff_batch_edit',
            'what_if_handoff_bulk_action',
            'clarification_group_label',
            'clarification_ready',
            'impact',
            'chip_column_widths',
            'compound',
            'transient',
            'saved_view_formatting',
        ];

        $actualKeys = array_keys($ai);
        $this->assertSame([], array_values(array_diff($expectedKeys, $actualKeys)), 'Missing ai translation keys');
        $this->assertSame([], array_values(array_diff($actualKeys, $expectedKeys)), 'Unexpected extra ai translation keys');
        $this->assertCount(413, $ai);
        $this->assertSame([
            'loading',
            'matches_same',
            'matches_fewer',
            'matches_more',
            'redacted',
            'timeout',
            'unavailable',
            'truncated',
            'recount_cta',
        ], array_keys($ai['impact']));

        foreach ([
            'diagnostics_label',
            'diagnostics_submit',
            'diagnostics_placeholder',
            'diagnostics_loading',
            'diagnostics_dismiss',
            'diagnostics_empty_link',
            'diagnostics_why_disabled',
            'diagnostics_locked_default',
        ] as $removedKey) {
            $this->assertArrayNotHasKey($removedKey, $ai);
        }

        $this->assertSame(
            'Metrics reflect the first 25 of 120 visible pending items evaluated.',
            trans('tabula::tabula.ai.triage_truncated_notice', ['count' => 25, 'total' => 120]),
        );
        $this->assertSame(
            'Filtered to eligible items. Select rows and run "Approve" to review and confirm.',
            trans('tabula::tabula.ai.triage_handoff_filter_notice', ['action' => 'Approve']),
        );
        $this->assertSame(
            'Matched more than 10 records in your accessible view. Please provide a more specific identifier such as an order number or exact ID.',
            trans('tabula::tabula.ai.diagnostics_ambiguous_summary', ['max' => 10]),
        );
        $this->assertSame(
            'Why is Refund disabled?',
            trans('tabula::tabula.ai.diagnose_action_label', ['action' => 'Refund']),
        );

        foreach ([
            'explanation_fallback',
            'proposal_empty',
            'skipped_section_notice',
            'section_query',
            'section_formatting',
            'section_saved_view',
            'review_and_save',
            'apply_selected',
            'discard',
            'changes_single',
            'changes_plural',
        ] as $compoundKey) {
            $this->assertArrayHasKey($compoundKey, $ai['compound']);
        }
        $this->assertArrayHasKey('save_rule', $ai['formatting']);
    }

    public function test_registers_all_five_vendor_publish_groups(): void
    {
        $expectedGroups = [
            'tabula-config',
            'tabula-lang',
            'tabula-components',
            'tabula-migrations',
            'tabula-governance-migrations',
            'tabula-automations-migrations',
            'tabula-custom-fields-migrations',
            'tabula-approvals-migrations',
            'tabula-ai-prompt-library-migrations',
            'tabula-ai-token-budgets-migration',
            'tabula-change-history-migrations',
            'tabula-frozen-snapshots-migrations',
            'tabula-break-glass-migrations',
            'tabula-comments-migrations',
            'tabula-import-profiles-migrations',
            'tabula-feeds-migrations',
            'tabula-partner-portals-migrations',
            'tabula-triggers-migrations',
            'tabula-hygiene-migrations',
            'tabula-stubs',
        ];

        foreach ($expectedGroups as $group) {
            $paths = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, $group);
            $this->assertNotEmpty($paths, "Publish group [{$group}] was not registered.");
        }

        $baseMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-migrations');
        $this->assertCount(4, $baseMigrations);

        $automationMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-automations-migrations');
        $this->assertCount(3, $automationMigrations);

        $joined = implode('|', array_keys($automationMigrations));
        $this->assertStringContainsString('create_tabula_scheduled_exports_table.php.stub', $joined);
        $this->assertStringContainsString('create_tabula_table_alerts_table.php.stub', $joined);
        $this->assertStringContainsString('create_tabula_alert_runs_table.php.stub', $joined);

        $dummyTableClass = (new class extends AbstractTable
        {
            public function columns(): array
            {
                return [];
            }
        })::class;

        $dummyAlert = TableAlert::make('test_code_alert', $dummyTableClass);
        $this->assertInstanceOf(TableAlert::class, $dummyAlert);

        Tabula::registerAlert($dummyAlert);
        $this->assertArrayHasKey('test_code_alert', Tabula::registeredAlerts());
        Tabula::clearRegisteredAlerts();
        $this->assertSame([], Tabula::registeredAlerts());

        foreach ($baseMigrations as $from => $to) {
            $this->assertStringNotContainsString('create_tabula_ai_prompt_templates_table', $from);
            $this->assertStringNotContainsString('create_tabula_ai_prompt_templates_table', $to);
            $this->assertStringNotContainsString('create_tabula_ai_token_usage_table', $from);
            $this->assertStringNotContainsString('create_tabula_ai_token_usage_table', $to);
            $this->assertStringNotContainsString('create_tabula_change_history_table', $from);
            $this->assertStringNotContainsString('create_tabula_change_history_table', $to);
            $this->assertStringNotContainsString('create_tabula_frozen_snapshots_table', $from);
            $this->assertStringNotContainsString('create_tabula_frozen_snapshots_table', $to);
            $this->assertStringNotContainsString('create_tabula_pii_reveal_audits_table', $from);
            $this->assertStringNotContainsString('create_tabula_pii_reveal_audits_table', $to);
        }

        $breakGlassMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-break-glass-migrations');
        $this->assertCount(1, $breakGlassMigrations);
        $breakGlassDestination = array_values($breakGlassMigrations)[0];
        $this->assertStringEndsWith('_create_tabula_pii_reveal_audits_table.php', $breakGlassDestination);

        $aiPromptMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-ai-prompt-library-migrations');
        $this->assertCount(1, $aiPromptMigrations);
        $promptDestination = array_values($aiPromptMigrations)[0];
        $this->assertStringEndsWith('_create_tabula_ai_prompt_templates_table.php', $promptDestination);

        $aiBudgetMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-ai-token-budgets-migration');
        $this->assertCount(1, $aiBudgetMigrations);
        $destination = array_values($aiBudgetMigrations)[0];
        $this->assertStringEndsWith('_create_tabula_ai_token_usage_table.php', $destination);
        $this->assertNotSame(basename($promptDestination), basename($destination));
        $this->assertNotSame(
            substr(basename($promptDestination), 0, 17),
            substr(basename($destination), 0, 17),
        );

        $historyMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-change-history-migrations');
        $this->assertCount(1, $historyMigrations);
        $historyDestination = array_values($historyMigrations)[0];
        $this->assertStringEndsWith('_create_tabula_change_history_table.php', $historyDestination);
        $this->assertNotSame(
            substr(basename($destination), 0, 17),
            substr(basename($historyDestination), 0, 17),
        );

        $frozenMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-frozen-snapshots-migrations');
        $this->assertCount(1, $frozenMigrations);
        $frozenDestination = array_values($frozenMigrations)[0];
        $this->assertStringEndsWith('_create_tabula_frozen_snapshots_table.php', $frozenDestination);
        $this->assertNotSame(
            substr(basename($frozenDestination), 0, 17),
            substr(basename($destination), 0, 17),
        );
        $this->assertNotSame(
            substr(basename($frozenDestination), 0, 17),
            substr(basename($historyDestination), 0, 17),
        );
        $this->assertNotSame(
            substr(basename($breakGlassDestination), 0, 17),
            substr(basename($frozenDestination), 0, 17),
        );
        $this->assertNotSame(
            substr(basename($breakGlassDestination), 0, 17),
            substr(basename($historyDestination), 0, 17),
        );
        $this->assertNotSame(
            substr(basename($breakGlassDestination), 0, 17),
            substr(basename($destination), 0, 17),
        );

        $commentsMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-comments-migrations');
        $this->assertCount(3, $commentsMigrations);
        $commentDestinations = array_values($commentsMigrations);
        $this->assertStringEndsWith('_create_tabula_comments_table.php', $commentDestinations[0]);
        $this->assertStringEndsWith('_create_tabula_comment_mentions_table.php', $commentDestinations[1]);
        $this->assertStringEndsWith('_create_tabula_comment_reads_table.php', $commentDestinations[2]);

        $importProfileMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-import-profiles-migrations');
        $this->assertCount(1, $importProfileMigrations);
        $importProfileDest = array_values($importProfileMigrations)[0];
        $this->assertStringEndsWith('_create_tabula_import_mapping_profiles_table.php', $importProfileDest);
        $this->assertNotSame(basename($destination), basename($importProfileDest));

        foreach ($baseMigrations as $from => $to) {
            $this->assertStringNotContainsString('create_tabula_import_mapping_profiles_table', $from);
            $this->assertStringNotContainsString('create_tabula_import_mapping_profiles_table', $to);
            $this->assertStringNotContainsString('create_tabula_data_feeds_table', $from);
            $this->assertStringNotContainsString('create_tabula_data_feeds_table', $to);
            $this->assertStringNotContainsString('create_tabula_partner_portals_table', $from);
            $this->assertStringNotContainsString('create_tabula_partner_portals_table', $to);
            $this->assertStringNotContainsString('create_tabula_trigger_runs_table', $from);
            $this->assertStringNotContainsString('create_tabula_trigger_runs_table', $to);
            $this->assertStringNotContainsString('create_tabula_hygiene_issues_table', $from);
            $this->assertStringNotContainsString('create_tabula_hygiene_issues_table', $to);
            $this->assertStringNotContainsString('create_tabula_duplicate_clusters_table', $from);
            $this->assertStringNotContainsString('create_tabula_duplicate_clusters_table', $to);
        }

        $feedsMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-feeds-migrations');
        $this->assertCount(1, $feedsMigrations);
        $feedsDest = array_values($feedsMigrations)[0];
        $this->assertStringEndsWith('_create_tabula_data_feeds_table.php', $feedsDest);

        $partnerPortalMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-partner-portals-migrations');
        $this->assertCount(1, $partnerPortalMigrations);
        $partnerPortalDest = array_values($partnerPortalMigrations)[0];
        $this->assertStringEndsWith('_create_tabula_partner_portals_table.php', $partnerPortalDest);

        $triggerMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-triggers-migrations');
        $this->assertCount(1, $triggerMigrations);
        $triggerDest = array_values($triggerMigrations)[0];
        $this->assertStringEndsWith('_create_tabula_trigger_runs_table.php', $triggerDest);

        $hygieneMigrations = ServiceProvider::pathsToPublish(TabulaServiceProvider::class, 'tabula-hygiene-migrations');
        $this->assertCount(2, $hygieneMigrations);
        $hygieneDestinations = array_values($hygieneMigrations);
        $this->assertStringEndsWith('_create_tabula_hygiene_issues_table.php', $hygieneDestinations[0]);
        $this->assertStringEndsWith('_create_tabula_duplicate_clusters_table.php', $hygieneDestinations[1]);

        $allMigrationPrefixes = [
            substr(basename($destination), 0, 17),
            substr(basename($historyDestination), 0, 17),
            substr(basename($frozenDestination), 0, 17),
            substr(basename($breakGlassDestination), 0, 17),
            substr(basename($commentDestinations[0]), 0, 17),
            substr(basename($commentDestinations[1]), 0, 17),
            substr(basename($commentDestinations[2]), 0, 17),
            substr(basename($importProfileDest), 0, 17),
            substr(basename($feedsDest), 0, 17),
            substr(basename($partnerPortalDest), 0, 17),
            substr(basename($triggerDest), 0, 17),
            substr(basename($hygieneDestinations[0]), 0, 17),
            substr(basename($hygieneDestinations[1]), 0, 17),
        ];
        $this->assertCount(13, array_unique($allMigrationPrefixes));
    }

    public function test_fake_frozen_snapshots_configures_array_store_and_blob_drivers(): void
    {
        $fakeStore = Tabula::fakeFrozenSnapshots();
        $this->assertInstanceOf(ArrayFrozenSnapshotStore::class, $fakeStore);
        $this->assertSame('array', config('tabula.frozen_snapshots.driver'));
        $this->assertSame('array', config('tabula.frozen_snapshots.blob.driver'));
    }

    public function test_registers_ai_token_budget_store_extensions_and_tenant_resolvers(): void
    {
        $storeCallback = static fn (): string => 'custom-store';
        $tenantResolver = static fn (Request $request): string => 'tenant-42';

        Tabula::extendAiTokenBudgetStore('redis_lua', $storeCallback);
        $this->assertSame(['redis_lua' => $storeCallback], Tabula::aiTokenBudgetStoreExtensions());

        Tabula::resolveTenantUsing($tenantResolver);
        $this->assertSame($tenantResolver, Tabula::tenantResolver());

        Tabula::clearTenantResolver();
        $this->assertNull(Tabula::tenantResolver());

        $fakeStore = Tabula::fakeAiTokenBudgetStore();
        $this->assertSame('array', config('tabula.ai.token_budgets.store'));
        $this->assertInstanceOf(ArrayAiTokenBudgetStore::class, $fakeStore);

        $auditExt = static fn (): string => 'audit';
        $rateExt = static fn (): string => 'limiter';
        Tabula::extendPiiRevealAuditStore('siem', $auditExt);
        Tabula::extendPiiRevealRateLimiter('redis_bg', $rateExt);
        $this->assertSame(['siem' => $auditExt], Tabula::piiRevealAuditStoreExtensions());
        $this->assertSame(['redis_bg' => $rateExt], Tabula::piiRevealRateLimiterExtensions());
    }

    public function test_table_context_is_immutable_and_extracts_route_parameters(): void
    {
        $empty = TableContext::empty();
        $this->assertSame([], $empty->routeParameters());
        $this->assertSame([], $empty->parents());
        $this->assertSame('fallback', $empty->route('team', 'fallback'));
        $this->assertNull($empty->parent('order'));

        $team = new stdClass;
        $order = new stdClass;

        $withParams = $empty->withRouteParams(['team' => $team, 'nullable' => null]);
        $this->assertSame([], $empty->routeParameters());
        $this->assertSame($team, $withParams->route('team'));
        $this->assertNull($withParams->route('nullable', 'not-used'));

        $withParent = $withParams->withParent('order', $order);
        $this->assertSame([], $withParams->parents());
        $this->assertSame($order, $withParent->parent('order'));
        $this->assertSame($team, $withParent->route('team'));

        $request = Request::create('/teams/acme/orders');
        $route = new Route('GET', '/teams/{team}/orders', static fn (): string => 'ok');
        $route->bind($request);
        $request->setRouteResolver(static fn (): Route => $route);

        $fromRequest = TableContext::fromRequest($request);
        $this->assertSame('acme', $fromRequest->route('team'));

        $bareRequest = Request::create('/plain');
        $this->assertSame([], TableContext::fromRequest($bareRequest)->routeParameters());
    }

    public function test_table_config_loads_defaults_from_laravel_config_and_supports_fluent_overrides(): void
    {
        config()->set('tabula.defaults.per_page', 25);
        config()->set('tabula.defaults.pagination_mode', 'cursor');
        config()->set('tabula.transport', 'inertia');
        config()->set('tabula.security.row_key_encoder', 'laravel_crypt');

        $config = TableConfig::make();

        $this->assertSame('id', $config->getRowKey());
        $this->assertSame('laravel_crypt', $config->getRowKeyEncoder());
        $this->assertSame('updated_at', $config->getVersionColumn());
        $this->assertFalse($config->hasExplicitVersionColumn());
        $this->assertSame(PaginationMode::Cursor, $config->getPaginationMode());
        $this->assertSame(CountStrategy::Exact, $config->getCountStrategy());
        $this->assertSame(10000, $config->getCountCap());
        $this->assertSame(60, $config->getCountCacheTtl());
        $this->assertNull($config->getReadConnection());
        $this->assertTrue($config->shouldForceWriteAfterMutation());
        $this->assertSame([10, 25, 50], $config->getPerPageOptions());
        $this->assertSame(25, $config->getDefaultPerPage());
        $this->assertNull($config->getMaxPage());
        $this->assertFalse($config->shouldClampOutOfRangePage());
        $this->assertFalse($config->allowsMultiSort());
        $this->assertSame(3, $config->getMaxSortColumns());
        $this->assertTrue($config->allowsColumnVisibility());
        $this->assertTrue($config->allowsColumnOrdering());
        $this->assertTrue($config->allowsColumnPinning());
        $this->assertTrue($config->allowsColumnResizing());
        $this->assertSame(TableDensity::Comfortable, $config->getDefaultDensity());
        $this->assertTrue($config->allowsDensityToggle());
        $this->assertFalse($config->allowsKeyboardNavigation());
        $this->assertSame(TabCountMode::Auto, $config->getTabCountsMode());
        $this->assertFalse($config->allowsRowSelection());
        $this->assertTrue($config->allowsSelectAllMatching());
        $this->assertTrue($config->highlightsSearch());
        $this->assertSame('default', $config->getTheme());
        $this->assertSame('UTC', $config->getTimezone());
        $this->assertTrue($config->allowsSavedViews());
        $this->assertFalse($config->allowsSharedViews());
        $this->assertNull($config->getUrlParamPrefix());
        $this->assertFalse($config->hasExplicitUrlParamPrefix());
        $this->assertSame(TransportMode::Inertia, $config->getTransport());
        $this->assertSame('client', $config->getPreferenceDriver());
        $this->assertSame('url', $config->getStateDriver());
        $this->assertNull($config->getRouteNamePrefix());
        $this->assertNull($config->getInertiaPropName());
        $this->assertSame('auto', $config->getEncryptInertiaHistory());
        $this->assertTrue($config->usesStrictApiValidation());
        $this->assertFalse($config->shouldIncludeCursorTotal());
        $this->assertFalse($config->isDebug());

        $config
            ->rowKey('uuid')
            ->rowKeyEncoder('plain')
            ->versionColumn(null)
            ->paginationMode(PaginationMode::Simple)
            ->countStrategy(CountStrategy::Capped, 5000, 120)
            ->connection('read', false)
            ->perPageOptions([20, 40])
            ->defaultPerPage(20)
            ->maxPage(500)
            ->clampOutOfRangePage()
            ->allowMultiSort(true, 5)
            ->allowColumnVisibility(false)
            ->allowColumnOrdering(false)
            ->allowColumnPinning(false)
            ->allowColumnResizing(false)
            ->defaultDensity(TableDensity::Compact)
            ->allowDensityToggle(false)
            ->keyboardNavigation()
            ->tabCounts(TabCountMode::Grouped)
            ->allowRowSelection(true, false)
            ->highlightSearch(false)
            ->theme('minimal')
            ->timezone('America/New_York')
            ->allowSavedViews(true, true)
            ->urlParamPrefix('orders')
            ->transport(TransportMode::Fetch)
            ->preferenceDriver('database')
            ->stateDriver('session')
            ->routeNamePrefix('admin.orders')
            ->inertiaPropName('ordersTable')
            ->encryptInertiaHistory(true)
            ->strictApiValidation(false)
            ->includeCursorTotal()
            ->debug();

        $this->assertSame('uuid', $config->getRowKey());
        $this->assertSame('plain', $config->getRowKeyEncoder());
        $this->assertNull($config->getVersionColumn());
        $this->assertTrue($config->hasExplicitVersionColumn());
        $this->assertSame(PaginationMode::Simple, $config->getPaginationMode());
        $this->assertSame(CountStrategy::Capped, $config->getCountStrategy());
        $this->assertSame(5000, $config->getCountCap());
        $this->assertSame(120, $config->getCountCacheTtl());
        $this->assertSame('read', $config->getReadConnection());
        $this->assertFalse($config->shouldForceWriteAfterMutation());
        $this->assertSame([20, 40], $config->getPerPageOptions());
        $this->assertSame(20, $config->getDefaultPerPage());
        $this->assertSame(500, $config->getMaxPage());

        $config->maxPage(null);
        $this->assertNull($config->getMaxPage());

        $config->maxPage(0);
        $this->assertSame(1, $config->getMaxPage());

        config()->set('tabula.defaults.max_page', 2500);
        $this->assertSame(2500, TableConfig::make()->getMaxPage());

        foreach ([0, -1, 'invalid', false, null] as $invalidMaxPage) {
            config()->set('tabula.defaults.max_page', $invalidMaxPage);
            $this->assertNull(TableConfig::make()->getMaxPage());
        }
        $this->assertTrue($config->shouldClampOutOfRangePage());
        $this->assertTrue($config->allowsMultiSort());
        $this->assertSame(5, $config->getMaxSortColumns());
        $this->assertFalse($config->allowsColumnVisibility());
        $this->assertFalse($config->allowsColumnOrdering());
        $this->assertFalse($config->allowsColumnPinning());
        $this->assertFalse($config->allowsColumnResizing());
        $this->assertSame(TableDensity::Compact, $config->getDefaultDensity());
        $this->assertFalse($config->allowsDensityToggle());
        $this->assertTrue($config->allowsKeyboardNavigation());
        $this->assertSame(TabCountMode::Grouped, $config->getTabCountsMode());
        $this->assertTrue($config->allowsRowSelection());
        $this->assertFalse($config->allowsSelectAllMatching());
        $this->assertFalse($config->highlightsSearch());
        $this->assertSame('minimal', $config->getTheme());
        $this->assertSame('America/New_York', $config->getTimezone());
        $this->assertTrue($config->allowsSavedViews());
        $this->assertTrue($config->allowsSharedViews());
        $this->assertSame('orders', $config->getUrlParamPrefix());
        $this->assertTrue($config->hasExplicitUrlParamPrefix());
        $this->assertSame(TransportMode::Fetch, $config->getTransport());
        $this->assertSame('database', $config->getPreferenceDriver());
        $this->assertSame('session', $config->getStateDriver());
        $this->assertSame('admin.orders', $config->getRouteNamePrefix());
        $this->assertSame('ordersTable', $config->getInertiaPropName());
        $this->assertTrue($config->getEncryptInertiaHistory());
        $this->assertFalse($config->usesStrictApiValidation());
        $this->assertTrue($config->shouldIncludeCursorTotal());
        $this->assertTrue($config->isDebug());

        $config->timezone(static fn (?Request $req): string => $req?->path() === 'orders' ? 'Europe/London' : 'UTC');
        $this->assertSame('Europe/London', $config->resolveTimezone(Request::create('/orders')));

        $this->assertContains(Macroable::class, class_uses_recursive(TableConfig::class));

        TableConfig::macro(
            'compactOps',
            static fn (): TableConfig => TableConfig::make()->defaultDensity(TableDensity::Compact)->theme('compact-ops'),
        );

        try {
            $this->assertTrue(TableConfig::hasMacro('compactOps'));
            /** @var TableConfig $macroed */
            $macroed = TableConfig::make()->__call('compactOps', []);
            $this->assertSame(TableDensity::Compact, $macroed->getDefaultDensity());
            $this->assertSame('compact-ops', $macroed->getTheme());
        } finally {
            TableConfig::flushMacros();
        }
    }

    public function test_ambiguous_table_route_exception_lists_table_and_all_prefixes(): void
    {
        $exception = AmbiguousTableRouteException::forTable('App\\Tables\\OrdersTable', [
            'admin.orders',
            'portal.orders',
        ]);

        $this->assertSame('App\\Tables\\OrdersTable', $exception->tableClass);
        $this->assertSame(['admin.orders', 'portal.orders'], $exception->routePrefixes);
        $this->assertStringContainsString('App\\Tables\\OrdersTable', $exception->getMessage());
        $this->assertStringContainsString('admin.orders', $exception->getMessage());
        $this->assertStringContainsString('portal.orders', $exception->getMessage());
        $this->assertStringContainsString('forRoutePrefix', $exception->getMessage());
    }

    public function test_data_source_dtos_and_enums_expose_exact_contract_values(): void
    {
        $allCapabilities = DataSourceCapabilities::all();
        $minimalCapabilities = DataSourceCapabilities::minimal();

        $this->assertTrue($allCapabilities->cursorPagination);
        $this->assertTrue($allCapabilities->relations);
        $this->assertFalse($minimalCapabilities->cursorPagination);
        $this->assertTrue($minimalCapabilities->toArray()['offset_pagination']);

        $result = new DataSourceResult(
            rows: new Collection([['id' => 1]]),
            mode: PaginationMode::Offset,
            currentPage: 1,
            perPage: 10,
            total: 1,
            totalIsEstimate: false,
            totalCapped: false,
            lastPage: 1,
            from: 1,
            to: 1,
            nextCursor: null,
            prevCursor: null,
            hasMore: false,
            hasPrevious: false,
        );

        $this->assertSame([
            'mode' => 'offset',
            'current_page' => 1,
            'per_page' => 10,
            'total' => 1,
            'total_is_estimate' => false,
            'total_capped' => false,
            'last_page' => 1,
            'from' => 1,
            'to' => 1,
            'next_cursor' => null,
            'prev_cursor' => null,
            'has_more' => false,
            'has_previous' => false,
        ], $result->toMetaArray());

        $this->assertSame('left', Alignment::Left->value);
        $this->assertSame('function', ActionType::Function->value);
        $this->assertSame('danger', ActionVariant::Danger->value);
        $this->assertSame('capped', CountStrategy::Capped->value);
        $this->assertSame('last_30_days', DatePreset::Last30Days->value);
        $this->assertSame('auto', ExecutionMode::Auto->value);
        $this->assertSame('lazy', ExpandMode::Lazy->value);
        $this->assertSame('last', NullsPosition::Last->value);
        $this->assertSame('load_more', PaginationMode::LoadMore->value);
        $this->assertSame('right', PinPosition::Right->value);
        $this->assertSame('inertia', RouteDispatch::Inertia->value);
        $this->assertSame('starts_with', SearchMode::StartsWith->value);
        $this->assertSame('both', SummaryScope::Both->value);
        $this->assertSame('grouped', TabCountMode::Grouped->value);
        $this->assertSame('spacious', TableDensity::Spacious->value);
        $this->assertSame('tanstack-query', TransportMode::TanStackQuery->value);
        $this->assertSame('truncate', WrapMode::Truncate->value);
    }
}
