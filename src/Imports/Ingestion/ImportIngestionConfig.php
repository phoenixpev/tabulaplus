<?php

declare(strict_types=1);

namespace Tabula\Imports\Ingestion;

use Closure;
use Illuminate\Auth\GenericUser;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;

/**
 * Fluent per-table configuration for automated drop-in file ingestion pipelines.
 */
final class ImportIngestionConfig
{
    private ?string $driver = null;

    private ?string $disk = null;

    private string $inbox = 'tabula/ingestion/inbox';

    private string $processing = 'tabula/ingestion/processing';

    private string $processed = 'tabula/ingestion/processed';

    private string $failed = 'tabula/ingestion/failed';

    /** @var list<string> */
    private array $patterns = ['*.csv', '*.xlsx'];

    private int $minFileAgeSeconds = 10;

    private int $maxFilesPerRun = 50;

    private ?string $profileId = null;

    private bool $autoMatchProfiles = true;

    private float $minAutoMatchConfidence = 0.85;

    private bool $skipInvalidRows = false;

    private bool $deduplicateByChecksum = true;

    private ?int $dedupWindowHours = null;

    private ?int $staleProcessingMinutes = null;

    private bool $deleteAfterProcessing = false;

    private bool $archiveErrorReport = true;

    private ?string $tenantScope = null;

    private Closure|string|null $tenantScopeResolver = null;

    private string|int|null $runAsUserId = null;

    private ?string $runAsUserClass = null;

    private ?string $systemActorId = null;

    private ?string $pipelineKey = null;

    private ?string $queueConnection = null;

    private ?string $queue = null;

    private bool|Closure $enabled = true;

    private function __construct(?string $pipelineKey = null)
    {
        if ($pipelineKey !== null && trim($pipelineKey) !== '') {
            $this->pipelineKey = trim($pipelineKey);
        }
    }

    public static function make(?string $pipelineKey = null): self
    {
        return new self($pipelineKey);
    }

