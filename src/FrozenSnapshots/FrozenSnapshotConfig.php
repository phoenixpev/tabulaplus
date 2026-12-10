<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots;

use Closure;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Approvals\MakerCheckerGuard;
use Tabula\Enums\ExecutionMode;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\Enums\MaskedColumnPolicy;
use Tabula\Support\ContainerConfig;

/**
 * Per-table opt-in configuration for immutable period-close / sign-off frozen dataset snapshots.
 */
final class FrozenSnapshotConfig
{
    private bool $enabled = true;

    private ?string $storeDriver = null;

    private ?string $blobDriver = null;

    private ?string $disk = null;

    private ?string $path = null;

    private ?string $compression = null;

    private ?ExecutionMode $mode = null;

    private ?int $syncRowThreshold = null;

    private ?int $chunkSize = null;

    private ?int $maxRows = null;

    private ?int $maxSnapshotsPerTable = null;

    private ?int $defaultRetentionDays = null;

    private bool $permanentlyLocked = false;

    private ?int $minRetentionDays = null;

    private ?int $maxRetentionDays = null;

    private ?int $expiresAfterDays = null;

    private bool $requirePeriodLabel = true;

    private bool $requireAttestationNote = false;

    /** @var list<string> */
    private array $signOffRoles = [];

    private int $requiredSignOffs = 1;

    /** @var list<string> */
    private array $allowedSignOffRoles = [];

    private bool $distinctSignOffRoles = false;

    private bool $allowAdditionalSignOffs = true;

    private bool $disallowCreatorSignOff = false;

    private ?MakerCheckerGuard $makerChecker = null;

    private ?Closure $signOffApprovalHook = null;

    private MaskedColumnPolicy $maskedColumnPolicy = MaskedColumnPolicy::Redacted;

    private bool $enforceViewerColumnVisibility = true;

    /** @var list<string> */
    private array $excludedColumns = [];

    private ?bool $blockTamperedReads = null;

    private bool $includeVerificationHeader = true;

    private bool $allowExport = true;

    /** @var list<string> */
    private array $exportFormats = ['csv', 'xlsx'];

    private bool $allowLiveDiff = true;

    private ?int $maxDiffRows = null;

    private ?string $queue = null;

    private ?string $queueConnection = null;

    private bool|Closure $authorizeCreate = true;

    private bool $explicitAuthorizeCreate = false;

    private bool|Closure $authorizeView = true;

    private bool $explicitAuthorizeView = false;

    private bool|Closure $authorizeSignOff = true;

    private bool $explicitAuthorizeSignOff = false;

    private bool|Closure $authorizeDelete = true;

    private bool $explicitAuthorizeDelete = false;

    private function __construct() {}

    public static function make(): self
    {
        return new self;
    }

    public function enabled(bool $enabled = true): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function storeDriver(?string $driver): self
    {
        $this->storeDriver = $driver !== null && trim($driver) !== '' ? strtolower(trim($driver)) : null;

        return $this;
    }

    public function getStoreDriver(): ?string
    {
        return $this->storeDriver;
    }

    public function blobDriver(?string $driver): self
    {
        $this->blobDriver = $driver !== null && trim($driver) !== '' ? strtolower(trim($driver)) : null;

        return $this;
    }

    public function getBlobDriver(): ?string
    {
        return $this->blobDriver;
    }

    public function disk(?string $disk): self
    {
        $this->disk = $disk !== null && trim($disk) !== '' ? trim($disk) : null;

        return $this;
    }

    public function getDisk(): ?string
    {
        return $this->disk ?? ContainerConfig::nullableString('tabula.frozen_snapshots.blob.disk');
    }

    public function path(?string $path): self
    {
        $this->path = $path !== null && trim($path) !== '' ? trim($path, '/') : null;

        return $this;
    }

    public function getPath(): string
    {
        return $this->path ?? trim(ContainerConfig::string('tabula.frozen_snapshots.blob.path', 'tabula/frozen-snapshots'), '/');
    }

    public function compression(string $compression): self
    {
        $normalized = strtolower(trim($compression));
        $this->compression = in_array($normalized, ['gzip', 'none'], true) ? $normalized : 'gzip';

        return $this;
    }

    public function getCompression(): string
    {
        $configured = $this->compression ?? strtolower(ContainerConfig::string('tabula.frozen_snapshots.blob.compression', 'gzip'));

        return in_array($configured, ['gzip', 'none'], true) ? $configured : 'gzip';
    }

