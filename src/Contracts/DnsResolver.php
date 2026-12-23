<?php

declare(strict_types=1);

namespace Tabula\Contracts;

interface DnsResolver
{
    /**
     * Resolve a hostname to IPv4 and/or IPv6 address strings.
     *
     * @return list<string>
     */
    public function resolve(string $host): array;
}
