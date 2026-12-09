import type { ColumnSchema, DatePeriod, TableSchema } from './types/schema'
import type {
    DataTableUiClasses,
    TabulaFormatterContext,
    TabulaFormatters,
    TabulaTranslator,
} from './types/components'
import type { TableRow, TableSummaryItem } from './types/wire'

const ISO_4217_MINOR_UNITS: Record<string, number> = {
    BIF: 0,
    CLP: 0,
    DJF: 0,
    GNF: 0,
    ISK: 0,
    JPY: 0,
    KMF: 0,
    KRW: 0,
    PYG: 0,
    RWF: 0,
    UGX: 0,
    VND: 0,
    VUV: 0,
    XAF: 0,
    XOF: 0,
    XPF: 0,
    BHD: 3,
    IQD: 3,
    JOD: 3,
    KWD: 3,
    LYD: 3,
    OMR: 3,
    TND: 3,
    CLF: 4,
    UYW: 4,
}

const numberFormatCache = new Map<string, Intl.NumberFormat>()
const dateFormatCache = new Map<string, Intl.DateTimeFormat>()
const relativeFormatCache = new Map<string, Intl.RelativeTimeFormat>()

const DEFAULT_I18N: Record<string, string> = {
    'pagination.showing': 'Showing :from to :to of :total results',
    'pagination.showing_estimated': 'Showing :from to :to of ~:total results',
    'pagination.showing_capped': 'Showing :from to :to of :total+ results',
    'pagination.showing_simple': 'Showing :from to :to',
    'pagination.showing_all': 'Showing all :total results',
    'pagination.virtual_position': 'Rows :from–:to of :total',
    'pagination.page_of': 'Page :page of :last_page',
    'pagination.page': 'Page :page',
    'pagination.rows_per_page': 'Rows per page',
    'pagination.previous': 'Previous',
    'pagination.next': 'Next',
    'pagination.first': 'First',
    'pagination.last': 'Last',
    'pagination.load_more': 'Load more',
    'pagination.loading_more': 'Loading more...',
    'pagination.no_results': '0 results',
    'pagination.today': 'Today',
    'pagination.period_day': 'Day',
    'pagination.period_week': 'Week',
    'pagination.period_month': 'Month',
    'pagination.period_quarter': 'Quarter',
    'accessibility.date_pagination_nav': 'Date range pagination',
    'search.placeholder': 'Search...',
    'search.clear': 'Clear search',
    'search.searching': 'Searching...',
    'filters.label': 'Filters',
    'filters.apply': 'Apply',
    'filters.reset': 'Reset',
    'filters.clear_all': 'Clear all',
    'filters.active_count': ':count active',
    'filters.all': 'All',
    'filters.from': 'From',
    'filters.to': 'To',
    'filters.min': 'Min',
    'filters.max': 'Max',
    'filters.yes': 'Yes',
    'filters.no': 'No',
    'filters.any': 'Any',
    'filters.with_trashed': 'With deleted',
    'filters.only_trashed': 'Only deleted',
    'filters.without_trashed': 'Without deleted',
    'filters.presets.today': 'Today',
    'filters.presets.yesterday': 'Yesterday',
    'filters.presets.last_7_days': 'Last 7 days',
    'filters.presets.last_30_days': 'Last 30 days',
    'filters.presets.this_month': 'This month',
    'filters.presets.last_month': 'Last month',
    'filters.presets.this_quarter': 'This quarter',
    'filters.presets.year_to_date': 'Year to date',
    'sorting.sort_by': 'Sort by :column',
    'sorting.sort_asc': 'Sort :column ascending',
    'sorting.sort_desc': 'Sort :column descending',
    'empty.heading': 'No records found',
    'empty.description': 'There are no records to display yet.',
    'empty.filtered_heading': 'No matching records',
    'empty.filtered_description': 'Try adjusting or clearing your search and filters.',
    'empty.clear_filters': 'Clear filters',
    'errors.generic': 'Something went wrong. Please try again.',
    'errors.version_conflict': 'This record was modified by someone else. Refreshing with the latest data.',
    'errors.selection_drift': 'The matching rows changed before confirmation. Please review and try again.',
    'selection.selected_count': ':count selected',
    'selection.select_all_page': 'Select all on page',
    'selection.select_all_matching': 'Select all :count matching',
    'selection.clear': 'Clear selection',
    'selection.select_row': 'Select row',
    'selection.deselect_row': 'Deselect row',
    'selection.incompatible': 'Incompatible with current selection',
    'actions.confirm': 'Confirm',
    'actions.cancel': 'Cancel',
    'actions.submit': 'Submit',
    'actions.processing': 'Processing...',
    'actions.undo': 'Undo',
    'actions.success': 'Action completed.',
    'actions.error': 'Action failed.',
    'actions.close': 'Close',
    'actions.refresh': 'Refresh',
    'quick_create.trigger': 'Quick add',
    'quick_create.submit': 'Add',
    'quick_create.reset': 'Reset',
    'columns.label': 'Columns',
    'columns.show_all': 'Show all',
    'columns.hide': 'Hide column',
    'columns.pin_left': 'Pin left',
    'columns.pin_right': 'Pin right',
    'columns.unpin': 'Unpin',
    'columns.reset': 'Reset columns',
    'columns.resize': 'Resize :column column',
    'columns.resize_title': 'Drag to resize column (double-click to auto-fit)',
    'columns.reorder': 'Drag to reorder :column column',
    'columns.density': 'Density',
    'columns.densities.compact': 'Compact',
    'columns.densities.comfortable': 'Comfortable',
    'columns.densities.spacious': 'Spacious',
    'views.label': 'Views',
    'views.presets': 'Preset views',
    'views.saved': 'Saved views',
    'views.save': 'Save view',
    'views.update': 'Update view',
    'views.delete': 'Delete view',
    'views.duplicate': 'Duplicate as personal view',
    'views.rename': 'Rename view',
    'views.set_default': 'Set as default',
    'views.share': 'Share with team',
    'views.locked': 'Locked view',
    'views.name_placeholder': 'View name...',
    'exports.label': 'Export',
    'exports.export': 'Export :format',
    'exports.format': 'Format',
    'exports.scope_filtered': 'All matching rows',
    'exports.scope_selected': 'Selected rows',
    'exports.scope_page': 'Current page',
    'exports.columns': 'Columns to export',
    'exports.queued': 'Export queued...',
    'exports.processing': 'Preparing export (:processed / :total rows)...',
    'exports.ready': 'Export ready.',
    'exports.download': 'Download export',
    'exports.failed': 'Export failed.',
    'imports.label': 'Import',
    'imports.download_template': 'Download template',
    'imports.upload': 'Upload file',
    'imports.preview': 'Preview import',
    'imports.commit': 'Run import',
    'imports.valid_rows': ':count valid rows',
    'imports.invalid_rows': ':count invalid rows',
    'imports.download_errors': 'Download rejected rows CSV',
    'imports.skip_invalid': 'Skip invalid rows',
    'imports.processing': 'Importing rows...',
    'imports.completed': 'Import complete.',
    'imports.failed': 'Import failed.',
    'accessibility.table_label': 'Data table',
    'accessibility.table_region': 'Interactive data table',
    'accessibility.loading': 'Loading table data',
    'accessibility.sort_ascending': 'Sorted ascending',
    'accessibility.sort_descending': 'Sorted descending',
    'accessibility.sort_none': 'Not sorted',
    'accessibility.expand_row': 'Expand row details',
    'accessibility.collapse_row': 'Collapse row details',
    'accessibility.select_all_rows': 'Select all rows on this page',
    'accessibility.select_row': 'Select row :key',
    'accessibility.row_actions': 'Row actions',
    'accessibility.pagination_nav': 'Table pagination',
    'accessibility.close_modal': 'Close dialog',
    'accessibility.close_drawer': 'Close detail drawer',
    'accessibility.previous_row': 'Previous row',
    'accessibility.next_row': 'Next row',
    'accessibility.reorder_handle': 'Drag to reorder row :key',
    'accessibility.move_up': 'Move row :key up',
    'accessibility.move_down': 'Move row :key down',
    'accessibility.moved_to_position': 'Moved item to position :position',
    'accessibility.pin_row': 'Pin row :key',
    'accessibility.unpin_row': 'Unpin row :key',
    'filters.add_rule': 'Add rule',
    'filters.add_group': 'Add group',
    'filters.remove_rule': 'Remove rule',
    'filters.remove_group': 'Remove group',
    'filters.match_all': 'Match all (AND)',
    'filters.match_any': 'Match any (OR)',
    'filters.operators.equals': 'Equals',
    'filters.operators.not_equals': 'Does not equal',
    'filters.operators.contains': 'Contains',
    'filters.operators.not_contains': 'Does not contain',
    'filters.operators.starts_with': 'Starts with',
    'filters.operators.ends_with': 'Ends with',
    'filters.operators.gt': 'Greater than',
    'filters.operators.gte': 'Greater than or equal',
    'filters.operators.lt': 'Less than',
    'filters.operators.lte': 'Less than or equal',
    'filters.operators.between': 'Between',
    'filters.operators.in': 'In',
    'filters.operators.not_in': 'Not in',
    'filters.operators.on': 'On',
    'filters.operators.before': 'Before',
    'filters.operators.after': 'After',
    'filters.operators.in_last_days': 'In last N days',
    'filters.operators.in_next_days': 'In next N days',
    'filters.operators.is_empty': 'Is empty',
    'filters.operators.is_not_empty': 'Is not empty',
    'filters.operators.is_true': 'Is true',
    'filters.operators.is_false': 'Is false',
    'query_builder.and': 'AND',
    'query_builder.or': 'OR',
    'query_builder.add_rule': 'Add rule',
    'query_builder.add_group': 'Add group',
    'query_builder.remove': 'Remove',
    'query_builder.field': 'Field',
    'query_builder.operator': 'Operator',
    'query_builder.value': 'Value',
    'query_builder.operators.equals': 'Equals',
    'query_builder.operators.not_equals': 'Does not equal',
    'query_builder.operators.contains': 'Contains',
    'query_builder.operators.not_contains': 'Does not contain',
    'query_builder.operators.starts_with': 'Starts with',
    'query_builder.operators.ends_with': 'Ends with',
    'query_builder.operators.gt': 'Greater than',
    'query_builder.operators.gte': 'Greater than or equal',
    'query_builder.operators.lt': 'Less than',
    'query_builder.operators.lte': 'Less than or equal',
    'query_builder.operators.between': 'Between',
    'query_builder.operators.in': 'In',
    'query_builder.operators.not_in': 'Not in',
    'query_builder.operators.on': 'On',
    'query_builder.operators.before': 'Before',
    'query_builder.operators.after': 'After',
    'query_builder.operators.in_last_days': 'In last N days',
    'query_builder.operators.in_next_days': 'In next N days',
    'query_builder.operators.is_empty': 'Is empty',
    'query_builder.operators.is_not_empty': 'Is not empty',
    'query_builder.operators.is_true': 'Is true',
    'query_builder.operators.is_false': 'Is false',
    'errors.offline': 'Offline — your changes are preserved locally until reconnected',
    'errors.retry': 'Retry',
    'batch.toggle': 'Batch edit',
    'batch.edit_mode': 'Batch edit',
    'batch.unsaved_count': ':count unsaved changes',
    'batch.unsaved_single': '1 unsaved change',
    'batch.discard': 'Discard',
    'batch.save': 'Save changes',
    'batch.saving': 'Saving...',
    'batch.retry': 'Retry',
    'batch.unsaved_confirm': 'You have unsaved changes. Leave anyway?',
    'command_palette.title': 'Command palette',
    'command_palette.placeholder': 'Type a command or search views, filters, actions...',
    'command_palette.empty': 'No matching commands',
    'command_palette.no_results': 'No matching commands',
    'realtime.updates_available': ':count new updates available',
    'realtime.update_available': '1 new update available',
    'realtime.new_updates_count': ':count new updates available',
    'realtime.new_update_single': '1 new update available',
    'realtime.refresh': 'Refresh',
    'realtime.dismiss': 'Dismiss',
    'locks.editing_by': 'Editing: :name',
    'pin.top': 'Pin to top',
    'pin.bottom': 'Pin to bottom',
    'pin.unpin': 'Unpin',
    'pin.selected_badge': 'Selected',
    'truncated.show_full': 'Show full text',
    'clipboard.copy': 'Copy',
    'clipboard.copied': 'Copied!',
    'clipboard.copy_tsv': 'Copy as TSV',
    'clipboard.copy_markdown': 'Copy as Markdown',
    'clipboard.copy_json': 'Copy as JSON',
    'clipboard.tsv': 'Copy as TSV',
    'clipboard.markdown': 'Copy as Markdown',
    'clipboard.json': 'Copy as JSON',
    'compare.title': 'Compare rows',
    'compare.differences_only': 'Highlight differences only',
    'compare.highlight_differences': 'Highlight differences only',
    'compare.field': 'Field',
    'compare.no_differences': 'No differing fields among selected rows.',
    'grouping.label': 'Group by',
    'grouping.none': 'None',
    'group_by.label': 'Group by',
    'group_by.none': 'None',
    'charts.title': 'Charts',
    'charts.show': 'Show charts',
    'charts.hide': 'Hide charts',
    'ai.ask_label': 'Ask AI',
    'ai.ask_placeholder': 'Ask a question to filter, sort, or group this table...',
    'ai.ask_placeholder_charts': 'Ask AI to filter, sort, group, or chart data...',
    'ai.chip_chart': 'Chart',
    'ai.chart_other_bucket': 'Other',
    'ai.chart_preview_title': 'Chart preview',
    'ai.chart_truncated_notice': 'Showing top :count buckets',
    'ai.chart_mixed_currencies_split': 'Multiple currencies (:currencies) detected — split into separate series to avoid summing across currencies.',
    'ai.chart_mixed_currencies_blocked': 'Cannot combine :currencies in a single :type chart. Filter to a single currency or switch to a bar chart split by currency.',
    'ai.chart_mixed_currencies_per_bucket': 'Values are displayed in their native currencies and are not converted to a common exchange rate.',
    'ai.chart_filter_currency': 'Filter to :currency',
    'ai.chart_switch_bar_split': 'Switch to Bar (split by currency)',
    'ai.chart_remove': 'Remove chart',
    'ai.chart_badge': 'AI',
    'ai.summarize_label': 'Summarize',
    'ai.apply': 'Apply',
    'ai.refine': 'Refine',
    'ai.undo': 'Undo',
    'ai.dismiss': 'Dismiss',
    'ai.submit': 'Ask',
    'ai.cancel': 'Cancel',
    'ai.confidence': ':percent% confidence',
    'ai.aggregates_only_badge': 'Aggregates only — 0 raw rows sent',
    'ai.row_sample_badge': 'Includes redacted sample rows',
    'ai.dropped_fields_notice': 'Some fields could not be applied: :fields',
    'ai.applied_notice': 'Applied from AI query',
    'ai.proposal_empty': 'No valid filters or sorting options matched your request.',
    'ai.import_suggest_mappings': 'Suggest mappings with AI',
    'ai.import_apply_high_confidence': 'Apply high-confidence mappings (≥ 80%)',
    'ai.import_normalizations': 'Normalization suggestions',
    'ai.unavailable': 'AI assistant is currently unavailable for this table.',
    'ai.rate_limited': 'Too many AI requests. Please wait a moment and try again.',
    'ai.token_budget_exceeded': 'AI token budget has been reached. Resets at :reset_at.',
    'ai.token_budget_exceeded_no_reset': 'AI token budget has been reached. Please try again later.',
    'ai.token_budget_exceeded_user_daily': 'Your daily AI token budget has been reached. Resets at :reset_at.',
    'ai.token_budget_exceeded_user_daily_no_reset': 'Your daily AI token budget has been reached. Please try again tomorrow.',
    'ai.token_budget_exceeded_user_monthly': 'Your monthly AI token budget has been reached. Resets at :reset_at.',
    'ai.token_budget_exceeded_user_monthly_no_reset': 'Your monthly AI token budget has been reached. Please try again next month.',
    'ai.token_budget_exceeded_tenant_daily': "Your workspace's daily AI token budget has been reached. Resets at :reset_at.",
    'ai.token_budget_exceeded_tenant_daily_no_reset': "Your workspace's daily AI token budget has been reached. Please try again tomorrow.",
    'ai.token_budget_exceeded_tenant_monthly': "Your workspace's monthly AI token budget has been reached. Resets at :reset_at.",
    'ai.token_budget_exceeded_tenant_monthly_no_reset': "Your workspace's monthly AI token budget has been reached. Please try again next month.",
    'ai.driver_error': 'AI assistant encountered an upstream error. Please try again.',
    'ai.summary_title': 'AI Executive Summary',
    'ai.summary_regenerate': 'Regenerate',
    'ai.summary_focus_placeholder': 'Optional focus (e.g., anomalies or top segments)...',
    'ai.summary_anomalies': 'Anomalies',
    'ai.summary_follow_ups': 'Suggested follow-ups',
    'ai.loading_query': 'Translating request...',
    'ai.loading_summary': 'Summarizing aggregates...',
    'ai.loading_import': 'Analyzing import headers...',
    'ai.drill_down_fallback_label': 'Matched record',
    'ai.drill_down_action_open_inline': 'Expand Row Detail',
    'ai.drill_down_action_open_drawer': 'Open Detail Drawer',
    'ai.drill_down_action_focus_link': 'Focus & Filter Linked Tables',
    'ai.drill_down_action_both': 'Open Detail & Filter Linked Tables',
    'ai.drill_down_cta_open': 'Open',
    'ai.drill_down_cta_focus': 'Focus',
    'ai.drill_down_cta_both': 'Open & Focus',
    'ai.drill_down_cta_apply_and_open': 'Apply & Open',
    'ai.drill_down_cta_apply_and_focus': 'Apply & Focus',
    'ai.drill_down_cta_apply_and_both': 'Apply, Open & Focus',
    'ai.drill_down_more_matches': 'Top of multiple matching records',
    'ai.drill_down_empty': 'No authorized row matched this lookup rule.',
    'ai.drill_down_tab_badge': 'Tab: :label',
    'ai.drill_down_sub_table_badge': 'Sub-table: :label',
    'ai.drill_down_linked_badge': 'Filters: :label',
    'ai.drill_down_off_page_drawer_note': 'Opened in drawer (row is on another page)',
    'ai.drill_down_applied_opened': 'Opened :label via AI',
    'ai.drill_down_applied_focused': 'Focused :label via AI',
    'ai.drill_down_applied_both': 'Opened and focused :label via AI',
    'ai.drill_down_undo_close': 'Undo / Close',
    'ai.drill_down_undone': 'Closed detail and restored previous selection',
    'ai.drill_down_command_label': 'Inspect row detail or focus linked tables with AI',
    'ai.triage_label': 'Triage My Approvals',
    'ai.triage_title': 'Approval Queue Triage',
    'ai.triage_tab_summary': 'View Summary',
    'ai.triage_tab_approvals': 'Approval Triage',
    'ai.triage_command_label': 'Triage my approval queue with AI',
    'ai.triage_privacy_badge': 'Actor-scoped aggregates only — zero row PII sent to AI',
    'ai.triage_focus_placeholder': 'e.g. Summarize my overdue approvals over $10k',
    'ai.triage_refresh': 'Refresh triage',
    'ai.triage_loading': 'Analyzing your pending approval queue...',
    'ai.triage_waiting_on_me': 'Waiting on Me',
    'ai.triage_overdue_sla': 'Overdue SLA',
    'ai.triage_due_soon_sla': 'Due Soon (:hours h)',
    'ai.triage_maker_blocked': 'Maker-Checker Excluded',
    'ai.triage_already_voted': 'Already Voted',
    'ai.triage_delegated': 'Delegated (:count)',
    'ai.triage_quorum_in_progress': 'Quorum in progress (:count)',
    'ai.triage_break_glass': 'Break-glass eligible: :count',
    'ai.triage_max_overdue': 'Max overdue: :hours',
    'ai.triage_oldest_pending': 'Oldest pending: :hours',
    'ai.triage_truncated_notice': 'Metrics reflect the first :count of :total visible pending items evaluated.',
    'ai.triage_currency_totals_heading': 'Exposure by currency',
    'ai.triage_currency_overdue': ':count overdue (:amount)',
    'ai.triage_currency_high_value': ':count high value',
    'ai.triage_prompt_threshold': 'Prompt threshold match: :count actionable (:overdue overdue)',
    'ai.triage_callouts_heading': 'Priority callouts',
    'ai.triage_apply_filter': 'Apply filter',
    'ai.triage_filter_chips_heading': 'Quick filter slices',
    'ai.triage_chip_applied_notice': 'Applied triage filter: :label',
    'ai.triage_stages_heading': 'Stage breakdown',
    'ai.triage_stage_actionable': ':count actionable',
    'ai.triage_stage_overdue': ':count overdue',
    'ai.triage_stage_due_soon': ':count due soon',
    'ai.triage_stage_maker_blocked': ':count maker-blocked',
    'ai.triage_stage_already_voted': ':count voted',
    'ai.triage_handoff_heading': 'Bulk review handoff',
    'ai.triage_handoff_partial_failures': 'Partial failures are supported; ineligible rows are skipped cleanly per row.',
    'ai.triage_compliance_notice': 'Maker-checker, quorum, delegation & stage authorization are enforced server-side. No approval is submitted automatically.',
    'ai.triage_handoff_filter_notice': 'Filtered to eligible items. Select rows and run ":action" to review and confirm.',
    'ai.triage_handoff_modal_notice': 'Prepared confirmed bulk review proposal for ":action". Review and confirm in the action modal.',
    'ai.triage_severity_critical': 'Critical',
    'ai.triage_severity_warning': 'Warning',
    'ai.triage_severity_info': 'Info',
    'ai.triage_dropped_fields': 'Some suggested filter fields were omitted: :fields',
    'ai.triage_empty': 'No pending items are currently awaiting your approval.',
    'ai.diagnose_open': 'Diagnose',
    'ai.diagnose_trigger': 'Diagnose',
    'ai.diagnose_placeholder': 'Ask why a record is missing or an action is disabled...',
    'ai.diagnose_command_label': 'Diagnose missing records or disabled actions',
    'ai.diagnose_action_label': 'Why is :action disabled?',
    'ai.diagnose_row_selection_label': 'Why is this row unselectable?',
    'ai.diagnose_empty_link': 'Missing a specific record? Ask Diagnostics',
    'ai.diagnostics_title': 'Diagnostics',
    'ai.diagnostics_privacy_badge': 'Checked inside your authorized view — 0 row values sent to AI',
    'ai.loading_diagnostics': 'Running diagnostics...',
    'ai.diagnostics_timeout': 'Diagnostic check timed out. Please narrow your query and try again.',
    'ai.diagnostics_redacted': 'Redacted',
    'ai.diagnostics_verified': 'Verified',
    'ai.diagnostics_expected': 'Active constraint',
    'ai.diagnostics_actual': 'Record value',
    'ai.diagnostics_rows_heading': 'Row eligibility (:count)',
    'ai.diagnostics_eligible': 'Eligible',
    'ai.diagnostics_blocked': 'Blocked',
    'ai.diagnostics_not_found_headline': 'No matching record was found in your accessible view.',
    'ai.diagnostics_not_found_summary': 'No accessible record matched your lookup criteria in the current scope.',
    'ai.diagnostics_ambiguous_headline': 'Multiple matching records found.',
    'ai.diagnostics_ambiguous_summary': 'Matched more than :max records in your accessible view. Please provide a more specific identifier such as an order number or exact ID.',
    'ai.diagnostics_lookup_unresolved_headline': 'Could not determine which record to look up.',
    'ai.diagnostics_lookup_unresolved_summary': 'Try specifying a visible searchable identifier such as an order number or customer name.',
    'ai.diagnostics_action_unresolved_headline': 'Could not determine which action to inspect.',
    'ai.diagnostics_action_unresolved_summary': 'Select a valid action or ask about a specific action available on this table.',
    'ai.diagnostics_unselectable_default': 'This record cannot be selected based on the table selection rules.',
    'ai.diagnostics_unauthorized_action_default': 'Your account is not permitted to run :action on this record.',
    'ai.diagnostics_unauthorized_schema_default': 'Your account is not permitted to run :action on this table.',
    'ai.diagnostics_another_user': 'another user',
    'ai.diagnostics_record_not_in_scope': 'This record is not accessible in your current view.',
    'ai.brief_share_heading': 'Share executive brief',
    'ai.brief_copy_slack': 'Copy for Slack',
    'ai.brief_copy_email': 'Copy for Email',
    'ai.brief_copy_markdown': 'Copy as Markdown',
    'ai.brief_copied': 'Copied!',
    'ai.brief_copied_announcement': 'Copied :format brief to clipboard.',
    'ai.brief_copied_with_snapshot_announcement':
        'Copied :format brief with shareable snapshot link to clipboard.',
    'ai.brief_include_snapshot': 'Include shareable snapshot link',
    'ai.brief_snapshot_creating': 'Creating snapshot link...',
    'ai.brief_snapshot_ready': 'Snapshot link ready',
    'ai.brief_snapshot_ready_ttl': 'Snapshot link ready · Expires in :days days',
    'ai.brief_snapshot_error': 'Could not create snapshot link.',
    'ai.brief_snapshot_retry': 'Retry',
    'ai.brief_snapshot_link_label': 'Open live table snapshot',
    'ai.brief_snapshot_expires_note': 'expires in :days days',
    'ai.brief_clipboard_blocked':
        'Clipboard access was blocked by your browser. Click Retry copy or copy the text below.',
    'ai.brief_retry_copy': 'Retry copy',
    'ai.brief_section_headline': 'Headline',
    'ai.brief_section_takeaways': 'Key Takeaways',
    'ai.brief_section_callouts': 'Callouts',
    'ai.brief_scope_label': 'Scope',
    'ai.brief_rows_count': ':count matching rows',
    'ai.brief_generated_prefix': 'Generated',
    'ai.voice_start': 'Start voice input',
    'ai.voice_stop': 'Stop voice input',
    'ai.voice_listening': 'Listening...',
    'ai.voice_listening_status': 'Listening for voice query...',
    'ai.voice_ready': 'Voice input stopped. Review your prompt before submitting.',
    'ai.voice_privacy_notice': 'Transcribed by your browser. No audio is sent to the server, and queries are never auto-applied.',
    'ai.voice_mode_append': 'Append',
    'ai.voice_mode_replace': 'Replace',
    'ai.voice_timeout': 'Voice listening limit reached (:seconds s).',
    'ai.voice_truncated': 'Transcript reached the maximum prompt length.',
    'ai.voice_error_permission': 'Microphone access was blocked. Allow microphone permission in your browser settings and try again.',
    'ai.voice_error_no_speech': 'No speech was detected. Try speaking closer to your microphone.',
    'ai.voice_error_no_mic': 'No microphone was found. Check that a microphone is connected and enabled.',
    'ai.voice_error_network': 'Voice recognition requires a network connection in this browser. Check your connection or type your query.',
    'ai.voice_error_language': 'Voice recognition is not supported for language :locale.',
    'ai.voice_error_generic': 'Voice input stopped unexpectedly. Please try again or type your query.',
    'ai.prompts_label': 'Prompts',
    'ai.prompts_title': 'Prompt Library',
    'ai.prompts_search_placeholder': 'Search saved prompts...',
    'ai.prompts_empty': 'No prompt templates found.',
    'ai.prompts_scope_all': 'All',
    'ai.prompts_scope_code': 'Recommended',
    'ai.prompts_scope_team': 'Team',
    'ai.prompts_scope_personal': 'Personal',
    'ai.prompts_save': 'Save prompt',
    'ai.prompts_new': 'New prompt',
    'ai.prompts_edit': 'Edit prompt',
    'ai.prompts_delete': 'Delete prompt',
    'ai.prompts_delete_confirm': 'Delete this saved prompt?',
    'ai.prompts_run': 'Run prompt',
    'ai.prompts_insert_text': 'Edit as text',
    'ai.prompts_preview': 'Preview',
    'ai.prompts_inputs_count': ':count inputs',
    'ai.prompts_share_with_team': 'Share with team',
    'ai.prompts_saved_notice': 'Prompt saved to library.',
    'ai.prompts_deleted_notice': 'Prompt removed from library.',
}