    /**
     * Rehydrate an ImportIngestionConfig instance from a serializable or config array definition.
     *
     * @param  array<string, mixed>  $definition
     */
    public static function fromArray(array $definition): self
    {
        $pipelineKey = self::readString($definition, ['pipeline_key', 'pipelineKey', 'key']);
        $config = new self($pipelineKey);

        if (($driver = self::readString($definition, ['driver'])) !== null) {
            $config->driver($driver);
        }

        if (($disk = self::readString($definition, ['disk'])) !== null) {
            $config->disk($disk);
        }

        if (isset($definition['prefixes']) && is_array($definition['prefixes'])) {
            $prefixes = $definition['prefixes'];
            $config->prefixes(
                inbox: isset($prefixes['inbox']) && is_string($prefixes['inbox']) ? $prefixes['inbox'] : null,
                processing: isset($prefixes['processing']) && is_string($prefixes['processing']) ? $prefixes['processing'] : null,
                processed: isset($prefixes['processed']) && is_string($prefixes['processed']) ? $prefixes['processed'] : null,
                failed: isset($prefixes['failed']) && is_string($prefixes['failed']) ? $prefixes['failed'] : null,
            );
        }

        if (($inbox = self::readString($definition, ['inbox'])) !== null) {
            $config->inbox($inbox);
        }

        if (($processing = self::readString($definition, ['processing'])) !== null) {
            $config->processing($processing);
        }

        if (($processed = self::readString($definition, ['processed'])) !== null) {
            $config->processed($processed);
        }

        if (($failed = self::readString($definition, ['failed'])) !== null) {
            $config->failed($failed);
        }

        $patterns = $definition['patterns'] ?? $definition['file_patterns'] ?? $definition['filePatterns'] ?? null;

        if (is_array($patterns)) {
            $config->patterns(array_values(array_map('strval', $patterns)));
        }

        if (($minAge = self::readInt($definition, ['min_file_age_seconds', 'minFileAgeSeconds'])) !== null) {
            $config->minFileAgeSeconds($minAge);
        }

        if (($maxFiles = self::readInt($definition, ['max_files_per_run', 'maxFilesPerRun'])) !== null) {
            $config->maxFilesPerRun($maxFiles);
        }

        $profileId = self::readString($definition, ['profile_id', 'profileId', 'profile']);

        if ($profileId !== null) {
            $config->profileId($profileId);
        }

        if (($autoMatch = self::readBool($definition, ['auto_match_profiles', 'autoMatchProfiles'])) !== null) {
            $config->autoMatchProfiles($autoMatch);
        }

        $minConf = $definition['min_auto_match_confidence'] ?? $definition['minAutoMatchConfidence'] ?? null;

        if (is_numeric($minConf)) {
            $config->minAutoMatchConfidence((float) $minConf);
        }

        if (($skipInvalid = self::readBool($definition, ['skip_invalid_rows', 'skipInvalidRows'])) !== null) {
            $config->skipInvalidRows($skipInvalid);
        }

        if (($dedup = self::readBool($definition, ['deduplicate_by_checksum', 'deduplicateByChecksum'])) !== null) {
            $config->deduplicateByChecksum($dedup);
        }

        if (($dedupHours = self::readInt($definition, ['dedup_window_hours', 'dedupWindowHours'])) !== null) {
            $config->dedupWindowHours($dedupHours);
        }

        if (($staleMins = self::readInt($definition, ['stale_processing_minutes', 'staleProcessingMinutes'])) !== null) {
            $config->staleProcessingMinutes($staleMins);
        }

        if (($deleteAfter = self::readBool($definition, ['delete_after_processing', 'deleteAfterProcessing'])) !== null) {
            $config->deleteAfterProcessing($deleteAfter);
        }

        if (($archiveErrors = self::readBool($definition, ['archive_error_report', 'archiveErrorReport'])) !== null) {
            $config->archiveErrorReport($archiveErrors);
        }

        if (($tenantScope = self::readString($definition, ['tenant_scope', 'tenantScope'])) !== null) {
            $config->tenantScope($tenantScope);
        }

        $tenantResolver = $definition['tenant_scope_resolver'] ?? $definition['tenantScopeResolver'] ?? null;

        if ($tenantResolver instanceof Closure || is_string($tenantResolver)) {
            $config->resolveTenantScopeUsing($tenantResolver);
        }

        $runAsUser = $definition['run_as_user'] ?? $definition['runAsUser'] ?? null;
        $runAsUserId = $definition['run_as_user_id'] ?? $definition['runAsUserId'] ?? null;
        $runAsUserClass = self::readString($definition, ['run_as_user_class', 'runAsUserClass']);

        if ($runAsUser instanceof Authenticatable || is_int($runAsUser) || is_string($runAsUser)) {
            $config->runAsUser($runAsUser, $runAsUserClass);
        } elseif (is_int($runAsUserId) || (is_string($runAsUserId) && $runAsUserId !== '')) {
            $config->runAsUser($runAsUserId, $runAsUserClass);
        }

        if (($systemActor = self::readString($definition, ['system_actor_id', 'systemActorId', 'as_system_actor', 'asSystemActor'])) !== null) {
            $config->asSystemActor($systemActor);
        }

        $queueConn = self::readString($definition, ['queue_connection', 'queueConnection']);

        if ($queueConn !== null) {
            $config->queueConnection($queueConn);
        }

        $queueDef = $definition['queue'] ?? null;

        if (is_string($queueDef) && trim($queueDef) !== '') {
            $config->queue(trim($queueDef));
        } elseif (is_array($queueDef)) {
            if (is_string($queueDef['connection'] ?? null) && trim($queueDef['connection']) !== '') {
                $config->queueConnection(trim($queueDef['connection']));
            }

            if (is_string($queueDef['queue'] ?? null) && trim($queueDef['queue']) !== '') {
                $config->queue(trim($queueDef['queue']));
            }
        }

        $enabled = $definition['enabled'] ?? $definition['when'] ?? null;

        if (is_bool($enabled) || $enabled instanceof Closure) {
            $config->when($enabled);
        }

        return $config;
    }

