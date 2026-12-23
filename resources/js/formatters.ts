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
    UYI: 0,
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
    'errors.unauthorized': 'You do not have permission to perform this action.',
    'errors.version_conflict': 'This record was modified by someone else. Refreshing with the latest data.',
    'errors.selection_drift': 'The matching rows changed before confirmation. Please review and try again.',
    'errors.export_quota_exceeded': 'Export quota exceeded. Please try again later.',
    'errors.export_quota_unavailable': 'Export quota service is temporarily unavailable.',
    'errors.export_approval_required': 'Approval is required before exporting this data.',
    'errors.export_self_approval_forbidden': 'You cannot approve your own export request.',
    'errors.export_approval_already_resolved': 'This export approval request has already been resolved.',
    'errors.export_governance_forbidden': 'You are not authorized to run this export under the configured governance policy.',
    'errors.tree_cycle_detected': 'Cannot move a row inside itself or one of its descendants.',
    'errors.tree_max_depth_exceeded': 'Maximum tree depth reached.',
    'errors.tree_invalid_target': 'The selected target cannot accept child rows.',
    'errors.ai_action_not_allowed': 'This action is not allowed for AI execution.',
    'errors.ai_action_expired': 'This action confirmation expired before submission. Refresh affected items to continue.',
    'errors.invalid_ai_action_token': 'The AI action confirmation token is invalid or no longer authorized.',
    'errors.ai_action_blocked': 'This action cannot proceed until all blockers and confirmations are resolved.',
    'errors.affected_items_capped': 'Affected items inspection is capped at :max records. Narrow your filters or inspect a smaller batch.',
    'errors.preview_stale': 'Action inputs changed after preview calculation. Refresh affected items before confirming.',
    'errors.invalid_ai_triage_handoff_token': 'The approval triage handoff token is invalid or has expired.',
    'errors.step_up_auth_required': 'Recent authentication is required before revealing sensitive data.',
    'errors.pii_reveal_rate_limited': 'Too many sensitive value reveal requests. Please wait before trying again.',
    'errors.pii_reveal_quota_unavailable': 'Reveal quota service is temporarily unavailable. Disclosure blocked.',
    'errors.audit_store_unavailable': 'Audit logging is temporarily unavailable. Disclosure blocked.',
    'selection.selected_count': ':count selected',
    'selection.select_all_page': 'Select all on page',
    'selection.select_all_matching': 'Select all :count matching',
    'selection.clear': 'Clear selection',
    'selection.select_row': 'Select row',
    'selection.deselect_row': 'Deselect row',
    'selection.incompatible': 'Incompatible with current selection',
    'selection.min_rows': 'Select at least :min rows.',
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
    'exports.layouts.delimited': 'Delimited cell (single column)',
    'exports.layouts.slots': 'Multi-slot dropdown columns',
    'exports.layouts.child_sheet': 'Linked child sheet (Rel_*)',
    'exports.layouts.matrix': 'Toggle matrix sheet (Matrix_*)',
    'exports.layout_descriptions.delimited': 'Join multiple selections in a single column.',
    'exports.layout_descriptions.slots': 'Expand multi-value columns into separate dropdown columns.',
    'exports.layout_descriptions.child_sheet': 'Export related child rows into dedicated Rel_* sheets.',
    'exports.layout_descriptions.matrix': 'Use Yes/No toggle columns on a Matrix_* sheet.',
    'exports.scope_filtered': 'All matching rows',
    'exports.scope_selected': 'Selected rows',
    'exports.scope_page': 'Current page',
    'exports.columns': 'Columns to export',
    'exports.xlsx_layout': 'Excel layout',
    'exports.queued': 'Export queued...',
    'exports.processing': 'Preparing export (:processed / :total rows)...',
    'exports.ready': 'Export ready.',
    'exports.download': 'Download export',
    'exports.failed': 'Export failed.',
    'exports.governance.reason_label': 'Reason for export',
    'exports.governance.reason_preset_label': 'Reason',
    'exports.governance.reason_preset_placeholder': 'Select a reason...',
    'exports.governance.reason_note_label': 'Justification details',
    'exports.governance.reason_note_placeholder': 'Provide context for this export...',
    'exports.governance.reason_min_hint': 'Minimum :min characters',
    'exports.governance.reason_other': 'Other',
    'exports.governance.redaction_profile': 'Redaction profile',
    'exports.governance.redaction_mask': 'Masked',
    'exports.governance.redaction_partial_mask': 'Partially masked',
    'exports.governance.redaction_hash': 'Hashed',
    'exports.governance.redaction_omit': 'Omitted by policy',
    'exports.governance.redaction_static': 'Redacted',
    'exports.governance.quota_remaining': ':remaining of :limit remaining',
    'exports.governance.quota_exceeded_title': 'Export quota exceeded',
    'exports.governance.quota_reset_at': 'Resets at :time',
    'exports.governance.approval_notice': 'This export requires secondary approval before download.',
    'exports.governance.pending_approval_title': 'Awaiting approval',
    'exports.governance.pending_approval_description': 'Your export request has been submitted and is waiting for an authorized approver.',
    'exports.governance.approval_expires_at': 'Expires at :time',
    'exports.governance.rejected_title': 'Export request rejected',
    'exports.governance.expired_title': 'Export approval expired',
    'exports.governance.check_status': 'Check status',
    'imports.label': 'Import',
    'imports.download_template': 'Download template',
    'imports.download_template_xlsx': 'Download XLSX template',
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
    'imports.workbook_sheets': 'Workbook sheets',
    'imports.sheet_roles.primary': 'Primary',
    'imports.sheet_roles.child': 'Child',
    'imports.sheet_roles.matrix': 'Matrix',
    'imports.sheet_roles.lookup': 'Lookup (ignored)',
    'imports.sheet_roles.ignored': 'Ignored',
    'imports.slot_columns_merged': ':count slot columns merged: :range',
    'imports.use_single_column_mapping': 'Use single column',
    'imports.use_slot_mapping': 'Use slot columns',
    'imports.error_location': 'Location',
    'imports.error_field': 'Field',
    'imports.error_message': 'Message',
    'imports.csv_child_sheet_notice': 'CSV imports update primary rows only. Upload an XLSX workbook to import linked child or matrix sheets.',
    'imports.profiles.label': 'Mapping profile',
    'imports.profiles.auto_detect': 'Auto-detect best match',
    'imports.profiles.no_profile': 'No profile (manual)',
    'imports.profiles.auto_matched': 'Auto-matched',
    'imports.profiles.auto_applied': 'Auto-applied ":name" (:confidence% match)',
    'imports.profiles.match_score': ':score% match',
    'imports.profiles.reason_explicit': 'Selected profile',
    'imports.profiles.reason_header_fingerprint': 'Header fingerprint match',
    'imports.profiles.reason_default': 'Default profile',
    'imports.profiles.suggestions': 'Suggested profiles',
    'imports.profiles.suggested': 'Suggested profile: ":name" (:confidence% match)',
    'imports.profiles.apply': 'Apply',
    'imports.profiles.clear': 'Clear',
    'imports.profiles.save': 'Save profile',
    'imports.profiles.save_new': 'Save as new',
    'imports.profiles.update': 'Update profile',
    'imports.profiles.delete': 'Delete profile',
    'imports.profiles.delete_confirm': 'Confirm delete',
    'imports.profiles.name_label': 'Profile name',
    'imports.profiles.name_placeholder': 'e.g. Monthly Stripe Export',
    'imports.profiles.description_label': 'Description (optional)',
    'imports.profiles.description_placeholder': 'Notes about this import profile...',
    'imports.profiles.visibility_label': 'Visibility',
    'imports.profiles.visibility_personal': 'Personal',
    'imports.profiles.visibility_team': 'Team shared',
    'imports.profiles.visibility_preset': 'Preset',
    'imports.profiles.group_presets': 'Presets',
    'imports.profiles.group_team': 'Team Profiles',
    'imports.profiles.group_personal': 'My Profiles',
    'imports.profiles.is_default': 'Set as default profile',
    'imports.profiles.readonly_preset': 'Built-in presets are read-only. Save a copy to customize.',
    'imports.profiles.missing_headers': 'Missing headers: :headers',
    'imports.profiles.matched_count': 'Matched: :count',
    'imports.profiles.missing_count': 'Missing: :count',
    'imports.profiles.repreview': 'Re-run dry-run preview',
    'imports.profiles.repreviewing': 'Refreshing preview...',
    'imports.profiles.saved_notice': 'Saved mapping profile ":name".',
    'imports.profiles.updated_notice': 'Updated mapping profile ":name".',
    'imports.profiles.deleted_notice': 'Deleted mapping profile.',
    'imports.profiles.sheet_mappings_label': 'Companion sheet mappings',
    'imports.match_modes.label': 'Duplicate handling',
    'imports.match_modes.upsert': 'Create new & update matching',
    'imports.match_modes.insert_only': 'Insert new rows only',
    'imports.match_modes.update_only': 'Update matching rows only',
    'imports.match_modes.skip_duplicates': 'Insert new & skip duplicates',
    'imports.dry_run.label': 'Dry-run impact',
    'imports.dry_run.total': 'Total: :count',
    'imports.dry_run.inserts': 'Create: :count',
    'imports.dry_run.updates': 'Update: :count',
    'imports.dry_run.skips': 'Skip: :count',
    'imports.dry_run.invalid': 'Invalid: :count',
    'imports.dry_run.approximate': 'Estimated on sample',
    'imports.transforms.label': 'Transforms & defaults',
    'imports.transforms.button': 'Transforms',
    'imports.transforms.add': 'Add transform',
    'imports.transforms.empty': 'No transforms configured for this column.',
    'imports.transforms.move_up': 'Move transform up',
    'imports.transforms.move_down': 'Move transform down',
    'imports.transforms.remove': 'Remove transform',
    'imports.transforms.default_label': 'Fallback default value',
    'imports.transforms.default_placeholder': 'Optional fallback if empty...',
    'imports.transforms.types.trim': 'Trim whitespace',
    'imports.transforms.types.lowercase': 'Lowercase',
    'imports.transforms.types.uppercase': 'Uppercase',
    'imports.transforms.types.titlecase': 'Title case',
    'imports.transforms.types.regex_replace': 'Regex replace',
    'imports.transforms.types.default_if_empty': 'Default if empty',
    'imports.transforms.types.parse_number': 'Parse number',
    'imports.transforms.types.parse_boolean': 'Parse boolean',
    'imports.transforms.types.format_date': 'Format date',
    'imports.transforms.types.map_values': 'Map values',
    'imports.transforms.types.split_delimiter': 'Split by delimiter',
    'imports.transforms.params.pattern': 'Pattern',
    'imports.transforms.params.replacement': 'Replacement',
    'imports.transforms.params.value': 'Default value',
    'imports.transforms.params.decimal_separator': 'Decimal separator',
    'imports.transforms.params.thousands_separator': 'Thousands separator',
    'imports.transforms.params.true_values': 'Truthy values (comma-separated)',
    'imports.transforms.params.false_values': 'Falsy values (comma-separated)',
    'imports.transforms.params.from_format': 'Input format',
    'imports.transforms.params.to_format': 'Output format',
    'imports.transforms.params.map': 'Value mappings (from=to)',
    'imports.transforms.params.fallback': 'Fallback',
    'imports.transforms.params.delimiter': 'Delimiter',
    'imports.transforms.params.limit': 'Max items',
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
    'errors.query_timeout': 'This query took too long. Try narrowing your filters.',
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
    'compare.focused_fields': 'Showing :shown focused fields',
    'compare.show_all_fields': 'Show all fields (:total)',
    'compare.show_focused_fields': 'Show focused fields only',
    'grouping.label': 'Group by',
    'grouping.none': 'None',
    'group_by.label': 'Group by',
    'group_by.none': 'None',
    'charts.title': 'Charts',
    'charts.show': 'Show charts',
    'charts.hide': 'Hide charts',
    'scheduled_reports.label': 'Schedule',
    'scheduled_reports.title': 'Scheduled reports',
    'scheduled_reports.subtitle': 'Automate recurring exports delivered on your schedule.',
    'scheduled_reports.schedule_from_export': 'Schedule recurring export…',
    'scheduled_reports.my_schedules': 'My schedules',
    'scheduled_reports.create': 'New schedule',
    'scheduled_reports.edit': 'Edit schedule',
    'scheduled_reports.name': 'Schedule name',
    'scheduled_reports.name_placeholder': 'e.g. Weekly Unpaid Invoices',
    'scheduled_reports.scope': 'Filters & view',
    'scheduled_reports.scope_current': 'Uses current filters',
    'scheduled_reports.scope_view': 'Saved view: :name',
    'scheduled_reports.detach_view': 'Detach from saved view and save custom filter snapshot',
    'scheduled_reports.format': 'Format',
    'scheduled_reports.columns': 'Columns to include',
    'scheduled_reports.cadence': 'Cadence',
    'scheduled_reports.timezone': 'Timezone',
    'scheduled_reports.channel': 'Delivery channel',
    'scheduled_reports.recipients': 'Recipients',
    'scheduled_reports.self_only_notice': 'Delivered to your account email',
    'scheduled_reports.allowed_domains': 'Allowed domains: :domains',
    'scheduled_reports.run_now': 'Run now',
    'scheduled_reports.run_now_queued': 'Scheduled export queued.',
    'scheduled_reports.pause': 'Pause',
    'scheduled_reports.resume': 'Resume',
    'scheduled_reports.reverify_resume': 'Re-verify & resume',
    'scheduled_reports.delete': 'Delete',
    'scheduled_reports.save': 'Save schedule',
    'scheduled_reports.update': 'Update schedule',
    'scheduled_reports.empty': 'No scheduled reports yet.',
    'scheduled_reports.quota': ':used / :max schedules used',
    'scheduled_reports.status_active': 'Active',
    'scheduled_reports.status_paused_user': 'Paused',
    'scheduled_reports.status_paused_unauthorized': 'Paused — permission changed',
    'scheduled_reports.status_paused_failed': 'Paused — repeated failures',
    'scheduled_reports.paused_unauthorized_hint': 'Access to this table, export, or saved view changed. Re-verify permissions to resume.',
    'scheduled_reports.presets.hourly': 'Hourly',
    'scheduled_reports.presets.daily': 'Daily',
    'scheduled_reports.presets.weekdays': 'Weekdays',
    'scheduled_reports.presets.weekly': 'Weekly',
    'scheduled_reports.presets.monthly': 'Monthly',
    'alerts.label': 'Alerts',
    'alerts.title': 'Threshold alerts',
    'alerts.subtitle': 'Get notified when table metrics cross a threshold or change sharply.',
    'alerts.my_alerts': 'My alerts',
    'alerts.create': 'New alert',
    'alerts.edit': 'Edit alert',
    'alerts.name': 'Alert name',
    'alerts.name_placeholder': 'e.g. High Failed Payouts',
    'alerts.scope': 'Filters & view',
    'alerts.scope_current': 'Uses current filters',
    'alerts.metric': 'Metric',
    'alerts.operator': 'Condition',
    'alerts.threshold': 'Threshold',
    'alerts.test_condition': 'Test condition',
    'alerts.testing': 'Testing…',
    'alerts.test_would_trigger': 'Current value: :value — would trigger immediately',
    'alerts.test_would_not_trigger': 'Current value: :value — below trigger threshold',
    'alerts.test_requires_baseline': 'Current value: :value — baseline required on first scheduled run',
    'alerts.cadence': 'Check cadence',
    'alerts.timezone': 'Timezone',
    'alerts.cooldown_minutes': 'Cooldown (minutes)',
    'alerts.only_on_state_change': 'Only notify when status changes',
    'alerts.notify_on_recovery': 'Notify when condition recovers',
    'alerts.channel': 'Delivery channel',
    'alerts.recipients': 'Recipients',
    'alerts.save': 'Save alert',
    'alerts.update': 'Update alert',
    'alerts.empty': 'No alerts configured yet.',
    'alerts.quota': ':used / :max alerts used',
    'alerts.status_active': 'Active',
    'alerts.status_triggered': 'Triggered',
    'alerts.status_ok': 'OK',
    'alerts.status_paused_user': 'Paused',
    'alerts.status_paused_unauthorized': 'Paused — permission changed',
    'alerts.status_paused_failed': 'Paused — repeated failures',
    'alerts.recent_runs': 'Recent evaluations',
    'alerts.no_runs': 'No evaluations recorded yet.',
    'alerts.operators.gt': 'Greater than (>)',
    'alerts.operators.gte': 'Greater than or equal (>=)',
    'alerts.operators.lt': 'Less than (<)',
    'alerts.operators.lte': 'Less than or equal (<=)',
    'alerts.operators.eq': 'Equals (==)',
    'alerts.operators.neq': 'Not equals (!=)',
    'alerts.operators.delta_gt': 'Increased by more than (+)',
    'alerts.operators.delta_lt': 'Changed by less than (-)',
    'alerts.operators.delta_pct_gt': 'Increased by more than (%)',
    'alerts.operators.delta_pct_lt': 'Dropped by more than (%)',
    'approvals.approval_status': 'Approval Status',
    'approvals.approval_history': 'Approval History',
    'approvals.pending_my_approval': 'Pending My Approval',
    'approvals.pending_any': 'Any pending approval',
    'approvals.overdue': 'SLA overdue',
    'approvals.approved': 'Approved',
    'approvals.rejected': 'Rejected',
    'approvals.cancelled': 'Withdrawn',
    'approvals.submit': 'Submit for Approval',
    'approvals.withdraw': 'Withdraw Submission',
    'approvals.approve': 'Approve',
    'approvals.reject': 'Reject',
    'approvals.return': 'Return to previous stage',
    'approvals.maker_checker_denied': 'You cannot approve or transition a record you created or modified.',
    'approvals.stage_unauthorized': 'You are not authorized to act on the current approval stage.',
    'approvals.already_decided': 'This approval stage was already updated by another user.',
    'approvals.already_submitted': 'This record has already been submitted for approval.',
    'approvals.cannot_withdraw': 'Only pending approval submissions can be withdrawn.',
    'approvals.ineligible': 'This record is not eligible for the requested approval action.',
    'approvals.external_driver_error': 'External approval submission failed.',
    'approvals.invalid_external_url': 'External approval URL must use http or https.',
    'approvals.break_glass_reason_required': 'Break-glass override requires a justification of at least :min characters.',
    'approvals.partial_failure_warning': ':succeeded of :total record(s) processed; :failed skipped.',
    'approvals.partial_failure_error': 'No records were updated (:failed failed).',
    'tree.expand_row': 'Expand child rows',
    'tree.collapse_row': 'Collapse child rows',
    'tree.expand_all': 'Expand all',
    'tree.collapse_all': 'Collapse all',
    'tree.loading_children': 'Loading child rows...',
    'tree.load_more_children': 'Load more children',
    'tree.load_more_remaining': 'Load more (:count remaining)',
    'tree.children_load_error': 'Failed to load child rows.',
    'tree.retry_children': 'Retry',
    'tree.unloaded_children_hint': 'Expand to include unloaded child rows',
    'tree.drag_handle': 'Drag to move row :key',
    'tree.move_to_root': 'Move to root',
    'tree.move_row': 'Move row',
    'tree.move_up': 'Move row up',
    'tree.move_down': 'Move row down',
    'tree.move_to_parent': 'Move under parent',
    'tree.root_dropzone': 'Drop here to move to root level',
    'tree.rollup_tooltip': ':label: :value',
    'tree.rollup_tooltip_with_own': ':label: :value (Own: :own)',
    'tree.truncated_notice': 'Showing the first :count nodes (tree truncated at maximum limit).',
    'tree.child_count': ':count children',
    'gantt.unassigned': 'Unassigned',
    'gantt.capped_notice': 'Showing first :count tasks for this date window. Narrow filters or zoom in to see all items.',
    'gantt.overload_warning': 'Near capacity (:pct%)',
    'gantt.overload_danger': 'Overallocated (:pct%)',
    'gantt.milestone': 'Milestone',
    'gantt.locked_by': 'Locked by :name',
    'gantt.no_tasks': 'No tasks in this date window.',
    'gantt.collapse_lane': 'Collapse :resource lane',
    'gantt.expand_lane': 'Expand :resource lane',
    'gantt.bar_aria_label': ':title, :resource, :start to :end',
    'gantt.announced_moved': 'Moved :title to :start – :end',
    'gantt.announced_resized': 'Resized :title to :start – :end',
    'gantt.announced_reassigned': 'Reassigned :title to :resource',
    'gantt.dismiss_error': 'Dismiss error',
    'formatting.title': 'Conditional formatting',
    'formatting.trigger_label': 'Formatting',
    'formatting.subtitle': 'Highlight rows or cells automatically when conditions match.',
    'formatting.add_rule': 'Add rule',
    'formatting.add_for_column': 'Add formatting rule...',
    'formatting.add_rule_for_column': 'Add formatting rule...',
    'formatting.empty_heading': 'No formatting rules yet',
    'formatting.empty_description': 'Create a rule to highlight matching rows or cells.',
    'formatting.rule_name': 'Rule name',
    'formatting.rule_name_placeholder': 'e.g. Overdue high-value invoices',
    'formatting.enabled': 'Enable rule',
    'formatting.toggle_rule': 'Toggle rule',
    'formatting.scope': 'Apply to',
    'formatting.scope_cell': 'Cell',
    'formatting.scope_row': 'Row',
    'formatting.target_column': 'Target column',
    'formatting.conditions': 'Conditions',
    'formatting.style': 'Style',
    'formatting.tone': 'Semantic tone',
    'formatting.palette': 'Color palette',
    'formatting.color_none': 'None',
    'formatting.emphasis': 'Highlight style',
    'formatting.emphasis_subtle': 'Subtle',
    'formatting.emphasis_tinted': 'Tinted',
    'formatting.emphasis_border_start': 'Accent bar',
    'formatting.font_weight': 'Font weight',
    'formatting.weight_normal': 'Normal',
    'formatting.weight_medium': 'Medium',
    'formatting.weight_semibold': 'Semibold',
    'formatting.weight_bold': 'Bold',
    'formatting.text_decoration': 'Text decoration',
    'formatting.decoration_none': 'None',
    'formatting.decoration_line_through': 'Strikethrough',
    'formatting.decoration_underline': 'Underline',
    'formatting.indicator': 'Indicator',
    'formatting.indicator_none': 'None',
    'formatting.indicator_dot': 'Dot',
    'formatting.indicator_icon': 'Icon',
    'formatting.indicator_badge': 'Badge',
    'formatting.indicator_icon_label': 'Icon',
    'formatting.indicator_badge_label': 'Badge label',
    'formatting.indicator_badge_placeholder': 'e.g. Due soon',
    'formatting.tooltip': 'Tooltip (optional)',
    'formatting.tooltip_placeholder': 'Shown on hover',
    'formatting.value_literal': 'Value',
    'formatting.value_column': 'Column',
    'formatting.value_source_literal': 'Value',
    'formatting.value_source_column': 'Column',
    'formatting.compare_column': 'Compare column',
    'formatting.move_up': 'Move rule up',
    'formatting.move_down': 'Move rule down',
    'formatting.drag_reorder': 'Drag to reorder rule',
    'formatting.duplicate': 'Duplicate rule',
    'formatting.duplicate_rule': 'Duplicate rule',
    'formatting.delete': 'Delete rule',
    'formatting.delete_rule': 'Delete rule',
    'formatting.save': 'Save rules',
    'formatting.saving': 'Saving...',
    'formatting.cancel': 'Cancel',
    'formatting.matches_count': 'Matches :matched of :total rows',
    'formatting.capacity': ':count / :max rules',
    'formatting.rules_capacity': ':count / :max rules',
    'formatting.readonly_locked':
        'This team view is locked. Inspect its formatting rules or duplicate the view to customize your own.',
    'formatting.readonly_preset':
        'Preset views are read-only. Duplicate this view to customize its formatting rules.',
    'formatting.readonly_unauthorized':
        'You do not have permission to edit conditional formatting rules on this table.',
    'formatting.readonly_permission':
        'You do not have permission to edit conditional formatting rules on this table.',
    'formatting.duplicate_to_edit': 'Duplicate View to Edit',
    'formatting.command_label': 'Conditional formatting rules',
    'formatting.column_menu_label': 'Column actions for :column',
    'formatting.style_required_error':
        'Each rule must select at least one visual effect (color, weight, decoration, or indicator).',
    'formatting.operators.equals': 'Equals',
    'formatting.operators.not_equals': 'Does not equal',
    'formatting.operators.gt': 'Greater than',
    'formatting.operators.gte': 'Greater than or equal',
    'formatting.operators.lt': 'Less than',
    'formatting.operators.lte': 'Less than or equal',
    'formatting.operators.between': 'Between',
    'formatting.operators.contains': 'Contains',
    'formatting.operators.not_contains': 'Does not contain',
    'formatting.operators.starts_with': 'Starts with',
    'formatting.operators.ends_with': 'Ends with',
    'formatting.operators.in': 'In',
    'formatting.operators.not_in': 'Not in',
    'formatting.operators.is_null': 'Is null',
    'formatting.operators.is_not_null': 'Is not null',
    'formatting.operators.is_empty': 'Is empty',
    'formatting.operators.is_not_empty': 'Is not empty',
    'formatting.operators.is_true': 'Is true',
    'formatting.operators.is_false': 'Is false',
    'formatting.operators.on': 'On',
    'formatting.operators.before': 'Before',
    'formatting.operators.after': 'After',
    'formatting.operators.within_days': 'Within N days',
    'formatting.operators.in_last_days': 'In last N days',
    'formatting.operators.in_next_days': 'In next N days',
    'formatting.operators.is_today': 'Is today',
    'formatting.operators.is_past': 'Is past',
    'formatting.operators.is_future': 'Is future',
    'dry_run.preview_action': 'Preview impact',
    'dry_run.refresh_preview': 'Refresh preview',
    'dry_run.edit_inputs': 'Edit inputs',
    'dry_run.confirm_count': 'Confirm (:count rows)',
    'dry_run.loading': 'Calculating impact preview...',
    'dry_run.eligible_count': ':count eligible',
    'dry_run.skipped_count': ':count skipped',
    'dry_run.queued_notice': 'Will run in background queue',
    'dry_run.sampled_notice':
        'Evaluated first :evaluated of :total matching rows. Exact eligibility will be enforced during execution.',
    'dry_run.sample_heading': 'Sample affected rows',
    'dry_run.skipped_heading': 'Skipped rows breakdown',
    'dry_run.reasons.unauthorized': 'Not authorized for this action',
    'dry_run.reasons.unselectable': 'Row cannot be selected',
    'dry_run.reasons.cohort_mismatch': 'Does not match selected cohort',
    'dry_run.reasons.ineligible': 'Not eligible for this action',
    'dry_run.errors.dry_run_not_enabled': 'Dry-run preview is not enabled for this action.',
    'dry_run.errors.no_eligible_rows': 'No eligible rows match this action.',
    'dry_run.errors.ineligible_rows_selected':
        'Some selected rows are ineligible. Deselect ineligible rows before continuing.',
    'dry_run.errors.max_records_exceeded': 'Matched rows (:count) exceed maximum allowed (:max).',
    'dry_run.errors.preview_required': 'Please preview the impact before running this action.',
    'dry_run.errors.preview_expired':
        'This impact preview has expired. Please refresh the preview before confirming.',
    'dry_run.errors.preview_stale':
        'Action inputs changed after preview. Please refresh the preview before confirming.',
    'dry_run.errors.preview_blocked':
        'This action cannot be executed while blocking issues are present.',
    'dry_run.errors.invalid_impact_token': 'The impact preview token is invalid.',
    'ai.ask_label': 'Ask AI',
    'ai.ask_placeholder': 'Ask a question to filter, sort, or group this table...',
    'ai.ask_placeholder_columns': 'Ask AI to filter, sort, group, or show/hide columns...',
    'ai.ask_placeholder_layout': 'Ask AI to filter, sort, reorder/pin columns, or change density...',
    'ai.ask_placeholder_charts': 'Ask AI to filter, sort, group, or chart data...',
    'ai.chip_hide': 'Hide',
    'ai.chip_show': 'Show',
    'ai.chip_column_set': 'Column Set',
    'ai.chip_visible_columns': 'Visible Columns',
    'ai.min_visible_column_ambiguity': 'At least one column must remain visible.',
    'ai.chip_layout': 'Layout',
    'ai.chip_reset_layout_value': 'Reset to defaults',
    'ai.chip_order': 'Order',
    'ai.chip_move_first': 'Move first',
    'ai.chip_move_last': 'Move last',
    'ai.chip_pin_left': 'Pin left',
    'ai.chip_pin_right': 'Pin right',
    'ai.chip_unpin': 'Unpin',
    'ai.chip_density': 'Density',
    'ai.chip_wrap': 'Text wrap',
    'ai.wrap_modes.truncate': 'Truncate',
    'ai.wrap_modes.wrap': 'Wrap',
    'ai.wrap_modes.nowrap': 'No wrap',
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
    'ai.undone_notice': 'Reverted last AI query',
    'ai.view_chip_label': 'View',
    'ai.date_window_chip_label': 'Date window',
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
    'ai.pin_rows_top_heading': 'Pin :count of :total rows to top',
    'ai.pin_rows_bottom_heading': 'Pin :count of :total rows to bottom',
    'ai.unpin_rows_heading': 'Unpin :count of :total rows',
    'ai.pin_rows_cap_notice': 'Showing first :limit matches (table maximum: :max)',
    'ai.pin_rows_empty': 'No authorized rows matched this pinning rule.',
    'ai.pin_rows_select_all': 'Select all',
    'ai.pin_rows_deselect_all': 'Deselect all',
    'ai.pin_rows_currently_top': 'Pinned top',
    'ai.pin_rows_currently_bottom': 'Pinned bottom',
    'ai.pin_rows_applied_top': 'Pinned :count rows to top via AI',
    'ai.pin_rows_applied_bottom': 'Pinned :count rows to bottom via AI',
    'ai.pin_rows_unpinned': 'Unpinned :count rows via AI',
    'ai.pin_rows_undone': 'Restored previous pinned rows',
    'ai.pin_rows_command_label': 'Pin or unpin rows with AI',
    'ai.compare_rows_heading': 'Compare :count rows',
    'ai.compare_rows_apply': 'Compare :count rows',
    'ai.compare_rows_apply_combined': 'Apply & Compare (:count)',
    'ai.compare_rows_reopen': 'Re-open comparison',
    'ai.compare_rows_focus_label': 'Focus: :columns',
    'ai.compare_rows_cap_notice': 'Showing top :limit matches (maximum: :max)',
    'ai.compare_rows_min_required': 'Select at least :min rows to compare.',
    'ai.compare_rows_insufficient': 'Found only :found matching row — at least :min rows are required to compare.',
    'ai.compare_rows_insufficient_plural': 'Found only :found matching rows — at least :min rows are required to compare.',
    'ai.compare_rows_insufficient_zero': 'No matching rows found — at least :min rows are required to compare.',
    'ai.compare_rows_insufficient_generic': 'At least 2 matching rows are required to compare.',
    'ai.compare_rows_command_label': 'Compare rows with AI',
    'ai.compare_rows_differences_only': 'Differences only',
    'ai.actions.title': 'AI Actions',
    'ai.actions.query_mode': 'Filter & Query',
    'ai.actions.propose_mode': 'Propose Action',
    'ai.actions.mode_group_label': 'AI Assistant Mode',
    'ai.actions.prompt_placeholder': 'Describe an action to propose (e.g., "Archive completed orders")...',
    'ai.actions.propose_submit': 'Propose Action',
    'ai.actions.proposing': 'Proposing action and resolving affected items...',
    'ai.actions.include_selection': 'Use current selection (:count)',
    'ai.actions.badge': 'AI Proposed — Review Required',
    'ai.actions.row_scope': 'Row Action',
    'ai.actions.bulk_scope': 'Bulk Action',
    'ai.actions.confirm_single': 'Confirm :action (1 row)',
    'ai.actions.confirm_bulk': 'Confirm :action (:count rows)',
    'ai.actions.will_affect': 'Will affect :selected of :eligible eligible',
    'ai.actions.skipped_count': 'Skipped :count',
    'ai.actions.queued_badge': 'Queued',
    'ai.actions.deselected_count': ':count deselected',
    'ai.actions.reset_deselections': 'Reset exclusions',
    'ai.actions.select_page': 'Select page',
    'ai.actions.deselect_page': 'Deselect page',
    'ai.actions.search_affected_placeholder': 'Search affected items...',
    'ai.actions.showing_affected': 'Showing :from–:to of :total affected items',
    'ai.actions.refresh_items': 'Refresh Affected Items',
    'ai.actions.select_target_row': 'Select the exact row to target with this action:',
    'ai.actions.danger_ack': 'I have reviewed the affected items and understand this destructive action cannot be undone automatically.',
    'ai.actions.type_phrase': 'Type ":phrase" to confirm',
    'ai.actions.open_bulk_ai': 'AI Action',
    'ai.actions.ai_filled': 'AI filled',
    'ai.actions.mode_query': 'Query',
    'ai.actions.mode_action': 'Propose action',
    'ai.actions.propose_label': 'Propose action',
    'ai.actions.propose_placeholder': 'Describe the row or bulk action to propose...',
    'ai.actions.proposal_empty': 'Could not determine valid constraints or target records for this action.',
    'ai.actions.datasource_unsupported': 'AI action proposals require an Eloquent-backed table.',
    'ai.actions.skipped_unauthorized': 'Not authorized for this action',
    'ai.actions.skipped_ineligible': 'Not eligible for this action',
    'ai.actions.skipped_not_selectable': 'Row cannot be selected',
    'ai.actions.skipped_cohort_excluded': 'Excluded by cohort match constraint',
    'ai.actions.skipped_row_locked': 'Locked by another editor',
    'ai.actions.skipped_dry_run_skip': 'Skipped by dry-run policy',
    'ai.actions.no_eligible_rows': 'No eligible records matched this action.',
    'ai.actions.max_records_exceeded': 'Eligible records (:count) exceed the maximum allowed (:max).',
    'ai.actions.too_many_row_candidates': 'Matched :count candidate records for a single-row action (maximum :max). Narrow your criteria.',
    'ai.actions.affected_items_capped': 'Evaluation reached the cap of :max matched records; narrow filters to inspect all items.',
    'ai.actions.queued_execution': 'This bulk action will run asynchronously in the background.',
    'ai.actions.multiple_row_candidates': 'Multiple records matched. Select the exact record to run this action on.',
    'ai.actions.missing_required_fields': 'Complete the required action fields before confirming.',
    'ai.actions.danger_ack_required': 'Please confirm that you understand this destructive action before proceeding.',
    'ai.actions.danger_phrase_mismatch': 'Please type ":phrase" exactly to confirm this destructive action.',
    'ai.actions.impact_eligible_count': 'Affected records',
    'ai.actions.impact_skipped_count': 'Skipped records',
    'ai.actions.impact_execution_mode': 'Execution mode',
    'ai.actions.execution_queued': 'Background queue',
    'ai.actions.execution_sync': 'Immediate',
    'ai.actions.locked_row_conflict': 'A target record is currently locked by another editor. Refresh affected items and try again.',
    'ai.actions.errors.ai_action_not_allowed': 'The requested action is not allowed for AI execution on this table.',
    'ai.actions.errors.ai_action_expired': 'This AI action proposal has expired. Refresh affected items to continue.',
    'ai.actions.errors.invalid_ai_action_token': 'Invalid or tampered AI action confirmation token.',
    'ai.actions.errors.ai_action_blocked': 'This AI action cannot be executed because one or more blockers are active.',
    'ai.actions.errors.affected_items_capped': 'Matching rows exceed the maximum preview limit.',
    'ai.actions.errors.ai_proposal_empty': 'Could not resolve any valid action target from your prompt.',
    'ai.actions.errors.preview_stale': 'Input values changed after the preview was computed. Refresh affected items to continue.',
    'ai.actions.errors.row_locked': 'One or more target rows are currently locked by another editor.',
    'ai.formatting.prompt_label': 'Generate formatting rules with AI',
    'ai.formatting.prompt_placeholder': 'Describe how to highlight rows or cells (e.g. "Highlight overdue invoices in red")...',
    'ai.formatting.submit': 'Generate Rules',
    'ai.formatting.cancel': 'Cancel',
    'ai.formatting.merge_mode': 'Merge (add)',
    'ai.formatting.replace_mode': 'Replace existing',
    'ai.formatting.preview_title': 'AI Formatting Preview',
    'ai.formatting.save_rules': 'Save Rules',
    'ai.formatting.save_rule': 'Save Rule',
    'ai.formatting.edit_in_builder': 'Edit in Rule Builder',
    'ai.formatting.discard': 'Discard',
    'ai.formatting.undo': 'Undo',
    'ai.formatting.saved_notice': 'Saved :count AI formatting rules.',
    'ai.formatting.dropped_warning': ':count proposed rules were skipped during validation.',
    'ai.formatting.proposal_empty': 'Could not translate your prompt into valid conditional formatting rules.',
    'ai.formatting.no_formattable_fields': 'No conditionally formattable columns are available for your view.',
    'ai.formatting.locked_view_hint': 'Duplicate this view to author conditional formatting rules with AI.',
    'ai.formatting.loading': 'Generating conditional formatting rules...',
    'ai.formatting.open_builder_prompt': 'Generate rules with AI',
    'ai.mode_query': 'Ask / Filter',
    'ai.mode_formatting': 'Formatting',
    'ai.mode_batch_edits': 'Stage Edits',
    'ai.route.routed_to': 'Routed to :capability',
    'ai.route.alternatives': ':count alternative capability available',
    'ai.route.alternatives_single': ':count alternative capability available',
    'ai.route.alternatives_plural': ':count alternative capabilities available',
    'ai.route.partial_failure': 'Some results are unavailable',
    'ai.route.no_capability': 'Could not match your prompt to an available AI capability.',
    'ai.capability.query': 'Query',
    'ai.capability.conditional_formatting': 'Conditional formatting',
    'ai.capability.action': 'Action',
    'ai.capability.batch_edits': 'Batch edits',
    'ai.capability.formula': 'Formula',
    'ai.capability.saved_view': 'Saved view',
    'ai.capability.quick_create': 'Quick create',
    'ai.capability.summarize': 'Summary',
    'ai.capability.investigate': 'Outlier investigation',
    'ai.capability.approval_triage': 'Approval triage',
    'ai.capability.diagnose': 'Diagnostics',
    'ai.capability.what_if': 'What-if simulation',
    'ai.batch_edit_label': 'Stage batch edits with AI',
    'ai.batch_edit_placeholder': 'Describe the cell updates to stage (e.g., Mark overdue invoices as needs_review)...',
    'ai.batch_edit_safety_note': 'Drafts only — nothing is saved until you click Save changes.',
    'ai.batch_edit_submit': 'Stage edits',
    'ai.batch_edit_loading': 'Staging edits...',
    'ai.batch_edit_limit_selection': 'Limit to :count selected rows',
    'ai.batch_edit_staged_notice': 'Staged :count cell changes in the batch edit bar — review diffs below and click Save changes.',
    'ai.batch_edit_empty_notice': 'No changes staged.',
    'ai.batch_edit_review_diffs': 'Review diffs',
    'ai.batch_edit_hide_diffs': 'Hide diffs',
    'ai.batch_edit_filter_affected': 'Filter to affected rows',
    'ai.batch_edit_discard_ai': 'Discard AI drafts',
    'ai.batch_edit_truncated_notice': 'Capped at :max changes (:total rows matched).',
    'ai.batch_edit_skipped_summary': 'Skipped: :summary',
    'ai.batch_edit_dropped_edits': 'Ignored non-editable columns: :columns',
    'ai.batch_edit_off_page_notice': ':count staged changes are on other pages — open Review diffs to inspect.',
    'ai.batch_edit_revert_cell': 'Revert change to :column',
    'ai.batch_edit_changed_sr': 'Changed from :before to :after',
    'ai.batch_edit_source_ai': 'AI',
    'ai.batch_edit_source_manual': 'Manual',
    'ai.no_editable_columns': 'No editable columns are available for AI batch editing.',
    'ai.batch_edit_target_required': 'Please specify which rows to edit by filtering, searching, or selecting rows first.',
    'ai.mode_formula': 'Add Formula',
    'ai.formula_label': 'AI Formula',
    'ai.formula_placeholder': 'Describe a calculated column, e.g. average price per item in USD...',
    'ai.formula_generate': 'Generate with AI',
    'ai.formula_refine': 'Refine with AI',
    'ai.formula_refine_placeholder': 'Ask AI to adjust this formula (e.g., round to 0 decimals, format as EUR)...',
    'ai.formula_modal_title': 'Review AI Formula Column',
    'ai.formula_explanation': 'AI Explanation',
    'ai.formula_preview': 'Sample Row Preview',
    'ai.formula_preview_empty': 'No rows on the current page to preview.',
    'ai.formula_ready_announcement': 'AI proposed formula ready for review',
    'ai.formula_manually_modified': 'Expression modified manually after AI generation',
    'ai.formula_sql_disabled': 'SQL sorting unavailable for this formula',
    'ai.loading_formula': 'Generating formula...',
    'ai.no_referenceable_columns': 'No columns on this table can be referenced in formulas.',
    'ai.formula_invalid': 'The suggested formula is invalid or references an unavailable column.',
    'ai.saved_view_label': 'AI View',
    'ai.saved_view_save_as_with_ai': 'Save as View with AI',
    'ai.saved_view_title': 'Create or Update Saved View with AI',
    'ai.saved_view_placeholder':
        "e.g., Save as 'Q4 High-Value' in Finance showing only Order #, Customer, and Amount...",
    'ai.saved_view_generate': 'Generate Proposal',
    'ai.saved_view_save': 'Save View',
    'ai.saved_view_update': 'Update View',
    'ai.saved_view_save_copy': 'Save as Personal Copy',
    'ai.saved_view_apply_after': 'Apply view after saving',
    'ai.saved_view_locked_notice':
        '":name" is locked and cannot be modified directly. Save your changes as a personal copy instead.',
    'ai.saved_view_preset_notice':
        '":name" is a preset view and cannot be modified directly. Save your changes as a personal copy instead.',
    'ai.saved_view_not_owner_notice':
        '":name" is owned by another user and cannot be modified directly. Save your changes as a personal copy instead.',
    'ai.saved_view_quota_exceeded':
        'Saved view limit reached (:used / :max). Delete or update an existing view to continue.',
    'ai.saved_view_share_downgraded':
        'Sharing is not enabled for your account; this view will be saved privately.',
    'ai.saved_view_lock_downgraded':
        'Locking views is not permitted for your account.',
    'ai.saved_view_column_changes': 'Column layout changes',
    'ai.saved_view_filter_changes': 'Query & filter changes',
    'ai.saved_view_refine': 'Refine prompt',
    'ai.saved_view_discard': 'Discard',
    'ai.saved_view_saved': 'Saved view ":name".',
    'ai.loading_saved_view': 'Generating saved view proposal...',
    'ai.quick_create_trigger': 'AI Fill',
    'ai.quick_create_mode_label': 'Draft new row',
    'ai.query_mode_label': 'Filter table',
    'ai.quick_create_placeholder': 'Paste an email, Slack message, or PO snippet to pre-fill fields...',
    'ai.quick_create_submit': 'Extract fields',
    'ai.quick_create_loading': 'Extracting fields from snippet...',
    'ai.quick_create_review_notice': 'AI only pre-fills fields — review and click Create to save.',
    'ai.quick_create_merge_fill_empty': 'Fill empty fields only',
    'ai.quick_create_merge_overwrite': 'Overwrite existing values',
    'ai.quick_create_filled_badge': 'AI',
    'ai.quick_create_missing_badge': 'Required',
    'ai.quick_create_undo': 'Undo AI fill',
    'ai.quick_create_missing_summary': ':count required field(s) still needed',
    'ai.quick_create_ready_summary': 'Pre-filled :count field(s) — ready to review and create',
    'ai.quick_create_review_cta': 'Review in Quick-Create',
    'ai.prefill_kind_export': 'Export',
    'ai.prefill_kind_schedule': 'Scheduled Report',
    'ai.prefill_kind_alert': 'Threshold Alert',
    'ai.prefill_review_notice': 'Opens the review modal — nothing is exported or saved until you confirm.',
    'ai.prefill_modal_banner': 'Pre-filled by AI — review before exporting',
    'ai.prefill_modal_banner_dlp_reason': 'Please select or enter an export justification before exporting.',
    'ai.prefill_reset': 'Reset',
    'ai.apply_and_review_export': 'Apply filters & review export…',
    'ai.apply_and_review_schedule': 'Apply filters & review schedule…',
    'ai.apply_and_review_alert': 'Apply filters & review alert…',
    'ai.review_export': 'Review export…',
    'ai.review_schedule': 'Review schedule…',
    'ai.review_alert': 'Review alert…',
    'ai.apply_filters_only': 'Apply filters only',
    'ai.prefill_selected_scope_fallback': 'No rows are currently selected; switched export scope to all filtered rows.',
    'ai.refine_placeholder': 'Refine results (e.g., exclude a category or change sorting)...',
    'ai.thread_turn_single': '1 turn',
    'ai.thread_turns_count': ':count turns',
    'ai.reset_conversation': 'Reset conversation',
    'ai.new_conversation': 'New conversation',
    'ai.step_back_turn': 'Undo to before turn :turn',
    'ai.thread_limit_notice': 'Keeping the last :max turns in context.',
    'ai.conversation_reset_notice': 'Started a new AI conversation.',
    'ai.turn_undone_notice': 'Reverted AI refinement turn.',
    'ai.response_locale_badge': 'Response language: :locale',
    'ai.summary_based_on_rows': 'Based on :count matching rows',
    'ai.import_rationale': 'Rationale',
    'ai.investigate_outliers_label': 'Investigate Outliers',
    'ai.investigate_outliers_title': 'Outlier & Data-Quality Findings',
    'ai.investigate_outliers_loading': 'Scanning column distributions for outliers...',
    'ai.investigate_outliers_privacy_badge': 'Distribution stats only — 0 raw rows sent',
    'ai.investigate_outliers_inspect': 'Inspect in Table',
    'ai.investigate_outliers_active': 'Active',
    'ai.investigate_outliers_inspecting_notice': 'Inspecting: :title',
    'ai.investigate_outliers_clean': 'No significant outliers or data-quality issues detected in the current view.',
    'ai.investigate_outliers_empty_dataset': 'No matching rows to investigate.',
    'ai.investigate_outliers_truncated_notice': 'Based on bounded statistical profile',
    'ai.investigate_outliers_approx_rows': '~:count rows',
    'ai.investigate_outliers_exact_rows': ':count rows',
    'ai.what_if_label': 'What-If',
    'ai.what_if_title': 'AI What-If Simulation',
    'ai.what_if_placeholder': 'Ask a what-if scenario (e.g., 10% discount on Enterprise)...',
    'ai.what_if_readonly_badge': 'Read-only preview — 0 rows modified, 0 raw rows sent',
    'ai.what_if_recalculate': 'Recalculate',
    'ai.what_if_loading': 'Running read-only simulation...',
    'ai.what_if_before': 'Before',
    'ai.what_if_after': 'After',
    'ai.what_if_delta': 'Impact',
    'ai.what_if_overall': 'Overall view',
    'ai.what_if_affected_subset': 'Affected rows',
    'ai.what_if_multi_currency_notice': 'Grouped by currency — totals are never summed across different currencies.',
    'ai.what_if_truncated_warning': 'Preview capped at :cap rows for safety; totals reflect the evaluated subset only.',
    'ai.what_if_other_group': 'Other',
    'ai.what_if_filter_affected': 'Filter to affected rows',
    'ai.what_if_handoff_batch_edit': 'Turn into Staged Edit',
    'ai.what_if_handoff_bulk_action': 'Turn into Bulk Action',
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
    'ai.clarification_group_label': 'Clarify your request',
    'ai.clarification_ready': 'Clarification options available.',
    'ai.impact.loading': 'Counting rows…',
    'ai.impact.matches_same': ':matched of :total rows match',
    'ai.impact.matches_fewer': ':matched rows match · :delta fewer than now',
    'ai.impact.matches_more': ':matched rows match · :delta more than now',
    'ai.impact.redacted': 'Row count hidden: this filter targets a protected column',
    'ai.impact.timeout': 'Row count skipped (query timeout)',
    'ai.impact.unavailable': 'Row count unavailable',
    'ai.impact.truncated': 'Counted the first :rows rows',
    'ai.impact.recount_cta': 'Count all rows',
    'ai.chip_column_widths': 'Column widths',
    'ai.compound.explanation_fallback': 'Prepared compound table changes.',
    'ai.compound.proposal_empty': 'No applicable changes were proposed.',
    'ai.compound.skipped_section_notice': 'Skipped :section (:reason).',
    'ai.compound.section_query': 'Apply filters & sorting',
    'ai.compound.section_formatting': 'Preview formatting rules',
    'ai.compound.section_saved_view': 'Prepare saved view',
    'ai.compound.review_and_save': 'Review & save',
    'ai.compound.apply_selected': 'Apply selected',
    'ai.compound.discard': 'Discard',
    'ai.compound.changes_single': '1 change',
    'ai.compound.changes_plural': ':count changes',
    'ai.transient.preview_label': 'Preview highlights (not saved)',
    'ai.saved_view_formatting.chip_label': 'Conditional formatting',
    'ai.saved_view_formatting.rule_count_singular': '1 rule',
    'ai.saved_view_formatting.rule_count_plural': ':count rules',
    'ai.saved_view_formatting.invalid_subset_warning': 'Some proposed formatting rules could not be applied to this view.',
    'history.title': 'Change History',
    'history.view_history': 'View history',
    'history.empty': 'No change history recorded for this record.',
    'history.changed_redacted': 'Changed (redacted)',
    'history.filter_column_all': 'All columns',
    'history.filter_actor_all': 'All actors',
    'history.filter_event_all': 'All events',
    'history.clear_filters': 'Clear filters',
    'history.compare_with_current': 'Compare with current',
    'history.close_comparison': 'Close comparison',
    'history.snapshot_heading': 'Point-in-time comparison',
    'history.snapshot_state_at': 'State at :time',
    'history.snapshot_current_row': 'Current row',
    'history.snapshot_differences_only': 'Show changed fields only',
    'history.snapshot_restore_selected': 'Restore selected fields',
    'history.snapshot_restore_all_changed':
        'All changed revertible fields will be restored to this revision.',
    'history.snapshot_no_differences': 'No differences found between this revision and the comparison target.',
    'history.revert_field': 'Revert',
    'history.restore_snapshot': 'Restore snapshot',
    'history.confirm_revert_title': 'Confirm field revert',
    'history.confirm_restore_title': 'Confirm snapshot restore',
    'history.reason_label': 'Reason',
    'history.reason_required': 'A reason of at least :min characters is required.',
    'history.ticket_label': 'Ticket ID (optional)',
    'history.approval_required_notice': 'Requires approval',
    'history.reverted_success': 'Change reverted successfully.',
    'history.restored_success': 'Restored row fields from selected revision.',
    'history.revert_queued_approval': 'Revert submitted for approval.',
    'history.snapshot_truncated_warning': 'Snapshot reconstruction was truncated after :max newer revisions; snapshot restore is disabled for this revision.',
    'history.load_more': 'Load older changes',
    'history.loading': 'Loading change history...',
    'history.loading_snapshot': 'Reconstructing point-in-time snapshot...',
    'history.reverted_from': 'Reverted from #:id',
    'history.events.created': 'Created',
    'history.events.inline_edit': 'Inline edit',
    'history.events.batch_edit': 'Batch edit',
    'history.events.action': 'Action',
    'history.events.bulk_action': 'Bulk action',
    'history.events.approval': 'Approval',
    'history.events.revert_field': 'Field revert',
    'history.events.restore_snapshot': 'Snapshot restore',
    'history.events.eloquent_created': 'Model created',
    'history.events.eloquent_updated': 'Model updated',
    'history.events.eloquent_restored': 'Model restored',
    'history.events.external': 'External',
    'frozen_snapshots.label': 'Period Close / Archives',
    'frozen_snapshots.archives_tab': 'Archives',
    'frozen_snapshots.filter_status': 'Filter by status',
    'frozen_snapshots.freeze_period': 'Freeze Period',
    'frozen_snapshots.period_label': 'Period label',
    'frozen_snapshots.period_label_placeholder': 'e.g. Q3 2026 Month-End Close',
    'frozen_snapshots.period_label_required': 'Please enter a period label.',
    'frozen_snapshots.description': 'Description',
    'frozen_snapshots.description_placeholder': 'Optional notes about scope, reconciliation, or close context...',
    'frozen_snapshots.retention_days': 'Retention lock (days)',
    'frozen_snapshots.open_archive': 'Open Archive',
    'frozen_snapshots.exit_archive': 'Exit Archive',
    'frozen_snapshots.read_only_notice': 'Read-only archive view — live edits and actions are disabled.',
    'frozen_snapshots.sign_off': 'Sign Off',
    'frozen_snapshots.sign_off_role': 'Sign-off role',
    'frozen_snapshots.attestation_note': 'Attestation note',
    'frozen_snapshots.attestation_note_placeholder': 'Reconciliation reference or sign-off notes...',
    'frozen_snapshots.attestation_note_required': 'Please provide an attestation note.',
    'frozen_snapshots.maker_checker_notice': 'Four-eyes policy active: the snapshot creator cannot sign it off.',
    'frozen_snapshots.compare_live': 'Compare with Live',
    'frozen_snapshots.export_frozen': 'Export Frozen',
    'frozen_snapshots.delete': 'Delete',
    'frozen_snapshots.empty': 'No frozen period-close snapshots yet.',
    'frozen_snapshots.capture_queued': 'Capturing frozen snapshot in background...',
    'frozen_snapshots.capture_in_progress': 'Capturing frozen dataset...',
    'frozen_snapshots.capture_completed': 'Frozen snapshot captured and sealed.',
    'frozen_snapshots.capture_failed': 'Frozen snapshot capture failed.',
    'frozen_snapshots.active_scope_preview': 'Active query scope',
    'frozen_snapshots.pending_sign_off': 'Pending Sign-Off (:count/:required)',
    'frozen_snapshots.signed_off_by': 'Signed off by :name',
    'frozen_snapshots.integrity.verified': 'Verified',
    'frozen_snapshots.integrity.tampered': 'Tamper Warning — Integrity Check Failed',
    'frozen_snapshots.integrity.unverifiable': 'Unverifiable',
    'frozen_snapshots.status.pending': 'Pending',
    'frozen_snapshots.status.capturing': 'Capturing',
    'frozen_snapshots.status.ready': 'Ready',
    'frozen_snapshots.status.partially_signed': 'Partially Signed',
    'frozen_snapshots.status.signed_off': 'Signed Off',
    'frozen_snapshots.status.failed': 'Failed',
    'frozen_snapshots.locked_until': 'Locked until :date',
    'frozen_snapshots.permanently_locked': 'Permanently Locked',
    'frozen_snapshots.delete_locked_tooltip': 'Cannot delete while retention lock is active.',
    'frozen_snapshots.diff_title': 'Compare Frozen Snapshot with Live Data',
    'frozen_snapshots.diff_summary_deltas': 'Summary Deltas',
    'frozen_snapshots.diff_added': 'Added',
    'frozen_snapshots.diff_removed': 'Removed',
    'frozen_snapshots.diff_modified': 'Modified',
    'frozen_snapshots.diff_unchanged': 'Unchanged',
    'frozen_snapshots.diff_all': 'All',
    'frozen_snapshots.diff_no_changes': 'No differences detected between this frozen snapshot and live data.',
    'frozen_snapshots.diff_frozen_value': 'Frozen',
    'frozen_snapshots.diff_live_value': 'Live',
    'break_glass.title': 'Reveal Sensitive Value',
    'break_glass.trigger': 'Reveal',
    'break_glass.warning_banner': 'Access to this sensitive value is logged with your identity, timestamp, and stated justification.',
    'break_glass.ttl_notice': 'Value will automatically re-mask after :seconds seconds.',
    'break_glass.reason_code_label': 'Reason',
    'break_glass.reason_code_placeholder': 'Select a reason...',
    'break_glass.reason_note_label': 'Justification details',
    'break_glass.reason_note_placeholder': 'Explain why you need to view this sensitive value...',
    'break_glass.reason_min_hint': 'Minimum :min characters',
    'break_glass.submit': 'Reveal for :seconds s',
    'break_glass.submitting': 'Revealing...',
    'break_glass.cancel': 'Cancel',
    'break_glass.hide_action': 'Hide',
    'break_glass.remask_all': 'Hide all revealed',
    'break_glass.copy_action': 'Copy',
    'break_glass.copied_notice': 'Copied',
    'break_glass.countdown': ':seconds s',
    'break_glass.quota_remaining': ':remaining of :limit reveals remaining',
    'break_glass.step_up_notice': 'Recent authentication is required before revealing sensitive data.',
    'break_glass.step_up_cta': 'Re-authenticate',
    'break_glass.step_up_retry': 'I have re-authenticated — Retry',
    'break_glass.audit_notice': 'Access to :column is audited. The value will automatically re-mask after :seconds seconds.',
    'comments.title': 'Comments',
    'comments.cell_title': 'Comments on :column',
    'comments.add_comment': 'Add a comment...',
    'comments.add_reply': 'Write a reply...',
    'comments.post': 'Comment',
    'comments.reply': 'Reply',
    'comments.edit': 'Edit',
    'comments.save': 'Save',
    'comments.cancel': 'Cancel',
    'comments.delete': 'Delete',
    'comments.delete_confirm': 'Delete this comment?',
    'comments.resolve': 'Resolve',
    'comments.reopen': 'Reopen',
    'comments.resolved_badge': 'Resolved',
    'comments.resolved_by': 'Resolved by :name',
    'comments.edited': 'Edited',
    'comments.filter_all': 'All',
    'comments.filter_unresolved': 'Unresolved',
    'comments.filter_resolved': 'Resolved',
    'comments.filter_has_unresolved': 'Has unresolved comments',
    'comments.filter_has_resolved': 'Resolved comments only',
    'comments.filter_has_any': 'Has comments',
    'comments.filter_has_none': 'No comments',
    'comments.filter_mentioned_me': 'Mentioned me',
    'comments.filter_unread': 'Unread comments',
    'comments.empty': 'No comments yet.',
    'comments.view_all_row': 'View all row comments',
    'comments.context_row': 'Comments',
    'comments.context_cell': 'Comment on :column',
    'comments.invalid_mention': 'One or more mentioned users are invalid or unavailable.',
    'comments.cell_not_allowed': 'Comments are not allowed on this column.',
    'comments.edit_window_expired': 'The edit window for this comment has expired.',
    'comments.max_depth_exceeded': 'Replies can only be added to top-level comments.',
    'comments.limit_exceeded': 'Comment limit reached for this record.',
    'comments.aria_row_badge': ':count comment(s) on row (:unresolved unresolved)',
    'comments.aria_cell_badge': ':count comment(s) on :column (:unresolved unresolved)',
    'comments.scope_all': 'All on row',
    'comments.scope_row': 'Row notes',
    'comments.load_more': 'Load more',
    'comments.only_root_resolvable': 'Only top-level comments can be resolved.',
    'comments.loading': 'Loading comments...',
    'comments.cell_badge': 'Cell: :column',
    'comments.mentions_suggestions': 'Mention suggestions',
    'comments.mentions_count': ':count suggestion(s) available',
    'comments.mentions_none': 'No matching users',
    'comments.status_posted': 'Comment posted.',
    'comments.status_updated': 'Comment updated.',
    'comments.status_deleted': 'Comment deleted.',
    'comments.status_resolved': 'Thread marked as resolved.',
    'comments.status_reopened': 'Thread reopened.',
    'attachments.preview_title': 'Attachments',
    'attachments.open_gallery': 'Open attachments (:count)',
    'attachments.upload': 'Upload files',
    'attachments.upload_short': 'Add file',
    'attachments.uploading': 'Uploading...',
    'attachments.drop_hint': 'Drop files to upload',
    'attachments.download': 'Download',
    'attachments.open_in_new_tab': 'Open in new tab',
    'attachments.delete': 'Delete',
    'attachments.confirm_delete': 'Confirm delete',
    'attachments.cancel_delete': 'Cancel',
    'attachments.deleting': 'Deleting...',
    'attachments.close': 'Close',
    'attachments.previous_file': 'Previous attachment',
    'attachments.next_file': 'Next attachment',
    'attachments.empty': 'No attachments',
    'attachments.no_preview': 'Preview is not available for this file type.',
    'attachments.loading': 'Loading attachments...',
    'attachments.loading_text': 'Loading text preview...',
    'attachments.text_preview_error': 'Could not load text preview.',
    'attachments.quarantined': 'This file was quarantined by security scanning and cannot be previewed or downloaded.',
    'attachments.scan_pending': 'Security scan is pending. Preview and download will unlock once completed.',
    'attachments.scan_failed': 'Security scan could not complete for this file.',
    'attachments.row_locked': 'This row is currently locked by :name.',
    'attachments.limit_exceeded': 'You can attach at most :max file(s) to this field.',
    'attachments.size_exceeded': '":name" exceeds the maximum allowed size of :max.',
    'attachments.mime_rejected': '":name" is not an accepted file type.',
    'attachments.upload_failed': 'Failed to upload attachment.',
    'attachments.delete_failed': 'Failed to delete attachment.',
    'attachments.file_count': ':count file(s)',
    'comparison.trigger_label': 'Compare',
    'comparison.versus_prefix': 'vs.',
    'comparison.prior_label': 'Prior',
    'comparison.modes.off': 'No comparison',
    'comparison.modes.previous_period': 'Previous period',
    'comparison.modes.mom': 'Previous month (MoM)',
    'comparison.modes.qoq': 'Previous quarter (QoQ)',
    'comparison.modes.yoy': 'Same period last year (YoY)',
    'comparison.modes.custom': 'Custom range',
    'comparison.short_modes.previous_period': 'Prev',
    'comparison.short_modes.mom': 'MoM',
    'comparison.short_modes.qoq': 'QoQ',
    'comparison.short_modes.yoy': 'YoY',
    'comparison.short_modes.custom': 'Custom',
    'comparison.status_na': 'N/A',
    'comparison.status_new': 'New',
    'comparison.status_currency_mismatch': 'Mixed FX',
    'comparison.hint_select_date_range': 'Select a start and end date to enable period comparison.',
    'comparison.custom_start': 'Compare start',
    'comparison.custom_end': 'Compare end',
    'comparison.apply': 'Apply',
    'comparison.clear': 'Turn off comparison',
    'comparison.sr_sparkline': ':buckets-period trend: :trend from :first to :last (min :min, max :max)',
    'comparison.aria_announcement': 'Comparing :current against :compare.',
    'comparison.sentiment_positive': 'favorable',
    'comparison.sentiment_negative': 'unfavorable',
    'comparison.sentiment_neutral': 'neutral',
    'merge.title': 'Merge Records',
    'merge.selected_count': ':count records selected',
    'merge.show_differences': 'Show differences only',
    'merge.no_differences': 'No differing fields among selected records.',
    'merge.field_column': 'Field',
    'merge.select_master': 'Surviving (Master) Record',
    'merge.master_badge': 'Master',
    'merge.recommended_badge': 'Recommended',
    'merge.selected_badge': 'Selected',
    'merge.surviving_result': 'Surviving Value',
    'merge.custom_value_option': 'Custom value',
    'merge.custom_value_placeholder': 'Enter custom value...',
    'merge.use_strategy_option': 'Use strategy',
    'merge.empty_value': '—',
    'merge.locked_by': 'Row :record is currently locked by :name until :expires.',
    'merge.locked_badge': 'Locked by :name',
    'merge.strategy_pick': 'Pick',
    'merge.strategy_concat_unique': 'Combine',
    'merge.strategy_max': 'Max',
    'merge.strategy_min': 'Min',
    'merge.strategy_custom': 'Custom',
    'merge.impact_heading': 'Merge Impact Preview',
    'merge.impact_summary': ':relations will move to :master. :disposition',
    'merge.reparent_none': 'No related child records will be moved.',
    'merge.overlap_deduplicated': ':count duplicate(s) deduplicated',
    'merge.disposition_soft_delete': ':count duplicate record(s) will be soft-deleted.',
    'merge.disposition_archive': ':count duplicate record(s) will be archived.',
    'merge.disposition_delete': ':count duplicate record(s) will be permanently deleted.',
    'merge.disposition_custom': ':count duplicate record(s) will be processed by custom merge handler.',
    'merge.danger_confirm_label': 'Type :phrase to confirm',
    'merge.approval_required_notice': 'This merge requires approval before changes are applied.',
    'merge.approval_chain_meta': 'Approval chain: :chain (:stages stage(s))',
    'merge.approval_note_label': 'Approval Note (optional)',
    'merge.approval_note_placeholder': 'Add context for the approver...',
    'merge.submit_commit': 'Merge Records',
    'merge.submit_for_approval': 'Submit Merge for Approval',
    'merge.refresh_preview': 'Refresh Preview',
    'merge.loading_preview': 'Calculating merge preview...',
    'merge.preview_updated': 'Merge preview updated. :summary',
    'merge.committing': 'Merging records...',
    'merge.errors.select_explicit_rows': 'Select specific records to merge.',
    'merge.errors.row_locked': 'Cannot merge because one or more selected records are currently being edited by another user.',
    'merge.errors.version_conflict': 'One or more selected records changed since preview was generated. Refresh the preview and review before merging.',
    'merge.errors.token_expired': 'Your merge preview expired. Refresh the preview to continue.',
    'merge.errors.plan_mismatch': 'The merge plan no longer matches your last preview. Refresh the preview to continue.',
    'merge.errors.record_missing': 'One or more selected records no longer exist or were already merged.',
    'merge.errors.blocked': 'This merge is blocked by one or more conflict checks.',
    'merge.errors.confirm_phrase_mismatch': 'Please enter the exact confirmation phrase to proceed.',
    'merge.errors.preview_failed': 'Failed to load merge preview.',
    'merge.errors.commit_failed': 'Failed to commit merge.',
    'grouping.add_level': 'Add group level',
    'grouping.remove_level': 'Remove group level',
    'grouping.move_up': 'Move group level up',
    'grouping.move_down': 'Move group level down',
    'grouping.max_levels': 'Maximum of :max grouping levels',
    'grouping.unassigned': 'Unassigned',
    'grouping.truncated_notice': 'Showing first :count groups. Narrow filters to view all groups.',
    'pivot.label': 'Pivot',
    'pivot.rows': 'Rows',
    'pivot.columns': 'Columns',
    'pivot.measures': 'Measures',
    'pivot.calculation': 'Display as',
    'pivot.calc.value': 'Value',
    'pivot.calc.pct_row': '% of row',
    'pivot.calc.pct_col': '% of column',
    'pivot.calc.pct_grand_total': '% of grand total',
    'pivot.row_total': 'Total',
    'pivot.col_total': 'Total',
    'pivot.grand_total': 'Grand total',
    'pivot.all_rows': 'All rows',
    'pivot.truncated_rows': 'Pivot rows truncated to the configured maximum. Narrow filters to view all rows.',
    'pivot.truncated_columns': 'Pivot columns truncated to the configured maximum. Narrow filters to view all columns.',
    'pivot.truncated_cells': 'Pivot cells truncated to the configured maximum. Narrow filters to view all values.',
    'pivot.unsupported_datasource': 'Pivot view is not supported by this data source.',
    'pivot.drill_through_hint': 'Click to view matching records in table view',
    'pivot.empty': 'No data matches the current pivot configuration.',
    'charts.cross_filter_clear': 'Clear filter',
    'charts.cross_filter_active': 'Filtered by :value',
    'charts.cross_filter_toggle': 'Filter by :label (:value)',
    'fx.label': 'Currency',
    'fx.native': 'Native',
    'fx.rate_info': 'Exchange rates',
    'fx.rate_line': '1 :from = :rate :to',
    'fx.source': 'Source: :source',
    'fx.as_of': 'As of :time',
    'fx.stale_warning': 'Using cached FX rates',
    'fx.unconvertible': 'Exchange rate unavailable',
    'fx.unconvertible_count': ':count value(s) could not be converted to :currency',
    'fx.missing_rates': 'Missing rates: :pairs',
    'fx.native_value': 'Native: :value',
    'fx.switch_to_native': 'Switch to Native',
    'errors.fx_rate_unavailable': 'Exchange rate unavailable for :pairs.',
    'errors.unsupported_datasource_operation': 'This operation is not supported by the current data source.',
    'exports.pdf.options': 'PDF options',
    'exports.pdf.paper': 'Paper size',
    'exports.pdf.orientation': 'Orientation',
    'exports.pdf.orientation_auto': 'Auto',
    'exports.pdf.orientation_portrait': 'Portrait',
    'exports.pdf.orientation_landscape': 'Landscape',
    'exports.pdf.max_rows_exceeded': 'PDF export rows (:count) exceed maximum allowed for PDF (:max).',
    'exports.pdf.empty_rows': 'No records match the current filters.',
    'feeds.tab_label': 'Live Data Feeds',
    'feeds.download_tab_label': 'Download Export',
    'feeds.create': 'Create feed',
    'feeds.name': 'Feed name',
    'feeds.name_placeholder': 'e.g. Q4 Delivery Schedule',
    'feeds.format': 'Format',
    'feeds.ttl_days': 'Expires after (days)',
    'feeds.columns': 'Columns',
    'feeds.empty': 'No live data feeds yet.',
    'feeds.one_time_url_notice': 'Copy this feed URL now — it will not be shown again.',
    'feeds.copy_url': 'Copy URL',
    'feeds.copy_webcal': 'Copy webcal://',
    'feeds.copied': 'Feed URL copied.',
    'feeds.revoke': 'Revoke',
    'feeds.revoked': 'Feed revoked.',
    'feeds.status_active': 'Active',
    'feeds.status_expired': 'Expired',
    'feeds.status_revoked': 'Revoked',
    'feeds.access_count': ':count reads',
    'feeds.expires_at': 'Expires :date',
    'feeds.ics_unavailable': 'Calendar (.ics) feeds require a calendar or Gantt date configuration.',
    'feeds.url_label': 'Feed URL',
    'feeds.loading': 'Loading live data feeds...',
    'feeds.confirm_revoke': 'Confirm revoke',
    'portal.loading': 'Loading portal...',
    'portal.otp_title': 'Verify your identity',
    'portal.otp_description': 'Enter the 6-digit verification code sent to :email.',
    'portal.otp_send': 'Send verification code',
    'portal.otp_resend': 'Resend code',
    'portal.otp_resend_in': 'Resend in :seconds s',
    'portal.otp_code_label': 'Verification code',
    'portal.otp_verify': 'Verify & continue',
    'portal.otp_verifying': 'Verifying...',
    'portal.otp_invalid': 'Invalid or expired verification code.',
    'portal.otp_locked': 'Too many failed attempts. Please request a new code.',
    'portal.otp_cooldown': 'Please wait before requesting another code.',
    'portal.sign_out': 'Sign out',
    'portal.expires_at': 'Access expires :date',
    'portal.session_expired_title': 'Session expired',
    'portal.session_expired_description': 'Your portal session has expired. Verify again to continue.',
    'portal.revoked_title': 'Access revoked',
    'portal.revoked_description': 'This portal link has been revoked and is no longer available.',
    'portal.expired_title': 'Link expired',
    'portal.expired_description': 'This portal link has expired.',
    'portal.not_found_title': 'Portal not found',
    'portal.not_found_description': 'This portal link is invalid or no longer available.',
    'portal.region_label': 'Partner portal',
    'portal.otp_sent_announcement': 'Verification code sent to :email.',
    'portal.signed_out_title': 'Signed out',
    'portal.signed_out_description': 'You have signed out of this portal. Verify again to continue.',
    'portal.verify_again': 'Verify again',
    'automations.empty_targets': 'No delivery targets are configured for this channel.',
    'spreadsheet.staged_summary': 'Staged :staged edit(s)',
    'spreadsheet.staged_with_skipped': 'Staged :staged edit(s) (:skipped skipped)',
    'spreadsheet.batch_limit_exceeded': 'Operation requires :requested edits, exceeding the batch limit of :max.',
    'spreadsheet.large_paste_confirm': 'Stage :count edits across :rows rows?',
    'spreadsheet.find_placeholder': 'Find in loaded rows...',
    'spreadsheet.replace_placeholder': 'Replace with...',
    'spreadsheet.find_scope_loaded': 'Searching :count loaded rows',
    'spreadsheet.find_scope_selection': 'Selection',
    'spreadsheet.find_scope_all': 'All columns',
    'spreadsheet.find_count': ':current of :total',
    'spreadsheet.replace_current': 'Replace',
    'spreadsheet.replace_all': 'Replace all',
    'spreadsheet.invalid_regex': 'Unsupported or unsafe regex pattern.',
    'hygiene.title': 'Data Hygiene & Duplicates',
    'hygiene.tab_issues': 'Hygiene Issues',
    'hygiene.tab_duplicates': 'Duplicate Candidates',
    'hygiene.scan_now': 'Scan now',
    'hygiene.scanning': 'Scanning...',
    'hygiene.empty': 'No hygiene issues or duplicate candidates found.',
    'hygiene.review_and_merge': 'Review & Merge',
    'hygiene.dismiss_duplicate': 'Not a duplicate',
    'hygiene.restore_duplicate': 'Restore',
    'hygiene.preset_issues': 'Only hygiene issues',
    'hygiene.preset_duplicates': 'Duplicate candidates',
    'hygiene.truncated_notice': 'Scanned first :scanned rows. Schedule tabula:scan-hygiene for full coverage.',
    'hygiene.cluster_single': ':count cluster',
    'hygiene.cluster_plural': ':count clusters',
    'hygiene.cluster_dismissed': 'Marked :cluster as not a duplicate.',
    'hygiene.cluster_restored': 'Restored duplicate cluster :cluster.',
    'hygiene.cluster_dismissed_generic': 'Marked duplicate cluster as not a duplicate.',
    'hygiene.cluster_restored_generic': 'Restored duplicate cluster.',
    'hygiene.clusters_filter_single': 'Showing 1 duplicate cluster.',
    'hygiene.clusters_filter_plural': 'Showing :count duplicate clusters.',
    'hygiene.show_dismissed': 'Show dismissed',
    'hygiene.match_score': ':score match',
    'hygiene.records_count': ':count records',
    'hygiene.dismissed': 'Dismissed',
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
    const rawCurrency = typeof currency === 'string' ? currency.trim().toUpperCase() : ''
    const normalizedCurrency = rawCurrency !== '' ? rawCurrency : 'USD'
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
    const formatFallbackMoney = (): string =>
        `${normalizedCurrency} ${formatNumber(majorAmount, { locale, timezone, decimals: exponent })}`

    if (!/^[A-Z]{3}$/.test(normalizedCurrency)) {
        return formatFallbackMoney()
    }

    const fastKey = `${locale}|c|${normalizedCurrency}|${exponent}`

    try {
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
    } catch {
        return formatFallbackMoney()
    }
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