export function getCachedNumberFormatter(
    locale: string,
    optionsOrFactory: Intl.NumberFormatOptions | (() => Intl.NumberFormatOptions),
    fastKey?: string,
): Intl.NumberFormat {
    if (fastKey !== undefined) {
        const existing = numberFormatCache.get(fastKey)
        if (existing) {
            return existing
        }
        const options =
            typeof optionsOrFactory === 'function' ? optionsOrFactory() : optionsOrFactory
        const created = new Intl.NumberFormat(locale, options)
        numberFormatCache.set(fastKey, created)
        return created
    }

    const options = typeof optionsOrFactory === 'function' ? optionsOrFactory() : optionsOrFactory
    const key = `${locale}|${JSON.stringify(options)}`
    const existing = numberFormatCache.get(key)
    if (existing) {
        return existing
    }

    const created = new Intl.NumberFormat(locale, options)
    numberFormatCache.set(key, created)
    return created
}

export function getCachedDateFormatter(
    locale: string,
    optionsOrFactory: Intl.DateTimeFormatOptions | (() => Intl.DateTimeFormatOptions),
    fastKey?: string,
): Intl.DateTimeFormat {
    if (fastKey !== undefined) {
        const existing = dateFormatCache.get(fastKey)
        if (existing) {
            return existing
        }
        const options =
            typeof optionsOrFactory === 'function' ? optionsOrFactory() : optionsOrFactory
        let created: Intl.DateTimeFormat
        try {
            created = new Intl.DateTimeFormat(locale, options)
        } catch {
            const { timeZone: _ignored, ...rest } = options
            created = new Intl.DateTimeFormat(locale, rest)
        }
        dateFormatCache.set(fastKey, created)
        return created
    }

    const options = typeof optionsOrFactory === 'function' ? optionsOrFactory() : optionsOrFactory
    const key = `${locale}|${JSON.stringify(options)}`
    const existing = dateFormatCache.get(key)
    if (existing) {
        return existing
    }

    let created: Intl.DateTimeFormat
    try {
        created = new Intl.DateTimeFormat(locale, options)
    } catch {
        const { timeZone: _ignored, ...rest } = options
        created = new Intl.DateTimeFormat(locale, rest)
    }
    dateFormatCache.set(key, created)
    return created
}

