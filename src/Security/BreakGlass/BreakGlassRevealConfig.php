<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use Tabula\Columns\Column;
use Tabula\Support\ContainerConfig;

/**
 * Fluent opt-in configuration for break-glass PII unmasking on MaskedTextCell.
 */
final class BreakGlassRevealConfig
{
    protected bool|Closure|null $authorize = null;

    protected ?Closure $authorizeMany = null;

    protected string $policyAbility = 'revealMaskedValue';

    protected ?int $ttlSeconds = null;

    protected ?bool $reasonRequired = null;

    protected ?int $reasonMinLength = null;

    protected ?int $reasonMaxLength = null;

    /** @var list<BreakGlassReasonCode>|null */
    protected ?array $reasonCodes = null;

    protected bool $allowCustomNote = true;

    protected bool $allowCopy = false;

    protected bool $auditCopy = true;

    protected ?bool $requireRecentAuth = null;

    protected ?int $stepUpMaxAgeSeconds = null;

    protected ?string $reauthUrl = null;

    protected ?Closure $confirmedAtResolver = null;

    protected bool $rateLimitConfigured = false;

    protected ?int $rateLimitMax = null;

    protected ?int $rateLimitDecaySeconds = null;

    protected ?string $rateLimitScope = null;

    protected ?Closure $rateLimitExempt = null;

    /**
     * @var array{
     *     paramCount: int,
     *     firstIsRequest: bool,
     *     firstIsRow: bool,
     *     firstUntypedRowHint: bool,
     *     secondIsColumn: bool,
     *     thirdIsString: bool,
     * }|null
     */
    private ?array $authorizeMeta = null;

    /**
     * @var array{
     *     paramCount: int,
     *     firstIsRequest: bool,
     *     firstIsRow: bool,
     *     firstUntypedRowHint: bool,
     *     secondIsColumn: bool,
     *     thirdIsString: bool,
     * }|null
     */
    private ?array $rateLimitExemptMeta = null;

    protected bool $blurOnWindowLoseFocus = true;

    protected bool $remaskOnPrint = true;

    protected ?string $auditStoreDriver = null;

    protected ?bool $failClosedOnAuditFailure = null;

    protected bool $maskDeniedAsNotFound = false;

    public static function make(): static
    {
        return new self;
    }

    public function authorize(bool|Closure $callback): static
    {
        $this->authorize = $callback;
        $this->authorizeMeta = null;

        return $this;
    }

    public function authorizeMany(Closure $callback): static
    {
        $this->authorizeMany = $callback;

        return $this;
    }

    public function policyAbility(string $ability): static
    {
        $trimmed = trim($ability);

        if ($trimmed !== '') {
            $this->policyAbility = $trimmed;
        }

        return $this;
    }

    public function ttlSeconds(int $seconds): static
    {
        $this->ttlSeconds = $seconds;

        return $this;
    }

    public function reasonRequired(bool $required = true): static
    {
        $this->reasonRequired = $required;

        return $this;
    }

    public function reasonMinLength(int $length): static
    {
        $this->reasonMinLength = max(0, $length);

        return $this;
    }

    public function reasonMaxLength(int $length): static
    {
        $this->reasonMaxLength = max(1, $length);

        return $this;
    }

    /**
     * @param  array<int|string, BreakGlassReasonCode|string|array{label?: string, requires_note?: bool}>  $codes
     */
    public function reasonCodes(array $codes): static
    {
        $this->reasonCodes = self::normalizeReasonCodes($codes);

        return $this;
    }

    public function allowCustomNote(bool $allow = true): static
    {
        $this->allowCustomNote = $allow;

        return $this;
    }

    public function allowCopy(bool $allow = true, ?bool $auditCopy = null): static
    {
        $this->allowCopy = $allow;

        if ($auditCopy !== null) {
            $this->auditCopy = $auditCopy;
        }

        return $this;
    }

    public function auditCopy(bool $audit = true): static
    {
        $this->auditCopy = $audit;

        return $this;
    }

