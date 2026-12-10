<?php

declare(strict_types=1);

namespace Tabula\History;

use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Components\Cells\SelectCell;
use Tabula\Contracts\ChangeHistoryDriver;
use Tabula\Events\TableChangeHistoryRecorded;
use Tabula\History\DTO\ChangeHistoryActor;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\History\DTO\FieldChange;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use UnitEnum;

/**
 * Automatic write-path recorder capturing tracked field diffs across inline edits, batches, creates, actions, and reverts.
 */
final class ChangeHistoryRecorder
{
    public function __construct(
        private readonly ChangeHistoryManager $manager,
    ) {}

    public static function resolveInstance(): self
    {
        $container = Container::getInstance();

        return $container->bound(self::class)
            ? $container->make(self::class)
            : new self($container->bound(ChangeHistoryManager::class) ? $container->make(ChangeHistoryManager::class) : new ChangeHistoryManager);
    }

    public function shouldRecord(AbstractTable $table, TableConfig $config): bool
    {
        $historyConfig = $config->getChangeHistoryConfig();

        if ($historyConfig === null || ! $historyConfig->shouldRecordTabulaWrites()) {
            return false;
        }

        $driverName = $this->manager->resolveEffectiveDriverName($historyConfig);

        if ($driverName === 'null' && ! $this->manager->hasFake()) {
            return false;
        }

        return $this->manager->driver($historyConfig->getDriver())->supportsRecording();
    }

    /**
     * Resolve tracked column definitions for write-path diffing.
     *
     * @return array<string, ?Column<mixed>>
     */
    public function resolveTrackedColumns(
        AbstractTable $table,
        TableConfig $config,
        ChangeHistoryConfig $historyConfig,
        ?Request $request = null,
        ?TableBuilder $builder = null,
    ): array {
        $req = $request ?? Request::create('/');
        $resolvedBuilder = $builder ?? TableBuilder::resolve($table, $config, $req);
        $only = $historyConfig->getOnlyColumns();
        $excluded = $this->resolvedExcludedAttributes($historyConfig);

        /** @var array<string, ?Column<mixed>> $tracked */
        $tracked = [];

        foreach ($resolvedBuilder->columns() as $column) {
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

            $tracked[$key] = $column;
        }

        foreach ($historyConfig->getIncludedUnmappedAttributes() as $attribute) {
            if (in_array($attribute, $excluded, true)) {
                continue;
            }

            if ($only !== null && ! in_array($attribute, $only, true)) {
                continue;
            }

            if (! array_key_exists($attribute, $tracked)) {
                $tracked[$attribute] = null;
            }
        }

        return $tracked;
    }

    /**
     * Snapshot tracked attribute values for a model prior to executing a mutation.
     *
     * @return array<string, mixed>
     */
    public function snapshotModel(
        AbstractTable $table,
        TableConfig $config,
        ChangeHistoryConfig $historyConfig,
        Model $model,
        ?Request $request = null,
        ?TableBuilder $builder = null,
    ): array {
        $tracked = $this->resolveTrackedColumns($table, $config, $historyConfig, $request, $builder);
        $snapshot = [];

        foreach ($tracked as $field => $column) {
            $snapshot[$field] = $this->extractTrackableValue($model, $column, $field);
        }

        return $snapshot;
    }

    /**
     * Compute and persist field-level diffs comparing a pre-mutation snapshot with the persisted model state.
     *
     * @param  array<string, mixed>  $beforeSnapshot
     * @param  array<string, mixed>  $meta
     * @param  list<string>  $skipFields
     */
    public function recordDiff(
        AbstractTable $table,
        TableConfig $config,
        string $event,
        array $beforeSnapshot,
        Model $afterModel,
        ?Request $request = null,
        array $meta = [],
        ?string $reason = null,
        ?string $ticketId = null,
        ?string $approvalRequestId = null,
        ?string $approvalChainKey = null,
        ?string $batchId = null,
        ?string $revertedFromEntryId = null,
        ?TableBuilder $builder = null,
        array $skipFields = [],
        mixed $explicitActor = null,
        ?string $explicitActorLabel = null,
    ): ?ChangeHistoryEntry {
        $historyConfig = $config->getChangeHistoryConfig();

        if ($historyConfig === null || ! $historyConfig->shouldRecordTabulaWrites()) {
            return null;
        }

        $driver = $this->resolveWritableDriver($historyConfig);

        if ($driver === null) {
            return null;
        }

        $tracked = $this->resolveTrackedColumns($table, $config, $historyConfig, $request, $builder);
        $changes = [];

        foreach ($tracked as $field => $column) {
            if (in_array($field, $skipFields, true)) {
                continue;
            }

            $oldVal = $beforeSnapshot[$field] ?? null;
            $newVal = $this->extractTrackableValue($afterModel, $column, $field);

            if (self::valuesEqual($oldVal, $newVal)) {
                continue;
            }

            $fieldChange = $this->buildFieldChange($field, $column, $oldVal, $newVal, $historyConfig);

            if ($fieldChange !== null) {
                $changes[] = $fieldChange;
            }
        }

        if ($changes === [] && ! in_array($event, ['created', 'approval'], true)) {
            return null;
        }

        return $this->persistEntry(
            tableName: $table->name(),
            model: $afterModel,
            event: $event,
            changes: $changes,
            historyConfig: $historyConfig,
            driver: $driver,
            request: $request,
            meta: $meta,
            reason: $reason,
            ticketId: $ticketId,
            approvalRequestId: $approvalRequestId,
            approvalChainKey: $approvalChainKey,
            batchId: $batchId,
            revertedFromEntryId: $revertedFromEntryId,
            explicitActor: $explicitActor,
            explicitActorLabel: $explicitActorLabel,
        );
    }

