<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Closure;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Automations\DeliveryChannelManager;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Automations\RecipientPolicy;
use Tabula\Contracts\PolicyAwareDeliveryChannel;
use Tabula\Contracts\RecipientResolver;
use Tabula\Enums\ScheduleCadencePreset;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;

/**
 * Per-table opt-in configuration enabling UI-managed self-service recurring scheduled reports.
 */
class ScheduledReportConfig
{
    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    /** @var list<ScheduleCadencePreset> */
    protected array $presets = [
        ScheduleCadencePreset::Daily,
        ScheduleCadencePreset::Weekly,
        ScheduleCadencePreset::Monthly,
    ];

    protected bool $allowCustomTime = true;

    protected ?int $minIntervalMinutes = null;

    protected ?int $maxPerUser = null;

    /** @var list<string> */
    protected array $channels = ['mail'];

    protected bool $allowTeamRecipients = false;

    /** @var list<string> */
    protected array $allowedRecipientDomains = [];

    protected ?Closure $validateRecipient = null;

    protected RecipientResolver|string|null $recipientResolver = null;

    protected ?int $maxRecipients = null;

    protected bool $allowColumnSelection = true;

    protected bool $allowRunNow = true;

    protected ?string $disk = null;

    protected ?string $path = null;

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

    public function allowColumnSelection(bool $allow = true): static
    {
        $this->allowColumnSelection = $allow;

        return $this;
    }

    public function allowRunNow(bool $allow = true): static
    {
        $this->allowRunNow = $allow;

        return $this;
    }

    public function disk(?string $disk): static
    {
        $this->disk = $disk !== null && trim($disk) !== '' ? trim($disk) : null;

        return $this;
    }

    public function path(?string $path): static
    {
        $this->path = $path !== null ? trim($path) : null;

        return $this;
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
        return $this->minIntervalMinutes ?? ContainerConfig::int('tabula.scheduled_reports.min_interval_minutes', 60, 1);
    }

    public function getEffectiveMinIntervalMinutes(): int
    {
        $configMin = ContainerConfig::int('tabula.scheduled_reports.min_interval_minutes', 60, 1);

        return max($this->minIntervalMinutes ?? $configMin, $configMin);
    }

    public function getMaxPerUser(): int
    {
        return $this->maxPerUser ?? ContainerConfig::int('tabula.scheduled_reports.max_per_user_per_table', 5, 1);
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
        $configured = ContainerConfig::int('tabula.scheduled_reports.max_recipients', 5, 1);

        return min(25, max(1, $this->maxRecipients ?? $configured));
    }

    public function allowsColumnSelection(): bool
    {
        return $this->allowColumnSelection;
    }

    public function allowsRunNow(): bool
    {
        return $this->allowRunNow;
    }

    public function getDisk(): ?string
    {
        return $this->disk;
    }

    public function getPath(): ?string
    {
        return $this->path;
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
     * @return array<string, mixed>
     */
    public function toSchema(
        ExportConfig $exportConfig,
        TableConfig $tableConfig,
        Request $request,
        DeliveryChannelManager $channels,
    ): array {
        $policy = $this->toRecipientPolicy(OwnerAuthorizationGuard::resolveTenantScope($request));
        $channelSchemas = [];

        foreach ($channels->resolveMany($this->channels) as $driver) {
            if (! $driver->supportsSchedules()) {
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
            'presets' => array_map(
                static fn (ScheduleCadencePreset $preset): string => $preset->value,
                $this->getEffectivePresets(),
            ),
            'allow_custom_time' => $this->allowCustomTime,
            'allow_column_selection' => $this->allowColumnSelection && $exportConfig->allowsColumnSelection(),
            'allow_team_recipients' => $this->allowTeamRecipients,
            'allow_run_now' => $this->allowRunNow && ContainerConfig::bool('tabula.scheduled_reports.allow_run_now', true),
            'allowed_recipient_domains' => $this->allowedRecipientDomains,
            'max_per_user' => $this->getMaxPerUser(),
            'max_recipients' => $this->getMaxRecipients(),
            'min_interval_minutes' => $this->getEffectiveMinIntervalMinutes(),
            'formats' => $exportConfig->toFormatsSchema(),
            'channels' => $channelSchemas,
            'default_timezone' => $tableConfig->resolveTimezone($request),
        ];
    }
}
