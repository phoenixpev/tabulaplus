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
    'errors.export_quota_exceeded': 'Export quota exceeded. Please try again later.',
    'errors.export_quota_unavailable': 'Export quota service is temporarily unavailable.',
    'errors.export_approval_required': 'Approval is required before exporting this data.',
    'errors.export_self_approval_forbidden': 'You cannot approve your own export request.',
    'errors.export_approval_already_resolved': 'This export approval request has already been resolved.',
    'errors.export_governance_forbidden': 'You are not authorized to run this export under the configured governance policy.',
    'errors.tree_cycle_detected': 'Cannot move a row inside itself or one of its descendants.',
    'errors.tree_max_depth_exceeded': 'Maximum tree depth reached.',
    'errors.tree_invalid_target': 'The selected target cannot accept child rows.',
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
    'exports.xlsx_layout': 'XLSX layout',
    'exports.layouts.delimited': 'Delimited cell (single column)',
    'exports.layouts.slots': 'Multi-slot dropdown columns',
    'exports.layouts.child_sheet': 'Linked child sheet (Rel_*)',
    'exports.layouts.matrix': 'Toggle matrix sheet (Matrix_*)',
    'exports.scope_filtered': 'All matching rows',
    'exports.scope_selected': 'Selected rows',
    'exports.scope_page': 'Current page',
    'exports.columns': 'Columns to export',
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