    public function mode(ExecutionMode $mode): self
    {
        $this->mode = $mode;

        return $this;
    }

    public function getMode(): ExecutionMode
    {
        if ($this->mode !== null) {
            return $this->mode;
        }

        $configured = strtolower(ContainerConfig::string('tabula.frozen_snapshots.mode', 'auto'));

        return ExecutionMode::tryFrom($configured) ?? ExecutionMode::Auto;
    }

    public function syncRowThreshold(int $rows): self
    {
        $this->syncRowThreshold = max(0, $rows);

        return $this;
    }

    public function getSyncRowThreshold(): int
    {
        return $this->syncRowThreshold
            ?? ContainerConfig::int('tabula.frozen_snapshots.sync_row_threshold', 2000, 0);
    }

    public function chunkSize(int $size): self
    {
        $this->chunkSize = max(1, $size);

        return $this;
    }

    public function getChunkSize(): int
    {
        return $this->chunkSize
            ?? ContainerConfig::int('tabula.frozen_snapshots.chunk_size', 500, 1);
    }

    public function maxRows(int $maxRows): self
    {
        $this->maxRows = max(1, $maxRows);

        return $this;
    }

    public function getMaxRows(): int
    {
        $configured = $this->maxRows ?? ContainerConfig::int('tabula.frozen_snapshots.max_rows', 50000, 1);
        $hardMax = ContainerConfig::int('tabula.frozen_snapshots.hard_max_rows', 250000, 1);

        return min($configured, $hardMax);
    }

    public function maxSnapshotsPerTable(?int $max): self
    {
        $this->maxSnapshotsPerTable = $max !== null ? max(1, $max) : null;

        return $this;
    }

    public function getMaxSnapshotsPerTable(): ?int
    {
        return $this->maxSnapshotsPerTable
            ?? $this->nullableConfigInt('tabula.frozen_snapshots.max_snapshots_per_table', 1);
    }

    public function retainForDays(?int $days): self
    {
        $this->defaultRetentionDays = $days !== null ? max(0, $days) : null;

        return $this;
    }

    public function getDefaultRetentionDays(): ?int
    {
        return $this->defaultRetentionDays
            ?? $this->nullableConfigInt('tabula.frozen_snapshots.default_retention_days', 0);
    }

    private function nullableConfigInt(string $key, int $min): ?int
    {
        $raw = ContainerConfig::get($key);

        if (is_int($raw) || is_numeric($raw)) {
            return max($min, (int) $raw);
        }

        return null;
    }

    public function immutableForever(bool $locked = true): self
    {
        $this->permanentlyLocked = $locked;

        return $this;
    }

    public function isPermanentlyLocked(): bool
    {
        return $this->permanentlyLocked;
    }

    public function retentionBounds(?int $minDays, ?int $maxDays): self
    {
        $this->minRetentionDays = $minDays !== null ? max(0, $minDays) : null;
        $this->maxRetentionDays = $maxDays !== null ? max(0, $maxDays) : null;

        return $this;
    }

    public function getMinRetentionDays(): ?int
    {
        return $this->minRetentionDays;
    }

    public function getMaxRetentionDays(): ?int
    {
        return $this->maxRetentionDays;
    }

    public function expiresAfterDays(?int $days): self
    {
        $this->expiresAfterDays = $days !== null ? max(1, $days) : null;

        return $this;
    }

    public function getExpiresAfterDays(): ?int
    {
        return $this->expiresAfterDays;
    }

    public function requirePeriodLabel(bool $required = true): self
    {
        $this->requirePeriodLabel = $required;

        return $this;
    }

    public function requiresPeriodLabel(): bool
    {
        return $this->requirePeriodLabel;
    }

    public function requireAttestationNote(bool $required = true): self
    {
        $this->requireAttestationNote = $required;

        return $this;
    }

    public function requiresAttestationNote(): bool
    {
        return $this->requireAttestationNote;
    }

