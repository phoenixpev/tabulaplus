<?php

declare(strict_types=1);

namespace Tabula\Imports\Ingestion;

use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\AbstractTable;

/**
 * Declarative pipeline binding an AbstractTable class to an ImportIngestionConfig for Artisan/queue ingestion.
 */
final class ImportIngestionPipeline
{
    private ?string $routeNamePrefix = null;

    private bool|Closure $enabled = true;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    private function __construct(
        private readonly string $key,
        private readonly string $tableClass,
        private ?ImportIngestionConfig $config = null,
    ) {
        if (! is_subclass_of($this->tableClass, AbstractTable::class)) {
            throw new InvalidArgumentException("ImportIngestionPipeline [{$this->key}] target [{$this->tableClass}] must extend ".AbstractTable::class.'.');
        }

        if ($this->config !== null && $this->config->getPipelineKey() === null) {
            $this->config->pipelineKey($this->key);
        }
    }

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public static function make(string $key, string $tableClass, ?ImportIngestionConfig $config = null): self
    {
        return new self(trim($key), $tableClass, $config);
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    public static function fromArray(array $definition): self
    {
        $key = is_string($definition['key'] ?? null) && trim($definition['key']) !== ''
            ? trim($definition['key'])
            : (string) Str::ulid();

        $rawTable = $definition['table'] ?? $definition['table_class'] ?? '';
        $tableClass = is_string($rawTable) ? trim($rawTable) : '';

        $rawConfig = $definition['config'] ?? null;
        $inlineConfigKeys = [
            'driver',
            'disk',
            'inbox',
            'processing',
            'processed',
            'failed',
            'prefixes',
            'patterns',
            'file_patterns',
            'filePatterns',
            'min_file_age_seconds',
            'minFileAgeSeconds',
            'max_files_per_run',
            'maxFilesPerRun',
            'profile_id',
            'profileId',
            'profile',
            'auto_match_profiles',
            'autoMatchProfiles',
            'min_auto_match_confidence',
            'minAutoMatchConfidence',
            'skip_invalid_rows',
            'skipInvalidRows',
            'deduplicate_by_checksum',
            'deduplicateByChecksum',
            'dedup_window_hours',
            'dedupWindowHours',
            'stale_processing_minutes',
            'staleProcessingMinutes',
            'delete_after_processing',
            'deleteAfterProcessing',
            'archive_error_report',
            'archiveErrorReport',
            'tenant_scope',
            'tenantScope',
            'tenant_scope_resolver',
            'tenantScopeResolver',
            'run_as_user',
            'runAsUser',
            'run_as_user_id',
            'runAsUserId',
            'system_actor_id',
            'systemActorId',
            'as_system_actor',
            'asSystemActor',
            'queue',
            'queue_connection',
            'queueConnection',
        ];
        $hasInlineConfig = array_intersect_key($definition, array_flip($inlineConfigKeys)) !== [];
        $config = match (true) {
            $rawConfig instanceof ImportIngestionConfig => $rawConfig,
            is_array($rawConfig) => ImportIngestionConfig::fromArray(array_merge(['pipeline_key' => $key], $rawConfig)),
            $hasInlineConfig => ImportIngestionConfig::fromArray(array_merge(['pipeline_key' => $key], $definition)),
            default => null,
        };

        /** @var class-string<AbstractTable> $tableClass */
        $pipeline = self::make($key, $tableClass, $config);

        $prefix = $definition['route_name_prefix'] ?? $definition['routeNamePrefix'] ?? null;

        if (is_string($prefix) && trim($prefix) !== '') {
            $pipeline->routeNamePrefix($prefix);
        }

        $enabled = $definition['enabled'] ?? $definition['when'] ?? null;

        if (is_bool($enabled) || $enabled instanceof Closure) {
            $pipeline->when($enabled);
        }

        return $pipeline;
    }

    public function config(ImportIngestionConfig $config): self
    {
        $this->config = $config;

        if ($this->config->getPipelineKey() === null) {
            $this->config->pipelineKey($this->key);
        }

        return $this;
    }

    public function when(bool|Closure $condition): self
    {
        $this->enabled = $condition;

        return $this;
    }

    public function isEnabled(): bool
    {
        $pipelineEnabled = is_bool($this->enabled) ? $this->enabled : (bool) ($this->enabled)();

        if (! $pipelineEnabled) {
            return false;
        }

        return $this->config === null || $this->config->isEnabled();
    }

    public function routeNamePrefix(?string $prefix): self
    {
        $trimmed = $prefix !== null ? trim($prefix) : null;
        $this->routeNamePrefix = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function getRouteNamePrefix(): ?string
    {
        return $this->routeNamePrefix;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    /**
     * @return class-string<AbstractTable>
     */
    public function getTableClass(): string
    {
        return $this->tableClass;
    }

    public function hasExplicitConfig(): bool
    {
        return $this->config !== null;
    }

    public function getConfig(): ImportIngestionConfig
    {
        return $this->config ??= ImportIngestionConfig::make($this->key);
    }
}