    public function driver(?string $driver): self
    {
        $trimmed = $driver !== null ? strtolower(trim($driver)) : null;
        $this->driver = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function disk(?string $disk): self
    {
        $trimmed = $disk !== null ? trim($disk) : null;
        $this->disk = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function prefixes(
        ?string $inbox = null,
        ?string $processing = null,
        ?string $processed = null,
        ?string $failed = null,
    ): self {
        if ($inbox !== null) {
            $this->inbox($inbox);
        }

        if ($processing !== null) {
            $this->processing($processing);
        }

        if ($processed !== null) {
            $this->processed($processed);
        }

        if ($failed !== null) {
            $this->failed($failed);
        }

        return $this;
    }

    public function inbox(string $prefix): self
    {
        $this->inbox = self::sanitizePrefix($prefix);

        return $this;
    }

    public function processing(string $prefix): self
    {
        $this->processing = self::sanitizePrefix($prefix);

        return $this;
    }

    public function processed(string $prefix): self
    {
        $this->processed = self::sanitizePrefix($prefix);

        return $this;
    }

    public function failed(string $prefix): self
    {
        $this->failed = self::sanitizePrefix($prefix);

        return $this;
    }

    /**
     * @param  list<string>  $patterns
     */
    public function patterns(array $patterns): self
    {
        $clean = array_values(array_filter(
            array_map(static fn (mixed $p): string => trim((string) $p), $patterns),
            static fn (string $p): bool => $p !== '',
        ));

        if ($clean !== []) {
            $this->patterns = $clean;
        }

        return $this;
    }

    /**
     * @param  list<string>  $patterns
     */
    public function filePatterns(array $patterns): self
    {
        return $this->patterns($patterns);
    }

    public function minFileAgeSeconds(int $seconds): self
    {
        $this->minFileAgeSeconds = max(0, $seconds);

        return $this;
    }

    public function maxFilesPerRun(int $limit): self
    {
        $this->maxFilesPerRun = max(1, $limit);

        return $this;
    }

    public function profileId(?string $profileId): self
    {
        $trimmed = $profileId !== null ? trim($profileId) : null;
        $this->profileId = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function profile(?string $profileId): self
    {
        return $this->profileId($profileId);
    }

    public function autoMatchProfiles(bool $enabled = true): self
    {
        $this->autoMatchProfiles = $enabled;

        return $this;
    }

    public function autoMatchProfile(bool $enabled = true, ?float $minConfidence = null): self
    {
        $this->autoMatchProfiles = $enabled;

        if ($minConfidence !== null) {
            $this->minAutoMatchConfidence($minConfidence);
        }

        return $this;
    }

    public function minAutoMatchConfidence(float $confidence): self
    {
        $this->minAutoMatchConfidence = max(0.0, min(1.0, $confidence));

        return $this;
    }

    public function skipInvalidRows(bool $skip = true): self
    {
        $this->skipInvalidRows = $skip;

        return $this;
    }

    public function deduplicateByChecksum(bool $enabled = true, ?int $windowHours = null): self
    {
        $this->deduplicateByChecksum = $enabled;

        if ($windowHours !== null) {
            $this->dedupWindowHours($windowHours);
        }

        return $this;
    }

    public function dedupWindowHours(?int $hours): self
    {
        $this->dedupWindowHours = $hours !== null ? max(0, $hours) : null;

        return $this;
    }

    public function staleProcessingMinutes(?int $minutes): self
    {
        $this->staleProcessingMinutes = $minutes !== null ? max(1, $minutes) : null;

        return $this;
    }

    public function deleteAfterProcessing(bool $delete = true): self
    {
        $this->deleteAfterProcessing = $delete;

        return $this;
    }

    public function archiveErrorReport(bool $archive = true): self
    {
        $this->archiveErrorReport = $archive;

        return $this;
    }

    public function tenantScope(?string $scope): self
    {
        $trimmed = $scope !== null ? trim($scope) : null;
        $this->tenantScope = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function resolveTenantScopeUsing(Closure|string|null $resolver): self
    {
        $this->tenantScopeResolver = is_string($resolver)
            ? (trim($resolver) !== '' ? trim($resolver) : null)
            : $resolver;

        return $this;
    }

    public function runAsUser(Authenticatable|string|int|null $user, ?string $userClass = null): self
    {
        if ($user === null) {
            $this->runAsUserId = null;
            $this->runAsUserClass = null;

            return $this;
        }

        if ($user instanceof Authenticatable) {
            $identifier = $user->getAuthIdentifier();

            if (! is_int($identifier) && ! is_string($identifier)) {
                throw new InvalidArgumentException('Authenticated ingestion user must have a scalar identifier.');
            }

            $this->runAsUserId = $identifier;
            $this->runAsUserClass = $user instanceof Model
                ? $user::class
                : ($userClass ?? GenericUser::class);

            return $this;
        }

        $this->runAsUserId = $user;
        $this->runAsUserClass = $userClass !== null && trim($userClass) !== '' ? trim($userClass) : null;

        return $this;
    }

    public function asSystemActor(?string $actorId = 'system:ingestion'): self
    {
        $trimmed = $actorId !== null ? trim($actorId) : null;
        $this->systemActorId = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function pipelineKey(?string $key): self
    {
        $trimmed = $key !== null ? trim($key) : null;
        $this->pipelineKey = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function queue(?string $queue, ?string $connection = null): self
    {
        $trimmed = $queue !== null ? trim($queue) : null;
        $this->queue = $trimmed !== '' ? $trimmed : null;

        if ($connection !== null) {
            $this->queueConnection($connection);
        }

        return $this;
    }

    public function queueConnection(?string $connection): self
    {
        $trimmed = $connection !== null ? trim($connection) : null;
        $this->queueConnection = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function when(bool|Closure $condition): self
    {
        $this->enabled = $condition;

        return $this;
    }

    public function getDriver(): ?string
    {
        return $this->driver;
    }

    public function getDisk(): ?string
    {
        return $this->disk;
    }

    public function getInbox(): string
    {
        return $this->inbox;
    }

    public function getProcessing(): string
    {
        return $this->processing;
    }

    public function getProcessed(): string
    {
        return $this->processed;
    }

    public function getFailed(): string
    {
        return $this->failed;
    }

    /**
     * @return list<string>
     */
    public function getPatterns(): array
    {
        return $this->patterns;
    }

    public function getMinFileAgeSeconds(): int
    {
        return $this->minFileAgeSeconds;
    }

    public function getMaxFilesPerRun(): int
    {
        return $this->maxFilesPerRun;
    }

    public function getProfileId(): ?string
    {
        return $this->profileId;
    }

    public function shouldAutoMatchProfiles(): bool
    {
        return $this->autoMatchProfiles;
    }

    public function getMinAutoMatchConfidence(): float
    {
        return $this->minAutoMatchConfidence;
    }

    public function shouldSkipInvalidRows(): bool
    {
        return $this->skipInvalidRows;
    }

    public function shouldDeduplicateByChecksum(): bool
    {
        return $this->deduplicateByChecksum;
    }

    public function getDedupWindowHours(): int
    {
        return $this->dedupWindowHours
            ?? ContainerConfig::int('tabula.imports.ingestion.dedup_window_hours', 168, 0);
    }

    public function getStaleProcessingMinutes(): int
    {
        return $this->staleProcessingMinutes
            ?? ContainerConfig::int('tabula.imports.ingestion.stale_processing_minutes', 60, 1);
    }

    public function shouldDeleteAfterProcessing(): bool
    {
        return $this->deleteAfterProcessing;
    }

    public function shouldArchiveErrorReport(): bool
    {
        return $this->archiveErrorReport;
    }

    public function getTenantScope(): ?string
    {
        return $this->tenantScope;
    }

    public function resolveTenantScope(mixed ...$args): ?string
    {
        if ($this->tenantScope !== null) {
            return $this->tenantScope;
        }

        if ($this->tenantScopeResolver === null) {
            return null;
        }

        $value = null;

        if ($this->tenantScopeResolver instanceof Closure) {
            $value = ($this->tenantScopeResolver)(...$args);
        } elseif (is_string($this->tenantScopeResolver) && $this->tenantScopeResolver !== '') {
            $instance = Container::getInstance()->make($this->tenantScopeResolver);
            $value = is_callable($instance) ? $instance(...$args) : null;
        }

        $normalized = ScalarNormalizer::toNullableString($value, allowBool: false);

        return $normalized !== null && $normalized !== '' ? $normalized : null;
    }

    public function getRunAsUserId(): string|int|null
    {
        return $this->runAsUserId;
    }

    public function getRunAsUserClass(): ?string
    {
        return $this->runAsUserClass;
    }

    public function getSystemActorId(): ?string
    {
        return $this->systemActorId;
    }

    public function getPipelineKey(): ?string
    {
        return $this->pipelineKey;
    }

    public function getQueueConnection(): ?string
    {
        return $this->queueConnection
            ?? ContainerConfig::nullableString('tabula.imports.ingestion.queue.connection');
    }

    public function getQueue(): ?string
    {
        return $this->queue
            ?? ContainerConfig::nullableString('tabula.imports.ingestion.queue.queue');
    }

    public function isEnabled(): bool
    {
        if (is_bool($this->enabled)) {
            return $this->enabled;
        }

        return (bool) ($this->enabled)();
    }

    /**
     * Export a strictly serializable payload (stripping closures) safe for async queue job transport.
     *
     * @return array<string, mixed>
     */
    public function toSerializableArray(): array
    {
        return [
            'driver' => $this->driver,
            'disk' => $this->disk,
            'inbox' => $this->inbox,
            'processing' => $this->processing,
            'processed' => $this->processed,
            'failed' => $this->failed,
            'patterns' => $this->patterns,
            'min_file_age_seconds' => $this->minFileAgeSeconds,
            'max_files_per_run' => $this->maxFilesPerRun,
            'profile_id' => $this->profileId,
            'auto_match_profiles' => $this->autoMatchProfiles,
            'min_auto_match_confidence' => $this->minAutoMatchConfidence,
            'skip_invalid_rows' => $this->skipInvalidRows,
            'deduplicate_by_checksum' => $this->deduplicateByChecksum,
            'dedup_window_hours' => $this->dedupWindowHours,
            'stale_processing_minutes' => $this->staleProcessingMinutes,
            'delete_after_processing' => $this->deleteAfterProcessing,
            'archive_error_report' => $this->archiveErrorReport,
            'tenant_scope' => $this->tenantScope,
            'run_as_user_id' => $this->runAsUserId,
            'run_as_user_class' => $this->runAsUserClass,
            'system_actor_id' => $this->systemActorId,
            'pipeline_key' => $this->pipelineKey,
            'queue_connection' => $this->queueConnection,
            'queue' => $this->queue,
        ];
    }

    private static function sanitizePrefix(string $prefix): string
    {
        if (str_contains($prefix, "\0")) {
            throw new InvalidArgumentException('Ingestion path prefix cannot contain null bytes.');
        }

        $normalized = trim(str_replace('\\', '/', $prefix), "/ \t\n\r\0\x0B");

        if ($normalized === '') {
            return '';
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException("Invalid ingestion path prefix [{$prefix}]: traversal segments are not allowed.");
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  list<string>  $keys
     */
    private static function readString(array $source, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($source[$key]) && is_string($source[$key]) && trim($source[$key]) !== '') {
                return trim($source[$key]);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  list<string>  $keys
     */
    private static function readInt(array $source, array $keys): ?int
    {
        foreach ($keys as $key) {
            if (isset($source[$key]) && is_numeric($source[$key])) {
                return (int) $source[$key];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  list<string>  $keys
     */
    private static function readBool(array $source, array $keys): ?bool
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $source) && is_bool($source[$key])) {
                return $source[$key];
            }
        }

        return null;
    }
}