    public function requireRecentAuth(
        bool $require = true,
        ?int $maxAgeSeconds = null,
        ?string $reauthUrl = null,
        ?Closure $confirmedAtResolver = null,
    ): static {
        $this->requireRecentAuth = $require;

        if ($maxAgeSeconds !== null) {
            $this->stepUpMaxAgeSeconds = max(1, $maxAgeSeconds);
        }

        if ($reauthUrl !== null) {
            $this->reauthUrl = $reauthUrl;
        }

        if ($confirmedAtResolver !== null) {
            $this->confirmedAtResolver = $confirmedAtResolver;
        }

        return $this;
    }

    public function stepUpMaxAgeSeconds(int $seconds): static
    {
        $this->stepUpMaxAgeSeconds = max(1, $seconds);

        return $this;
    }

    public function reauthUrl(?string $url): static
    {
        $this->reauthUrl = $url !== null && trim($url) !== '' ? trim($url) : null;

        return $this;
    }

    public function confirmedAtResolver(?Closure $resolver): static
    {
        $this->confirmedAtResolver = $resolver;

        return $this;
    }

    public function rateLimit(?int $maxReveals, ?int $decaySeconds = null, ?string $scope = null): static
    {
        $this->rateLimitConfigured = true;
        $this->rateLimitMax = $maxReveals !== null ? max(0, $maxReveals) : null;

        if ($decaySeconds !== null) {
            $this->rateLimitDecaySeconds = max(1, $decaySeconds);
        }

        if ($scope !== null && trim($scope) !== '') {
            $this->rateLimitScope = trim($scope);
        }

        return $this;
    }

    public function withoutRateLimit(): static
    {
        return $this->rateLimit(null);
    }

    public function exemptFromRateLimit(Closure $callback): static
    {
        $this->rateLimitExempt = $callback;
        $this->rateLimitExemptMeta = null;

        return $this;
    }

    public function blurOnWindowLoseFocus(bool $enabled = true): static
    {
        $this->blurOnWindowLoseFocus = $enabled;

        return $this;
    }

    public function remaskOnPrint(bool $enabled = true): static
    {
        $this->remaskOnPrint = $enabled;

        return $this;
    }

    public function auditStore(?string $driver): static
    {
        $this->auditStoreDriver = $driver !== null && trim($driver) !== '' ? trim($driver) : null;

        return $this;
    }

    public function failClosedOnAuditFailure(?bool $failClosed = true): static
    {
        $this->failClosedOnAuditFailure = $failClosed;

        return $this;
    }

    public function maskDeniedAsNotFound(bool $mask = true): static
    {
        $this->maskDeniedAsNotFound = $mask;

        return $this;
    }

    public function hasExplicitAuthorize(): bool
    {
        return $this->authorize !== null || $this->authorizeMany !== null;
    }

    public function hasAuthorizeMany(): bool
    {
        return $this->authorizeMany !== null;
    }

    public function getPolicyAbility(): string
    {
        return $this->policyAbility;
    }

    public function getTtlSeconds(): int
    {
        $defaultTtl = ContainerConfig::int('tabula.security.break_glass.default_ttl_seconds', 30, 1);
        $maxTtl = ContainerConfig::int('tabula.security.break_glass.max_ttl_seconds', 300, 1);
        $requested = $this->ttlSeconds ?? $defaultTtl;

        return max(1, min($maxTtl, $requested));
    }

    public function allowsCopy(): bool
    {
        return $this->allowCopy;
    }

    public function auditsCopy(): bool
    {
        return $this->auditCopy;
    }

    public function requiresRecentAuth(): bool
    {
        if ($this->requireRecentAuth !== null) {
            return $this->requireRecentAuth;
        }

        if ($this->confirmedAtResolver !== null) {
            return true;
        }

        return ContainerConfig::bool('tabula.security.break_glass.step_up.enabled', false);
    }

    public function getStepUpMaxAgeSeconds(): int
    {
        return $this->stepUpMaxAgeSeconds
            ?? ContainerConfig::int('tabula.security.break_glass.step_up.max_age_seconds', 900, 1);
    }

    public function getReauthUrl(): ?string
    {
        return $this->reauthUrl
            ?? ContainerConfig::nullableString('tabula.security.break_glass.step_up.reauth_url');
    }

    public function getConfirmedAtResolver(): ?Closure
    {
        return $this->confirmedAtResolver;
    }

