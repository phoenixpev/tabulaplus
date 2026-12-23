<?php

declare(strict_types=1);

namespace Tabula\Alerts;

use Closure;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Automations\DeliveryChannelManager;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Automations\RecipientPolicy;
use Tabula\Contracts\PolicyAwareDeliveryChannel;
use Tabula\Contracts\RecipientResolver;
use Tabula\Enums\AlertOperator;
use Tabula\Enums\ScheduleCadencePreset;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;

/**
 * Per-table opt-in configuration enabling UI-managed threshold and delta alerts.
 */
class AlertConfig
{
    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    /** @var list<AlertMetric> */
    protected array $metrics = [];

    /** @var list<ScheduleCadencePreset> */
    protected array $presets = [
        ScheduleCadencePreset::Hourly,
        ScheduleCadencePreset::Daily,
        ScheduleCadencePreset::Weekdays,
        ScheduleCadencePreset::Weekly,
        ScheduleCadencePreset::Monthly,
    ];

    protected bool $allowCustomTime = true;

    protected ?int $minIntervalMinutes = null;

    protected ?int $defaultCooldownMinutes = null;

    protected ?int $minCooldownMinutes = null;

    protected bool $allowDeltaConditions = true;

    protected bool $allowRecoveryNotification = true;

    protected ?int $maxPerUser = null;

    /** @var list<string> */
    protected array $channels = ['mail'];

    protected bool $allowTeamRecipients = false;

    /** @var list<string> */
    protected array $allowedRecipientDomains = [];

    protected ?Closure $validateRecipient = null;

    protected RecipientResolver|string|null $recipientResolver = null;

    protected ?int $maxRecipients = null;

    protected ?string $queue = null;

    protected ?string $queueConnection = null;

    protected ?int $maxExecutionMs = null;

    final protected function __construct() {}

    public static function make(): static
    {
        return new static;
    }

    public function authorize(bool|Closure $callback): static
    {
        $this->authorize = $callback;
        $this->explicitAuthorize = true;

        return $this;
    }

    public function hasExplicitAuthorize(): bool
    {
        return $this->explicitAuthorize;
    }