    /**
     * @param  list<string>  $roles
     */
    public function signOffRoles(array $roles): self
    {
        $clean = [];

        foreach ($roles as $role) {
            $trimmed = trim((string) $role);

            if ($trimmed !== '' && ! in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
            }
        }

        $this->signOffRoles = $clean;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getSignOffRoles(): array
    {
        return $this->signOffRoles;
    }

    /**
     * @param  list<string>  $allowedRoles
     */
    public function requiredSignOffs(int $count = 1, array $allowedRoles = [], bool $distinctRoles = false): self
    {
        $this->requiredSignOffs = max(1, $count);
        $this->distinctSignOffRoles = $distinctRoles;

        $clean = [];

        foreach ($allowedRoles as $role) {
            $trimmed = trim((string) $role);

            if ($trimmed !== '' && ! in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
            }
        }

        $this->allowedSignOffRoles = $clean;

        if ($clean !== [] && $this->signOffRoles === []) {
            $this->signOffRoles = $clean;
        }

        return $this;
    }

    public function getRequiredSignOffCount(): int
    {
        return $this->requiredSignOffs;
    }

    /**
     * @return list<string>
     */
    public function getAllowedSignOffRolesForQuorum(): array
    {
        return $this->allowedSignOffRoles !== [] ? $this->allowedSignOffRoles : $this->signOffRoles;
    }

    public function requiresDistinctSignOffRoles(): bool
    {
        return $this->distinctSignOffRoles;
    }

    public function allowAdditionalSignOffs(bool $allow = true): self
    {
        $this->allowAdditionalSignOffs = $allow;

        return $this;
    }

    public function allowsAdditionalSignOffs(): bool
    {
        return $this->allowAdditionalSignOffs;
    }

    public function disallowCreatorSignOff(bool $enabled = true): self
    {
        $this->disallowCreatorSignOff = $enabled;

        return $this;
    }

    public function disallowsCreatorSignOff(): bool
    {
        return $this->disallowCreatorSignOff;
    }

    public function makerChecker(?MakerCheckerGuard $guard): self
    {
        $this->makerChecker = $guard;

        return $this;
    }

    public function getMakerChecker(): ?MakerCheckerGuard
    {
        return $this->makerChecker;
    }

    public function onSignOffApprovalHook(?Closure $callback): self
    {
        $this->signOffApprovalHook = $callback;

        return $this;
    }

    public function getSignOffApprovalHook(): ?Closure
    {
        return $this->signOffApprovalHook;
    }

    public function maskedColumnPolicy(MaskedColumnPolicy $policy): self
    {
        $this->maskedColumnPolicy = $policy;

        return $this;
    }

    public function getMaskedColumnPolicy(): MaskedColumnPolicy
    {
        return $this->maskedColumnPolicy;
    }

    public function enforceViewerColumnVisibility(bool $enforce = true): self
    {
        $this->enforceViewerColumnVisibility = $enforce;

        return $this;
    }

    public function enforcesViewerColumnVisibility(): bool
    {
        return $this->enforceViewerColumnVisibility;
    }

    /**
     * @param  list<string>  $columns
     */
    public function excludeColumns(array $columns): self
    {
        $clean = [];

        foreach ($columns as $col) {
            $trimmed = trim((string) $col);

            if ($trimmed !== '' && ! in_array($trimmed, $clean, true)) {
                $clean[] = $trimmed;
            }
        }

        $this->excludedColumns = $clean;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getExcludedColumns(): array
    {
        return $this->excludedColumns;
    }

    public function blockTamperedReads(bool $block = true): self
    {
        $this->blockTamperedReads = $block;

        return $this;
    }

    public function blocksTamperedReads(): bool
    {
        return $this->blockTamperedReads
            ?? ContainerConfig::bool('tabula.frozen_snapshots.block_tampered_reads', false);
    }

    public function includeVerificationHeader(bool $include = true): self
    {
        $this->includeVerificationHeader = $include;

        return $this;
    }

    public function includesVerificationHeader(): bool
    {
        return $this->includeVerificationHeader;
    }

    /**
     * @param  list<string>  $formats
     */
    public function allowExport(bool $allow = true, array $formats = ['csv', 'xlsx']): self
    {
        $this->allowExport = $allow;
        $clean = [];

        foreach ($formats as $format) {
            $normalized = strtolower(trim((string) $format));

            if ($normalized !== '' && ! in_array($normalized, $clean, true)) {
                $clean[] = $normalized;
            }
        }

        $this->exportFormats = $clean !== [] ? $clean : ['csv', 'xlsx'];

        return $this;
    }

    public function allowsExport(): bool
    {
        return $this->allowExport;
    }

    /**
     * @return list<string>
     */
    public function getExportFormats(): array
    {
        return $this->allowExport ? $this->exportFormats : [];
    }

    public function allowLiveDiff(bool $allow = true, int $maxDiffRows = 5000): self
    {
        $this->allowLiveDiff = $allow;
        $this->maxDiffRows = max(1, $maxDiffRows);

        return $this;
    }

    public function allowsLiveDiff(): bool
    {
        return $this->allowLiveDiff;
    }

    public function getMaxDiffRows(): int
    {
        return $this->maxDiffRows
            ?? ContainerConfig::int('tabula.frozen_snapshots.max_diff_rows', 5000, 1);
    }

    public function queue(?string $queue, ?string $connection = null): self
    {
        $this->queue = $queue !== null && trim($queue) !== '' ? trim($queue) : null;
        $this->queueConnection = $connection !== null && trim($connection) !== '' ? trim($connection) : null;

        return $this;
    }

    public function getQueue(): string
    {
        return $this->queue
            ?? ContainerConfig::string('tabula.frozen_snapshots.queue.queue', 'default');
    }

    public function getQueueConnection(): ?string
    {
        return $this->queueConnection
            ?? ContainerConfig::nullableString('tabula.frozen_snapshots.queue.connection');
    }

    public function authorizeCreate(bool|Closure $callback): self
    {
        $this->authorizeCreate = $callback;
        $this->explicitAuthorizeCreate = true;

        return $this;
    }

    public function hasExplicitAuthorizeCreate(): bool
    {
        return $this->explicitAuthorizeCreate;
    }

    public function isCreateAuthorized(Request $request): bool
    {
        return $this->evaluateAuthCallback($this->authorizeCreate, $request);
    }

    public function authorizeView(bool|Closure $callback): self
    {
        $this->authorizeView = $callback;
        $this->explicitAuthorizeView = true;

        return $this;
    }

    public function hasExplicitAuthorizeView(): bool
    {
        return $this->explicitAuthorizeView;
    }

    public function isViewAuthorized(Request $request, ?FrozenSnapshotRecord $snapshot = null): bool
    {
        return $this->evaluateAuthCallback($this->authorizeView, $request, $snapshot);
    }

    public function authorizeSignOff(bool|Closure $callback): self
    {
        $this->authorizeSignOff = $callback;
        $this->explicitAuthorizeSignOff = true;

        return $this;
    }

    public function hasExplicitAuthorizeSignOff(): bool
    {
        return $this->explicitAuthorizeSignOff;
    }

    public function isSignOffAuthorized(Request $request, ?FrozenSnapshotRecord $snapshot = null): bool
    {
        return $this->evaluateAuthCallback($this->authorizeSignOff, $request, $snapshot);
    }

    public function authorizeDelete(bool|Closure $callback): self
    {
        $this->authorizeDelete = $callback;
        $this->explicitAuthorizeDelete = true;

        return $this;
    }

    public function hasExplicitAuthorizeDelete(): bool
    {
        return $this->explicitAuthorizeDelete;
    }

    public function isDeleteAuthorized(Request $request, ?FrozenSnapshotRecord $snapshot = null): bool
    {
        return $this->evaluateAuthCallback($this->authorizeDelete, $request, $snapshot);
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchemaArray(
        bool $canCreate,
        bool $canView,
        bool $canSignOff,
        bool $canDelete,
    ): array {
        return [
            'can_create' => $canCreate,
            'can_view' => $canView,
            'can_sign_off' => $canSignOff,
            'can_delete' => $canDelete,
            'can_export' => $this->allowExport,
            'export_formats' => $this->getExportFormats(),
            'can_diff_live' => $this->allowLiveDiff,
            'require_period_label' => $this->requirePeriodLabel,
            'require_attestation_note' => $this->requireAttestationNote,
            'sign_off_roles' => $this->getSignOffRoles(),
            'required_sign_offs' => $this->requiredSignOffs,
            'disallow_creator_sign_off' => $this->disallowCreatorSignOff || $this->makerChecker !== null,
            'default_retention_days' => $this->getDefaultRetentionDays(),
            'is_permanently_locked' => $this->permanentlyLocked,
            'max_rows' => $this->getMaxRows(),
        ];
    }

    private function evaluateAuthCallback(
        bool|Closure $callback,
        Request $request,
        ?FrozenSnapshotRecord $snapshot = null,
    ): bool {
        if (is_bool($callback)) {
            return $callback;
        }

        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) $callback();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return count($params) >= 2
                ? (bool) $callback($request->user(), $snapshot, $request)
                : (bool) $callback($request->user());
        }

        return count($params) >= 2
            ? (bool) $callback($request, $snapshot)
            : (bool) $callback($request);
    }
}
