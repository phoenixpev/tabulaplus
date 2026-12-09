<?php

declare(strict_types=1);

namespace Tabula\Ai\Prompts;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tabula\Ai\AiConfig;
use Tabula\Ai\Prompts\Stores\ArrayAiPromptLibraryStore;
use Tabula\Ai\Prompts\Stores\CacheAiPromptLibraryStore;
use Tabula\Ai\Prompts\Stores\DatabaseAiPromptLibraryStore;
use Tabula\Ai\Prompts\Stores\NullAiPromptLibraryStore;
use Tabula\Ai\Prompts\Stores\PromptStoreSupport;
use Tabula\Contracts\AiPromptLibraryStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Tabula\TabulaManager;

/**
 * Resolves built-in and custom AiPromptLibraryStore drivers, tenant scope, and template ownership.
 */
final class AiPromptLibraryManager extends AbstractDriverManager
{
    private ?ArrayAiPromptLibraryStore $arrayStore = null;

    public function __construct(
        ?TabulaManager $tabula = null,
        private readonly ?PreferenceManager $preferenceManager = null,
    ) {
        parent::__construct($tabula);
    }

    public function driver(?string $name = null): AiPromptLibraryStore
    {
        $driverName = strtolower(trim($name ?? $this->configString('tabula.ai.prompt_library.driver', 'null')));

        if ($driverName === '') {
            $driverName = 'null';
        }

        $driverConfig = $this->driverConfig('tabula.ai.prompt_library.drivers', $driverName);

        $custom = $this->resolveCustomExtension(
            $this->resolveTabulaManager()->aiPromptLibraryStoreExtensions(),
            $driverName,
            AiPromptLibraryStore::class,
            'AI prompt library store',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        $scopeResolver = fn (Request $request): ?string => $this->resolveTenantScope($request);

        return match ($driverName) {
            'null' => new NullAiPromptLibraryStore,
            'array' => $this->arrayStore ??= new ArrayAiPromptLibraryStore(scopeResolver: $scopeResolver),
            'cache' => new CacheAiPromptLibraryStore(
                cacheStore: is_string($driverConfig['cache_store'] ?? null) && $driverConfig['cache_store'] !== ''
                    ? $driverConfig['cache_store']
                    : null,
                ttlDays: array_key_exists('ttl_days', $driverConfig) && $driverConfig['ttl_days'] !== null && is_numeric($driverConfig['ttl_days'])
                    ? max(1, (int) $driverConfig['ttl_days'])
                    : (array_key_exists('ttl_days', $driverConfig) && $driverConfig['ttl_days'] === null ? null : 365),
                scopeResolver: $scopeResolver,
            ),
            'database' => new DatabaseAiPromptLibraryStore(
                connection: is_string($driverConfig['connection'] ?? null) && $driverConfig['connection'] !== ''
                    ? $driverConfig['connection']
                    : null,
                table: is_string($driverConfig['table'] ?? null) && $driverConfig['table'] !== ''
                    ? $driverConfig['table']
                    : 'tabula_ai_prompt_templates',
                scopeResolver: $scopeResolver,
            ),
            default => throw new InvalidArgumentException("Unsupported AI prompt library store [{$driverName}]."),
        };
    }

    public function resolveForTable(?AiConfig $aiConfig): AiPromptLibraryStore
    {
        $configured = $aiConfig?->getPromptLibraryStore();

        if ($configured instanceof AiPromptLibraryStore) {
            return $configured;
        }

        if (is_string($configured) && trim($configured) !== '') {
            return $this->driver($configured);
        }

        return $this->driver(null);
    }

    public function resolveTenantScope(Request $request): ?string
    {
        $resolver = ContainerConfig::get('tabula.ai.prompt_library.drivers.database.scope_resolver');

        if ($resolver !== null) {
            return PromptStoreSupport::resolveTenantScope($request, $resolver);
        }

        return $this->resolvePreferenceManager()->resolveTenantScope($request);
    }

    public function isTemplateOwner(AiPromptTemplateData $template, Request $request): bool
    {
        if ($template->source === 'code') {
            return false;
        }

        if ($template->ownerType === null || $template->ownerId === null || $template->ownerType === '' || $template->ownerId === '') {
            return false;
        }

        $authOwner = PromptStoreSupport::resolveAuthenticatedOwner($request);

        if ($authOwner !== null) {
            return $template->ownerType === $authOwner[0] && $template->ownerId === $authOwner[1];
        }

        return $request->hasSession()
            && $template->ownerType === 'session'
            && $request->session()->getId() !== ''
            && hash_equals($request->session()->getId(), $template->ownerId);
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
