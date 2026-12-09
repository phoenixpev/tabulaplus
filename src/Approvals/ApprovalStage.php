<?php

declare(strict_types=1);

namespace Tabula\Approvals;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;

/**
 * Declarative stage definition inside a multi-stage ApprovalChain.
 */
final class ApprovalStage
{
    private string $label;

    private ?Closure $whenCondition = null;

    private ?Closure $authorizeCallback = null;

    private ?string $authorizeAbility = null;

    /** @var list<string> */
    private array $authorizeRoles = [];

    private ?Closure $scopeQueryCallback = null;

    private int $minApprovals = 1;

    private int|float|Closure|null $slaHours = null;

    private ?Closure $onOverdueCallback = null;

    private bool $allowReturnToPrevious = false;

    private ?string $returnToStageKey = null;

    private bool $requireCommentOnApprove = false;

    private bool $requireCommentOnReject = true;

    /** @var array<string, mixed> */
    private array $meta = [];

    private function __construct(
        private readonly string $key,
        ?string $label = null,
    ) {
        $this->label = $label ?? Str::headline($key);
    }

    public static function make(string $key, ?string $label = null): self
    {
        return new self($key, $label);
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    /**
     * @param  Closure(mixed, Request): bool  $condition
     */
    public function when(Closure $condition): self
    {
        $this->whenCondition = $condition;

        return $this;
    }

    public function isApplicable(mixed $row, Request $request): bool
    {
        if ($this->whenCondition === null) {
            return true;
        }

        $ref = new ReflectionFunction($this->whenCondition);
        $params = $ref->getParameters();

        if ($params === []) {
            return (bool) ($this->whenCondition)();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() === Request::class) {
            return (bool) ($this->whenCondition)($request, $row);
        }

        return (bool) ($this->whenCondition)($row, $request);
    }

    /**
     * @param  Closure(Request, mixed, ?DelegationResolution): bool  $callback
     */
    public function authorize(Closure $callback): self
    {
        $this->authorizeCallback = $callback;

        return $this;
    }

    public function authorizeAbility(string $ability): self
    {
        $this->authorizeAbility = $ability;

        return $this;
    }

    /**
     * @param  string|list<string>  $roles
     */
    public function authorizeRole(string|array $roles): self
    {
        $list = is_array($roles) ? $roles : [$roles];
        $this->authorizeRoles = array_values(array_filter(array_map('strval', $list), static fn (string $v): bool => $v !== ''));

        return $this;
    }

    /**
     * Optional SQL scope used by TableTab::pendingMyApproval() / ApprovalFilter for row-dependent stages.
     *
     * @param  Closure(Builder<Model>, Request, list<string>): void  $callback
     */
    public function scopeQuery(Closure $callback): self
    {
        $this->scopeQueryCallback = $callback;

        return $this;
    }

    public function getScopeQueryCallback(): ?Closure
    {
        return $this->scopeQueryCallback;
    }

    public function minApprovals(int $count = 1): self
    {
        $this->minApprovals = max(1, $count);

        return $this;
    }

    public function getMinApprovals(): int
    {
        return $this->minApprovals;
    }

    public function slaHours(int|float|Closure|null $hours): self
    {
        $this->slaHours = $hours;

        return $this;
    }

    public function resolveDueAt(CarbonImmutable $startedAt, mixed $row = null, ?Request $request = null): ?CarbonImmutable
    {
        $hours = $this->slaHours instanceof Closure
            ? ($this->slaHours)($row, $request)
            : $this->slaHours;

        if (! is_int($hours) && ! is_float($hours)) {
            return null;
        }

        if ($hours <= 0) {
            return $startedAt;
        }

        $seconds = (int) round((float) $hours * 3600);

        return $startedAt->addSeconds($seconds);
    }

    /**
     * @param  Closure(ApprovalRequestData, ?Model): void  $callback
     */
    public function onOverdue(Closure $callback): self
    {
        $this->onOverdueCallback = $callback;

        return $this;
    }

    public function getOnOverdueCallback(): ?Closure
    {
        return $this->onOverdueCallback;
    }

    public function allowReturnToPrevious(bool $enabled = true): self
    {
        $this->allowReturnToPrevious = $enabled;

        return $this;
    }

    public function returnToStage(string $stageKey): self
    {
        $this->returnToStageKey = $stageKey;
        $this->allowReturnToPrevious = true;

        return $this;
    }

    public function allowsReturn(): bool
    {
        return $this->allowReturnToPrevious || $this->returnToStageKey !== null;
    }

    public function getReturnToStageKey(): ?string
    {
        return $this->returnToStageKey;
    }

    public function requireCommentOnApprove(bool $required = false): self
    {
        $this->requireCommentOnApprove = $required;

        return $this;
    }

    public function requiresCommentOnApprove(): bool
    {
        return $this->requireCommentOnApprove;
    }

    public function requireCommentOnReject(bool $required = true): self
    {
        $this->requireCommentOnReject = $required;

        return $this;
    }

    public function requiresCommentOnReject(): bool
    {
        return $this->requireCommentOnReject;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function meta(array $meta): self
    {
        $this->meta = array_merge($this->meta, $meta);

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    public function authorizeAcceptsDelegationParameter(): bool
    {
        if ($this->authorizeCallback === null) {
            return false;
        }

        $ref = new ReflectionFunction($this->authorizeCallback);

        return count($ref->getParameters()) >= 3;
    }

    /**
     * True when stage authorization depends on the target row (and cannot be resolved solely from the user).
     */
    public function hasRowDependentAuthorization(): bool
    {
        if ($this->authorizeAbility !== null) {
            return true;
        }

        if ($this->authorizeCallback !== null) {
            $ref = new ReflectionFunction($this->authorizeCallback);
            $params = $ref->getParameters();

            if ($params === []) {
                return false;
            }

            if (count($params) === 1) {
                $firstType = $params[0]->getType();

                if ($firstType instanceof ReflectionNamedType && $firstType->getName() === Request::class) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Evaluate whether the given request's user is authorized for this stage.
     */
    public function isUserAuthorized(Request $request, mixed $row = null, ?DelegationResolution $delegation = null): bool
    {
        $user = $request->user();

        if ($this->authorizeRoles !== []) {
            if ($user === null || ! $this->userMatchesRoles($user, $this->authorizeRoles)) {
                return false;
            }
        }

        if ($this->authorizeAbility !== null) {
            if ($user === null) {
                return false;
            }

            $target = $row;

            if ($target !== null) {
                if (! Gate::forUser($user)->allows($this->authorizeAbility, $target)) {
                    return false;
                }
            } elseif (! Gate::forUser($user)->allows($this->authorizeAbility)) {
                return false;
            }
        }

        if ($this->authorizeCallback !== null) {
            return $this->invokeAuthorizeCallback($request, $row, $delegation);
        }

        if ($this->authorizeRoles === [] && $this->authorizeAbility === null) {
            return $user !== null;
        }

        return true;
    }

    private function invokeAuthorizeCallback(Request $request, mixed $row, ?DelegationResolution $delegation): bool
    {
        $callback = $this->authorizeCallback;

        if ($callback === null) {
            return true;
        }

        $ref = new ReflectionFunction($callback);
        $params = $ref->getParameters();

        if ($params === []) {
            return (bool) $callback();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) $callback($row, $request, $delegation);
        }

        if (count($params) === 1 && $firstType instanceof ReflectionNamedType && $firstType->getName() === Request::class) {
            return (bool) $callback($request);
        }

        return (bool) $callback($request, $row, $delegation);
    }

    /**
     * @param  list<string>  $roles
     */
    private function userMatchesRoles(mixed $user, array $roles): bool
    {
        $checker = ContainerConfig::get('tabula.approvals.role_checker');

        if (is_string($checker) && $checker !== '' && class_exists($checker)) {
            $checker = app()->make($checker);
        }

        if (is_callable($checker)) {
            return (bool) $checker($user, $roles);
        }

        if (method_exists($user, 'hasAnyRole')) {
            return (bool) $user->hasAnyRole($roles);
        }

        if (method_exists($user, 'hasRole')) {
            foreach ($roles as $role) {
                if ($user->hasRole($role)) {
                    return true;
                }
            }

            return false;
        }

        $singleRole = data_get($user, 'role');

        if ($singleRole !== null) {
            $normalized = ScalarNormalizer::toNullableString($singleRole, allowBool: false);

            if ($normalized !== null && in_array($normalized, $roles, true)) {
                return true;
            }
        }

        $userRoles = data_get($user, 'roles');

        if (is_iterable($userRoles)) {
            foreach ($userRoles as $entry) {
                $val = is_object($entry) && isset($entry->name)
                    ? (string) $entry->name
                    : ScalarNormalizer::toNullableString($entry, allowBool: false);

                if ($val !== null && in_array($val, $roles, true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