    /**
     * Record initial creation entry for newly created models (e.g. via QuickCreate).
     *
     * @param  array<string, mixed>  $meta
     */
    public function recordCreated(
        AbstractTable $table,
        TableConfig $config,
        Model $createdModel,
        ?Request $request = null,
        array $meta = [],
        ?string $reason = null,
        ?string $ticketId = null,
    ): ?ChangeHistoryEntry {
        $historyConfig = $config->getChangeHistoryConfig();

        if ($historyConfig === null || ! $historyConfig->shouldRecordTabulaWrites()) {
            return null;
        }

        $driver = $this->resolveWritableDriver($historyConfig);

        if ($driver === null) {
            return null;
        }

        $tracked = $this->resolveTrackedColumns($table, $config, $historyConfig, $request);
        $changes = [];

        foreach ($tracked as $field => $column) {
            $newVal = $this->extractTrackableValue($createdModel, $column, $field);

            if ($newVal === null) {
                continue;
            }

            $fieldChange = $this->buildFieldChange($field, $column, null, $newVal, $historyConfig);

            if ($fieldChange !== null) {
                $changes[] = $fieldChange;
            }
        }

        return $this->persistEntry(
            tableName: $table->name(),
            model: $createdModel,
            event: 'created',
            changes: $changes,
            historyConfig: $historyConfig,
            driver: $driver,
            request: $request,
            meta: $meta,
            reason: $reason,
            ticketId: $ticketId,
        );
    }

    /**
     * Record pre-built FieldChanges directly (used by observers and approval listeners).
     *
     * @param  list<FieldChange>  $changes
     * @param  array<string, mixed>  $meta
     */
    public function recordDirectChanges(
        string $tableName,
        Model $model,
        string $event,
        array $changes,
        ?Request $request = null,
        ?ChangeHistoryConfig $historyConfig = null,
        array $meta = [],
        ?string $reason = null,
        ?string $ticketId = null,
        ?string $approvalRequestId = null,
        ?string $approvalChainKey = null,
        ?string $batchId = null,
        ?string $revertedFromEntryId = null,
        mixed $explicitActor = null,
        ?string $explicitActorLabel = null,
    ): ?ChangeHistoryEntry {
        $globallyEnabled = ContainerConfig::bool('tabula.change_history.enabled', false) || $this->manager->hasFake();
        $resolvedConfig = $historyConfig ?? ChangeHistoryConfig::fromContainerConfig()->enabled($globallyEnabled);

        if (! $resolvedConfig->isEnabled()) {
            return null;
        }

        $driver = $this->resolveWritableDriver($resolvedConfig);

        if ($driver === null) {
            return null;
        }

        return $this->persistEntry(
            tableName: $tableName,
            model: $model,
            event: $event,
            changes: $changes,
            historyConfig: $resolvedConfig,
            driver: $driver,
            request: $request,
            meta: $meta,
            reason: $reason,
            ticketId: $ticketId,
            approvalRequestId: $approvalRequestId,
            approvalChainKey: $approvalChainKey,
            batchId: $batchId,
            revertedFromEntryId: $revertedFromEntryId,
            explicitActor: $explicitActor,
            explicitActorLabel: $explicitActorLabel,
        );
    }