    public function getAuditStoreDriver(): ?string
    {
        return $this->auditStoreDriver;
    }

    public function shouldFailClosedOnAuditFailure(): bool
    {
        return $this->failClosedOnAuditFailure ?? true;
    }

    public function shouldMaskDeniedAsNotFound(): bool
    {
        return $this->maskDeniedAsNotFound;
    }

    public function isExemptFromRateLimit(Request $request, mixed $row = null): bool
    {
        if ($this->rateLimitExempt === null) {
            return false;
        }

        $meta = $this->rateLimitExemptMeta ??= self::describeCallback($this->rateLimitExempt, $request);

        return $this->invokeRowCallback($this->rateLimitExempt, $meta, $request, $row, null);
    }

    /**
     * Resolve effective justification validation rules combining instance overrides and global config defaults.
     *
     * @return array{
     *     reason_required: bool,
     *     reason_min_length: int,
     *     reason_max_length: int,
     *     reason_codes: list<BreakGlassReasonCode>,
     *     allow_custom_note: bool,
     * }
     */
    public function resolveReasonRules(): array
    {
        $required = $this->reasonRequired ?? ContainerConfig::bool('tabula.security.break_glass.reason_required', true);
        $minLength = $this->reasonMinLength ?? ContainerConfig::int('tabula.security.break_glass.reason_min_length', 10, 0);
        $maxLength = $this->reasonMaxLength ?? ContainerConfig::int('tabula.security.break_glass.reason_max_length', 500, 1);
        $maxLength = max(1, $minLength, $maxLength);

        $reasonCodes = $this->reasonCodes;

        if ($reasonCodes === null) {
            /** @var array<int|string, BreakGlassReasonCode|string|array{label?: string, requires_note?: bool}> $configured */
            $configured = ContainerConfig::array('tabula.security.break_glass.reason_codes');
            $reasonCodes = self::normalizeReasonCodes($configured);
        }

        if (! $this->allowCustomNote) {
            $reasonCodes = array_values(array_map(
                static fn (BreakGlassReasonCode $code): BreakGlassReasonCode => $code->requiresNote
                    ? new BreakGlassReasonCode($code->code, $code->label, false)
                    : $code,
                $reasonCodes,
            ));
        }

        return [
            'reason_required' => $required,
            'reason_min_length' => $minLength,
            'reason_max_length' => $maxLength,
            'reason_codes' => $reasonCodes,
            'allow_custom_note' => $this->allowCustomNote,
        ];
    }

    /**
     * @return array{max: int|null, decay_seconds: int, scope: string}|null
     */
    public function resolveRateLimit(): ?array
    {
        $driver = ContainerConfig::string('tabula.security.break_glass.rate_limit.driver', 'cache');

        if ($driver === 'null') {
            return null;
        }

        $defaultMaxRaw = ContainerConfig::get('tabula.security.break_glass.rate_limit.max_reveals', 20);
        $defaultMax = is_numeric($defaultMaxRaw) ? max(0, (int) $defaultMaxRaw) : null;
        $defaultDecay = ContainerConfig::int('tabula.security.break_glass.rate_limit.decay_seconds', 3600, 1);
        $defaultScope = ContainerConfig::string('tabula.security.break_glass.rate_limit.scope', 'user_table');

        if ($this->rateLimitConfigured) {
            if ($this->rateLimitMax === null) {
                return null;
            }

            return [
                'max' => $this->rateLimitMax,
                'decay_seconds' => $this->rateLimitDecaySeconds ?? $defaultDecay,
                'scope' => $this->rateLimitScope ?? $defaultScope,
            ];
        }

        if ($defaultMax === null) {
            return null;
        }

        return [
            'max' => $defaultMax,
            'decay_seconds' => $defaultDecay,
            'scope' => $defaultScope,
        ];
    }

