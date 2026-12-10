<?php

declare(strict_types=1);

namespace Tabula\History;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Approvals\ApprovalChain;
use Tabula\Columns\Column;
use Tabula\Support\ContainerConfig;

/**
 * Fluent per-table configuration builder for opt-in field-level change history, point-in-time diffing, and field revert.
 */
final class ChangeHistoryConfig
{
    public const int MAX_PER_PAGE = 100;

    public const int DEFAULT_PER_PAGE = 20;

    public const int MAX_SNAPSHOT_WALK_ENTRIES = 500;

    public const int HARD_MAX_SNAPSHOT_WALK_ENTRIES = 2000;

    /** @var list<string> */
    private const array VALID_DRAWER_WIDTHS = ['md', 'lg', 'xl', '2xl'];

    private bool $enabled = true;

    private ?string $driver = null;

    /** @var list<string>|null */
    private ?array $onlyColumns = null;

    /** @var list<string> */
    private array $excludedColumns = [];

    /** @var list<string> */
    private array $redactedColumns = [];

    /** @var list<string> */
    private array $includedUnmappedAttributes = [];

    private bool $storeRedactedForSensitive = true;

    private ?Closure $unredactedHistoryAuthorizer = null;

    private bool $recordTabulaWrites = true;

    private bool|Closure $showIp = false;

    private bool|Closure $showUserAgent = false;

    private bool $storeIp = true;

    private bool $storeUserAgent = false;

    private bool $anonymizeIp = false;

    private ?Closure $actorLabelResolver = null;

    private ?Closure $tenantScopeResolver = null;

    private ?Closure $headingResolver = null;

    private int $perPage = self::DEFAULT_PER_PAGE;

    private bool $pointInTimeDiff = true;

    private int $maxSnapshotWalkEntries = self::MAX_SNAPSHOT_WALK_ENTRIES;

    private ?int $retentionDays = null;

    private bool $allowFieldRevert = false;

    /** @var list<string>|null */
    private ?array $revertibleColumns = null;

    private bool $allowVersionRestore = false;

    private bool $requireRevertReason = false;

    private int $revertReasonMinLength = 5;

    private ?Closure $revertWriter = null;

    private ?ApprovalChain $revertApprovalChain = null;

    private ?Closure $revertApprovalCondition = null;

    private bool|Closure $viewAuthorize = true;

    private bool $hasExplicitViewAuthorize = false;

    private bool|Closure $revertAuthorize = true;

    private bool $hasExplicitRevertAuthorize = false;

    private bool $showInRowActionsMenu = true;

    private bool $showInContextMenu = true;

    private string $drawerWidth = 'xl';

    private bool $hideEmptyEntriesAfterFiltering = true;

    private ?string $redactLabel = null;

    private function __construct()
    {
        $this->perPage = max(5, min(self::MAX_PER_PAGE, ContainerConfig::int('tabula.change_history.per_page', self::DEFAULT_PER_PAGE, 1)));
        $this->storeIp = ContainerConfig::bool('tabula.change_history.store_ip', true);
        $this->storeUserAgent = ContainerConfig::bool('tabula.change_history.store_user_agent', false);
        $this->showIp = ContainerConfig::bool('tabula.change_history.show_ip', false);
        $this->showUserAgent = ContainerConfig::bool('tabula.change_history.show_user_agent', false);
        $this->anonymizeIp = ContainerConfig::bool('tabula.change_history.anonymize_ip', false);
        $this->storeRedactedForSensitive = ContainerConfig::bool('tabula.change_history.store_redacted_for_sensitive', true);
        $this->maxSnapshotWalkEntries = max(1, min(self::HARD_MAX_SNAPSHOT_WALK_ENTRIES, ContainerConfig::int('tabula.change_history.max_snapshot_walk_entries', self::MAX_SNAPSHOT_WALK_ENTRIES, 1)));

        $retention = ContainerConfig::get('tabula.change_history.retention_days');
        $this->retentionDays = is_numeric($retention) && (int) $retention >= 1 ? (int) $retention : null;
    }

    public static function make(): self
    {
        return new self;
    }