function getCachedRelativeFormatter(locale: string): Intl.RelativeTimeFormat {
    const existing = relativeFormatCache.get(locale)
    if (existing) {
        return existing
    }

    const created = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' })
    relativeFormatCache.set(locale, created)
    return created
}

export function getCurrencyExponent(currency: string): number {
    const normalized = currency.trim().toUpperCase()
    return ISO_4217_MINOR_UNITS[normalized] ?? 2
}

export function majorToMinorUnits(input: string | number, exponent: number): number | null {
    const safeExp = Math.max(0, Math.trunc(exponent))
    let raw: string
    if (typeof input === 'number') {
        if (!Number.isFinite(input)) {
            return null
        }
        raw = String(input)
    } else {
        raw = input.trim()
    }

    if (raw === '') {
        return null
    }

    if (/[eE]/.test(raw)) {
        const parsed = Number(raw)
        if (!Number.isFinite(parsed)) {
            return null
        }
        raw = parsed.toFixed(safeExp + 4)
    }

    const match = /^([+-]?)(?:(\d+)(?:\.(\d*))?|\.(\d+))$/.exec(raw)
    if (!match) {
        return null
    }

    const sign = match[1] === '-' ? -1 : 1
    const intPart = match[2] ?? '0'
    const fracPart = match[3] ?? match[4] ?? ''

    if (safeExp === 0) {
        const num = Number(`${intPart}${fracPart !== '' ? `.${fracPart}` : ''}`)
        if (!Number.isFinite(num)) {
            return null
        }
        const rounded = sign * Math.round(num)
        return rounded === 0 ? 0 : rounded
    }

    const paddedFrac = fracPart.padEnd(safeExp, '0')
    const wholeMinor = intPart + paddedFrac.slice(0, safeExp)
    const remainder = paddedFrac.slice(safeExp)

    if (remainder === '' || /^0+$/.test(remainder)) {
        const intVal = Number(wholeMinor)
        if (!Number.isFinite(intVal)) {
            return null
        }
        const signed = sign * intVal
        return signed === 0 ? 0 : signed
    }

    const shifted = Number(`${wholeMinor}.${remainder}`)
    if (!Number.isFinite(shifted)) {
        return null
    }
    const rounded = sign * Math.round(shifted)
    return rounded === 0 ? 0 : rounded
}

