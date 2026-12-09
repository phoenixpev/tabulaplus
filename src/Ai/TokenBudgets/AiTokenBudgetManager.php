<?php

declare(strict_types=1);

namespace Tabula\Ai\TokenBudgets;

use Illuminate\Container\Container;
use InvalidArgumentException;
use Tabula\Contracts\AiTokenBudgetStore;
use Tabula\Support\AbstractDriverManager;

/**
 * Resolves built-in and custom AiTokenBudgetStore instances registered via Tabula::extendAiTokenBudgetStore() or config.
 */
final class AiTokenBudgetManager extends AbstractDriverManager
{
    private ?ArrayAiTokenBudgetStore $defaultArrayStore = null;

    public function driver(?string $name = null): AiTokenBudgetStore
    {
        $driverName = strtolower(trim($name ?? $this->configString('tabula.ai.token_budgets.store', 'cache')));

        if ($driverName === '') {
            $driverName = 'cache';
        }

        $storeConfig = $this->driverConfig('tabula.ai.token_budgets.stores', $driverName);

        $custom = $this->resolveCustomExtension(
            $this->resolveTabulaManager()->aiTokenBudgetStoreExtensions(),
            $driverName,
            AiTokenBudgetStore::class,
            'AI token budget store',
            $storeConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        $configuredClass = is_string($storeConfig['driver'] ?? null) ? $storeConfig['driver'] : null;

        if ($configuredClass !== null && $configuredClass !== '') {
            $resolved = Container::getInstance()->make($configuredClass);

            if (! $resolved instanceof AiTokenBudgetStore) {
                throw new InvalidArgumentException(sprintf(
                    'Configured AI token budget store [%s] must implement %s.',
                    $configuredClass,
                    AiTokenBudgetStore::class,
                ));
            }

            return $resolved;
        }

        return match ($driverName) {
            'null' => new NullAiTokenBudgetStore,
            'cache' => new CacheAiTokenBudgetStore,
            'array' => $this->defaultArrayStore ??= new ArrayAiTokenBudgetStore,
            'database' => new DatabaseAiTokenBudgetStore,
            default => throw new InvalidArgumentException("Unsupported AI token budget store [{$driverName}]."),
        };
    }
}