    /**
     * Evaluate explicit break-glass authorization at schema level (without a row model).
     *
     * @param  Column<mixed>|null  $column
     */
    public function isAuthorizedForSchema(Request $request, ?Column $column = null): bool
    {
        if ($this->authorize === null) {
            return $this->authorizeMany !== null;
        }

        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        $meta = $this->authorizeMeta ??= self::describeCallback($this->authorize, $request);

        if ($meta['paramCount'] === 0) {
            return (bool) ($this->authorize)();
        }

        if ($meta['paramCount'] === 1 && $meta['firstIsRequest']) {
            return (bool) ($this->authorize)($request);
        }

        if ($meta['paramCount'] === 2 && $meta['firstIsRequest'] && $meta['secondIsColumn']) {
            return (bool) ($this->authorize)($request, $column);
        }

        return true;
    }

    /**
     * Evaluate explicit break-glass authorization for a specific row and optional column.
     *
     * @param  Column<mixed>|null  $column
     */
    public function isAuthorized(Request $request, mixed $row = null, ?Column $column = null): bool
    {
        if ($this->authorize === null) {
            if ($this->authorizeMany !== null && $row !== null) {
                return $this->resolveFromBatch($request, $row);
            }

            return false;
        }

        if (is_bool($this->authorize)) {
            if (! $this->authorize) {
                return false;
            }

            if ($this->authorizeMany !== null && $row !== null) {
                return $this->resolveFromBatch($request, $row);
            }

            return true;
        }

        $meta = $this->authorizeMeta ??= self::describeCallback($this->authorize, $request);

        return $this->invokeRowCallback($this->authorize, $meta, $request, $row, $column);
    }

    /**
     * @param  Collection<int, mixed>  $rows
     * @return array<string|int, bool>
     */
    public function evaluateAuthorizeMany(Request $request, Collection $rows): array
    {
        if ($this->authorizeMany === null) {
            return [];
        }

        $result = ($this->authorizeMany)($request, $rows);

        return is_array($result) ? $result : [];
    }

    /**
     * Serialize non-sensitive break-glass schema configuration for the frontend modal and cell UI.
     *
     * @return array{
     *     ttl_seconds: int,
     *     reason_required: bool,
     *     reason_min_length: int,
     *     reason_max_length: int,
     *     reason_codes: list<array{code: string, label: string, requires_note: bool}>,
     *     allow_custom_note: bool,
     *     allow_copy: bool,
     *     audit_copy: bool,
     *     require_recent_auth: bool,
     *     rate_limit: array{max: int|null, decay_seconds: int, scope: string}|null,
     *     blur_on_window_lose_focus: bool,
     *     remask_on_print: bool,
     * }
     */
    public function toSchema(Request $request): array
    {
        $rules = $this->resolveReasonRules();

        return [
            'ttl_seconds' => $this->getTtlSeconds(),
            'reason_required' => $rules['reason_required'],
            'reason_min_length' => $rules['reason_min_length'],
            'reason_max_length' => $rules['reason_max_length'],
            'reason_codes' => array_values(array_map(
                static fn (BreakGlassReasonCode $code): array => $code->toArray(),
                $rules['reason_codes'],
            )),
            'allow_custom_note' => $rules['allow_custom_note'],
            'allow_copy' => $this->allowCopy,
            'audit_copy' => $this->auditCopy,
            'require_recent_auth' => $this->requiresRecentAuth(),
            'rate_limit' => $this->resolveRateLimit(),
            'blur_on_window_lose_focus' => $this->blurOnWindowLoseFocus,
            'remask_on_print' => $this->remaskOnPrint,
        ];
    }

    /**
     * @param  array{
     *     paramCount: int,
     *     firstIsRequest: bool,
     *     firstIsRow: bool,
     *     firstUntypedRowHint: bool,
     *     secondIsColumn: bool,
     *     thirdIsString: bool,
     * }  $meta
     * @param  Column<mixed>|null  $column
     */
    private function invokeRowCallback(
        Closure $callback,
        array $meta,
        Request $request,
        mixed $row,
        ?Column $column,
    ): bool {
        if ($meta['paramCount'] === 0) {
            return (bool) $callback();
        }

        $rowFirst = $meta['firstIsRow'] || $meta['firstUntypedRowHint'];

        if ($meta['paramCount'] === 1) {
            return $rowFirst
                ? (bool) $callback($row)
                : (bool) $callback($request);
        }

        if ($meta['paramCount'] === 2) {
            if ($rowFirst) {
                return $meta['secondIsColumn']
                    ? (bool) $callback($row, $column)
                    : (bool) $callback($row, $request);
            }

            return $meta['secondIsColumn']
                ? (bool) $callback($request, $column)
                : (bool) $callback($request, $row);
        }

        $thirdArg = $meta['thirdIsString'] ? $column?->getKey() : $column;

        return $rowFirst
            ? (bool) $callback($row, $request, $thirdArg)
            : (bool) $callback($request, $row, $thirdArg);
    }