export function minorToMajorInputString(
    minorAmount: number | string | null | undefined,
    exponent: number,
): string {
    if (minorAmount === null || minorAmount === undefined || minorAmount === '') {
        return ''
    }

    const numeric = typeof minorAmount === 'number' ? minorAmount : Number(minorAmount)
    if (!Number.isFinite(numeric)) {
        return ''
    }

    const safeExp = Math.max(0, Math.trunc(exponent))
    if (safeExp === 0) {
        const rounded = Math.round(numeric)
        return String(rounded === 0 ? 0 : rounded)
    }

    const negative = numeric < 0
    const absInt = Math.round(Math.abs(numeric))
    const digits = String(absInt).padStart(safeExp + 1, '0')
    const splitAt = digits.length - safeExp
    const whole = digits.slice(0, splitAt)
    const frac = digits.slice(splitAt)

    return `${negative && absInt !== 0 ? '-' : ''}${whole}.${frac}`
}

export function formatNumber(
    value: number | string | null | undefined,
    ctx: Partial<TabulaFormatterContext> & {
        decimals?: number | undefined
        prefix?: string | undefined
        suffix?: string | undefined
        emptyText?: string | undefined
    } = {},
    overrides?: TabulaFormatters,
): string {
    const locale = ctx.locale || 'en'
    const timezone = ctx.timezone || 'UTC'

    if (overrides?.number) {
        return overrides.number(value, {
            locale,
            timezone,
            ...(ctx.column !== undefined ? { column: ctx.column } : {}),
            ...(ctx.row !== undefined ? { row: ctx.row } : {}),
            ...(ctx.format !== undefined ? { format: ctx.format } : {}),
        })
    }

    if (value === null || value === undefined || value === '') {
        return ctx.emptyText ?? '—'
    }

    const numeric = typeof value === 'number' ? value : Number(value)
    if (!Number.isFinite(numeric)) {
        return String(value)
    }

    const hasDecimals = typeof ctx.decimals === 'number' && ctx.decimals >= 0
    const decimals = ctx.decimals
    const fastKey = `${locale}|n|${hasDecimals ? decimals : ''}`

    const formatted = getCachedNumberFormatter(
        locale,
        () =>
            hasDecimals
                ? { minimumFractionDigits: decimals, maximumFractionDigits: decimals }
                : {},
        fastKey,
    ).format(numeric)
    return `${ctx.prefix ?? ''}${formatted}${ctx.suffix ?? ''}`
}