    public function buildFieldChange(
        string $field,
        ?Column $column,
        mixed $oldValue,
        mixed $newValue,
        ChangeHistoryConfig $historyConfig,
        bool $forceSensitive = false,
    ): ?FieldChange {
        $normalizedOld = self::normalizeValueForStorage($oldValue);
        $normalizedNew = self::normalizeValueForStorage($newValue);
        $defaultExcluded = self::defaultExcludedAttributes();

        $isSensitive = $forceSensitive
            || ($column?->isSensitive() ?? false)
            || in_array($field, $historyConfig->getRedactedColumns(), true)
            || in_array($field, $defaultExcluded, true);

        $label = $column?->getLabel() ?? Str::headline($field);

        if ($isSensitive) {
            if (! $historyConfig->shouldStoreRedactedForSensitive()) {
                return null;
            }

            return new FieldChange(
                field: $field,
                oldValue: null,
                newValue: null,
                redacted: true,
                redactedLabel: $historyConfig->getRedactLabel(),
                oldHash: self::hmacDigest($normalizedOld),
                newHash: self::hmacDigest($normalizedNew),
                columnLabel: $label,
            );
        }

        return new FieldChange(
            field: $field,
            oldValue: $normalizedOld,
            newValue: $normalizedNew,
            redacted: false,
            columnLabel: $label,
        );
    }

    public function extractTrackableValue(Model $model, ?Column $column, string $field): mixed
    {
        if ($column === null) {
            return self::normalizeValueForStorage($model->getAttribute($field));
        }

        if ($column->hasJsonPath()) {
            return self::normalizeValueForStorage($column->extractValue($model));
        }

        $component = $column->getComponent();

        if ($component instanceof SelectCell && $component->isMultiple()) {
            return self::normalizeValueForStorage($component->serializeValue($column->extractValue($model), $model));
        }

        if (str_contains($column->getAttribute(), '.')) {
            return self::normalizeValueForStorage($column->extractValue($model));
        }

        return self::normalizeValueForStorage($model->getAttribute($column->getAttribute()));
    }

    public static function anonymizeIp(?string $ip): ?string
    {
        if ($ip === null || trim($ip) === '') {
            return null;
        }

        $trimmed = trim($ip);

        if (filter_var($trimmed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $packed = inet_pton($trimmed);

            if ($packed === false) {
                return null;
            }

            $masked = $packed & "\xff\xff\xff\x00";

            return inet_ntop($masked) ?: $trimmed;
        }

        if (filter_var($trimmed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($trimmed);

            if ($packed === false) {
                return null;
            }

            $masked = $packed & ("\xff\xff\xff\xff\xff\xff".str_repeat("\x00", 10));

            return inet_ntop($masked) ?: $trimmed;
        }

        return null;
    }

    public static function hmacDigest(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $key = (string) ContainerConfig::string('app.key', 'tabula-change-history');

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            if (is_string($decoded) && $decoded !== '') {
                $key = $decoded;
            }
        }

        return hash_hmac('sha256', is_string($encoded) ? $encoded : serialize($value), $key);
    }

    public static function normalizeValueForStorage(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->toIso8601ZuluString();
        }

        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        }

        if (is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $out[$k] = self::normalizeValueForStorage($v);
            }