    /**
     * @return array{
     *     paramCount: int,
     *     firstIsRequest: bool,
     *     firstIsRow: bool,
     *     firstUntypedRowHint: bool,
     *     secondIsColumn: bool,
     *     thirdIsString: bool,
     * }
     */
    private static function describeCallback(Closure $callback, Request $request): array
    {
        $params = (new ReflectionFunction($callback))->getParameters();
        $paramCount = count($params);

        if ($paramCount === 0) {
            return [
                'paramCount' => 0,
                'firstIsRequest' => false,
                'firstIsRow' => false,
                'firstUntypedRowHint' => false,
                'secondIsColumn' => false,
                'thirdIsString' => false,
            ];
        }

        $firstType = $params[0]->getType();
        $firstIsRequest = false;
        $firstIsRow = false;

        if ($firstType instanceof ReflectionNamedType) {
            $firstIsRequest = $firstType->getName() === Request::class || is_a($request, $firstType->getName());
            $firstIsRow = ! $firstIsRequest;
        } elseif ($firstType instanceof ReflectionUnionType) {
            foreach ($firstType->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType
                    && ($member->getName() === Request::class || is_a($request, $member->getName()))
                ) {
                    $firstIsRequest = true;

                    break;
                }
            }

            $firstIsRow = ! $firstIsRequest;
        }

        $firstUntypedRowHint = $firstType === null
            && in_array(strtolower($params[0]->getName()), ['row', 'model', 'record', 'item', 'entry', 'entity'], true);

        return [
            'paramCount' => $paramCount,
            'firstIsRequest' => $firstIsRequest,
            'firstIsRow' => $firstIsRow,
            'firstUntypedRowHint' => $firstUntypedRowHint,
            'secondIsColumn' => $paramCount >= 2 && self::isColumnParameter($params[1]),
            'thirdIsString' => $paramCount >= 3 && self::isStringParameter($params[2]),
        ];
    }

    private function resolveFromBatch(Request $request, mixed $row): bool
    {
        $map = $this->evaluateAuthorizeMany($request, new Collection([$row]));
        $key = $row instanceof Model ? $row->getKey() : data_get($row, 'id');

        if (! is_int($key) && ! is_string($key)) {
            return false;
        }

        return (bool) ($map[$key] ?? ($map[(string) $key] ?? false));
    }

    /**
     * @param  array<int|string, BreakGlassReasonCode|string|array{label?: string, requires_note?: bool}>  $codes
     * @return list<BreakGlassReasonCode>
     */
    private static function normalizeReasonCodes(array $codes): array
    {
        $normalized = [];

        foreach ($codes as $key => $entry) {
            if ($entry instanceof BreakGlassReasonCode) {
                if ($entry->code !== '') {
                    $normalized[$entry->code] = $entry;
                }

                continue;
            }

            if (is_int($key) && is_string($entry)) {
                $code = trim($entry);

                if ($code !== '') {
                    $normalized[$code] = new BreakGlassReasonCode($code, Str::headline($code), false);
                }

                continue;
            }

            $code = trim((string) $key);

            if ($code === '') {
                continue;
            }

            if (is_array($entry)) {
                $label = trim((string) ($entry['label'] ?? Str::headline($code)));
                $requiresNote = (bool) ($entry['requires_note'] ?? false);
                $normalized[$code] = new BreakGlassReasonCode($code, $label !== '' ? $label : $code, $requiresNote);
            } else {
                $label = trim((string) $entry);
                $normalized[$code] = new BreakGlassReasonCode($code, $label !== '' ? $label : $code, false);
            }
        }

        return array_values($normalized);
    }

    private static function isColumnParameter(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType && is_a($type->getName(), Column::class, true);
    }

    private static function isStringParameter(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType && $type->getName() === 'string';
    }
}
