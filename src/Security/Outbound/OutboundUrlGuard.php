<?php

declare(strict_types=1);

namespace Tabula\Security\Outbound;

use Tabula\Contracts\DnsResolver;
use Tabula\Exceptions\UnsafeOutboundUrlException;

/**
 * Validates outbound URLs against SSRF, DNS rebinding, private networks, metadata endpoints, and unsafe redirects.
 */
final class OutboundUrlGuard
{
    /** @var list<string> */
    private const BLOCKED_IPV4_CIDRS = [
        '0.0.0.0/8',       // Unspecified / current network
        '10.0.0.0/8',      // RFC 1918 private
        '100.64.0.0/10',   // RFC 6598 CGNAT (also covers 100.100.100.200 metadata)
        '127.0.0.0/8',     // Loopback
        '169.254.0.0/16',  // Link-local / cloud IMDS (AWS, GCP, Azure, Oracle)
        '172.16.0.0/12',   // RFC 1918 private
        '192.0.0.0/24',    // IETF protocol assignments
        '192.0.2.0/24',    // TEST-NET-1
        '192.168.0.0/16',  // RFC 1918 private
        '198.18.0.0/15',   // Benchmarking
        '198.51.100.0/24', // TEST-NET-2
        '203.0.113.0/24',  // TEST-NET-3
        '224.0.0.0/4',     // Multicast
        '240.0.0.0/4',     // Reserved / broadcast
    ];

    /** @var list<string> */
    private const BLOCKED_IPV6_CIDRS = [
        '::/128',          // Unspecified
        '::1/128',         // Loopback
        '::/96',           // Deprecated IPv4-compatible IPv6
        '64:ff9b:1::/48',  // NAT64 local-use (RFC 8215)
        '100::/64',        // Discard-only (RFC 6666)
        '2001::/32',       // Teredo tunneling
        '2001:2::/48',     // Benchmarking (RFC 5180)
        '2001:db8::/32',   // Documentation (RFC 3849)
        '2002::/16',       // Deprecated 6to4
        '3fff::/20',       // Documentation (RFC 9637)
        'fc00::/7',        // Unique local address (covers fd00:ec2::254 IMDS)
        'fe80::/10',       // Link-local
        'fec0::/10',       // Deprecated site-local
        'ff00::/8',        // Multicast
    ];

    public function __construct(
        private readonly DnsResolver $dnsResolver = new NativeDnsResolver,
    ) {}