export function formatMoney(
    amount: number | string | null | undefined,
    currency = 'USD',
    ctx: Partial<TabulaFormatterContext> & {
        inCents?: boolean | undefined
        emptyText?: string | undefined
    } = {},
    overrides?: TabulaFormatters,
): string {
    const locale = ctx.locale || 'en'
    const timezone = ctx.timezone || 'UTC'
    const normalizedCurrency = (currency || 'USD').trim().toUpperCase()
    const inCents = ctx.inCents ?? true

    if (overrides?.money) {
        return overrides.money(amount, normalizedCurrency, {
            locale,
            timezone,
            inCents,
            ...(ctx.column !== undefined ? { column: ctx.column } : {}),
            ...(ctx.row !== undefined ? { row: ctx.row } : {}),
            ...(ctx.format !== undefined ? { format: ctx.format } : {}),
        })
    }

    if (amount === null || amount === undefined || amount === '') {
        return ctx.emptyText ?? '—'
    }

    const numeric = typeof amount === 'number' ? amount : Number(amount)
    if (!Number.isFinite(numeric)) {
        return String(amount)
    }

    const exponent = getCurrencyExponent(normalizedCurrency)
    const majorAmount = inCents ? numeric / 10 ** exponent : numeric
    const fastKey = `${locale}|c|${normalizedCurrency}|${exponent}`

    return getCachedNumberFormatter(
        locale,
        () => ({
            style: 'currency',
            currency: normalizedCurrency,
            minimumFractionDigits: exponent,
            maximumFractionDigits: exponent,
        }),
        fastKey,
    ).format(majorAmount)
}

