<?php

declare(strict_types=1);

namespace Tabula\History;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Approvals\ApprovalManager;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Components\Cells\BadgeCell;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Events\TableSensitiveValueRevealed;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\History\DTO\FieldChange;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Enforces read-time column visibility filtering, two-stage sensitive redaction, IP/UA privacy, and cell display formatting.
 */
final class ChangeHistorySerializer
{
    /**
     * Build the schema.change_history block (or null if disabled or viewer unauthorized).
     *
     * @return array<string, mixed>|null
     */
    public function buildSchemaPayload(
        AbstractTable $table,
        TableConfig $config,
        TableBuilder $builder,
        Request $request,
    ): ?array {
        $history = $config->getChangeHistoryConfig();

        if ($history === null) {
            return null;
        }

        if (! PolicyResolver::authorizeChangeHistoryView($history, $table, $config, $request)) {
            return null;
        }

        $canRevert = PolicyResolver::authorizeChangeHistoryRevert($history, $table, $config, $request);
        $trackedColumns = $this->resolveVisibleTrackedColumns($builder, $history, $request);
        $trackedSchema = [];

        foreach ($trackedColumns as $field => $column) {
            $sensitive = $this->isFieldSensitive($field, $column, $history);
            $revertible = $canRevert
                && $column !== null
                && $this->isColumnStructurallyRevertible($column, $config, $history, $request)
                && ($history->getRevertWriter() !== null
                    || ($this->findEditableInteraction($column)?->isAuthorizedForSchema($request) ?? true));

            $trackedSchema[] = [
                'key' => $field,
                'label' => $column?->getLabel() ?? Str::headline($field),
                'revertible' => $revertible,
                'redacted' => $sensitive,
            ];
        }

        return [
            'enabled' => true,
            'per_page' => $history->getPerPage(),
            'drawer_width' => $history->getDrawerWidth(),
            'point_in_time_diff' => $history->allowsPointInTimeDiff(),
            'show_ip' => $history->shouldShowIp($request),
            'show_user_agent' => $history->shouldShowUserAgent($request),
            'show_in_row_actions_menu' => $history->shouldShowInRowActionsMenu(),
            'show_in_context_menu' => $history->shouldShowInContextMenu(),
            'can_revert_field' => $canRevert && $history->allowsFieldRevert(),
            'can_restore_version' => $canRevert && $history->allowsVersionRestore(),
            'require_revert_reason' => $history->isRevertReasonRequired(),
            'revert_reason_min_length' => $history->getRevertReasonMinLength(),
            'revert_uses_approval' => $history->getRevertApprovalChain() !== null,
            'tracked_columns' => $trackedSchema,
        ];
    }

    /**
     * Resolve all viewer-visible tracked columns/attributes keyed by field key.
     *
     * @return array<string, ?Column<mixed>>
     */
    public function resolveVisibleTrackedColumns(
        TableBuilder $builder,
        ChangeHistoryConfig $history,
        Request $request,
    ): array {
        $only = $history->getOnlyColumns();
        $excluded = $this->excludedAttributes($history);
        $visible = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            if ($column instanceof ComputedColumn || $column->isRelationAggregate()) {
                continue;
            }

            $key = $column->getKey();

            if (in_array($key, $excluded, true)) {
                continue;
            }

            if ($only !== null && ! in_array($key, $only, true)) {
                continue;
            }

            $visible[$key] = $column;
        }

        foreach ($history->getIncludedUnmappedAttributes() as $attribute) {
            if (in_array($attribute, $excluded, true)) {
                continue;
            }

            if ($only !== null && ! in_array($attribute, $only, true)) {
                continue;
            }

            if (! array_key_exists($attribute, $visible)) {
                $visible[$attribute] = null;
            }
        }