    public function validate(string $url, OutboundUrlPolicy $policy): ValidatedOutboundUrl
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            throw new UnsafeOutboundUrlException(
                'Outbound URL contains disallowed control characters.',
                'control_characters',
            );
        }

        $trimmed = trim($url, ' ');
        if ($trimmed === '') {
            throw new UnsafeOutboundUrlException('Outbound URL cannot be empty.', 'empty_url');
        }

        if (str_contains($trimmed, '\\')) {
            throw new UnsafeOutboundUrlException(
                'Outbound URL contains disallowed backslash characters.',
                'invalid_url',
            );
        }

        $schemeEnd = strpos($trimmed, '://');
        if ($schemeEnd === false || $schemeEnd === 0) {
            throw new UnsafeOutboundUrlException('Outbound URL must include an explicit scheme and authority.', 'invalid_url');
        }

        $scheme = strtolower(substr($trimmed, 0, $schemeEnd));
        if (preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme) !== 1) {
            throw new UnsafeOutboundUrlException('Outbound URL contains an invalid scheme.', 'invalid_url');
        }

        if (! in_array($scheme, $policy->allowedSchemes, true) || ($policy->requireHttps && $scheme !== 'https')) {
            throw new UnsafeOutboundUrlException(
                sprintf('Outbound URL scheme [%s] is not allowed.', $scheme),
                'disallowed_scheme',
            );
        }

        $authorityStart = $schemeEnd + 3;
        $authorityLength = strcspn($trimmed, '/?#', $authorityStart);
        $authority = substr($trimmed, $authorityStart, $authorityLength);

        if ($authority === '') {
            throw new UnsafeOutboundUrlException('Outbound URL must include a host.', 'invalid_url');
        }

        if (str_contains($authority, '@')) {
            throw new UnsafeOutboundUrlException(
                'Outbound URL must not contain embedded credentials.',
                'embedded_credentials',
            );
        }

        $this->assertValidAuthorityPortSyntax($authority);

        $parts = parse_url($trimmed);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new UnsafeOutboundUrlException('Outbound URL is malformed.', 'invalid_url');
        }

        if (array_key_exists('user', $parts) || array_key_exists('pass', $parts)) {
            throw new UnsafeOutboundUrlException(
                'Outbound URL must not contain embedded credentials.',
                'embedded_credentials',
            );
        }

        if (strtolower($parts['scheme']) !== $scheme) {
            throw new UnsafeOutboundUrlException('Outbound URL is malformed.', 'invalid_url');
        }

        $port = $this->resolvePort($parts['port'] ?? null, $scheme);
        if (! in_array($port, $policy->allowedPorts, true)) {
            throw new UnsafeOutboundUrlException(
                sprintf('Outbound URL port [%d] is not allowed.', $port),
                'disallowed_port',
            );
        }

        $normalizedHost = $this->normalizeHost($parts['host']);
        $isLiteralIp = filter_var($normalizedHost, FILTER_VALIDATE_IP) !== false;

        $this->assertHostNotBlocked($normalizedHost, $policy);

        if ($policy->allowedHosts !== [] && ! $this->matchesAllowedHosts($normalizedHost, $policy->allowedHosts)) {
            throw new UnsafeOutboundUrlException(
                sprintf('Outbound host [%s] is not in the allowed host list.', $normalizedHost),
                'host_not_allowed',
            );
        }

        if ($isLiteralIp) {
            $canonicalIp = $this->canonicalizeIp($normalizedHost);
            if ($canonicalIp === null) {
                throw new UnsafeOutboundUrlException('Outbound URL contains an invalid IP address.', 'invalid_hostname');
            }

            $resolvedIps = [$canonicalIp];
            $normalizedHost = $canonicalIp;
        } else {
            $resolvedIps = $this->resolveHostname($normalizedHost);
        }

        if (! $policy->allowPrivateNetworks) {
            foreach ($resolvedIps as $ip) {
                if (! $this->isPublicIp($ip)) {
                    throw new UnsafeOutboundUrlException(
                        'Outbound target resolves to a disallowed IP address.',
                        'blocked_ip',
                    );
                }
            }
        }

        $normalizedUrl = $this->rebuildUrl($scheme, $normalizedHost, $port, $parts);

        return new ValidatedOutboundUrl(
            url: $normalizedUrl,
            scheme: $scheme,
            host: $normalizedHost,
            port: $port,
            resolvedIps: $resolvedIps,
        );
    }

    /**
     * Validate a manual HTTP redirect hop against the policy and current origin URL.
     *
     * Callers must check `$current->isSameOrigin($next)` and strip sensitive headers cross-origin.
     */
    public function validateRedirect(
        ValidatedOutboundUrl $current,
        string $location,
        OutboundUrlPolicy $policy,
        int $redirectCount = 0,
    ): ValidatedOutboundUrl {
        if (! $policy->allowRedirects || $policy->maxRedirects <= 0) {
            throw new UnsafeOutboundUrlException(
                'Outbound HTTP redirects are not allowed.',
                'redirect_not_allowed',
            );
        }

        if ($redirectCount >= $policy->maxRedirects) {
            throw new UnsafeOutboundUrlException(
                'Outbound HTTP redirect limit exceeded.',
                'too_many_redirects',
            );
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $location) === 1) {
            throw new UnsafeOutboundUrlException(
                'Redirect Location header contains disallowed control characters.',
                'control_characters',
            );
        }

        $trimmed = trim($location, ' ');
        if ($trimmed === '') {
            throw new UnsafeOutboundUrlException('Redirect Location header cannot be empty.', 'invalid_url');
        }

        if (str_contains($trimmed, '\\')) {
            throw new UnsafeOutboundUrlException(
                'Redirect Location header contains disallowed backslash characters.',
                'invalid_url',
            );
        }

        $resolved = $this->resolveRedirectTarget($current->url, $trimmed);

        return $this->validate($resolved, $policy);
    }

    public function isPublicIp(string $ip): bool
    {
        $unbracketed = str_starts_with($ip, '[') && str_ends_with($ip, ']')
            ? substr($ip, 1, -1)
            : $ip;

        if (filter_var($unbracketed, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $packed = @inet_pton($unbracketed);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            foreach (self::BLOCKED_IPV4_CIDRS as $cidr) {
                if ($this->matchesCidr($packed, $cidr)) {
                    return false;
                }
            }

            return true;
        }

        // Unpack embedded IPv4 addresses for IPv4-mapped (::ffff:0:0/96),
        // IPv4-translated (::ffff:0:0:0/96, RFC 2765), and NAT64 (64:ff9b::/96).
        if (
            $this->matchesCidr($packed, '::ffff:0:0/96')
            || $this->matchesCidr($packed, '::ffff:0:0:0/96')
            || $this->matchesCidr($packed, '64:ff9b::/96')
        ) {
            $embeddedIpv4 = inet_ntop(substr($packed, 12, 4));
            if ($embeddedIpv4 === false) {
                return false;
            }

            return $this->isPublicIp($embeddedIpv4);
        }

        foreach (self::BLOCKED_IPV6_CIDRS as $cidr) {
            if ($this->matchesCidr($packed, $cidr)) {
                return false;
            }
        }

        return true;
    }

    private function assertValidAuthorityPortSyntax(string $authority): void
    {
        if (str_starts_with($authority, '[')) {
            $closingBracket = strpos($authority, ']');
            if ($closingBracket === false) {
                throw new UnsafeOutboundUrlException('Outbound URL contains an unclosed IPv6 literal.', 'invalid_hostname');
            }

            $rest = substr($authority, $closingBracket + 1);
            if ($rest === '') {
                return;
            }

            if (! str_starts_with($rest, ':') || preg_match('/^[1-9][0-9]*$/', substr($rest, 1)) !== 1) {
                throw new UnsafeOutboundUrlException('Outbound URL contains an invalid port.', 'disallowed_port');
            }

            return;
        }

        $colonPos = strpos($authority, ':');
        if ($colonPos === false) {
            return;
        }

        $portPart = substr($authority, $colonPos + 1);
        if (preg_match('/^[1-9][0-9]*$/', $portPart) !== 1) {
            throw new UnsafeOutboundUrlException('Outbound URL contains an invalid port.', 'disallowed_port');
        }
    }

    private function resolvePort(?int $explicitPort, string $scheme): int
    {
        if ($explicitPort !== null) {
            if ($explicitPort < 1 || $explicitPort > 65535) {
                throw new UnsafeOutboundUrlException(
                    sprintf('Outbound URL port [%d] is not allowed.', $explicitPort),
                    'disallowed_port',
                );
            }

            return $explicitPort;
        }

        return match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => throw new UnsafeOutboundUrlException(
                sprintf('Outbound URL scheme [%s] requires an explicit allowed port.', $scheme),
                'disallowed_port',
            ),
        };
    }

    private function normalizeHost(string $rawHost): string
    {
        if (str_starts_with($rawHost, '[') && str_ends_with($rawHost, ']')) {
            $ipv6 = substr($rawHost, 1, -1);
            if (str_contains($ipv6, '%') || filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw new UnsafeOutboundUrlException('Outbound URL contains an invalid IPv6 host.', 'invalid_hostname');
            }

            $canonical = $this->canonicalizeIp($ipv6);
            if ($canonical === null) {
                throw new UnsafeOutboundUrlException('Outbound URL contains an invalid IPv6 host.', 'invalid_hostname');
            }

            return $canonical;
        }

        if (str_contains($rawHost, '%')) {
            throw new UnsafeOutboundUrlException('Outbound URL contains a disallowed encoded host.', 'invalid_hostname');
        }

        $host = rtrim(strtolower($rawHost), '.');
        if ($host === '') {
            throw new UnsafeOutboundUrlException('Outbound URL must include a valid host.', 'invalid_hostname');
        }

        if (preg_match('/[^\x20-\x7E]/', $host) === 1) {
            $host = $this->normalizeIdnaHost($host);
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $host;
        }

        // Reject non-canonical numeric IP notations (decimal, octal, hex, shorthand like 127.1).
        if (preg_match('/^(?:0[xX][0-9a-fA-F]+|[0-9]+)(?:\.(?:0[xX][0-9a-fA-F]+|[0-9]+)){0,3}$/', $host) === 1) {
            throw new UnsafeOutboundUrlException(
                'Outbound URL contains a non-canonical numeric IP host.',
                'invalid_hostname',
            );
        }

        if (strlen($host) > 253) {
            throw new UnsafeOutboundUrlException('Outbound hostname exceeds maximum length.', 'invalid_hostname');
        }

        $labels = explode('.', $host);
        foreach ($labels as $label) {
            if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label) !== 1) {
                throw new UnsafeOutboundUrlException('Outbound hostname contains invalid characters.', 'invalid_hostname');
            }
        }

        return $host;
    }

    private function normalizeIdnaHost(string $host): string
    {
        if (! function_exists('idn_to_ascii')) {
            throw new UnsafeOutboundUrlException(
                'IDNA hostname normalization is unavailable.',
                'invalid_hostname',
            );
        }

        $ascii = idn_to_ascii(
            $host,
            IDNA_DEFAULT | IDNA_USE_STD3_RULES,
            INTL_IDNA_VARIANT_UTS46,
        );

        if (! is_string($ascii) || $ascii === '') {
            throw new UnsafeOutboundUrlException('Outbound hostname failed IDNA normalization.', 'invalid_hostname');
        }

        $normalized = rtrim(strtolower($ascii), '.');
        if ($normalized === '') {
            throw new UnsafeOutboundUrlException('Outbound hostname failed IDNA normalization.', 'invalid_hostname');
        }

        return $normalized;
    }

    private function assertHostNotBlocked(string $host, OutboundUrlPolicy $policy): void
    {
        foreach ($policy->blockedHosts as $blocked) {
            if ($host === $blocked || str_ends_with($host, ".{$blocked}")) {
                throw new UnsafeOutboundUrlException(
                    sprintf('Outbound host [%s] is blocked.', $host),
                    'blocked_host',
                );
            }
        }

        if (! $policy->allowPrivateNetworks) {
            if ($host === 'localhost' || str_ends_with($host, '.localhost') || $host === 'localhost.localdomain') {
                throw new UnsafeOutboundUrlException(
                    sprintf('Outbound host [%s] is blocked.', $host),
                    'blocked_host',
                );
            }
        }
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    private function matchesAllowedHosts(string $host, array $allowedHosts): bool
    {
        foreach ($allowedHosts as $rawPattern) {
            if (str_starts_with($rawPattern, '*.')) {
                $rawSuffix = substr($rawPattern, 2);
                if ($rawSuffix === '' || str_contains($rawSuffix, '*')) {
                    continue;
                }

                try {
                    $suffix = $this->normalizeHost($rawSuffix);
                } catch (UnsafeOutboundUrlException) {
                    continue;
                }

                if (str_ends_with($host, ".{$suffix}")) {
                    return true;
                }

                continue;
            }

            if (str_contains($rawPattern, '*')) {
                continue;
            }

            try {
                $pattern = $this->normalizeHost($rawPattern);
            } catch (UnsafeOutboundUrlException) {
                continue;
            }

            if ($host === $pattern) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function resolveHostname(string $host): array
    {
        $rawIps = $this->dnsResolver->resolve($host);
        if ($rawIps === []) {
            throw new UnsafeOutboundUrlException(
                sprintf('Unable to resolve outbound host [%s].', $host),
                'dns_resolution_failed',
            );
        }

        $canonicalIps = [];
        foreach ($rawIps as $ip) {
            $canonical = $this->canonicalizeIp($ip);
            if ($canonical === null) {
                throw new UnsafeOutboundUrlException(
                    sprintf('Outbound host [%s] resolved to an invalid IP record.', $host),
                    'dns_resolution_failed',
                );
            }

            $canonicalIps[] = $canonical;
        }

        return array_values(array_unique($canonicalIps));
    }

    private function canonicalizeIp(string $ip): ?string
    {
        $trimmed = trim($ip);
        $unbracketed = str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']')
            ? substr($trimmed, 1, -1)
            : $trimmed;

        if (filter_var($unbracketed, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = @inet_pton($unbracketed);
        if ($packed === false) {
            return null;
        }

        $canonical = inet_ntop($packed);

        return $canonical === false ? null : strtolower($canonical);
    }

    private function matchesCidr(string $packedIp, string $cidr): bool
    {
        [$network, $prefixString] = explode('/', $cidr, 2);
        $packedNetwork = @inet_pton($network);

        if ($packedNetwork === false || strlen($packedNetwork) !== strlen($packedIp)) {
            return false;
        }

        $prefix = (int) $prefixString;
        $fullBytes = intdiv($prefix, 8);
        $remainderBits = $prefix % 8;

        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedNetwork, 0, $fullBytes)) {
            return false;
        }

        if ($remainderBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainderBits)) & 0xFF;

        return (ord($packedIp[$fullBytes]) & $mask) === (ord($packedNetwork[$fullBytes]) & $mask);
    }

    /**
     * @param  array<string, mixed>  $parts
     */
    private function rebuildUrl(string $scheme, string $host, int $port, array $parts): string
    {
        $formattedHost = str_contains($host, ':') ? "[{$host}]" : $host;
        $isDefaultPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
        $portSegment = $isDefaultPort ? '' : ":{$port}";
        $path = isset($parts['path']) && is_string($parts['path']) ? $parts['path'] : '';
        $query = isset($parts['query']) && is_string($parts['query']) ? "?{$parts['query']}" : '';
        $fragment = isset($parts['fragment']) && is_string($parts['fragment']) ? "#{$parts['fragment']}" : '';

        return "{$scheme}://{$formattedHost}{$portSegment}{$path}{$query}{$fragment}";
    }

    private function resolveRedirectTarget(string $baseUrl, string $location): string
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $location) === 1) {
            return $location;
        }

        $base = parse_url($baseUrl);
        if (! is_array($base) || ! isset($base['scheme'], $base['host'])) {
            throw new UnsafeOutboundUrlException('Current outbound URL is malformed.', 'invalid_url');
        }

        $scheme = strtolower($base['scheme']);

        if (str_starts_with($location, '//')) {
            return "{$scheme}:{$location}";
        }

        $host = $base['host'];
        $port = isset($base['port']) ? ":{$base['port']}" : '';
        $origin = "{$scheme}://{$host}{$port}";

        if (str_starts_with($location, '/')) {
            $rel = parse_url($origin.$location);
            if (! is_array($rel)) {
                throw new UnsafeOutboundUrlException('Redirect Location header is malformed.', 'invalid_url');
            }

            $path = $this->removeDotSegments(isset($rel['path']) && is_string($rel['path']) ? $rel['path'] : '/');
            $query = isset($rel['query']) && is_string($rel['query']) ? "?{$rel['query']}" : '';
            $fragment = isset($rel['fragment']) && is_string($rel['fragment']) ? "#{$rel['fragment']}" : '';

            return "{$origin}{$path}{$query}{$fragment}";
        }

        $basePath = isset($base['path']) && is_string($base['path']) ? $base['path'] : '';
        $baseQuery = isset($base['query']) && is_string($base['query']) ? "?{$base['query']}" : '';

        if (str_starts_with($location, '#')) {
            return "{$origin}{$basePath}{$baseQuery}{$location}";
        }

        if (str_starts_with($location, '?')) {
            return "{$origin}{$basePath}{$location}";
        }

        $lastSlash = strrpos($basePath, '/');
        $directory = $lastSlash === false ? '/' : substr($basePath, 0, $lastSlash + 1);
        $rel = parse_url($origin.$directory.$location);
        if (! is_array($rel)) {
            throw new UnsafeOutboundUrlException('Redirect Location header is malformed.', 'invalid_url');
        }

        $path = $this->removeDotSegments(isset($rel['path']) && is_string($rel['path']) ? $rel['path'] : '/');
        $query = isset($rel['query']) && is_string($rel['query']) ? "?{$rel['query']}" : '';
        $fragment = isset($rel['fragment']) && is_string($rel['fragment']) ? "#{$rel['fragment']}" : '';

        return "{$origin}{$path}{$query}{$fragment}";
    }

    private function removeDotSegments(string $path): string
    {
        $input = $path;
        $output = '';

        while ($input !== '') {
            if (str_starts_with($input, '../')) {
                $input = substr($input, 3);
            } elseif (str_starts_with($input, './')) {
                $input = substr($input, 2);
            } elseif (str_starts_with($input, '/./')) {
                $input = '/'.substr($input, 3);
            } elseif ($input === '/.') {
                $input = '/';
            } elseif (str_starts_with($input, '/../')) {
                $input = '/'.substr($input, 4);
                $lastSlash = strrpos($output, '/');
                $output = $lastSlash === false ? '' : substr($output, 0, $lastSlash);
            } elseif ($input === '/..') {
                $input = '/';
                $lastSlash = strrpos($output, '/');
                $output = $lastSlash === false ? '' : substr($output, 0, $lastSlash);
            } elseif ($input === '.' || $input === '..') {
                $input = '';
            } else {
                $start = str_starts_with($input, '/') ? 1 : 0;
                $nextSlash = strpos($input, '/', $start);
                if ($nextSlash === false) {
                    $output .= $input;
                    $input = '';
                } else {
                    $output .= substr($input, 0, $nextSlash);
                    $input = substr($input, $nextSlash);
                }
            }
        }

        return $output === '' ? '/' : $output;
    }
}