function parseDateValue(value: string | number | Date | null | undefined): Date | null {
    if (value === null || value === undefined || value === '') {
        return null
    }

    if (value instanceof Date) {
        return Number.isNaN(value.getTime()) ? null : value
    }

    const parsed = new Date(value)
    return Number.isNaN(parsed.getTime()) ? null : parsed
}

function formatRelativeTime(parsed: Date, locale: string, referenceNow: Date): string {
    const diffSeconds = Math.round((parsed.getTime() - referenceNow.getTime()) / 1000)
    const absSeconds = Math.abs(diffSeconds)
    const formatter = getCachedRelativeFormatter(locale)

    if (absSeconds < 60) {
        return formatter.format(diffSeconds, 'second')
    }

    const diffMinutes = Math.round(diffSeconds / 60)
    if (Math.abs(diffMinutes) < 60) {
        return formatter.format(diffMinutes, 'minute')
    }

    const diffHours = Math.round(diffSeconds / 3600)
    if (Math.abs(diffHours) < 24) {
        return formatter.format(diffHours, 'hour')
    }

    const diffDays = Math.round(diffSeconds / 86400)
    if (Math.abs(diffDays) < 7) {
        return formatter.format(diffDays, 'day')
    }

    const diffWeeks = Math.round(diffDays / 7)
    if (Math.abs(diffWeeks) < 5) {
        return formatter.format(diffWeeks, 'week')
    }

    const diffMonths = Math.round(diffDays / 30)
    if (Math.abs(diffMonths) < 12) {
        return formatter.format(diffMonths, 'month')
    }

    const diffYears = Math.round(diffDays / 365)
    return formatter.format(diffYears, 'year')
}