export function translateWithFallback(
    schema: TableSchema | null | undefined,
    pluginTranslator: TabulaTranslator | undefined,
    key: string,
    fallback: string,
    params?: Record<string, string | number>,
): string {
    const resolved = translate(schema, pluginTranslator, key, params)
    if (resolved !== key) {
        return resolved
    }
    return interpolateParams(fallback, params)
}

const HTTP_403_PLACEHOLDER_MESSAGES = new Set([
    'forbidden',
    'unauthorized',
    'http 403',
])

function isMeaningfulHttpErrorMessage(value: unknown, status: number | null): value is string {
    if (typeof value !== 'string') {
        return false
    }
    const trimmed = value.trim()
    if (trimmed === '' || trimmed.startsWith('<')) {
        return false
    }
    if (status === 403 && HTTP_403_PLACEHOLDER_MESSAGES.has(trimmed.toLowerCase())) {
        return false
    }
    return true
}

/**
 * Resolves a user-facing HTTP or runtime error message without falling back to
 * generic errors or raw status placeholders (such as "Forbidden") on HTTP 403.
 */
export function resolveHttpErrorMessage(
    err: unknown,
    schema?: Partial<TableSchema> | null,
    pluginTranslator?: TabulaTranslator,
    fallbackKey = 'errors.generic',
): string {
    const errRecord =
        typeof err === 'object' && err !== null ? (err as Record<string, unknown>) : null
    const status = typeof errRecord?.['status'] === 'number' ? errRecord['status'] : null

    const rawPayload =
        (typeof errRecord?.['payload'] === 'object' && errRecord['payload'] !== null
            ? (errRecord['payload'] as Record<string, unknown>)
            : null) ??
        (typeof errRecord?.['data'] === 'object' && errRecord['data'] !== null
            ? (errRecord['data'] as Record<string, unknown>)
            : null)

    const candidates: unknown[] = [
        rawPayload?.['message'],
        rawPayload?.['error'],
        errRecord?.['message'],
        typeof err === 'string' ? err : null,
    ]

    for (const candidate of candidates) {
        if (isMeaningfulHttpErrorMessage(candidate, status)) {
            return candidate.trim()
        }
    }

    const key = status === 403 ? 'errors.unauthorized' : fallbackKey
    return translate((schema ?? null) as TableSchema | null, pluginTranslator, key)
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

    const itemCurrency =
        typeof item.currency === 'string' && item.currency.trim() !== ''
            ? item.currency.trim()
            : null

    if (
        item.key !== 'count' &&
        (itemCurrency !== null ||
            componentName === 'tabula:money' ||
            componentName === 'tabula:editable-money') &&
        (typeof val === 'number' || typeof val === 'string')
    ) {
        const currency =
            itemCurrency ??
            (typeof componentProps['currency'] === 'string' ? componentProps['currency'] : 'USD')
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