            return $out;
        }

        if ($value instanceof Model) {
            return $value->getKey();
        }

        return is_object($value) && method_exists($value, '__toString')
            ? (string) $value
            : null;
    }

    public static function valuesEqual(mixed $a, mixed $b): bool
    {
        $na = self::normalizeValueForStorage($a);
        $nb = self::normalizeValueForStorage($b);

        if ((is_int($na) && is_float($nb)) || (is_float($na) && is_int($nb))) {
            return (float) $na === (float) $nb;
        }

        if (is_array($na) && is_array($nb)) {
            if (count($na) !== count($nb)) {
                return false;
            }

            foreach ($na as $k => $v) {
                if (! array_key_exists($k, $nb) || ! self::valuesEqual($v, $nb[$k])) {
                    return false;
                }
            }

            return true;
        }

        return $na === $nb;
    }

    /**
     * @return list<string>
     */
    public static function defaultExcludedAttributes(): array
    {
        $raw = ContainerConfig::get('tabula.change_history.default_excluded_attributes', [
            'password',
            'remember_token',
            'two_factor_secret',
            'two_factor_recovery_codes',
            'api_token',
            'secret',
            'created_at',
            'updated_at',
            'deleted_at',
        ]);

        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter(array_map('strval', $raw), static fn (string $v): bool => $v !== ''));
    }

    /**
     * @param  list<FieldChange>  $changes
     * @param  array<string, mixed>  $meta
     */
    private function persistEntry(
        string $tableName,
        Model $model,
        string $event,
        array $changes,
        ChangeHistoryConfig $historyConfig,
        ChangeHistoryDriver $driver,
        ?Request $request,
        array $meta,
        ?string $reason = null,
        ?string $ticketId = null,
        ?string $approvalRequestId = null,
        ?string $approvalChainKey = null,
        ?string $batchId = null,
        ?string $revertedFromEntryId = null,
        mixed $explicitActor = null,
        ?string $explicitActorLabel = null,
    ): ChangeHistoryEntry {
        $context = ChangeHistoryContext::current($request);

        $resolvedReason = $reason ?? $context['reason'];
        $resolvedTicketId = $ticketId ?? $context['ticket_id'];
        $resolvedApprovalId = $approvalRequestId ?? $context['approval_request_id'];
        $resolvedChainKey = $approvalChainKey ?? $context['approval_chain_key'];
        $resolvedBatchId = $batchId ?? $context['batch_id'];

        if ($explicitActor instanceof ChangeHistoryActor) {
            $user = null;
            $actor = $explicitActor;
        } else {
            $user = $explicitActor ?? $request?->user();

            if ($user === null) {
                $container = Container::getInstance();

                if ($container->bound('auth')) {
                    $user = $container->make('auth')->user();
                }
            }

            $actor = is_object($user)
                ? ChangeHistoryActor::fromModel($user, $explicitActorLabel)
                : ChangeHistoryActor::system($explicitActorLabel ?? 'System');
        }

        $customResolver = $historyConfig->getActorLabelResolver();

        if ($customResolver !== null) {
            $customLabel = $customResolver(is_object($user) ? $user : null, $actor->id, $actor->label);

            if (is_string($customLabel) && trim($customLabel) !== '') {
                $actor = new ChangeHistoryActor(
                    type: $actor->type,
                    id: $actor->id,
                    label: trim($customLabel),
                );
            }
        }

        $ipAddress = null;

        if ($historyConfig->shouldStoreIp() && $request !== null) {
            $rawIp = $request->ip();
            $ipAddress = $historyConfig->shouldAnonymizeIp() ? self::anonymizeIp($rawIp) : $rawIp;
        }

        $userAgent = ($historyConfig->shouldStoreUserAgent() && $request !== null)
            ? $request->userAgent()
            : null;

        $tenantScope = $this->manager->resolveTenantScope($request, $historyConfig);

        $entry = new ChangeHistoryEntry(
            id: (string) Str::ulid(),
            tableName: $tableName,
            subjectType: $model->getMorphClass(),
            subjectId: (string) $model->getKey(),
            tenantScope: $tenantScope,
            event: $event,
            changes: $changes,
            actor: $actor,
            occurredAt: CarbonImmutable::now('UTC'),
            ipAddress: $ipAddress,
            userAgent: $userAgent,
            reason: $resolvedReason !== null && trim($resolvedReason) !== '' ? trim($resolvedReason) : null,
            ticketId: $resolvedTicketId !== null && trim($resolvedTicketId) !== '' ? trim($resolvedTicketId) : null,
            approvalRequestId: $resolvedApprovalId,
            approvalChainKey: $resolvedChainKey,
            batchId: $resolvedBatchId,
            revertedFromEntryId: $revertedFromEntryId,
            meta: $meta,
        );

        $driver->record($entry);

        $container = Container::getInstance();

        if ($container->bound('events') && ContainerConfig::bool('tabula.observability.events', true)) {
            $container->make('events')->dispatch(new TableChangeHistoryRecorded(
                tableName: $entry->tableName,
                subjectType: $entry->subjectType,
                subjectId: $entry->subjectId,
                entry: $entry,
            ));
        }

        return $entry;
    }

    private function resolveWritableDriver(ChangeHistoryConfig $historyConfig): ?ChangeHistoryDriver
    {
        if (! $historyConfig->isEnabled()) {
            return null;
        }

        $driverName = $this->manager->resolveEffectiveDriverName($historyConfig);

        if ($driverName === 'null' && ! $this->manager->hasFake()) {
            return null;
        }

        $driver = $this->manager->driver($historyConfig->getDriver());

        return $driver->supportsRecording() ? $driver : null;
    }

    /**
     * @return list<string>
     */
    private function resolvedExcludedAttributes(ChangeHistoryConfig $historyConfig): array
    {
        return array_values(array_unique(array_merge(
            self::defaultExcludedAttributes(),
            $historyConfig->getExcludedColumns(),
        )));
    }
}
