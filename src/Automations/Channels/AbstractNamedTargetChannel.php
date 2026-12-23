<?php

declare(strict_types=1);

namespace Tabula\Automations\Channels;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Automations\RecipientPolicy;
use Tabula\Contracts\DeliveryChannelDriver;
use Tabula\Contracts\PolicyAwareDeliveryChannel;
use Tabula\Contracts\RowTriggerDeliveryChannel;
use Tabula\Events\DeliveryChannelDispatched;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Security\Outbound\OutboundUrlPolicy;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Base class for server-configured named-target delivery channels enforcing tenant allowlists,
 * SSRF validation, IP pinning, disabled redirects, and bounded retry/response handling.
 */
abstract class AbstractNamedTargetChannel implements DeliveryChannelDriver, PolicyAwareDeliveryChannel, RowTriggerDeliveryChannel
{
    public function supportsSchedules(): bool
    {
        return true;
    }

    public function supportsAlerts(): bool
    {
        return true;
    }

    public function supportsRowTriggers(): bool
    {
        return true;
    }

    /**
     * @return array{mode: string, targets?: list<array{key: string, label: string}>, placeholder?: string}
     */
    public function targetSchema(Request $request): array
    {
        $tenantScope = OwnerAuthorizationGuard::resolveTenantScope($request);

        return $this->buildTargetSchema($request, $tenantScope);
    }

    /**
     * @return array{mode: string, targets?: list<array{key: string, label: string}>, placeholder?: string}
     */
    public function targetSchemaForPolicy(Request $request, RecipientPolicy $policy): array
    {
        $tenantScope = $policy->tenantScope ?? OwnerAuthorizationGuard::resolveTenantScope($request);

        return $this->buildTargetSchema($request, $tenantScope);
    }