export function formatDate(
    value: string | number | Date | null | undefined,
    ctx: Partial<TabulaFormatterContext> & {
        format?: 'date' | 'datetime' | 'relative' | (string & {}) | undefined
        emptyText?: string | undefined
        now?: Date | undefined
    } = {},
    overrides?: TabulaFormatters,
): string {
    const locale = ctx.locale || 'en'
    const timezone = ctx.timezone || 'UTC'
    const format = ctx.format ?? 'date'

    if (format === 'relative' && overrides?.relativeDate) {
        return overrides.relativeDate(value, {
            locale,
            timezone,
            format,
            ...(ctx.column !== undefined ? { column: ctx.column } : {}),
            ...(ctx.row !== undefined ? { row: ctx.row } : {}),
        })
    }

    if (format !== 'relative' && overrides?.date) {
        return overrides.date(value, {
            locale,
            timezone,
            format,
            ...(ctx.column !== undefined ? { column: ctx.column } : {}),
            ...(ctx.row !== undefined ? { row: ctx.row } : {}),
        })
    }

    if (value === null || value === undefined || value === '') {
        return ctx.emptyText ?? '—'
    }

    const parsed = parseDateValue(value)
    if (!parsed) {
        return String(value)
    }

    if (format === 'relative') {
        return formatRelativeTime(parsed, locale, ctx.now ?? new Date())
    }

    const isDateTime = format === 'datetime'
    const fastKey = `${locale}|d|${timezone}|${isDateTime ? 1 : 0}`
    return getCachedDateFormatter(
        locale,
        () =>
            isDateTime
                ? {
                      month: 'short',
                      day: 'numeric',
                      year: 'numeric',
                      hour: '2-digit',
                      minute: '2-digit',
                      timeZone: timezone,
                  }
                : {
                      month: 'short',
                      day: 'numeric',
                      year: 'numeric',
                      timeZone: timezone,
                  },
        fastKey,
    ).format(parsed)
}

function lookupNestedTranslation(
    source: Record<string, unknown>,
    key: string,
): string | undefined {
    const direct = source[key]
    if (typeof direct === 'string') {
        return direct
    }

    const segments = key.split('.')
    let cursor: unknown = source
    for (const segment of segments) {
        if (cursor === null || typeof cursor !== 'object' || Array.isArray(cursor)) {
            return undefined
        }
        cursor = (cursor as Record<string, unknown>)[segment]
    }

    return typeof cursor === 'string' ? cursor : undefined
}

function interpolateParams(
    template: string,
    params?: Record<string, string | number>,
): string {
    if (!params) {
        return template
    }

    return template.replace(/:([A-Za-z0-9_]+)/g, (match: string, key: string) => {
        if (!Object.hasOwn(params, key)) {
            return match
        }
        const value = params[key]
        return value !== undefined ? String(value) : match
    })
}

export function translate(
    schema: TableSchema | null | undefined,
    pluginTranslator: TabulaTranslator | undefined,
    key: string,
    params?: Record<string, string | number>,
): string {
    if (pluginTranslator) {
        const translated = pluginTranslator(key, params)
        if (translated !== key) {
            return translated
        }
    }

    if (schema?.i18n) {
        const fromSchema = lookupNestedTranslation(schema.i18n, key)
        if (fromSchema !== undefined) {
            return interpolateParams(fromSchema, params)
        }
    }

    const fallback = DEFAULT_I18N[key] ?? key
    return interpolateParams(fallback, params)
}

export function formatSummaryItem(
    item: TableSummaryItem,
    column: ColumnSchema | undefined,
    schema: TableSchema,
    overrides?: TabulaFormatters,
): string {
    if (typeof item.formatted === 'string' && item.formatted !== '') {
        return item.formatted
    }

    const val = item.value
    if (val === null || val === undefined) {
        return '—'
    }

    const componentName = column?.component.name
    const componentProps = column?.component.props ?? {}
    const inCents =
        typeof componentProps['in_cents'] === 'boolean' ? componentProps['in_cents'] : true

    if (typeof val === 'object' && !Array.isArray(val)) {
        const entries = Object.entries(val)
        if (entries.length === 0) {
            return '—'
        }
        return entries
            .map(([currency, amount]) =>
                formatMoney(
                    amount,
                    currency,
                    {
                        locale: schema.locale,
                        timezone: schema.timezone,
                        inCents,
                        ...(column !== undefined ? { column } : {}),
                    },
                    overrides,
                ),
            )
            .join(' · ')
    }

    if (
        item.key !== 'count' &&
        (componentName === 'tabula:money' || componentName === 'tabula:editable-money') &&
        (typeof val === 'number' || typeof val === 'string')
    ) {
        const currency =
            typeof componentProps['currency'] === 'string' ? componentProps['currency'] : 'USD'
        return formatMoney(
            val,
            currency,
            {
                locale: schema.locale,
                timezone: schema.timezone,
                inCents,
                ...(column !== undefined ? { column } : {}),
            },
            overrides,
        )
    }

    if (typeof val === 'number' || typeof val === 'string') {
        const decimals =
            item.key === 'count'
                ? 0
                : typeof componentProps['decimals'] === 'number'
                  ? componentProps['decimals']
                  : undefined
        return formatNumber(
            val,
            {
                locale: schema.locale,
                timezone: schema.timezone,
                ...(decimals !== undefined ? { decimals } : {}),
                ...(column !== undefined ? { column } : {}),
            },
            overrides,
        )
    }

    return JSON.stringify(val)
}

export const MINIMAL_THEME_UI: DataTableUiClasses = {
    root: 'overflow-hidden p-0 border-0 shadow-none bg-transparent text-tabula-text',
    toolbar: 'flex flex-col gap-1 border-b border-tabula-border/50 bg-transparent px-1 py-1',
    filters: 'gap-1',
    filterChips: 'px-1 py-1 gap-1 border-b border-tabula-border/50 bg-transparent',
    tabsBar: 'px-1 py-1 gap-1 border-b border-tabula-border/50 bg-transparent',
    viewsBar: 'px-1 py-1 gap-1 border-b border-tabula-border/50 bg-transparent',
    bulkBar: 'px-1 py-1 gap-1',
    thead: 'bg-transparent text-[11px] font-semibold uppercase tracking-wide text-tabula-muted',
    th: 'px-1.5 py-1 text-[11px]',
    tbody: 'bg-transparent',
    td: 'px-1.5 py-0.5 text-xs leading-tight',
    pagination: 'flex flex-col gap-1 border-t border-tabula-border/50 bg-transparent px-1 py-1 text-xs sm:flex-row sm:items-center sm:justify-between',
}

export function isMinimalTheme(schema: Pick<TableSchema, 'theme'> | null | undefined): boolean {
    return schema?.theme === 'minimal'
}

export function mergeDataTableUiClasses(
    ...sources: Array<DataTableUiClasses | undefined>
): DataTableUiClasses | undefined {
    const merged: Record<string, string> = {}
    for (const source of sources) {
        if (!source) {
            continue
        }
        for (const [key, value] of Object.entries(source)) {
            if (typeof value === 'string' && value.trim() !== '') {
                merged[key] = merged[key] ? `${merged[key]} ${value}` : value
            }
        }
    }
    return Object.keys(merged).length > 0 ? (merged as DataTableUiClasses) : undefined
}

