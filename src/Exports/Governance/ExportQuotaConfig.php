<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Closure;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Enums\QuotaScope;

/**
 * Fluent per-actor and per-tenant export volume quota builder.
 */
final class ExportQuotaConfig
{
    /** @var list<QuotaRule> */
    protected array $rules = [];

    protected bool|Closure $exemptWhen = false;

    protected bool $showInModal = false;

    final protected function __construct() {}

    public static function make(): static
    {
        return new self;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        $config = new self;

        $config->perActor(
            maxRowsPerHour: isset($data['actor_rows_per_hour']) && is_numeric($data['actor_rows_per_hour']) ? (int) $data['actor_rows_per_hour'] : null,
            maxRowsPerDay: isset($data['actor_rows_per_day']) && is_numeric($data['actor_rows_per_day']) ? (int) $data['actor_rows_per_day'] : null,
            maxJobsPerDay: isset($data['actor_jobs_per_day']) && is_numeric($data['actor_jobs_per_day']) ? (int) $data['actor_jobs_per_day'] : null,
        );

        $config->perTenant(
            maxRowsPerDay: isset($data['tenant_rows_per_day']) && is_numeric($data['tenant_rows_per_day']) ? (int) $data['tenant_rows_per_day'] : null,
            maxJobsPerDay: isset($data['tenant_jobs_per_day']) && is_numeric($data['tenant_jobs_per_day']) ? (int) $data['tenant_jobs_per_day'] : null,
            maxRowsPerHour: isset($data['tenant_rows_per_hour']) && is_numeric($data['tenant_rows_per_hour']) ? (int) $data['tenant_rows_per_hour'] : null,
        );

        if (array_key_exists('show_in_modal', $data)) {
            $config->showInModal((bool) $data['show_in_modal']);
        }

        if (isset($data['exempt_when']) && ($data['exempt_when'] instanceof Closure || is_bool($data['exempt_when']))) {
            $config->exemptWhen($data['exempt_when']);
        }

        return $config;
    }

    public function perActor(
        ?int $maxRowsPerHour = null,
        ?int $maxRowsPerDay = null,
        ?int $maxJobsPerDay = null,
    ): static {
        if ($maxRowsPerHour !== null) {
            $this->addRule(QuotaScope::Actor, 'rows', $maxRowsPerHour, 3600);
        }

        if ($maxRowsPerDay !== null) {
            $this->addRule(QuotaScope::Actor, 'rows', $maxRowsPerDay, 86400);
        }

        if ($maxJobsPerDay !== null) {
            $this->addRule(QuotaScope::Actor, 'jobs', $maxJobsPerDay, 86400);
        }

        return $this;
    }

    public function perTenant(
        ?int $maxRowsPerDay = null,
        ?int $maxJobsPerDay = null,
        ?int $maxRowsPerHour = null,
    ): static {
        if ($maxRowsPerHour !== null) {
            $this->addRule(QuotaScope::Tenant, 'rows', $maxRowsPerHour, 3600);
        }

        if ($maxRowsPerDay !== null) {
            $this->addRule(QuotaScope::Tenant, 'rows', $maxRowsPerDay, 86400);
        }

        if ($maxJobsPerDay !== null) {
            $this->addRule(QuotaScope::Tenant, 'jobs', $maxJobsPerDay, 86400);
        }

        return $this;
    }

    public function addRule(QuotaScope $scope, string $metric, int $limit, int $windowSeconds): static
    {
        $this->rules[] = new QuotaRule($scope, $metric, $limit, $windowSeconds);

        return $this;
    }

    public function exemptWhen(bool|Closure $callback): static
    {
        $this->exemptWhen = $callback;

        return $this;
    }

    public function showInModal(bool $show = true): static
    {
        $this->showInModal = $show;

        return $this;
    }

    /**
     * @return list<QuotaRule>
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    public function isExempt(Request $request): bool
    {
        if (is_bool($this->exemptWhen)) {
            return $this->exemptWhen;
        }

        $reflection = new ReflectionFunction($this->exemptWhen);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) ($this->exemptWhen)();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) ($this->exemptWhen)($request->user(), $request);
        }

        return (bool) ($this->exemptWhen)($request);
    }

    public function shouldShowInModal(): bool
    {
        return $this->showInModal;
    }

    /**
     * @return array<string, int>|null
     */
    public function toSchemaLimits(): ?array
    {
        if ($this->rules === []) {
            return null;
        }

        $limits = [];

        foreach ($this->rules as $rule) {
            if ($rule->scope === QuotaScope::Actor && $rule->metric === 'rows' && $rule->windowSeconds === 3600) {
                $limits['actor_rows_per_hour'] = $rule->limit;
            } elseif ($rule->scope === QuotaScope::Actor && $rule->metric === 'rows' && $rule->windowSeconds === 86400) {
                $limits['actor_rows_per_day'] = $rule->limit;
            } elseif ($rule->scope === QuotaScope::Actor && $rule->metric === 'jobs' && $rule->windowSeconds === 86400) {
                $limits['actor_jobs_per_day'] = $rule->limit;
            } elseif ($rule->scope === QuotaScope::Tenant && $rule->metric === 'rows' && $rule->windowSeconds === 86400) {
                $limits['tenant_rows_per_day'] = $rule->limit;
            } elseif ($rule->scope === QuotaScope::Tenant && $rule->metric === 'jobs' && $rule->windowSeconds === 86400) {
                $limits['tenant_jobs_per_day'] = $rule->limit;
            }
        }

        return $limits !== [] ? $limits : null;
    }
}