    /**
     * @param  list<string>  $recipients
     * @return list<string>
     */
    public function validateRecipients(array $recipients, Request $request, RecipientPolicy $policy): array
    {
        $clean = $this->normalizeTargetKeys($recipients);

        if ($clean === []) {
            throw ValidationException::withMessages([
                'recipients' => ['Select at least one configured delivery target.'],
            ]);
        }

        if (count($clean) > $policy->maxRecipients) {
            throw ValidationException::withMessages([
                'recipients' => ["No more than {$policy->maxRecipients} delivery targets are allowed."],
            ]);
        }

        $authorized = $this->authorizedTargets($request, $policy->tenantScope ?? OwnerAuthorizationGuard::resolveTenantScope($request));
        $normalized = [];

        foreach ($clean as $targetKey) {
            if (! $this->isValidTargetKeyFormat($targetKey)) {
                throw ValidationException::withMessages([
                    'recipients' => ['Delivery targets must be configured target keys, not arbitrary URLs or paths.'],
                ]);
            }

            if (! array_key_exists($targetKey, $authorized)) {
                throw ValidationException::withMessages([
                    'recipients' => ["Delivery target [{$targetKey}] is not configured or not authorized."],
                ]);
            }

            if ($policy->validateRecipient !== null && ! (bool) ($policy->validateRecipient)($targetKey, $request)) {
                throw ValidationException::withMessages([
                    'recipients' => ["Delivery target [{$targetKey}] is not authorized for delivery."],
                ]);
            }

            $normalized[] = $targetKey;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param  list<string>  $recipients
     */
    public function countResolvedTargets(array $recipients, Authenticatable $owner, Request $request, RecipientPolicy $policy): int
    {
        return count($this->resolveAuthorizedTargets($recipients, $request, $policy));
    }

    /**
     * Resolve authorized server-side target configs for runtime dispatch (defense in depth).
     *
     * @param  list<string>  $recipients
     * @return array<string, array<string, mixed>>
     */
    protected function resolveAuthorizedTargets(array $recipients, Request $request, RecipientPolicy $policy): array
    {
        $clean = array_slice($this->normalizeTargetKeys($recipients), 0, $policy->maxRecipients);
        if ($clean === []) {
            return [];
        }

        $tenantScope = $policy->tenantScope ?? OwnerAuthorizationGuard::resolveTenantScope($request);
        $authorized = $this->authorizedTargets($request, $tenantScope);
        $resolved = [];

        foreach ($clean as $targetKey) {
            if (! $this->isValidTargetKeyFormat($targetKey) || ! array_key_exists($targetKey, $authorized)) {
                continue;
            }

            if ($policy->validateRecipient !== null && ! (bool) ($policy->validateRecipient)($targetKey, $request)) {
                continue;
            }

            $resolved[$targetKey] = $authorized[$targetKey];
        }

        return $resolved;
    }

    /**
     * @return array<string, mixed>
     */
    protected function channelConfig(): array
    {
        /** @var array<string, mixed> */
        return ContainerConfig::array("tabula.automations.channels.{$this->key()}");
    }

    /**
     * Default host allowlist when channel config does not explicitly specify allowed_hosts.
     *
     * @return list<string>
     */
    protected function defaultAllowedHosts(): array
    {
        return [];
    }

    /**
     * Verify a configured target entry contains the required channel fields (e.g. webhook_url or disk).
     *
     * @param  array<string, mixed>  $target
     */
    abstract protected function isTargetConfigured(array $target): bool;

    /**
     * Return authorized target definitions keyed by target key without exposing secrets in schemas.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function authorizedTargets(Request $request, ?string $tenantScope): array
    {
        $config = $this->channelConfig();
        $rawTargets = $config['targets'] ?? [];

        if (! is_array($rawTargets)) {
            return [];
        }

        $authorized = [];

        foreach ($rawTargets as $key => $target) {
            if (! is_string($key) || ! $this->isValidTargetKeyFormat($key) || ! is_array($target)) {
                continue;
            }

            if (! $this->isTargetConfigured($target)) {
                continue;
            }

            if (! $this->matchesTenantScope($target, $tenantScope)) {
                continue;
            }

            if (! $this->passesTargetAuthorize($target, $request, $tenantScope)) {
                continue;
            }

            /** @var array<string, mixed> $target */
            $authorized[$key] = $target;
        }

        return $authorized;
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<string>|null  $targetAllowedHosts
     */
    protected function sendGuardedJsonWebhook(
        #[SensitiveParameter] string $url,
        string $jsonBody,
        #[SensitiveParameter] array $headers = [],
        ?array $targetAllowedHosts = null,
    ): void {
        $config = $this->channelConfig();
        $allowedHosts = $this->resolveAllowedHosts($config, $targetAllowedHosts);

        $policy = new OutboundUrlPolicy(
            requireHttps: ContainerConfig::bool('tabula.security.outbound.require_https', true),
            allowedHosts: $allowedHosts,
            allowPrivateNetworks: ContainerConfig::bool('tabula.security.outbound.allow_private_networks', false),
            allowRedirects: false,
            maxRedirects: 0,
        );

        $guard = Container::getInstance()->make(OutboundUrlGuard::class);
        $validated = $guard->validate($url, $policy);

        $maxTimeout = min(30, ContainerConfig::int('tabula.security.outbound.max_timeout_seconds', 30, 1));
        $connectTimeout = min($maxTimeout, ContainerConfig::int('tabula.security.outbound.connect_timeout_seconds', 5, 1));
        $defaultTimeout = ContainerConfig::int('tabula.security.outbound.timeout_seconds', 10, 1);
        $timeout = isset($config['timeout_seconds']) && is_numeric($config['timeout_seconds'])
            ? (int) $config['timeout_seconds']
            : $defaultTimeout;
        $timeout = max(1, min($maxTimeout, $timeout));

        $maxRetries = isset($config['max_retries']) && is_numeric($config['max_retries'])
            ? (int) $config['max_retries']
            : 2;
        $maxRetries = max(0, min(3, $maxRetries));

        $maxResponseBytes = min(
            65536,
            ContainerConfig::int('tabula.security.outbound.max_response_bytes', 4096, 256),
        );

        $safeHeaders = $this->sanitizeHeaders($headers);
        $secretValues = $this->extractSensitiveHeaderValues($safeHeaders);
        $oversizedMessage = sprintf(
            'Delivery via [%s] response exceeded the maximum allowed size of %d bytes.',
            $this->key(),
            $maxResponseBytes,
        );
        $lastError = null;

        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            if ($attempt > 0) {
                $this->sleepBackoff($attempt, $lastErrorRetryAfterMs ?? null);
            }

            $lastErrorRetryAfterMs = null;

            $options = array_merge($validated->httpClientOptions(), [
                'on_headers' => static function (ResponseInterface $psrResponse) use ($maxResponseBytes, $oversizedMessage): void {
                    $length = trim($psrResponse->getHeaderLine('Content-Length'));
                    if ($length !== '' && ctype_digit($length) && (int) $length > $maxResponseBytes) {
                        throw new RuntimeException($oversizedMessage);
                    }
                },
                'progress' => static function (int|float $downloadTotal, int|float $downloadedBytes) use ($maxResponseBytes, $oversizedMessage): void {
                    if ($downloadTotal > $maxResponseBytes || $downloadedBytes > $maxResponseBytes) {
                        throw new RuntimeException($oversizedMessage);
                    }
                },
            ]);

            try {
                $response = Http::withHeaders($safeHeaders)
                    ->withOptions($options)
                    ->connectTimeout($connectTimeout)
                    ->timeout($timeout)
                    ->withBody($jsonBody, 'application/json')
                    ->send('POST', $validated->url);
            } catch (Throwable $exception) {
                $cursor = $exception;
                while ($cursor !== null) {
                    if ($cursor instanceof UnsafeOutboundUrlException) {
                        throw $cursor;
                    }

                    if ($cursor->getMessage() === $oversizedMessage) {
                        throw new RuntimeException($oversizedMessage);
                    }

                    $cursor = $cursor->getPrevious();
                }

                if ($exception instanceof ConnectionException) {
                    $lastError = sprintf('Delivery via [%s] failed due to a connection timeout or network error.', $this->key());

                    continue;
                }

                $safeMessage = $this->sanitizeErrorMessage($exception->getMessage(), $url, [...$secretValues, $validated->url]);

                throw new RuntimeException(
                    $safeMessage !== ''
                        ? sprintf('Delivery via [%s] failed: %s', $this->key(), $safeMessage)
                        : sprintf('Delivery via [%s] failed due to an unexpected transport error.', $this->key()),
                );
            }

            $status = $response->status();

            if ($status >= 200 && $status < 300) {
                return;
            }

            if ($status >= 300 && $status < 400) {
                throw new RuntimeException(
                    sprintf('Delivery via [%s] rejected unexpected HTTP %d redirect.', $this->key(), $status),
                );
            }

            // Consume at most $maxResponseBytes so oversized remote bodies cannot exhaust worker memory.
            $stream = $response->toPsrResponse()->getBody();
            if ($stream->isReadable()) {
                $stream->read($maxResponseBytes);
            }

            $lastError = sprintf('Delivery via [%s] failed with HTTP %d.', $this->key(), $status);

            $shouldRetry = $status === 429 || $status >= 500;
            if (! $shouldRetry) {
                throw new RuntimeException($lastError);
            }

            $retryAfterHeader = $response->header('Retry-After');
            if (is_string($retryAfterHeader) && is_numeric(trim($retryAfterHeader))) {
                $lastErrorRetryAfterMs = min(5000, max(0, (int) trim($retryAfterHeader) * 1000));
            }
        }

        throw new RuntimeException(
            $lastError ?? sprintf('Delivery via [%s] failed after retries.', $this->key()),
        );
    }

