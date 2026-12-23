<?php

declare(strict_types=1);

namespace Tabula\Security\Outbound;

use Tabula\Contracts\DnsResolver;

/**
 * Default DNS resolver querying both A and AAAA records with a gethostbynamel() IPv4 fallback.
 */
final class NativeDnsResolver implements DnsResolver
{
    /**
     * @return list<string>
     */
    public function resolve(string $host): array
    {
        $normalized = rtrim(strtolower(trim($host)), '.');
        $unbracketed = str_starts_with($normalized, '[') && str_ends_with($normalized, ']')
            ? substr($normalized, 1, -1)
            : $normalized;

        if ($unbracketed === '') {
            return [];
        }

        if (filter_var($unbracketed, FILTER_VALIDATE_IP) !== false) {
            return [$unbracketed];
        }

        $ips = [];
        $ipv4LookupFailed = false;

        $aRecords = @dns_get_record($unbracketed, DNS_A);
        if ($aRecords === false) {
            $ipv4LookupFailed = true;
        } else {
            foreach ($aRecords as $record) {
                $ip = $record['ip'] ?? null;
                if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    $ips[] = $ip;
                }
            }
        }

        $aaaaRecords = @dns_get_record($unbracketed, DNS_AAAA);
        if ($aaaaRecords !== false) {
            foreach ($aaaaRecords as $record) {
                $ip = $record['ipv6'] ?? null;
                if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                    $ips[] = $ip;
                }
            }
        }

        if ($ipv4LookupFailed || $ips === []) {
            $fallback = @gethostbynamel($unbracketed);
            if (is_array($fallback)) {
                foreach ($fallback as $ip) {
                    if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                        $ips[] = $ip;
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }
}
