<?php

declare(strict_types=1);

namespace Tabula\Security\Outbound;

/**
 * Immutable policy governing allowed schemes, ports, hosts, private networks, and redirects.
 */
final readonly class OutboundUrlPolicy
{
    /** @var list<string> */
    public const DEFAULT_BLOCKED_HOSTS = [
        'metadata.google.internal',
        'metadata.goog',
        'metadata',
        'instance-data',
    ];

    /** @var list<string> */
    public array $allowedSchemes;

    /** @var list<int> */
    public array $allowedPorts;

    /** @var list<string> */
    public array $allowedHosts;

    /** @var list<string> */
    public array $blockedHosts;

    public int $maxRedirects;

    /**
     * @param  list<string>|null  $allowedSchemes
     * @param  list<int>|null  $allowedPorts
     * @param  list<string>  $allowedHosts
     * @param  list<string>  $blockedHosts
     */
    public function __construct(
        public bool $requireHttps = true,
        ?array $allowedSchemes = null,
        ?array $allowedPorts = null,
        array $allowedHosts = [],
        public bool $allowPrivateNetworks = false,
        public bool $allowRedirects = false,
        int $maxRedirects = 0,
        array $blockedHosts = self::DEFAULT_BLOCKED_HOSTS,
    ) {
        $schemes = $allowedSchemes ?? ($requireHttps ? ['https'] : ['http', 'https']);
        $normalizedSchemes = [];

        foreach ($schemes as $scheme) {
            $normalized = strtolower(trim($scheme));
            if ($normalized !== '') {
                $normalizedSchemes[] = $normalized;
            }
        }

        $this->allowedSchemes = array_values(array_unique($normalizedSchemes));

        $ports = $allowedPorts ?? ($requireHttps ? [443] : [80, 443]);
        $normalizedPorts = [];

        foreach ($ports as $port) {
            if ($port >= 1 && $port <= 65535) {
                $normalizedPorts[] = $port;
            }
        }

        $this->allowedPorts = array_values(array_unique($normalizedPorts));

        $normalizedHosts = [];

        foreach ($allowedHosts as $host) {
            $normalized = rtrim(strtolower(trim($host)), '.');
            if ($normalized !== '') {
                $normalizedHosts[] = $normalized;
            }
        }

        $this->allowedHosts = array_values(array_unique($normalizedHosts));

        $normalizedBlocked = [];

        foreach ($blockedHosts as $host) {
            $normalized = rtrim(strtolower(trim($host)), '.');
            if ($normalized !== '') {
                $normalizedBlocked[] = $normalized;
            }
        }

        $this->blockedHosts = array_values(array_unique($normalizedBlocked));
        $this->maxRedirects = max(0, min($maxRedirects, 5));
    }
}