    public static function fromContainerConfig(): self
    {
        return (new self)
            ->enabled(true)
            ->driver(ContainerConfig::nullableString('tabula.change_history.driver'));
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

    public function driver(?string $driver): self
    {
        $trimmed = $driver !== null ? trim($driver) : null;
        $this->driver = ($trimmed !== null && $trimmed !== '') ? strtolower($trimmed) : null;

        return $this;
    }

    public function getDriver(): ?string
    {
        return $this->driver;
    }

    /**
     * @param  list<string>  $columns
     */
    public function onlyColumns(array $columns): self
    {
        $this->onlyColumns = $this->normalizeStringList($columns);

        return $this;
    }

    /**
     * @return list<string>|null
     */
    public function getOnlyColumns(): ?array
    {
        return $this->onlyColumns;
    }

    /**
     * @param  list<string>  $columns
     */
    public function excludeColumns(array $columns): self
    {
        $this->excludedColumns = $this->normalizeStringList($columns);

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getExcludedColumns(): array
    {
        return $this->excludedColumns;
    }

    /**
     * @param  list<string>  $columns
     */
    public function redactColumns(array $columns): self
    {
        $this->redactedColumns = $this->normalizeStringList($columns);

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getRedactedColumns(): array
    {
        return $this->redactedColumns;
    }

    /**
     * @param  list<string>  $attributes
     */
    public function includeUnmappedAttributes(array $attributes): self
    {
        $this->includedUnmappedAttributes = $this->normalizeStringList($attributes);

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getIncludedUnmappedAttributes(): array
    {
        return $this->includedUnmappedAttributes;
    }

    public function storeRedactedForSensitive(bool $enabled = true): self
    {
        $this->storeRedactedForSensitive = $enabled;

        return $this;
    }

    public function shouldStoreRedactedForSensitive(): bool
    {
        return $this->storeRedactedForSensitive;
    }

    public function allowUnredactedHistory(Closure $authorize): self
    {
        $this->unredactedHistoryAuthorizer = $authorize;

        return $this;
    }

    public function getUnredactedHistoryAuthorizer(): ?Closure
    {
        return $this->unredactedHistoryAuthorizer;
    }

    public function recordTabulaWrites(bool $enabled = true): self
    {
        $this->recordTabulaWrites = $enabled;

        return $this;
    }

    public function shouldRecordTabulaWrites(): bool
    {
        return $this->recordTabulaWrites;
    }

    public function showIp(bool|Closure $enabled = true): self
    {
        $this->showIp = $enabled;

        return $this;
    }

    public function shouldShowIp(Request $request): bool
    {
        if (is_bool($this->showIp)) {
            return $this->showIp;
        }

        return (bool) ($this->showIp)($request);
    }

    public function showUserAgent(bool|Closure $enabled = true): self
    {
        $this->showUserAgent = $enabled;

        return $this;
    }

    public function shouldShowUserAgent(Request $request): bool
    {
        if (is_bool($this->showUserAgent)) {
            return $this->showUserAgent;
        }

        return (bool) ($this->showUserAgent)($request);
    }

    public function storeIp(bool $enabled = true): self
    {
        $this->storeIp = $enabled;

        return $this;
    }

    public function shouldStoreIp(): bool
    {
        return $this->storeIp;
    }

    public function storeUserAgent(bool $enabled = true): self
    {
        $this->storeUserAgent = $enabled;

        return $this;
    }

    public function shouldStoreUserAgent(): bool
    {
        return $this->storeUserAgent;
    }

    public function anonymizeIp(bool $enabled = true): self
    {
        $this->anonymizeIp = $enabled;

        return $this;
    }

    public function shouldAnonymizeIp(): bool
    {
        return $this->anonymizeIp;
    }

    public function actorLabelResolver(?Closure $resolver): self
    {
        $this->actorLabelResolver = $resolver;

        return $this;
    }

    public function getActorLabelResolver(): ?Closure
    {
        return $this->actorLabelResolver;
    }

    public function tenantScopeResolver(?Closure $resolver): self
    {
        $this->tenantScopeResolver = $resolver;

        return $this;
    }

    public function getTenantScopeResolver(): ?Closure
    {
        return $this->tenantScopeResolver;
    }

    public function resolveHeadingUsing(?Closure $resolver): self
    {
        $this->headingResolver = $resolver;

        return $this;
    }

    public function getHeadingResolver(): ?Closure
    {
        return $this->headingResolver;
    }

    public function perPage(int $perPage): self
    {
        $this->perPage = max(5, min(self::MAX_PER_PAGE, $perPage));

        return $this;
    }

    public function getPerPage(): int
    {
        return $this->perPage;
    }

    public function pointInTimeDiff(bool $enabled = true): self
    {
        $this->pointInTimeDiff = $enabled;

        return $this;
    }

    public function allowsPointInTimeDiff(): bool
    {
        return $this->pointInTimeDiff;
    }

    public function maxSnapshotWalkEntries(int $limit): self
    {
        $this->maxSnapshotWalkEntries = max(1, min(self::HARD_MAX_SNAPSHOT_WALK_ENTRIES, $limit));

        return $this;
    }

    public function getMaxSnapshotWalkEntries(): int
    {
        return $this->maxSnapshotWalkEntries;
    }

    public function retentionDays(?int $days): self
    {
        $this->retentionDays = $days !== null ? max(1, $days) : null;

        return $this;
    }

    public function getRetentionDays(): ?int
    {
        return $this->retentionDays;
    }

    /**
     * @param  bool|list<string>  $columns
     */
    public function allowFieldRevert(bool|array $columns = true): self
    {
        if (is_bool($columns)) {
            $this->allowFieldRevert = $columns;
            $this->revertibleColumns = null;

            return $this;
        }

        $normalized = $this->normalizeStringList($columns);
        $this->allowFieldRevert = $normalized !== [];
        $this->revertibleColumns = $normalized;

        return $this;
    }

    public function allowsFieldRevert(): bool
    {
        return $this->allowFieldRevert;
    }

    /**
     * @return list<string>|null
     */
    public function getRevertibleColumns(): ?array
    {
        return $this->revertibleColumns;
    }

    public function allowVersionRestore(bool $enabled = true): self
    {
        $this->allowVersionRestore = $enabled;

        return $this;
    }

    public function allowsVersionRestore(): bool
    {
        return $this->allowVersionRestore;
    }

    public function requireRevertReason(bool $required = true, int $minLength = 5): self
    {
        $this->requireRevertReason = $required;
        $this->revertReasonMinLength = max(1, $minLength);

        return $this;
    }

    public function isRevertReasonRequired(): bool
    {
        return $this->requireRevertReason;
    }

    public function getRevertReasonMinLength(): int
    {
        return $this->revertReasonMinLength;
    }

    public function revertUsing(?Closure $callback): self
    {
        $this->revertWriter = $callback;

        return $this;
    }

    public function getRevertWriter(): ?Closure
    {
        return $this->revertWriter;
    }

    public function routeRevertsThroughApproval(ApprovalChain $chain, ?Closure $when = null): self
    {
        $this->revertApprovalChain = $chain;
        $this->revertApprovalCondition = $when;

        return $this;
    }

    public function getRevertApprovalChain(): ?ApprovalChain
    {
        return $this->revertApprovalChain;
    }

    public function getRevertApprovalCondition(): ?Closure
    {
        return $this->revertApprovalCondition;
    }

    public function viewAuthorize(bool|Closure $authorize): self
    {
        $this->viewAuthorize = $authorize;
        $this->hasExplicitViewAuthorize = true;

        return $this;
    }

    public function hasExplicitViewAuthorize(): bool
    {
        return $this->hasExplicitViewAuthorize;
    }

    public function isViewAuthorized(Request $request, mixed $row = null): bool
    {
        if (is_bool($this->viewAuthorize)) {
            return $this->viewAuthorize;
        }

        return (bool) $this->invokeAuthorizer($this->viewAuthorize, $request, $row);
    }

    public function revertAuthorize(bool|Closure $authorize): self
    {
        $this->revertAuthorize = $authorize;
        $this->hasExplicitRevertAuthorize = true;

        return $this;
    }

    public function hasExplicitRevertAuthorize(): bool
    {
        return $this->hasExplicitRevertAuthorize;
    }

    public function isRevertAuthorized(Request $request, mixed $row = null, ?string $columnKey = null): bool
    {
        if (is_bool($this->revertAuthorize)) {
            return $this->revertAuthorize;
        }

        return (bool) $this->invokeRevertAuthorizer($this->revertAuthorize, $request, $row, $columnKey);
    }

    public function showInRowActionsMenu(bool $enabled = true): self
    {
        $this->showInRowActionsMenu = $enabled;

        return $this;
    }

    public function shouldShowInRowActionsMenu(): bool
    {
        return $this->showInRowActionsMenu;
    }

    public function showInContextMenu(bool $enabled = true): self
    {
        $this->showInContextMenu = $enabled;

        return $this;
    }

    public function shouldShowInContextMenu(): bool
    {
        return $this->showInContextMenu;
    }

    public function drawerWidth(string $width): self
    {
        $normalized = strtolower(trim($width));

        if (! in_array($normalized, self::VALID_DRAWER_WIDTHS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid change history drawerWidth [%s]. Expected one of: %s.',
                $width,
                implode(', ', self::VALID_DRAWER_WIDTHS),
            ));
        }

        $this->drawerWidth = $normalized;

        return $this;
    }

    public function getDrawerWidth(): string
    {
        return $this->drawerWidth;
    }

    public function hideEmptyEntriesAfterFiltering(bool $enabled = true): self
    {
        $this->hideEmptyEntriesAfterFiltering = $enabled;

        return $this;
    }

    public function shouldHideEmptyEntriesAfterFiltering(): bool
    {
        return $this->hideEmptyEntriesAfterFiltering;
    }

    public function redactLabel(?string $label): self
    {
        $trimmed = $label !== null ? trim($label) : null;
        $this->redactLabel = ($trimmed !== null && $trimmed !== '') ? $trimmed : null;

        return $this;
    }

    public function getRedactLabel(): string
    {
        return $this->redactLabel ?? trans('tabula::tabula.history.changed_redacted');
    }

    public function allowsUnredactedHistory(Request $request, mixed $row = null, ?Column $column = null): bool
    {
        if ($this->unredactedHistoryAuthorizer === null) {
            return false;
        }

        return (bool) ($this->unredactedHistoryAuthorizer)($request, $row, $column);
    }

    public function isFieldRevertible(string $field): bool
    {
        if (! $this->allowFieldRevert && ! $this->allowVersionRestore) {
            return false;
        }

        if ($this->revertibleColumns === null) {
            return true;
        }

        return in_array($field, $this->revertibleColumns, true);
    }

    private function invokeAuthorizer(Closure $closure, Request $request, mixed $row): mixed
    {
        $params = (new ReflectionFunction($closure))->getParameters();

        if ($params === []) {
            return $closure();
        }

        if (count($params) === 1) {
            $firstType = $params[0]->getType();

            if ($firstType instanceof ReflectionNamedType && is_a($firstType->getName(), Request::class, true)) {
                return $closure($request);
            }

            if ($row === null && $firstType instanceof ReflectionNamedType && ! $params[0]->allowsNull()) {
                return true;
            }

            return $closure($row);
        }

        if ($row === null && $params[1]->getType() instanceof ReflectionNamedType && ! $params[1]->allowsNull()) {
            return true;
        }

        return $closure($request, $row);
    }

    private function invokeRevertAuthorizer(Closure $closure, Request $request, mixed $row, ?string $columnKey): mixed
    {
        $params = (new ReflectionFunction($closure))->getParameters();

        if ($params === []) {
            return $closure();
        }

        if (count($params) === 1) {
            $firstType = $params[0]->getType();

            if ($firstType instanceof ReflectionNamedType && is_a($firstType->getName(), Request::class, true)) {
                return $closure($request);
            }

            if ($row === null && $firstType instanceof ReflectionNamedType && ! $params[0]->allowsNull()) {
                return true;
            }

            return $closure($row);
        }

        if (count($params) === 2) {
            if ($row === null && $params[1]->getType() instanceof ReflectionNamedType && ! $params[1]->allowsNull()) {
                return true;
            }

            return $closure($request, $row);
        }

        if ($row === null && $params[1]->getType() instanceof ReflectionNamedType && ! $params[1]->allowsNull()) {
            return true;
        }

        return $closure($request, $row, $columnKey);
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return list<string>
     */
    private function normalizeStringList(array $values): array
    {
        $normalized = [];

        foreach ($values as $value) {
            if (! is_scalar($value)) {
                continue;
            }

            $trimmed = trim((string) $value);

            if ($trimmed !== '' && ! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        return $normalized;
    }
}