export function toIsoDateString(raw: unknown): string | null {
    if (raw === null || raw === undefined || raw === '') {
        return null
    }
    const str = String(raw).trim()
    const prefix = /^(\d{4}-\d{2}-\d{2})/.exec(str)
    if (prefix?.[1]) {
        return prefix[1]
    }
    const parsed = new Date(str)
    if (Number.isNaN(parsed.getTime())) {
        return null
    }
    return formatUtcIsoDate(parsed)
}

export function parseUtcIsoDate(isoDay: string): Date {
    const [yStr, mStr, dStr] = isoDay.split('-')
    const y = Number(yStr)
    const m = Number(mStr)
    const d = Number(dStr)
    if (!Number.isFinite(y) || !Number.isFinite(m) || !Number.isFinite(d)) {
        return new Date(Date.UTC(2026, 0, 1))
    }
    return new Date(Date.UTC(y, m - 1, d))
}

export function formatUtcIsoDate(date: Date): string {
    const y = date.getUTCFullYear()
    const m = String(date.getUTCMonth() + 1).padStart(2, '0')
    const d = String(date.getUTCDate()).padStart(2, '0')
    return `${y}-${m}-${d}`
}

export function computeDateWindowRange(
    period: DatePeriod,
    anchorIso: string,
): { start: string; end: string } {
    const anchor = parseUtcIsoDate(anchorIso)
    if (period === 'day') {
        const day = formatUtcIsoDate(anchor)
        return { start: day, end: day }
    }
    if (period === 'week') {
        const sunday = new Date(anchor)
        sunday.setUTCDate(anchor.getUTCDate() - anchor.getUTCDay())
        const saturday = new Date(sunday)
        saturday.setUTCDate(sunday.getUTCDate() + 6)
        return {
            start: formatUtcIsoDate(sunday),
            end: formatUtcIsoDate(saturday),
        }
    }
    if (period === 'quarter') {
        const quarterStartMonth = Math.floor(anchor.getUTCMonth() / 3) * 3
        const start = new Date(Date.UTC(anchor.getUTCFullYear(), quarterStartMonth, 1))
        const end = new Date(Date.UTC(anchor.getUTCFullYear(), quarterStartMonth + 3, 0))
        return {
            start: formatUtcIsoDate(start),
            end: formatUtcIsoDate(end),
        }
    }
    const start = new Date(Date.UTC(anchor.getUTCFullYear(), anchor.getUTCMonth(), 1))
    const end = new Date(Date.UTC(anchor.getUTCFullYear(), anchor.getUTCMonth() + 1, 0))
    return {
        start: formatUtcIsoDate(start),
        end: formatUtcIsoDate(end),
    }
}

export function shiftDateWindowRange(
    period: DatePeriod,
    currentStartIso: string,
    delta: -1 | 1,
): { start: string; end: string } {
    const d = parseUtcIsoDate(currentStartIso)
    if (period === 'day') {
        d.setUTCDate(d.getUTCDate() + delta)
    } else if (period === 'week') {
        d.setUTCDate(d.getUTCDate() + delta * 7)
    } else if (period === 'quarter') {
        d.setUTCMonth(d.getUTCMonth() + delta * 3, 1)
    } else {
        d.setUTCMonth(d.getUTCMonth() + delta, 1)
    }
    return computeDateWindowRange(period, formatUtcIsoDate(d))
}

export function formatDateWindowLabel(
    startIso: string,
    endIso: string,
    period: DatePeriod,
    locale = 'en',
): string {
    const startDate = parseUtcIsoDate(startIso)
    if (period === 'day') {
        return getCachedDateFormatter(
            locale,
            () => ({
                weekday: 'short',
                month: 'short',
                day: 'numeric',
                year: 'numeric',
                timeZone: 'UTC',
            }),
            `${locale}|w|day|UTC`,
        ).format(startDate)
    }
    if (period === 'week') {
        const endDate = parseUtcIsoDate(endIso || startIso)
        const startText = getCachedDateFormatter(
            locale,
            () => ({
                month: 'short',
                day: 'numeric',
                timeZone: 'UTC',
            }),
            `${locale}|w|md|UTC`,
        ).format(startDate)
        const endText = getCachedDateFormatter(
            locale,
            () => ({
                month: 'short',
                day: 'numeric',
                year: 'numeric',
                timeZone: 'UTC',
            }),
            `${locale}|w|mdy|UTC`,
        ).format(endDate)
        return `${startText} – ${endText}`
    }
    if (period === 'quarter') {
        const q = Math.floor(startDate.getUTCMonth() / 3) + 1
        return `Q${q} ${startDate.getUTCFullYear()}`
    }
    return getCachedDateFormatter(
        locale,
        () => ({
            month: 'long',
            year: 'numeric',
            timeZone: 'UTC',
        }),
        `${locale}|w|my|UTC`,
    ).format(startDate)
}

export function parseRowTimestamp(raw: unknown): number | null {
    if (raw === null || raw === undefined || raw === '') {
        return null
    }
    if (raw instanceof Date) {
        const ms = raw.getTime()
        return Number.isFinite(ms) ? ms : null
    }
    const ms = Date.parse(String(raw))
    return Number.isFinite(ms) ? ms : null
}

export function compareRowsChronologically<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    rows: readonly TableRow<TCells>[],
    primaryDateCol: string | null | undefined,
    secondaryDateCol?: string | null,
): TableRow<TCells>[] {
    if (!primaryDateCol && !secondaryDateCol) {
        return [...rows]
    }
    return rows
        .map((row, index) => ({
            row,
            index,
            primaryMs: primaryDateCol ? parseRowTimestamp(row.cells[primaryDateCol]) : null,
            secondaryMs: secondaryDateCol ? parseRowTimestamp(row.cells[secondaryDateCol]) : null,
        }))
        .sort((a, b) => {
            if (a.primaryMs !== null && b.primaryMs !== null) {
                if (a.primaryMs !== b.primaryMs) {
                    return a.primaryMs - b.primaryMs
                }
            } else if (a.primaryMs !== null) {
                return -1
            } else if (b.primaryMs !== null) {
                return 1
            }

            if (a.secondaryMs !== null && b.secondaryMs !== null && a.secondaryMs !== b.secondaryMs) {
                return a.secondaryMs - b.secondaryMs
            }
            if (a.secondaryMs !== null && b.secondaryMs === null) {
                return -1
            }
            if (a.secondaryMs === null && b.secondaryMs !== null) {
                return 1
            }

            return a.index - b.index
        })
        .map((entry) => entry.row)
}
