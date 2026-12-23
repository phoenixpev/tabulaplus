<?php

declare(strict_types=1);

namespace Tabula\Portals;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Request;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use SensitiveParameter;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Contracts\PartnerPortalOtpSender;
use Tabula\Contracts\PartnerPortalStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\Senders\MailPartnerPortalOtpSender;
use Tabula\Portals\Stores\ArrayPartnerPortalStore;
use Tabula\Portals\Stores\CachePartnerPortalStore;
use Tabula\Portals\Stores\DatabasePartnerPortalStore;
use Tabula\Portals\Stores\NullPartnerPortalStore;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Tabula\TabulaManager;

/**
 * Resolves built-in, fake, and custom PartnerPortalStore drivers, OTP senders, cookie policy, and tenant scope.
 */
final class PartnerPortalManager extends AbstractDriverManager
{
    private ?ArrayPartnerPortalStore $arrayStore = null;

    public function __construct(
        ?TabulaManager $tabula = null,
        ?PreferenceManager $preferenceManager = null,
    ) {
        parent::__construct($tabula);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function driver(?string $name = null, array $options = []): PartnerPortalStore
    {
        $tabula = $this->resolveTabulaManager();
        $fake = $tabula->fakePartnerPortalStore();

        if ($fake !== null && ($name === null || trim($name) === '' || strtolower(trim($name)) === 'array')) {
            return $fake;
        }

        $driverName = strtolower(trim(
            ($name !== null && $name !== '')
                ? $name
                : $this->configString('tabula.partner_portals.driver', 'cache'),
        ));

        $driverConfig = array_merge(
            $this->driverConfig('tabula.partner_portals.drivers', $driverName),
            $options,
        );

        $custom = $this->resolveCustomExtension(
            $tabula->partnerPortalStoreExtensions(),
            $driverName,
            PartnerPortalStore::class,
            'partner portal store',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullPartnerPortalStore,
            'array' => $this->arrayStore ??= new ArrayPartnerPortalStore,
            'cache' => new CachePartnerPortalStore(
                cacheStore: is_string($driverConfig['cache_store'] ?? null) && $driverConfig['cache_store'] !== ''
                    ? $driverConfig['cache_store']
                    : null,
                prefix: is_string($driverConfig['prefix'] ?? null) && $driverConfig['prefix'] !== ''
                    ? $driverConfig['prefix']
                    : null,
                pruneAfterDays: isset($driverConfig['prune_after_days']) && is_numeric($driverConfig['prune_after_days'])
                    ? (int) $driverConfig['prune_after_days']
                    : null,
            ),
            'database' => new DatabasePartnerPortalStore(
                connection: is_string($driverConfig['connection'] ?? null) && $driverConfig['connection'] !== ''
                    ? $driverConfig['connection']
                    : null,
                grantsTable: is_string($driverConfig['grants_table'] ?? null) && $driverConfig['grants_table'] !== ''
                    ? $driverConfig['grants_table']
                    : null,
                sessionsTable: is_string($driverConfig['sessions_table'] ?? null) && $driverConfig['sessions_table'] !== ''
                    ? $driverConfig['sessions_table']
                    : null,
            ),
            default => throw new InvalidArgumentException("Unsupported partner portal store driver [{$driverName}]."),
        };
    }

    public function resolveForConfig(?PartnerPortalConfig $config): PartnerPortalStore
    {
        return $this->driver($config?->getStoreDriver());
    }

    public function isServerBacked(?string $driver = null): bool
    {
        return $this->driver($driver)->isServerBacked();
    }

    public function resolveOtpSender(): PartnerPortalOtpSender
    {
        $resolver = $this->resolveTabulaManager()->portalOtpSenderResolver();

        if ($resolver === null) {
            return new MailPartnerPortalOtpSender;
        }

        if ($resolver instanceof PartnerPortalOtpSender) {
            return $resolver;
        }

        if (is_string($resolver)) {
            $instance = Container::getInstance()->make($resolver);

            if (! $instance instanceof PartnerPortalOtpSender) {
                throw new InvalidArgumentException(sprintf(
                    'Custom partner portal OTP sender [%s] must implement %s.',
                    $resolver,
                    PartnerPortalOtpSender::class,
                ));
            }

            return $instance;
        }

        if ($this->isOtpSenderFactory($resolver)) {
            $instance = $resolver(Container::getInstance());

            if (! $instance instanceof PartnerPortalOtpSender) {
                throw new InvalidArgumentException(sprintf(
                    'Custom partner portal OTP sender factory must return an instance of %s.',
                    PartnerPortalOtpSender::class,
                ));
            }

            return $instance;
        }

        return new class($resolver) implements PartnerPortalOtpSender
        {
            public function __construct(
                private readonly Closure $callback,
            ) {}

            public function send(
                PartnerPortalGrantRecord $grant,
                #[SensitiveParameter]
                string $code,
                int $ttlSeconds,
            ): void {
                ($this->callback)($grant, $code, $ttlSeconds);
            }
        };
    }

    public function resolveTenantScope(Request $request): ?string
    {
        $dbConfig = $this->driverConfig('tabula.partner_portals.drivers', 'database');

        return OwnerAuthorizationGuard::resolveTenantScope(
            $request,
            $dbConfig['scope_resolver'] ?? $this->resolveTabulaManager()->tenantResolver(),
        );
    }

    public function otpCacheStore(): CacheRepository
    {
        $store = ContainerConfig::nullableString('tabula.partner_portals.drivers.cache.cache_store')
            ?? ContainerConfig::nullableString('tabula.cache.store');

        return ContainerConfig::cacheStore($store);
    }

    public function optionalOtpCacheStore(): ?CacheRepository
    {
        $store = ContainerConfig::nullableString('tabula.partner_portals.drivers.cache.cache_store')
            ?? ContainerConfig::nullableString('tabula.cache.store');

        return ContainerConfig::optionalCacheStore($store);
    }

    public function cachePrefix(): string
    {
        return rtrim(ContainerConfig::string('tabula.partner_portals.drivers.cache.prefix', 'tabula:portals'), ':');
    }

    public function cookieName(): string
    {
        return ContainerConfig::string('tabula.partner_portals.cookie_name', 'tabula_portal_session');
    }

    public function cookieSameSite(): string
    {
        $value = strtolower(ContainerConfig::string('tabula.partner_portals.cookie_same_site', 'lax'));

        return in_array($value, ['lax', 'strict', 'none'], true) ? $value : 'lax';
    }

    public function resetArrayStore(): void
    {
        $this->arrayStore?->reset();
        $this->arrayStore = null;
    }

    private function isOtpSenderFactory(Closure $closure): bool
    {
        $reflection = new ReflectionFunction($closure);
        $paramCount = $reflection->getNumberOfParameters();

        if ($paramCount === 0) {
            return true;
        }

        $firstType = $reflection->getParameters()[0]->getType();

        if ($firstType instanceof ReflectionNamedType && ! $firstType->isBuiltin()) {
            return is_a($firstType->getName(), \Illuminate\Contracts\Container\Container::class, true);
        }

        return $paramCount === 1 && $firstType === null;
    }
}