    /**
     * Validate an optional action link URL before embedding it in Slack/Teams payloads.
     */
    protected function safeLinkUrl(mixed $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['https', 'http'], true) ? $url : null;
    }

    protected function translateLabel(string $fallback): string
    {
        $key = "tabula::tabula.automations.channels.{$this->key()}";
        $translated = trans($key);

        return is_string($translated) && $translated !== '' && $translated !== $key
            ? $translated
            : $fallback;
    }

    protected function dispatchDeliveryEvent(
        int $targetCount,
        string $kind,
        string $tableName,
        string $deliveryId,
        ?string $tenantScope,
    ): void {
        if ($targetCount <= 0) {
            return;
        }

        $container = Container::getInstance();
        if (! $container->bound('events') || ! ContainerConfig::bool('tabula.observability.events', true)) {
            return;
        }

        DeliveryChannelDispatched::dispatch(
            $this->key(),
            $targetCount,
            $kind,
            $tableName,
            $deliveryId,
            $tenantScope,
        );
    }

    /**
     * @param  list<string>  $secretValues
     */
    protected function sanitizeErrorMessage(
        string $message,
        #[SensitiveParameter] ?string $url = null,
        #[SensitiveParameter] array $secretValues = [],
    ): string {
        $sanitized = $message;

        $secrets = $secretValues;
        if ($url !== null && $url !== '') {
            $secrets[] = $url;
            $secrets[] = rawurlencode($url);
            $secrets[] = urldecode($url);
        }

        $secrets = array_values(array_unique(array_filter(
            $secrets,
            static fn (string $value): bool => $value !== '',
        )));
        usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        if ($secrets !== []) {
            $sanitized = str_replace($secrets, '[REDACTED]', $sanitized);
        }

        $sanitized = preg_replace_callback(
            '~https?://[^\s<>"\'\)\]]+~i',
            static function (array $matches): string {
                $parts = parse_url($matches[0]);
                if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
                    return '[REDACTED_URL]';
                }

                $scheme = strtolower($parts['scheme']);
                $host = $parts['host'];
                $port = isset($parts['port']) ? ':'.$parts['port'] : '';

                return "{$scheme}://{$host}{$port}/[REDACTED]";
            },
            $sanitized,
        ) ?? $sanitized;

        $sanitized = preg_replace(
            '~/services/[A-Za-z0-9._-]+/[A-Za-z0-9._-]+/[A-Za-z0-9._-]+~',
            '/services/[REDACTED]',
            $sanitized,
        ) ?? $sanitized;

        $sanitized = preg_replace(
            '~([?&](?:sig|sv|sp|se|sr|token|access_token|secret|key|api_key|apikey|signature|password|auth|x-amz-signature|x-amz-credential|x-amz-security-token|accountkey|sharedaccesssignature)=)[^&\s"\'#]+~i',
            '$1[REDACTED]',
            $sanitized,
        ) ?? $sanitized;

        $sanitized = preg_replace('~\b(Bearer|Basic)\s+[A-Za-z0-9\-._\~+/=]+~i', '$1 [REDACTED]', $sanitized) ?? $sanitized;
        $sanitized = preg_replace('~\bAWS4-HMAC-SHA256\s+[^\r\n;]+~i', 'AWS4-HMAC-SHA256 [REDACTED]', $sanitized) ?? $sanitized;
        $sanitized = preg_replace(
            '~\b(authorization|proxy-authorization|cookie|x-tabula-signature|x-api-key|api-key|x-webhook-secret|x-signature)\s*:\s*[^\r\n,;]+~i',
            '$1: [REDACTED]',
            $sanitized,
        ) ?? $sanitized;
        $sanitized = preg_replace(
            '~\b(AccountKey|SharedAccessSignature|aws_secret_access_key|secret_key|access_key|password|client_secret)\s*=\s*[^\s;&,"\']+~i',
            '$1=[REDACTED]',
            $sanitized,
        ) ?? $sanitized;

        $sanitized = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $sanitized) ?? '');

        return mb_substr($sanitized, 0, 240);
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    protected function sanitizeHeaders(#[SensitiveParameter] array $headers): array
    {
        $safe = [];

        foreach ($headers as $name => $value) {
            if (! is_string($name) || ! is_string($value)) {
                continue;
            }

            if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                throw new RuntimeException('Webhook header contains disallowed control characters.');
            }

            $trimmedName = trim($name);
            if ($trimmedName !== '') {
                $safe[$trimmedName] = $value;
            }
        }

        return $safe;
    }

    /**
     * @param  array<string, string>  $headers
     * @return list<string>
     */
    private function extractSensitiveHeaderValues(#[SensitiveParameter] array $headers): array
    {
        $values = [];

        foreach ($headers as $name => $value) {
            if ($value === '') {
                continue;
            }

            $lower = strtolower(trim($name));
            $isSensitive = in_array($lower, ['authorization', 'proxy-authorization', 'cookie', 'set-cookie', 'x-tabula-signature', 'x-api-key', 'api-key', 'x-webhook-secret', 'x-signature'], true)
                || preg_match('/(?:secret|token|signature|auth|key|password|credential)/', $lower) === 1;

            if (! $isSensitive) {
                continue;
            }

            $values[] = $value;
            if (preg_match('/^(?:Bearer|Basic)\s+(.+)$/i', $value, $matches) === 1) {
                $values[] = $matches[1];
            }
        }

        return $values;
    }

    /**
     * @return array{mode: string, targets: list<array{key: string, label: string}>}
     */
    private function buildTargetSchema(Request $request, ?string $tenantScope): array
    {
        $targets = [];

        foreach ($this->authorizedTargets($request, $tenantScope) as $key => $target) {
            $label = isset($target['label']) && is_string($target['label']) && trim($target['label']) !== ''
                ? trim($target['label'])
                : $key;

            $targets[] = [
                'key' => $key,
                'label' => $label,
            ];
        }

        return [
            'mode' => 'select_targets',
            'targets' => $targets,
        ];
    }

    /**
     * @param  array<string, mixed>  $target
     */
    private function matchesTenantScope(array $target, ?string $tenantScope): bool
    {
        if (! array_key_exists('tenant_scopes', $target) || $target['tenant_scopes'] === null) {
            return true;
        }

        if (! is_array($target['tenant_scopes']) || $tenantScope === null || $tenantScope === '') {
            return false;
        }

        $allowed = array_values(array_filter(
            $target['tenant_scopes'],
            static fn (mixed $scope): bool => is_string($scope) && $scope !== '',
        ));

        return in_array($tenantScope, $allowed, true);
    }

    /**
     * @param  array<string, mixed>  $target
     */
    private function passesTargetAuthorize(array $target, Request $request, ?string $tenantScope): bool
    {
        if (! array_key_exists('authorize', $target) || $target['authorize'] === null) {
            return true;
        }

        $callback = $target['authorize'];

        if (is_bool($callback)) {
            return $callback;
        }

        if ($callback instanceof Closure) {
            return (bool) $callback($request, $tenantScope);
        }

        if (is_string($callback) && $callback !== '') {
            $resolved = Container::getInstance()->make($callback);

            return is_callable($resolved) ? (bool) $resolved($request, $tenantScope) : false;
        }

        return is_callable($callback) ? (bool) $callback($request, $tenantScope) : false;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  list<string>|null  $targetAllowedHosts
     * @return list<string>
     */
    private function resolveAllowedHosts(array $config, ?array $targetAllowedHosts): array
    {
        if ($targetAllowedHosts !== null && $targetAllowedHosts !== []) {
            return array_values(array_filter($targetAllowedHosts, 'is_string'));
        }

        $configured = $config['allowed_hosts'] ?? null;
        if (is_array($configured) && $configured !== []) {
            return array_values(array_filter($configured, 'is_string'));
        }

        return $this->defaultAllowedHosts();
    }

    private function sleepBackoff(int $attempt, ?int $retryAfterMs): void
    {
        $baseMs = match ($attempt) {
            1 => 250,
            2 => 1000,
            default => 2000,
        };

        $jitterMs = random_int(0, 100);
        $delayMs = $retryAfterMs !== null ? min(5000, max(0, $retryAfterMs)) : min(5000, $baseMs + $jitterMs);

        if ($delayMs > 0) {
            Sleep::usleep($delayMs * 1000);
        }
    }

    /**
     * @param  list<string>  $recipients
     * @return list<string>
     */
    private function normalizeTargetKeys(array $recipients): array
    {
        $clean = [];

        foreach ($recipients as $entry) {
            $trimmed = trim((string) $entry);
            if ($trimmed !== '') {
                $clean[] = $trimmed;
            }
        }

        return array_values(array_unique($clean));
    }

    private function isValidTargetKeyFormat(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9._-]+$/', $key) === 1;
    }
}