        return $visible;
    }

    /**
     * Filter and serialize a timeline entry for the given viewer request.
     * Returns null when hideEmptyEntriesAfterFiltering is true and all visible changes were stripped.
     *
     * @return array<string, mixed>|null
     */
    public function serializeEntry(
        ChangeHistoryEntry $entry,
        AbstractTable $table,
        TableConfig $config,
        ChangeHistoryConfig $history,
        TableBuilder $builder,
        mixed $row,
        string $encodedRowKey,
        Request $request,
    ): ?array {
        $visibleColumns = $this->resolveVisibleTrackedColumns($builder, $history, $request);
        $canRevertRow = PolicyResolver::authorizeChangeHistoryRevert($history, $table, $config, $request, $row);
        $serializedChanges = [];
        $revealedColumns = [];

        foreach ($entry->changes as $change) {
            if (! array_key_exists($change->field, $visibleColumns)) {
                continue;
            }

            $column = $visibleColumns[$change->field];
            $didReveal = false;
            $serialized = $this->serializeFieldChange(
                change: $change,
                field: $change->field,
                column: $column,
                table: $table,
                config: $config,
                history: $history,
                row: $row,
                request: $request,
                canRevertRow: $canRevertRow,
                revealed: $didReveal,
            );

            if ($didReveal && ! isset($revealedColumns[$change->field])) {
                $revealedColumns[$change->field] = true;
                $this->dispatchSensitiveRevealed($table, $encodedRowKey, $change->field, $request);
            }

            $serializedChanges[] = $serialized;
        }

        if ($serializedChanges === [] && $history->shouldHideEmptyEntriesAfterFiltering()) {
            $hasNonFieldMetadata = in_array($entry->event, ['created', 'approval'], true);

            if (! $hasNonFieldMetadata) {
                return null;
            }
        }

        $actorLabel = $entry->actor->label;
        $customResolver = $history->getActorLabelResolver();

        if ($customResolver !== null) {
            $resolvedLabel = $customResolver(null, $entry->actor->id, $actorLabel);

            if (is_string($resolvedLabel) && trim($resolvedLabel) !== '') {
                $actorLabel = trim($resolvedLabel);
            }
        }

        $ipAddress = null;

        if ($history->shouldShowIp($request) && $entry->ipAddress !== null) {
            $ipAddress = $history->shouldAnonymizeIp()
                ? ChangeHistoryRecorder::anonymizeIp($entry->ipAddress)
                : $entry->ipAddress;
        }

        $userAgent = $history->shouldShowUserAgent($request) ? $entry->userAgent : null;
        $approval = $this->serializeEntryApproval($entry, $table, $row, $request);
        $hasRevertibleChange = false;

        foreach ($serializedChanges as $sc) {
            if ($sc['revertible']) {
                $hasRevertibleChange = true;

                break;
            }
        }

        $canRestoreSnapshot = $canRevertRow
            && $history->allowsVersionRestore()
            && ($hasRevertibleChange || $entry->changes !== []);

        return [
            'id' => $entry->id,
            'event' => $entry->event,
            'occurred_at' => $entry->occurredAt->utc()->toIso8601ZuluString(),
            'actor' => [
                'id' => $entry->actor->id,
                'label' => $actorLabel,
            ],
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'reason' => $entry->reason,
            'ticket_id' => $entry->ticketId,
            'batch_id' => $entry->batchId,
            'reverted_from_entry_id' => $entry->revertedFromEntryId,
            'approval' => $approval,
            'changes' => $serializedChanges,
            'can_restore_snapshot' => $canRestoreSnapshot,
        ];
    }

    /**
     * Resolve human-readable heading string for a row history drawer.
     */
    public function resolveHeading(
        ChangeHistoryConfig $history,
        mixed $row,
        Request $request,
    ): string {
        $resolver = $history->getHeadingResolver();

        if ($resolver !== null) {
            $custom = $resolver($row, $request);

            if (is_string($custom) && trim($custom) !== '') {
                return trim($custom);
            }
        }

        if ($row instanceof Model) {
            foreach (['title', 'name', 'order_number', 'number', 'code', 'label', 'subject'] as $attr) {
                $val = $row->getAttribute($attr);

                if (is_string($val) && trim($val) !== '') {
                    return trim($val);
                }
            }

            $key = $row->getKey();

            if ($key !== null) {
                return '#'.(string) $key;
            }
        }

        return trans('tabula::tabula.history.title');
    }

    public function isFieldSensitive(string $field, ?Column $column, ChangeHistoryConfig $history): bool
    {
        if ($column !== null && $column->isSensitive()) {
            return true;
        }

        if (in_array($field, $history->getRedactedColumns(), true)) {
            return true;
        }

        return in_array($field, ChangeHistoryRecorder::defaultExcludedAttributes(), true);
    }

    public function isColumnStructurallyRevertible(
        Column $column,
        TableConfig $config,
        ChangeHistoryConfig $history,
        Request $request,
    ): bool {
        $key = $column->getKey();

        if ($key === $config->getRowKey()) {
            return false;
        }

        if ($config->getVersionColumn() !== null && $key === $config->getVersionColumn()) {
            return false;
        }

        if ($column instanceof ComputedColumn || $column->isRelationAggregate()) {
            return false;
        }

        if (! $column->isVisible($request)) {
            return false;
        }

        if ($this->isFieldSensitive($key, $column, $history)) {
            return false;
        }

        if (in_array($key, $history->getExcludedColumns(), true)) {
            return false;
        }

        $only = $history->getOnlyColumns();

        if ($only !== null && ! in_array($key, $only, true)) {
            return false;
        }

        if (! $history->isFieldRevertible($key)) {
            return false;
        }

        if ($history->getRevertWriter() !== null || $this->findEditableInteraction($column) !== null) {
            return true;
        }

        return $history->getRevertibleColumns() !== null;
    }

    /**
     * @param  Column<mixed>  $column
     * @return ComponentInteraction<mixed>|null
     */
    public function findEditableInteraction(Column $column): ?ComponentInteraction
    {
        foreach ($column->getComponent()->interactions() as $interaction) {
            if (in_array($interaction->getName(), ['update', 'toggle'], true)) {
                return $interaction;
            }
        }

        return null;
    }

    /**
     * @param  Column<mixed>  $column
     */
    public function canActorRevertField(
        Column $column,
        AbstractTable $table,
        TableConfig $config,
        ChangeHistoryConfig $history,
        mixed $row,
        Request $request,
    ): bool {
        $field = $column->getKey();

        if (! $this->isColumnStructurallyRevertible($column, $config, $history, $request)) {
            return false;
        }

        if (! PolicyResolver::authorizeChangeHistoryRevert($history, $table, $config, $request, $row, $field)) {
            return false;
        }

        if ($history->getRevertWriter() === null) {
            $interaction = $this->findEditableInteraction($column);

            if ($interaction !== null && ! PolicyResolver::authorizeInteraction($interaction, $table, $config, $request, $row, $column)) {
                return false;
            }
        }

        return true;
    }

    public function canRevealUnredactedValue(
        ChangeHistoryConfig $history,
        AbstractTable $table,
        TableConfig $config,
        ?Column $column,
        mixed $row,
        Request $request,
    ): bool {
        if ($history->getUnredactedHistoryAuthorizer() === null) {
            return false;
        }

        if (! $history->allowsUnredactedHistory($request, $row, $column)) {
            return false;
        }

        if ($column !== null && $column->getComponent() instanceof MaskedTextCell) {
            $component = $column->getComponent();

            if (! $component->isRevealable()) {
                return false;
            }

            foreach ($component->interactions() as $interaction) {
                if ($interaction->getName() === 'reveal') {
                    return PolicyResolver::authorizeInteraction($interaction, $table, $config, $request, $row, $column);
                }
            }

            return false;
        }

        return true;
    }

    public function formatDisplayValue(?Column $column, mixed $rawValue, mixed $row, Request $request): ?string
    {
        if ($rawValue === null) {
            return null;
        }

        if ($column === null) {
            return $this->stringifyScalarOrArray($rawValue);
        }

        $component = $column->getComponent();

        if ($component instanceof MoneyCell) {
            $num = $component->serializeValue($rawValue, $row);

            if (! is_int($num) && ! is_float($num)) {
                return null;
            }

            $props = $component->schemaProps($request);
            $amount = $component->isInCents() ? ((float) $num / 100.0) : (float) $num;
            $decimals = $component->isInCents() ? max(2, (int) ($props['decimals'] ?? 2)) : (int) ($props['decimals'] ?? 2);
            $formatted = number_format($amount, $decimals);
            $prefix = is_string($props['prefix'] ?? null) ? $props['prefix'] : '';
            $suffix = is_string($props['suffix'] ?? null) ? $props['suffix'] : '';
            $currency = is_string($props['currency'] ?? null) ? $props['currency'] : '';

            if ($prefix === '' && $suffix === '' && $currency !== '') {
                return "{$currency} {$formatted}";
            }

            return "{$prefix}{$formatted}{$suffix}";
        }

        if ($component instanceof NumberCell) {
            $num = $component->serializeValue($rawValue, $row);

            if (! is_int($num) && ! is_float($num)) {
                return null;
            }

            $props = $component->schemaProps($request);
            $decimals = (int) ($props['decimals'] ?? 0);
            $prefix = is_string($props['prefix'] ?? null) ? $props['prefix'] : '';
            $suffix = is_string($props['suffix'] ?? null) ? $props['suffix'] : '';

            return $prefix.number_format((float) $num, $decimals).$suffix;
        }

        if ($component instanceof BooleanCell) {
            $props = $component->schemaProps($request);
            $bool = (bool) $component->serializeValue($rawValue, $row);

            return (string) ($bool ? ($props['true_label'] ?? 'Yes') : ($props['false_label'] ?? 'No'));
        }

        if ($component instanceof BadgeCell) {
            $props = $component->schemaProps($request);
            $labels = is_array($props['labels'] ?? null) ? $props['labels'] : [];

            if (is_array($rawValue)) {
                $parts = [];

                foreach ($rawValue as $item) {
                    $key = is_scalar($item) ? (string) $item : '';

                    if ($key !== '') {
                        $parts[] = (string) ($labels[$key] ?? $key);
                    }
                }

                return $parts !== [] ? implode(', ', $parts) : null;
            }

            if (is_scalar($rawValue)) {
                $key = (string) $rawValue;

                return (string) ($labels[$key] ?? $key);
            }
        }

        $serialized = $component->serializeValue($rawValue, $row);

        return $this->stringifyScalarOrArray($serialized);
    }

    /**
     * @return array{
     *     field: string,
     *     label: string,
     *     old_value: mixed,
     *     new_value: mixed,
     *     old_display: string|null,
     *     new_display: string|null,
     *     redacted: bool,
     *     redacted_label: string|null,
     *     revertible: bool,
     * }
     */
    private function serializeFieldChange(
        FieldChange $change,
        string $field,
        ?Column $column,
        AbstractTable $table,
        TableConfig $config,
        ChangeHistoryConfig $history,
        mixed $row,
        Request $request,
        bool $canRevertRow,
        ?bool &$revealed = false,
    ): array {
        $revealed = false;
        $label = $column?->getLabel() ?? $change->columnLabel ?? Str::headline($field);
        $isSensitive = $change->redacted || $this->isFieldSensitive($field, $column, $history);

        if ($isSensitive) {
            $canUnredact = ! $change->redacted
                && ($change->oldValue !== null || $change->newValue !== null)
                && $this->canRevealUnredactedValue($history, $table, $config, $column, $row, $request);

            if ($canUnredact) {
                $revealed = true;

                return [
                    'field' => $field,
                    'label' => $label,
                    'old_value' => $change->oldValue,
                    'new_value' => $change->newValue,
                    'old_display' => $this->stringifyScalarOrArray($change->oldValue),
                    'new_display' => $this->stringifyScalarOrArray($change->newValue),
                    'redacted' => false,
                    'redacted_label' => null,
                    'revertible' => false,
                ];
            }

            return [
                'field' => $field,
                'label' => $label,
                'old_value' => null,
                'new_value' => null,
                'old_display' => null,
                'new_display' => null,
                'redacted' => true,
                'redacted_label' => $change->redactedLabel ?? $history->getRedactLabel(),
                'revertible' => false,
            ];
        }

        $oldDisplay = $change->oldDisplay ?? $this->formatDisplayValue($column, $change->oldValue, $row, $request);
        $newDisplay = $change->newDisplay ?? $this->formatDisplayValue($column, $change->newValue, $row, $request);

        $revertible = $canRevertRow
            && $column !== null
            && $this->canActorRevertField($column, $table, $config, $history, $row, $request);

        return [
            'field' => $field,
            'label' => $label,
            'old_value' => $change->oldValue,
            'new_value' => $change->newValue,
            'old_display' => $oldDisplay,
            'new_display' => $newDisplay,
            'redacted' => false,
            'redacted_label' => null,
            'revertible' => $revertible,
        ];
    }

    /**
     * @return array{request_id: string, chain_key: string, status: string, external_reference_url: string|null}|null
     */
    private function serializeEntryApproval(
        ChangeHistoryEntry $entry,
        AbstractTable $table,
        mixed $row,
        Request $request,
    ): ?array {
        if ($entry->approvalRequestId === null || $entry->approvalRequestId === '') {
            return null;
        }

        $status = is_string($entry->meta['approval_status'] ?? null) && $entry->meta['approval_status'] !== ''
            ? $entry->meta['approval_status']
            : null;
        $externalUrl = is_string($entry->meta['external_reference_url'] ?? null) && $entry->meta['external_reference_url'] !== ''
            ? $entry->meta['external_reference_url']
            : null;

        if ($row instanceof Model && ($status === null || $externalUrl === null)) {
            $resolved = $this->lookupLiveApprovalData($entry, $table, $row, $request);

            if ($resolved !== null) {
                $status ??= $resolved->status->value;
                $externalUrl ??= $resolved->externalReferenceUrl;
            }
        }

        return [
            'request_id' => $entry->approvalRequestId,
            'chain_key' => $entry->approvalChainKey ?? '',
            'status' => $status ?? 'pending',
            'external_reference_url' => $externalUrl,
        ];
    }

    private function lookupLiveApprovalData(
        ChangeHistoryEntry $entry,
        AbstractTable $table,
        Model $row,
        Request $request,
    ): ?ApprovalRequestData {
        $chainKey = $entry->approvalChainKey;

        if ($chainKey === null || $chainKey === '') {
            return null;
        }

        try {
            $container = Container::getInstance();

            if (! $container->bound(ApprovalManager::class)) {
                return null;
            }

            /** @var ApprovalManager $approvalManager */
            $approvalManager = $container->make(ApprovalManager::class);
            $chain = null;

            foreach ($table->approvalChains() as $candidate) {
                if ($candidate->getKey() === $chainKey) {
                    $chain = $candidate;

                    break;
                }
            }

            if ($chain === null) {
                $historyChain = $table->resolveConfig()->getChangeHistoryConfig()?->getRevertApprovalChain();

                if ($historyChain !== null && $historyChain->getKey() === $chainKey) {
                    $chain = $historyChain;
                }
            }

            if ($chain === null) {
                return null;
            }

            $store = $approvalManager->resolveForChain($chain);
            $tenantScope = $approvalManager->resolveTenantScope($request, $chain);
            $req = $store->findForModel($chain, $row, $tenantScope, lockForUpdate: false);

            return ($req !== null && $req->id === $entry->approvalRequestId) ? $req : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function dispatchSensitiveRevealed(
        AbstractTable $table,
        string $encodedRowKey,
        string $columnKey,
        Request $request,
    ): void {
        $container = Container::getInstance();

        if ($container->bound('events') && ContainerConfig::bool('tabula.observability.events', true)) {
            $container->make('events')->dispatch(new TableSensitiveValueRevealed(
                tableClass: $table::class,
                rowKey: $encodedRowKey,
                columnKey: $columnKey,
                user: $request->user(),
                ip: $request->ip(),
            ));
        }
    }

    private function stringifyScalarOrArray(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            $flat = [];

            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $flat[] = (string) $item;
                } else {
                    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
                }
            }

            return implode(', ', $flat);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function excludedAttributes(ChangeHistoryConfig $history): array
    {
        return array_values(array_unique(array_merge(
            ChangeHistoryRecorder::defaultExcludedAttributes(),
            $history->getExcludedColumns(),
        )));
    }
}
