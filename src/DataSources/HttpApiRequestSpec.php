<?php

declare(strict_types=1);

namespace Tabula\DataSources;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Immutable outbound HTTP request specification built for HttpApiDataSource and WarehouseHttpDataSource.
 */
final readonly class HttpApiRequestSpec
{
    public string $method;

    /** @var list<string> */
    public array $secretHeaderNames;

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $jsonBody
     * @param  list<string>  $secretHeaderNames
     */
    public function __construct(
        string $method,
        public string $url,
        public array $query = [],
        public array $headers = [],
        public ?array $jsonBody = null,
        array $secretHeaderNames = [],
    ) {
        $normalizedMethod = strtoupper(trim($method));
        if (! in_array($normalizedMethod, ['GET', 'POST'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported HTTP method [%s]. Allowed methods: GET, POST.', $method));
        }

        $this->method = $normalizedMethod;

        $normalizedSecrets = [];
        foreach ($secretHeaderNames as $name) {
            $lower = strtolower(trim($name));
            if ($lower !== '') {
                $normalizedSecrets[] = $lower;
            }
        }

        foreach (array_keys($headers) as $headerName) {
            if (self::isSensitiveHeaderName((string) $headerName)) {
                $normalizedSecrets[] = strtolower((string) $headerName);
            }
        }

        $this->secretHeaderNames = array_values(array_unique($normalizedSecrets));
    }

    public static function isSensitiveHeaderName(string $name): bool
    {
        $lower = strtolower(trim($name));

        if (in_array($lower, [
            'authorization',
            'proxy-authorization',
            'cookie',
            'set-cookie',
            'x-api-key',
            'api-key',
            'x-auth-token',
            'x-access-token',
            'x-clickhouse-key',
            'x-snowflake-authorization-token',
        ], true)) {
            return true;
        }

        return preg_match('/(?:^|[-_])(api[-_]?key|auth[-_]?token|access[-_]?token|secret|password|passwd|private[-_]?key|signature|credential)(?:$|[-_])/', $lower) === 1;
    }

    public function withMethod(string $method): self
    {
        return new self($method, $this->url, $this->query, $this->headers, $this->jsonBody, $this->secretHeaderNames);
    }

    public function withUrl(string $url): self
    {
        return new self($this->method, $url, $this->query, $this->headers, $this->jsonBody, $this->secretHeaderNames);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public function withQuery(array $query): self
    {
        return new self($this->method, $this->url, $query, $this->headers, $this->jsonBody, $this->secretHeaderNames);
    }

    public function withAddedQuery(string $key, mixed $value): self
    {
        $query = $this->query;
        $query[$key] = $value;

        return new self($this->method, $this->url, $query, $this->headers, $this->jsonBody, $this->secretHeaderNames);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<string>|null  $secretHeaderNames
     */
    public function withHeaders(array $headers, ?array $secretHeaderNames = null): self
    {
        return new self(
            $this->method,
            $this->url,
            $this->query,
            $headers,
            $this->jsonBody,
            $secretHeaderNames ?? $this->secretHeaderNames,
        );
    }

    public function withHeader(string $name, #[SensitiveParameter] string $value, bool $secret = false): self
    {
        $headers = $this->headers;
        $headers[$name] = $value;
        $secrets = $this->secretHeaderNames;
        if ($secret || self::isSensitiveHeaderName($name)) {
            $secrets[] = strtolower(trim($name));
        }

        return new self($this->method, $this->url, $this->query, $headers, $this->jsonBody, $secrets);
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    public function withJsonBody(?array $body): self
    {
        return new self($this->method, $this->url, $this->query, $this->headers, $body, $this->secretHeaderNames);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function withMergedJsonBody(array $body): self
    {
        return new self(
            $this->method,
            $this->url,
            $this->query,
            $this->headers,
            array_merge($this->jsonBody ?? [], $body),
            $this->secretHeaderNames,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $maskedHeaders = [];
        foreach ($this->headers as $name => $value) {
            $lower = strtolower($name);
            $maskedHeaders[$name] = in_array($lower, $this->secretHeaderNames, true) || self::isSensitiveHeaderName($lower)
                ? '[REDACTED]'
                : $value;
        }

        $maskedQuery = [];
        foreach ($this->query as $key => $value) {
            $maskedQuery[$key] = self::isSensitiveQueryKey((string) $key) ? '[REDACTED]' : $value;
        }

        return [
            'method' => $this->method,
            'url' => self::sanitizeUrlForDebug($this->url),
            'query' => $maskedQuery,
            'headers' => $maskedHeaders,
            'jsonBody' => $this->jsonBody !== null ? '[ARRAY]' : null,
            'secretHeaderNames' => $this->secretHeaderNames,
        ];
    }

    public static function isSensitiveQueryKey(string $key): bool
    {
        return preg_match('/(?:^|[-_])(token|access[-_]?token|refresh[-_]?token|api[-_]?key|apikey|key|secret|password|passwd|auth|signature|sig|credential|bearer|jwt|cookie|session)(?:$|[-_])/i', $key) === 1;
    }

    public static function sanitizeUrlForDebug(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return '[INVALID_URL]';
        }

        $scheme = strtolower($parts['scheme']);
        $host = $parts['host'];
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = isset($parts['path']) && is_string($parts['path']) ? $parts['path'] : '';

        $sanitizedQuery = '';
        if (isset($parts['query']) && is_string($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $params);
            $clean = [];
            foreach ($params as $key => $value) {
                $clean[(string) $key] = self::isSensitiveQueryKey((string) $key) ? '[REDACTED]' : $value;
            }
            $sanitizedQuery = '?'.http_build_query($clean);
        }

        return "{$scheme}://{$host}{$port}{$path}{$sanitizedQuery}";
    }
}
