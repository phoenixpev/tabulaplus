<?php

declare(strict_types=1);

namespace Tabula\Approvals;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Approvals\Stores\DatabaseApprovalStore;
use Tabula\Approvals\Stores\JsonColumnApprovalStore;
use Tabula\Approvals\Stores\NullApprovalStore;
use Tabula\Contracts\ApprovalStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Support\AbstractDriverManager;
use Tabula\TabulaManager;

/**
 * Resolves built-in (database, json_column, null) and custom ApprovalStore drivers plus tenant scope.
 */
final class ApprovalManager extends AbstractDriverManager
{
    public function __construct(
        ?TabulaManager $tabula = null,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {
        parent::__construct($tabula);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function driver(?string $name = null, array $options = []): ApprovalStore
    {
        $driverName = $name ?? $this->configString('tabula.approvals.store', 'null');
        $tabula = $this->resolveTabulaManager();
        $driverConfig = array_merge(
            $this->driverConfig('tabula.approvals.drivers', $driverName),
            $options,
        );

        $custom = $this->resolveCustomExtension(
            $tabula->approvalStoreExtensions(),
            $driverName,
            ApprovalStore::class,
            'approval store',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullApprovalStore,
            'database' => new DatabaseApprovalStore(
                connection: is_string($driverConfig['connection'] ?? null) && $driverConfig['connection'] !== ''
                    ? $driverConfig['connection']
                    : null,
                requestsTable: is_string($driverConfig['requests_table'] ?? null) && $driverConfig['requests_table'] !== ''
                    ? $driverConfig['requests_table']
                    : 'tabula_approval_requests',
                stepsTable: is_string($driverConfig['steps_table'] ?? null) && $driverConfig['steps_table'] !== ''
                    ? $driverConfig['steps_table']
                    : 'tabula_approval_steps',
                scopeResolver: $driverConfig['scope_resolver'] ?? null,
                preferenceManager: $this->resolvePreferenceManager(),
            ),
            'json_column' => new JsonColumnApprovalStore(
                column: is_string($driverConfig['column'] ?? null) && $driverConfig['column'] !== ''
                    ? $driverConfig['column']
                    : 'approval_state',
            ),
            default => throw new InvalidArgumentException("Unsupported approval store [{$driverName}]."),
        };
    }

    public function resolveForChain(ApprovalChain $chain): ApprovalStore
    {
        return $this->driver($chain->getStoreDriver(), $chain->getStoreOptions());
    }

    public function resolveTenantScope(Request $request, ?ApprovalChain $chain = null): ?string
    {
        $dbConfig = $this->driverConfig('tabula.approvals.drivers', 'database');
        $scopeResolver = $chain?->getStoreOptions()['scope_resolver'] ?? ($dbConfig['scope_resolver'] ?? null);

        if ($scopeResolver !== null) {
            return (new DatabaseApprovalStore(
                scopeResolver: $scopeResolver,
                preferenceManager: $this->resolvePreferenceManager(),
            ))->resolveTenantScope($request);
        }

        return $this->resolvePreferenceManager()->resolveTenantScope($request);
    }

    private function resolvePreferenceManager(): PreferenceManager
    {
        if ($this->preferenceManager !== null) {
            return $this->preferenceManager;
        }

        $container = Container::getInstance();

        return $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager($this->resolveTabulaManager());
    }
}