    public function isAuthorized(Request $request): bool
    {
        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        $reflection = new ReflectionFunction($this->authorize);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) ($this->authorize)();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) ($this->authorize)($request->user(), $request);
        }

        return (bool) ($this->authorize)($request);
    }

    /**
     * @param  list<AlertMetric>  $metrics
     */
    public function metrics(array $metrics): static
    {
        $this->metrics = array_values(array_filter(
            $metrics,
            static fn (mixed $m): bool => $m instanceof AlertMetric,
        ));

        return $this;
    }

    /**
     * @param  list<ScheduleCadencePreset|string>  $presets
     */
    public function presets(array $presets): static
    {
        $resolved = [];

        foreach ($presets as $preset) {
            $enum = $preset instanceof ScheduleCadencePreset
                ? $preset
                : ScheduleCadencePreset::tryFrom(strtolower(trim((string) $preset)));

            if ($enum !== null && ! in_array($enum, $resolved, true)) {
                $resolved[] = $enum;
            }
        }

        if ($resolved !== []) {
            $this->presets = $resolved;
        }

        return $this;
    }

    public function allowCustomTime(bool $allow = true): static
    {
        $this->allowCustomTime = $allow;

        return $this;
    }

    public function minIntervalMinutes(int $minutes): static
    {
        $this->minIntervalMinutes = max(1, $minutes);

        return $this;
    }

    public function defaultCooldownMinutes(int $minutes): static
    {
        $this->defaultCooldownMinutes = max(1, $minutes);

        return $this;
    }

    public function minCooldownMinutes(int $minutes): static
    {
        $this->minCooldownMinutes = max(1, $minutes);

        return $this;
    }

    public function allowDeltaConditions(bool $allow = true): static
    {
        $this->allowDeltaConditions = $allow;

        return $this;
    }

    public function allowRecoveryNotification(bool $allow = true): static
    {
        $this->allowRecoveryNotification = $allow;

        return $this;
    }

    public function maxPerUser(int $max): static
    {
        $this->maxPerUser = max(1, $max);

        return $this;
    }

    /**
     * @param  list<string>  $channelKeys
     */
    public function channels(array $channelKeys): static
    {
        $clean = [];

        foreach ($channelKeys as $key) {
            $trimmed = strtolower(trim((string) $key));

            if ($trimmed !== '' && ! in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
            }
        }

        if ($clean !== []) {
            $this->channels = $clean;
        }

        return $this;
    }

    public function allowTeamRecipients(bool $allow = false): static
    {
        $this->allowTeamRecipients = $allow;

        return $this;
    }

    /**
     * @param  list<string>  $domains
     */
    public function allowedRecipientDomains(array $domains): static
    {
        $normalized = [];

        foreach ($domains as $domain) {
            $clean = strtolower(ltrim(trim((string) $domain), '@'));

            if ($clean !== '' && ! in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        $this->allowedRecipientDomains = $normalized;

        return $this;
    }

    /**
     * @param  Closure(string, Request): bool  $callback
     */
    public function validateRecipient(Closure $callback): static
    {
        $this->validateRecipient = $callback;

        return $this;
    }

    /**
     * @param  RecipientResolver|class-string<RecipientResolver>  $resolver
     */
    public function recipientResolver(RecipientResolver|string $resolver): static
    {
        $this->recipientResolver = $resolver;

        return $this;
    }

    public function maxRecipients(int $max): static
    {
        $this->maxRecipients = max(1, min(25, $max));

        return $this;
    }

    public function queue(?string $queue): static
    {
        $this->queue = $queue !== null && trim($queue) !== '' ? trim($queue) : null;

        return $this;
    }

    public function queueConnection(?string $connection): static
    {
        $this->queueConnection = $connection !== null && trim($connection) !== '' ? trim($connection) : null;

        return $this;
    }

    public function maxExecutionMs(?int $ms): static
    {
        $this->maxExecutionMs = $ms !== null && $ms > 0 ? $ms : null;

        return $this;
    }

    /**
     * Resolve all allowlisted AlertMetric definitions, expanding any deferred fromColumns() entries.
     *
     * @param  AbstractTable<mixed>  $table
     * @return list<AlertMetric>
     */
    public function resolveMetrics(AbstractTable $table, TableConfig $config, Request $request): array
    {
        $resolved = [];
        $seen = [];

        foreach ($this->metrics as $metric) {
            $items = $metric->isDeferredColumnExpansion()
                ? $metric->expandForTable($table, $config, $request)
                : [$metric];

            foreach ($items as $item) {
                if (! isset($seen[$item->key])) {
                    $seen[$item->key] = true;
                    $resolved[] = $item;
                }
            }
        }

        return $resolved;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function findMetric(string $metricKey, AbstractTable $table, TableConfig $config, Request $request): ?AlertMetric
    {
        foreach ($this->resolveMetrics($table, $config, $request) as $metric) {
            if ($metric->key === $metricKey) {
                return $metric;
            }
        }

        return null;
    }

    /**
     * @return list<AlertOperator>
     */
    public function allowedOperators(): array
    {
        return $this->allowDeltaConditions ? AlertOperator::all() : AlertOperator::scalars();
    }

    /**
     * @return list<ScheduleCadencePreset>
     */
    public function getPresets(): array
    {
        return $this->presets;
    }

    /**
     * @return list<ScheduleCadencePreset>
     */
    public function getEffectivePresets(): array
    {
        $min = $this->getEffectiveMinIntervalMinutes();

        return array_values(array_filter(
            $this->presets,
            static fn (ScheduleCadencePreset $preset): bool => $preset->minIntervalMinutes() >= $min,
        ));
    }

    public function allowsCustomTime(): bool
    {
        return $this->allowCustomTime;
    }

    public function getMinIntervalMinutes(): int
    {
        return $this->minIntervalMinutes ?? ContainerConfig::int('tabula.alerts.min_interval_minutes', 60, 1);
    }

    public function getEffectiveMinIntervalMinutes(): int
    {
        $configMin = ContainerConfig::int('tabula.alerts.min_interval_minutes', 60, 1);

        return max($this->minIntervalMinutes ?? $configMin, $configMin);
    }

    public function getEffectiveMinCooldownMinutes(): int
    {
        $configMin = ContainerConfig::int('tabula.alerts.min_cooldown_minutes', 15, 1);

        return max($this->minCooldownMinutes ?? $configMin, $configMin);
    }

    public function getEffectiveDefaultCooldownMinutes(): int
    {
        $min = $this->getEffectiveMinCooldownMinutes();
        $default = $this->defaultCooldownMinutes ?? ContainerConfig::int('tabula.alerts.default_cooldown_minutes', 60, 1);

        return max($min, $default);
    }

    public function allowsDeltaConditions(): bool
    {
        return $this->allowDeltaConditions;
    }

    public function allowsRecoveryNotification(): bool
    {
        return $this->allowRecoveryNotification;
    }

    public function getMaxPerUser(): int
    {
        return $this->maxPerUser ?? ContainerConfig::int('tabula.alerts.max_per_user_per_table', 10, 1);
    }

    /**
     * @return list<string>
     */
    public function getChannels(): array
    {
        return $this->channels;
    }

    public function allowsTeamRecipients(): bool
    {
        return $this->allowTeamRecipients;
    }

    /**
     * @return list<string>
     */
    public function getAllowedRecipientDomains(): array
    {
        return $this->allowedRecipientDomains;
    }

    public function getMaxRecipients(): int
    {
        $configured = ContainerConfig::int('tabula.alerts.max_recipients', 5, 1);

        return min(25, max(1, $this->maxRecipients ?? $configured));
    }

    public function getQueue(): ?string
    {
        return $this->queue ?? ContainerConfig::nullableString('tabula.alerts.queue.queue');
    }

    public function getQueueConnection(): ?string
    {
        return $this->queueConnection ?? ContainerConfig::nullableString('tabula.alerts.queue.connection');
    }

    public function getMaxExecutionMs(): ?int
    {
        return $this->maxExecutionMs;
    }

    public function toRecipientPolicy(?string $tenantScope = null): RecipientPolicy
    {
        return new RecipientPolicy(
            allowTeamRecipients: $this->allowTeamRecipients,
            allowedDomains: $this->allowedRecipientDomains,
            maxRecipients: $this->getMaxRecipients(),
            validateRecipient: $this->validateRecipient,
            recipientResolver: $this->recipientResolver,
            tenantScope: $tenantScope,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    public function toSchema(
        AbstractTable $table,
        TableConfig $tableConfig,
        Request $request,
        DeliveryChannelManager $channels,
    ): array {
        $resolvedMetrics = $this->resolveMetrics($table, $tableConfig, $request);
        $policy = $this->toRecipientPolicy(OwnerAuthorizationGuard::resolveTenantScope($request));
        $channelSchemas = [];

        foreach ($channels->resolveMany($this->channels) as $driver) {
            if (! $driver->supportsAlerts()) {
                continue;
            }

            $rawTarget = $driver instanceof PolicyAwareDeliveryChannel
                ? $driver->targetSchemaForPolicy($request, $policy)
                : $driver->targetSchema($request);
            $mode = (string) ($rawTarget['mode'] ?? 'self_only');
            $placeholder = isset($rawTarget['placeholder']) && is_string($rawTarget['placeholder'])
                ? $rawTarget['placeholder']
                : null;

            $entry = [
                'key' => $driver->key(),
                'label' => $driver->label(),
                'target_mode' => $mode,
            ];

            if (isset($rawTarget['targets']) && is_array($rawTarget['targets'])) {
                $entry['targets'] = $rawTarget['targets'];
            }

            if ($placeholder !== null) {
                $entry['placeholder'] = $placeholder;
            }

            $channelSchemas[] = $entry;
        }

        return [
            'metrics' => array_map(
                static fn (AlertMetric $metric): array => $metric->toSchema(),
                $resolvedMetrics,
            ),
            'operators' => array_map(
                static fn (AlertOperator $op): string => $op->value,
                $this->allowedOperators(),
            ),
            'presets' => array_map(
                static fn (ScheduleCadencePreset $preset): string => $preset->value,
                $this->getEffectivePresets(),
            ),
            'allow_delta_conditions' => $this->allowDeltaConditions,
            'allow_recovery_notification' => $this->allowRecoveryNotification,
            'allow_team_recipients' => $this->allowTeamRecipients,
            'allowed_recipient_domains' => $this->allowedRecipientDomains,
            'default_cooldown_minutes' => $this->getEffectiveDefaultCooldownMinutes(),
            'min_cooldown_minutes' => $this->getEffectiveMinCooldownMinutes(),
            'max_per_user' => $this->getMaxPerUser(),
            'max_recipients' => $this->getMaxRecipients(),
            'min_interval_minutes' => $this->getEffectiveMinIntervalMinutes(),
            'channels' => $channelSchemas,
            'default_timezone' => $tableConfig->resolveTimezone($request),
        ];
    }
}
