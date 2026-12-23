<?php

declare(strict_types=1);

namespace Tabula\Security\Outbound;

use Tabula\Exceptions\UnsafeOutboundUrlException;

/**
 * Validated, normalized outbound URL paired with pre-resolved IP addresses for DNS pinning.
 */
final readonly class ValidatedOutboundUrl
{
    /**
     * @param  list<string>  $resolvedIps
     */
    public function __construct(
        public string $url,
        public string $scheme,
        public string $host,
        public int $port,
        public array $resolvedIps,
    ) {}

    public function origin(): string
    {
        $formattedHost = str_contains($this->host, ':') ? "[{$this->host}]" : $this->host;

        return "{$this->scheme}://{$formattedHost}:{$this->port}";
    }

    public function isSameOrigin(self $other): bool
    {
        return $this->origin() === $other->origin();
    }

    /**
     * Return Guzzle/Laravel Http::withOptions() pinning the hostname to all validated IPs
     * via CURLOPT_RESOLVE to mitigate DNS rebinding between validation and socket connect.
     *
     * @return array<string, mixed>
     */
    public function curlResolveOptions(): array
    {
        if ($this->resolvedIps === [] || filter_var($this->host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }

        if (! defined('CURLOPT_RESOLVE')) {
            throw new UnsafeOutboundUrlException(
                'DNS pinning via CURLOPT_RESOLVE is unavailable for outbound requests.',
                'dns_pinning_unavailable',
            );
        }

        $formattedIps = array_map(
            static fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip,
            $this->resolvedIps,
        );

        return [
            'curl' => [
                CURLOPT_RESOLVE => [
                    sprintf('%s:%d:%s', $this->host, $this->port, implode(',', $formattedIps)),
                ],
            ],
        ];
    }

    /**
     * Return safe Guzzle/Laravel Http::withOptions() combining IP pinning, disabled redirects,
     * and protocol restrictions matching the validated URL scheme.
     *
     * @return array<string, mixed>
     */
    public function httpClientOptions(): array
    {
        $resolveOptions = $this->curlResolveOptions();
        /** @var array<int, mixed> $curl */
        $curl = isset($resolveOptions['curl']) && is_array($resolveOptions['curl'])
            ? $resolveOptions['curl']
            : [];

        if (defined('CURLOPT_FOLLOWLOCATION')) {
            $curl[CURLOPT_FOLLOWLOCATION] = false;
        }

        $scheme = strtolower($this->scheme);
        if ($scheme === 'https') {
            if (defined('CURLOPT_PROTOCOLS_STR')) {
                $curl[CURLOPT_PROTOCOLS_STR] = 'https';
            }
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
                $curl[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            }
        } elseif ($scheme === 'http') {
            if (defined('CURLOPT_PROTOCOLS_STR')) {
                $curl[CURLOPT_PROTOCOLS_STR] = 'http';
            }
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP')) {
                $curl[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP;
            }
        } else {
            throw new UnsafeOutboundUrlException(
                sprintf('Outbound URL scheme [%s] is not allowed for HTTP requests.', $scheme),
                'disallowed_scheme',
            );
        }

        $options = [];
        if ($curl !== []) {
            $options['curl'] = $curl;
        }
        $options['allow_redirects'] = false;

        return $options;
    }
}
