<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tabula\Contracts\DnsResolver;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Tabula\Security\Outbound\NativeDnsResolver;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Security\Outbound\OutboundUrlPolicy;

final class OutboundUrlGuardTest extends TestCase
{
    public function test_valid_public_https_url_is_normalized_and_pinned(): void
    {
        $guard = new OutboundUrlGuard($this->fakeDns([
            'api.example.com' => ['93.184.216.34', '93.184.216.35'],
        ]));

        $validated = $guard->validate('https://API.EXAMPLE.COM:443/v1/orders?page=2#top', new OutboundUrlPolicy);

        $this->assertSame('https://api.example.com/v1/orders?page=2#top', $validated->url);
        $this->assertSame('https', $validated->scheme);
        $this->assertSame('api.example.com', $validated->host);
        $this->assertSame(443, $validated->port);
        $this->assertSame(['93.184.216.34', '93.184.216.35'], $validated->resolvedIps);
        $this->assertSame('https://api.example.com:443', $validated->origin());

        if (defined('CURLOPT_RESOLVE')) {
            $this->assertSame([
                'curl' => [
                    CURLOPT_RESOLVE => ['api.example.com:443:93.184.216.34,93.184.216.35'],
                ],
            ], $validated->curlResolveOptions());

            $expectedCurl = [
                CURLOPT_RESOLVE => ['api.example.com:443:93.184.216.34,93.184.216.35'],
            ];
            if (defined('CURLOPT_FOLLOWLOCATION')) {
                $expectedCurl[CURLOPT_FOLLOWLOCATION] = false;
            }
            if (defined('CURLOPT_PROTOCOLS_STR')) {
                $expectedCurl[CURLOPT_PROTOCOLS_STR] = 'https';
            }
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
                $expectedCurl[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            }

            $httpOptions = $validated->httpClientOptions();
            $this->assertSame([
                'curl' => $expectedCurl,
                'allow_redirects' => false,
            ], $httpOptions);

            if (defined('CURLOPT_FOLLOWLOCATION')) {
                $this->assertFalse($httpOptions['curl'][CURLOPT_FOLLOWLOCATION]);
            }
            if (defined('CURLOPT_PROTOCOLS_STR')) {
                $this->assertSame('https', $httpOptions['curl'][CURLOPT_PROTOCOLS_STR]);
            }
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
                $this->assertSame(CURLPROTO_HTTPS, $httpOptions['curl'][CURLOPT_PROTOCOLS]);
            }
        } else {
            $this->expectException(UnsafeOutboundUrlException::class);
            $validated->curlResolveOptions();
        }
    }

    public function test_ipv6_hostname_resolution_formats_curl_resolve_with_brackets(): void
    {
        $guard = new OutboundUrlGuard($this->fakeDns([
            'ipv6.example.com' => ['2606:2800:0220:0001:0248:1893:25c8:1946'],
        ]));

        $validated = $guard->validate('https://ipv6.example.com/hook', new OutboundUrlPolicy);

        $this->assertSame(['2606:2800:220:1:248:1893:25c8:1946'], $validated->resolvedIps);

        if (defined('CURLOPT_RESOLVE')) {
            $this->assertSame([
                'curl' => [
                    CURLOPT_RESOLVE => ['ipv6.example.com:443:[2606:2800:220:1:248:1893:25c8:1946]'],
                ],
            ], $validated->curlResolveOptions());
        }
    }

    public function test_literal_public_ipv4_and_ipv6_urls_are_allowed_without_dns_or_curl_resolve(): void
    {
        $called = false;
        $resolver = new class($called) implements DnsResolver
        {
            public function __construct(private bool &$called) {}

            public function resolve(string $host): array
            {
                $this->called = true;

                return [];
            }
        };

        $guard = new OutboundUrlGuard($resolver);

        $v4 = $guard->validate('https://93.184.216.34/api', new OutboundUrlPolicy);
        $this->assertSame('https://93.184.216.34/api', $v4->url);
        $this->assertSame(['93.184.216.34'], $v4->resolvedIps);
        $this->assertSame([], $v4->curlResolveOptions());

        $v6 = $guard->validate('https://[2606:2800:220:1:248:1893:25c8:1946]/api', new OutboundUrlPolicy);
        $this->assertSame('https://[2606:2800:220:1:248:1893:25c8:1946]/api', $v6->url);
        $this->assertSame(['2606:2800:220:1:248:1893:25c8:1946'], $v6->resolvedIps);
        $this->assertSame([], $v6->curlResolveOptions());
        $this->assertFalse($called);
    }

    public function test_http_is_blocked_by_default_and_allowed_when_policy_opts_out(): void
    {
        $guard = new OutboundUrlGuard($this->fakeDns([
            'api.example.com' => ['93.184.216.34'],
        ]));

        try {
            $guard->validate('http://api.example.com/hook', new OutboundUrlPolicy);
            $this->fail('Expected http:// URL to be rejected by default.');
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame('disallowed_scheme', $e->reason);
        }

        $validated = $guard->validate('http://api.example.com/hook', new OutboundUrlPolicy(requireHttps: false));
        $this->assertSame('http://api.example.com/hook', $validated->url);
        $this->assertSame(80, $validated->port);

        // requireHttps: true still blocks http even if caller passes allowedSchemes containing 'http'.
        $this->expectException(UnsafeOutboundUrlException::class);
        $guard->validate('http://api.example.com/hook', new OutboundUrlPolicy(
            requireHttps: true,
            allowedSchemes: ['http', 'https'],
            allowedPorts: [80, 443],
        ));
    }

    #[DataProvider('malformedAndUnsafeUrlProvider')]
    public function test_rejects_malformed_schemes_credentials_control_chars_and_obfuscated_hosts(
        string $url,
        string $expectedReason,
        string $forbiddenFragment = '',
    ): void {
        $guard = new OutboundUrlGuard($this->fakeDns([
            'api.example.com' => ['93.184.216.34'],
            'good.com' => ['93.184.216.34'],
        ]));

        try {
            $guard->validate($url, new OutboundUrlPolicy);
            $this->fail("Expected URL [{$url}] to fail with reason [{$expectedReason}].");
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame($expectedReason, $e->reason);
            if ($forbiddenFragment !== '') {
                $this->assertStringNotContainsString($forbiddenFragment, $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string}>
     */
    public static function malformedAndUnsafeUrlProvider(): iterable
    {
        yield 'empty' => ['   ', 'empty_url'];
        yield 'missing scheme' => ['api.example.com/hook', 'invalid_url'];
        yield 'scheme without double slash' => ['https:api.example.com/hook', 'invalid_url'];
        yield 'empty host' => ['https:///hook', 'invalid_url'];
        yield 'file scheme' => ['file:///etc/passwd', 'disallowed_scheme'];
        yield 'gopher scheme' => ['gopher://api.example.com:443/_test', 'disallowed_scheme'];
        yield 'ftp scheme' => ['ftp://api.example.com:443/file', 'disallowed_scheme'];
        yield 'javascript scheme' => ['javascript://api.example.com/%0aalert(1)', 'disallowed_scheme'];
        yield 'user and pass credentials' => ['https://admin:s3cr3tPass@api.example.com/?api_key=tok999', 'embedded_credentials', 's3cr3tPass'];
        yield 'empty userinfo at sign' => ['https://@api.example.com/?token=tok999', 'embedded_credentials', 'tok999'];
        yield 'userinfo port trick' => ['https://good.com:443@api.example.com/hook', 'embedded_credentials'];
        yield 'crlf header injection' => ["https://api.example.com/hook\r\nX-Secret: val123", 'control_characters', 'val123'];
        yield 'null byte injection' => ["https://api.example.com/hook\0.png", 'control_characters'];
        yield 'tab character' => ["https://api.example.com/\thook", 'control_characters'];
        yield 'del character' => ["https://api.example.com/\x7fhook", 'control_characters'];
        yield 'backslash confusion' => ['https://good.com\\@api.example.com/?secret=leakme', 'invalid_url', 'leakme'];
        yield 'disallowed port 6379' => ['https://api.example.com:6379/?secret=leakme', 'disallowed_port', 'leakme'];
        yield 'disallowed port 80 on https' => ['https://api.example.com:80/hook', 'disallowed_port'];
        yield 'empty port colon' => ['https://api.example.com:/hook', 'disallowed_port'];
        yield 'leading zero port' => ['https://api.example.com:0443/hook', 'disallowed_port'];
        yield 'double colon port' => ['https://api.example.com:443:80/hook', 'disallowed_port'];
        yield 'decimal ipv4' => ['https://2130706433/hook', 'invalid_hostname'];
        yield 'hex ipv4' => ['https://0x7f000001/hook', 'invalid_hostname'];
        yield 'octal ipv4' => ['https://0177.0.0.1/hook', 'invalid_hostname'];
        yield 'shorthand ipv4' => ['https://127.1/hook', 'invalid_hostname'];
        yield 'percent encoded host' => ['https://127.0.0.%31/hook', 'invalid_hostname'];
        yield 'ipv6 zone identifier' => ['https://[fe80::1%25eth0]/hook', 'invalid_hostname'];
    }

    public function test_custom_port_and_explicit_empty_allowlists(): void
    {
        $guard = new OutboundUrlGuard($this->fakeDns([
            'api.example.com' => ['93.184.216.34'],
        ]));

        $validated = $guard->validate('https://api.example.com:8443/hook', new OutboundUrlPolicy(
            allowedPorts: [443, 8443],
        ));
        $this->assertSame(8443, $validated->port);
        $this->assertSame('https://api.example.com:8443/hook', $validated->url);

        try {
            $guard->validate('https://api.example.com/hook', new OutboundUrlPolicy(allowedSchemes: []));
            $this->fail('Expected empty allowedSchemes to fail closed.');
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame('disallowed_scheme', $e->reason);
        }

        try {
            $guard->validate('https://api.example.com/hook', new OutboundUrlPolicy(allowedPorts: []));
            $this->fail('Expected empty allowedPorts to fail closed.');
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame('disallowed_port', $e->reason);
        }
    }

    public function test_host_allowlist_supports_exact_and_wildcard_matching(): void
    {
        $guard = new OutboundUrlGuard($this->fakeDns([
            'hooks.slack.com' => ['93.184.216.34'],
            'acme.webhook.office.com' => ['93.184.216.34'],
            'a.b.webhook.office.com' => ['93.184.216.34'],
            'webhook.office.com' => ['93.184.216.34'],
            'evil-webhook.office.com' => ['93.184.216.34'],
            'other.example.com' => ['93.184.216.34'],
            'sub.xn--bcher-kva.example' => ['93.184.216.34'],
        ]));

        $policy = new OutboundUrlPolicy(allowedHosts: [
            'hooks.slack.com',
            '*.webhook.office.com',
            '*.bücher.example',
        ]);

        $this->assertSame('hooks.slack.com', $guard->validate('https://hooks.slack.com/services/a', $policy)->host);
        $this->assertSame('acme.webhook.office.com', $guard->validate('https://acme.webhook.office.com/hook', $policy)->host);
        $this->assertSame('a.b.webhook.office.com', $guard->validate('https://a.b.webhook.office.com/hook', $policy)->host);
        $this->assertSame('sub.xn--bcher-kva.example', $guard->validate('https://sub.bücher.example/hook', $policy)->host);

        foreach (['https://webhook.office.com/hook', 'https://evil-webhook.office.com/hook', 'https://other.example.com/hook'] as $blocked) {
            try {
                $guard->validate($blocked, $policy);
                $this->fail("Expected [{$blocked}] to be rejected by host allowlist.");
            } catch (UnsafeOutboundUrlException $e) {
                $this->assertSame('host_not_allowed', $e->reason);
            }
        }
    }

    public function test_idna_normalization_and_fullwidth_ip_blocking(): void
    {
        if (! function_exists('idn_to_ascii')) {
            $this->markTestSkipped('ext-intl is required for IDNA normalization.');
        }

        $guard = new OutboundUrlGuard($this->fakeDns([
            'xn--bcher-kva.example' => ['93.184.216.34'],
        ]));

        $validated = $guard->validate('https://bücher.example/api', new OutboundUrlPolicy);
        $this->assertSame('xn--bcher-kva.example', $validated->host);
        $this->assertSame('https://xn--bcher-kva.example/api', $validated->url);

        try {
            $guard->validate('https://１２７。０。０。１/latest/meta-data', new OutboundUrlPolicy);
            $this->fail('Expected fullwidth loopback IP to be rejected.');
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame('blocked_ip', $e->reason);
        }
    }

    #[DataProvider('metadataAndLocalhostProvider')]
    public function test_blocks_cloud_metadata_and_localhost_hostnames_before_dns(string $url, bool $allowPrivate): void
    {
        $dnsCalled = false;
        $resolver = new class($dnsCalled) implements DnsResolver
        {
            public function __construct(private bool &$dnsCalled) {}

            public function resolve(string $host): array
            {
                $this->dnsCalled = true;

                return ['93.184.216.34'];
            }
        };

        $guard = new OutboundUrlGuard($resolver);
        $policy = new OutboundUrlPolicy(
            allowedHosts: $allowPrivate ? [] : ['*.internal'],
            allowPrivateNetworks: $allowPrivate,
        );

        try {
            $guard->validate($url, $policy);
            $this->fail("Expected [{$url}] to be blocked.");
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame('blocked_host', $e->reason);
            $this->assertFalse($dnsCalled, 'Blocked metadata/localhost host must not trigger DNS resolution.');
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function metadataAndLocalhostProvider(): iterable
    {
        yield 'gcp metadata' => ['https://metadata.google.internal/computeMetadata/v1/', false];
        yield 'gcp metadata trailing dot' => ['https://metadata.google.internal./computeMetadata/v1/', false];
        yield 'gcp metadata uppercase subdomain' => ['https://SUB.METADATA.GOOGLE.INTERNAL/', false];
        yield 'gcp metadata blocked even with private networks' => ['https://metadata.google.internal/', true];
        yield 'metadata.goog' => ['https://metadata.goog/computeMetadata/v1/', false];
        yield 'metadata short name' => ['https://metadata/latest/', false];
        yield 'instance-data alias' => ['https://instance-data/latest/meta-data/', false];
        yield 'localhost' => ['https://localhost/admin', false];
        yield 'subdomain localhost' => ['https://app.localhost/admin', false];
        yield 'localhost.localdomain' => ['https://localhost.localdomain/admin', false];
    }

    public function test_legitimate_domain_containing_metadata_label_is_allowed(): void
    {
        $guard = new OutboundUrlGuard($this->fakeDns([
            'metadata.example.com' => ['93.184.216.34'],
        ]));

        $validated = $guard->validate('https://metadata.example.com/v1/schema', new OutboundUrlPolicy);
        $this->assertSame('metadata.example.com', $validated->host);
    }

    #[DataProvider('blockedIpProvider')]
    public function test_is_public_ip_blocks_private_loopback_link_local_cgnat_multicast_reserved_and_embedded_ipv4(string $ip): void
    {
        $guard = new OutboundUrlGuard($this->fakeDns([]));

        $this->assertFalse($guard->isPublicIp($ip), "Expected IP [{$ip}] to be classified as non-public.");
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function blockedIpProvider(): iterable
    {
        // IPv4 blocked ranges
        yield 'ipv4 unspecified' => ['0.0.0.0'];
        yield 'ipv4 current network' => ['0.1.2.3'];
        yield 'ipv4 rfc1918 10/8' => ['10.0.0.1'];
        yield 'ipv4 cgnat start' => ['100.64.0.0'];
        yield 'ipv4 alibaba metadata' => ['100.100.100.200'];
        yield 'ipv4 cgnat end' => ['100.127.255.255'];
        yield 'ipv4 loopback' => ['127.0.0.1'];
        yield 'ipv4 loopback high' => ['127.255.255.254'];
        yield 'ipv4 link-local imds' => ['169.254.169.254'];
        yield 'ipv4 ecs metadata' => ['169.254.170.2'];
        yield 'ipv4 rfc1918 172.16/12 start' => ['172.16.0.0'];
        yield 'ipv4 rfc1918 172.16/12 end' => ['172.31.255.255'];
        yield 'ipv4 ietf protocol' => ['192.0.0.1'];
        yield 'ipv4 test-net-1' => ['192.0.2.10'];
        yield 'ipv4 rfc1918 192.168/16' => ['192.168.1.1'];
        yield 'ipv4 benchmarking' => ['198.18.0.1'];
        yield 'ipv4 test-net-2' => ['198.51.100.1'];
        yield 'ipv4 test-net-3' => ['203.0.113.1'];
        yield 'ipv4 multicast' => ['224.0.0.1'];
        yield 'ipv4 reserved' => ['240.0.0.1'];
        yield 'ipv4 broadcast' => ['255.255.255.255'];

        // IPv6 blocked ranges
        yield 'ipv6 unspecified' => ['::'];
        yield 'ipv6 loopback' => ['::1'];
        yield 'ipv6 ipv4-compatible loopback' => ['::127.0.0.1'];
        yield 'ipv6 nat64 local-use' => ['64:ff9b:1::93.184.216.34'];
        yield 'ipv6 discard-only' => ['100::1'];
        yield 'ipv6 teredo' => ['2001::1'];
        yield 'ipv6 benchmarking' => ['2001:2::1'];
        yield 'ipv6 documentation' => ['2001:db8::1'];
        yield 'ipv6 rfc9637 documentation start' => ['3fff::1'];
        yield 'ipv6 rfc9637 documentation end' => ['3fff:0fff:ffff::1'];
        yield 'ipv6 6to4' => ['2002:7f00:1::'];
        yield 'ipv6 ula fc00' => ['fc00::1'];
        yield 'ipv6 aws imds fd00:ec2::254' => ['fd00:ec2::254'];
        yield 'ipv6 link-local' => ['fe80::1'];
        yield 'ipv6 site-local' => ['fec0::1'];
        yield 'ipv6 multicast' => ['ff00::1'];

        // IPv4-mapped IPv6 (::ffff:0:0/96)
        yield 'mapped ipv4 loopback dotted' => ['::ffff:127.0.0.1'];
        yield 'mapped ipv4 loopback hex' => ['::ffff:7f00:1'];
        yield 'mapped ipv4 imds dotted' => ['::ffff:169.254.169.254'];
        yield 'mapped ipv4 imds expanded hex' => ['0:0:0:0:0:ffff:a9fe:a9fe'];
        yield 'mapped ipv4 rfc1918' => ['::ffff:10.0.0.1'];
        yield 'mapped ipv4 bracketed' => ['[::ffff:192.168.0.1]'];

        // NAT64 (64:ff9b::/96)
        yield 'nat64 loopback dotted' => ['64:ff9b::127.0.0.1'];
        yield 'nat64 imds dotted' => ['64:ff9b::169.254.169.254'];
        yield 'nat64 imds hex' => ['64:ff9b::a9fe:a9fe'];
        yield 'nat64 rfc1918' => ['64:ff9b::10.0.0.1'];

        // IPv4-translated IPv6 (::ffff:0:0:0/96, RFC 2765)
        yield 'translated ipv4 loopback dotted' => ['::ffff:0:127.0.0.1'];
        yield 'translated ipv4 imds dotted' => ['::ffff:0:169.254.169.254'];
        yield 'translated ipv4 imds hex' => ['::ffff:0:a9fe:a9fe'];
        yield 'translated ipv4 rfc1918' => ['::ffff:0:10.0.0.1'];

        // Invalid strings
        yield 'invalid string' => ['not-an-ip'];
        yield 'empty string' => [''];
    }

    #[DataProvider('publicIpProvider')]
    public function test_is_public_ip_allows_public_ipv4_ipv6_and_public_embedded_ipv4(string $ip): void
    {
        $guard = new OutboundUrlGuard($this->fakeDns([]));

        $this->assertTrue($guard->isPublicIp($ip), "Expected IP [{$ip}] to be classified as public.");
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function publicIpProvider(): iterable
    {
        yield 'example.com ipv4' => ['93.184.216.34'];
        yield 'neighbor below 100.64/10' => ['100.63.255.255'];
        yield 'neighbor above 100.64/10' => ['100.128.0.0'];
        yield 'neighbor below 172.16/12' => ['172.15.255.255'];
        yield 'neighbor above 172.16/12' => ['172.32.0.0'];
        yield 'neighbor below 192.168/16' => ['192.167.255.255'];
        yield 'neighbor above 192.168/16' => ['192.169.0.0'];
        yield 'example.com ipv6' => ['2606:2800:220:1:248:1893:25c8:1946'];
        yield 'google dns ipv6' => ['2001:4860:4860::8888'];
        yield 'ipv4-mapped public ipv4' => ['::ffff:93.184.216.34'];
        yield 'ipv4-translated public ipv4' => ['::ffff:0:93.184.216.34'];
        yield 'nat64 public ipv4' => ['64:ff9b::93.184.216.34'];
        yield 'neighbor above 3fff::/20' => ['3fff:1000::1'];
    }

    public function test_dns_resolution_fails_closed_on_empty_invalid_or_mixed_private_ips(): void
    {
        $guard = new OutboundUrlGuard($this->fakeDns([
            'empty.example.com' => [],
            'invalid.example.com' => ['not-an-ip'],
            'mixed.example.com' => ['93.184.216.34', '10.20.30.40'],
        ]));

        try {
            $guard->validate('https://empty.example.com/hook', new OutboundUrlPolicy);
            $this->fail('Expected empty DNS result to fail closed.');
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame('dns_resolution_failed', $e->reason);
        }

        try {
            $guard->validate('https://invalid.example.com/hook', new OutboundUrlPolicy);
            $this->fail('Expected invalid DNS IP record to fail closed.');
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame('dns_resolution_failed', $e->reason);
        }

        try {
            $guard->validate('https://mixed.example.com/hook?secret=s3cr3t', new OutboundUrlPolicy);
            $this->fail('Expected mixed public + private DNS result to fail closed.');
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame('blocked_ip', $e->reason);
            $this->assertStringNotContainsString('10.20.30.40', $e->getMessage());
            $this->assertStringNotContainsString('s3cr3t', $e->getMessage());
        }
    }

    public function test_allow_private_networks_permits_internal_ips_and_localhost(): void
    {
        $guard = new OutboundUrlGuard($this->fakeDns([
            'internal.service.local' => ['10.0.0.5'],
            'localhost' => ['127.0.0.1'],
        ]));

        $policy = new OutboundUrlPolicy(
            requireHttps: false,
            allowedPorts: [80, 443, 3000],
            allowPrivateNetworks: true,
        );

        $this->assertSame(['10.0.0.5'], $guard->validate('http://internal.service.local:3000/forms', $policy)->resolvedIps);
        $this->assertSame(['127.0.0.1'], $guard->validate('http://localhost:3000/forms', $policy)->resolvedIps);
        $this->assertSame(['127.0.0.1'], $guard->validate('http://127.0.0.1:3000/forms', $policy)->resolvedIps);
    }

    public function test_redirect_validation_enforces_policy_limit_relative_resolution_ssrf_and_origin(): void
    {
        $guard = new OutboundUrlGuard($this->fakeDns([
            'api.example.com' => ['93.184.216.34'],
            'cdn.example.com' => ['93.184.216.35'],
        ]));

        $strictPolicy = new OutboundUrlPolicy;
        $origin = $guard->validate('https://api.example.com/v1/items/list?page=1', $strictPolicy);

        // Disabled by default.
        try {
            $guard->validateRedirect($origin, '/v1/next', $strictPolicy, 0);
            $this->fail('Expected redirect to be denied by default.');
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame('redirect_not_allowed', $e->reason);
        }

        $redirectPolicy = new OutboundUrlPolicy(allowRedirects: true, maxRedirects: 2);

        // Redirect count limit.
        try {
            $guard->validateRedirect($origin, '/v1/next', $redirectPolicy, 2);
            $this->fail('Expected redirect limit to be enforced.');
        } catch (UnsafeOutboundUrlException $e) {
            $this->assertSame('too_many_redirects', $e->reason);
        }

        // Relative targets keep same origin.
        $rootRel = $guard->validateRedirect($origin, '/v2/../v3/next?page=2', $redirectPolicy, 0);
        $this->assertSame('https://api.example.com/v3/next?page=2', $rootRel->url);
        $this->assertTrue($origin->isSameOrigin($rootRel));

        $dirRel = $guard->validateRedirect($origin, '../other', $redirectPolicy, 0);
        $this->assertSame('https://api.example.com/v1/other', $dirRel->url);

        $queryRel = $guard->validateRedirect($origin, '?page=2', $redirectPolicy, 0);
        $this->assertSame('https://api.example.com/v1/items/list?page=2', $queryRel->url);

        $fragRel = $guard->validateRedirect($origin, '#section', $redirectPolicy, 0);
        $this->assertSame('https://api.example.com/v1/items/list?page=1#section', $fragRel->url);

        // Protocol-relative & cross-origin targets.
        $crossOrigin = $guard->validateRedirect($origin, '//cdn.example.com/export.json', $redirectPolicy, 1);
        $this->assertSame('https://cdn.example.com/export.json', $crossOrigin->url);
        $this->assertFalse($origin->isSameOrigin($crossOrigin));

        // SSRF redirect targets rejected.
        foreach ([
            'http://169.254.169.254/latest/meta-data/' => 'disallowed_scheme',
            'https://169.254.169.254/latest/meta-data/' => 'blocked_ip',
            'https://[::ffff:127.0.0.1]/admin' => 'blocked_ip',
            'file:///etc/passwd' => 'disallowed_scheme',
            "https://cdn.example.com/\r\nX-Bad: 1" => 'control_characters',
            'https://cdn.example.com\\@evil.com' => 'invalid_url',
        ] as $location => $expectedReason) {
            try {
                $guard->validateRedirect($origin, $location, $redirectPolicy, 0);
                $this->fail("Expected redirect [{$location}] to be blocked.");
            } catch (UnsafeOutboundUrlException $e) {
                $this->assertSame($expectedReason, $e->reason);
            }
        }
    }

    public function test_native_dns_resolver_handles_empty_and_ip_literals_locally(): void
    {
        $resolver = new NativeDnsResolver;

        $this->assertSame([], $resolver->resolve('   '));
        $this->assertSame(['93.184.216.34'], $resolver->resolve('93.184.216.34'));
        $this->assertSame(['2606:2800:220:1:248:1893:25c8:1946'], $resolver->resolve('[2606:2800:220:1:248:1893:25c8:1946]'));
    }

    /**
     * @param  array<string, list<string>>  $map
     */
    private function fakeDns(array $map): DnsResolver
    {
        return new class($map) implements DnsResolver
        {
            /** @param array<string, list<string>> $map */
            public function __construct(private readonly array $map) {}

            public function resolve(string $host): array
            {
                return $this->map[$host] ?? [];
            }
        };
    }
}
