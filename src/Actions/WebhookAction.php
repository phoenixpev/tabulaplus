<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Security\Outbound\OutboundUrlPolicy;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Outbound HMAC-signed HTTP webhook dispatch action built atop the Function primitive.
 *
 * @template TRow of mixed = mixed
 *
 * @extends Action<TRow>
 */
class WebhookAction extends Action
{
    protected string|Closure|null $webhookUrl = null;

    protected string $httpMethod = 'POST';

    protected string|Closure|null $signingSecret = null;

    protected string $signatureHeader = 'X-Tabula-Signature';

    protected ?Closure $payloadBuilder = null;

    /** @var array<string, string>|Closure */
    protected array|Closure $customHeaders = [];

    protected int $timeoutSeconds = 10;

    protected int $retryTimes = 1;

    protected int $retrySleepMs = 100;

    protected bool $allowPrivateNetwork = false;

    /** @var list<string> */
    protected array $allowedHosts = [];

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $vars = get_object_vars($this);
        $vars['signingSecret'] = $this->signingSecret !== null ? '[REDACTED]' : null;

        if (is_array($this->customHeaders)) {
            $redactedHeaders = [];
            $signatureHeaderLower = strtolower(trim($this->signatureHeader));

            foreach ($this->customHeaders as $name => $value) {
                $lower = is_string($name) ? strtolower(trim($name)) : '';
                $redactedHeaders[$name] = $this->isSensitiveHeaderName($lower, $signatureHeaderLower)
                    ? '[REDACTED]'
                    : $value;
            }

            $vars['customHeaders'] = $redactedHeaders;
        }

        if (is_string($this->webhookUrl) && $this->webhookUrl !== '') {
            $vars['webhookUrl'] = $this->sanitizeUrlForDebug($this->webhookUrl);
        }

        return $vars;
    }

    protected function setUp(): void
    {
        $this->icon = 'arrow-top-right-on-square';

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            $url = $this->webhookUrl instanceof Closure
                ? ($this->webhookUrl)($target, $input, $request)
                : $this->webhookUrl;

            if (! is_string($url) || $url === '') {
                throw new InvalidArgumentException('WebhookAction requires a valid ->url(...).');
            }

            $policy = new OutboundUrlPolicy(
                requireHttps: ContainerConfig::bool('tabula.security.outbound.require_https', true),
                allowedHosts: $this->allowedHosts,
                allowPrivateNetworks: $this->allowPrivateNetwork || ContainerConfig::bool('tabula.security.outbound.allow_private_networks', false),
                allowRedirects: false,
                maxRedirects: 0,
            );

            $guard = Container::getInstance()->make(OutboundUrlGuard::class);
            $validated = $guard->validate($url, $policy);

            $payload = $this->buildPayload($target, $input, $request, $context);
            $jsonBody = json_encode($payload, JSON_THROW_ON_ERROR);

            $signatureHeader = trim($this->signatureHeader);
            if ($signatureHeader === '' || preg_match('/[\x00-\x1F\x7F]/', $signatureHeader) === 1) {
                throw new InvalidArgumentException('WebhookAction signature header name is invalid.');
            }

            $rawHeaders = $this->customHeaders instanceof Closure
                ? (array) ($this->customHeaders)($target, $request)
                : $this->customHeaders;
            $reservedLower = array_values(array_unique([
                'content-type',
                'x-tabula-signature',
                strtolower($signatureHeader),
            ]));
            $headers = $this->sanitizeHeaders($rawHeaders, $reservedLower);
            $headers['Content-Type'] = 'application/json';

            $secret = $this->signingSecret instanceof Closure
                ? ($this->signingSecret)($target, $request)
                : $this->signingSecret;

            if (is_string($secret) && $secret !== '') {
                $headers[$signatureHeader] = 'sha256='.hash_hmac('sha256', $jsonBody, $secret);
            }

            $maxTimeout = min(30, ContainerConfig::int('tabula.security.outbound.max_timeout_seconds', 30, 1));
            $connectTimeout = min($maxTimeout, ContainerConfig::int('tabula.security.outbound.connect_timeout_seconds', 5, 1));
            $timeout = max(1, min($maxTimeout, $this->timeoutSeconds));
            $retryTimes = max(1, min(3, $this->retryTimes));
            $retrySleepMs = max(0, min(5000, $this->retrySleepMs));
            $maxResponseBytes = min(
                65536,
                ContainerConfig::int('tabula.security.outbound.max_response_bytes', 4096, 256),
            );
            $oversizedMessage = sprintf('Webhook response exceeded the maximum allowed size of %d bytes.', $maxResponseBytes);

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

            $client = Http::withHeaders($headers)
                ->withOptions($options)
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->withBody($jsonBody, 'application/json');

            if ($retryTimes > 1) {
                $client = $client->retry(
                    $retryTimes,
                    $retrySleepMs,
                    static function (Throwable $exception) use ($oversizedMessage): bool {
                        $cursor = $exception;
                        while ($cursor !== null) {
                            if ($cursor instanceof UnsafeOutboundUrlException || $cursor->getMessage() === $oversizedMessage) {
                                return false;
                            }

                            $cursor = $cursor->getPrevious();
                        }

                        if ($exception instanceof ConnectionException) {
                            return true;
                        }

                        if ($exception instanceof RequestException) {
                            $status = $exception->response->status();

                            return $status === 429 || $status >= 500;
                        }

                        return false;
                    },
                    throw: false,
                );
            }

            try {
                $response = $client->send(strtoupper($this->httpMethod), $validated->url);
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

                throw $exception;
            }

            if (! $response->successful()) {
                return ActionResult::error("Webhook failed with HTTP {$response->status()}.")
                    ->noRefresh()
                    ->meta(['status' => $response->status()]);
            }

            return ActionResult::success('Webhook dispatched successfully.')
                ->clearSelection()
                ->noRefresh()
                ->meta(['status' => $response->status()]);
        });
    }

    public function allowPrivateNetwork(bool $allow = false): static
    {
        $this->allowPrivateNetwork = $allow;

        return $this;
    }

    /**
     * @param  list<string>  $hosts
     */
    public function allowedHosts(array $hosts): static
    {
        $normalized = [];

        foreach ($hosts as $host) {
            $clean = rtrim(strtolower(trim((string) $host)), '.');
            if ($clean !== '' && ! in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        $this->allowedHosts = $normalized;

        return $this;
    }

    public function webhookUrl(string|Closure $url): static
    {
        $this->webhookUrl = $url;

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure  $payload
     */
    public function url(
        string|Closure $url,
        string $method = 'POST',
        array|Closure $payload = [],
    ): static {
        $this->webhookUrl = $url;
        $this->httpMethod = strtoupper($method);

        if ($payload instanceof Closure) {
            $this->payloadBuilder = $payload;
        } elseif ($payload !== []) {
            $this->payloadBuilder = static fn (): array => $payload;
        }

        return $this;
    }

    public function method(string $method = 'POST'): static
    {
        $this->httpMethod = strtoupper($method);

        return $this;
    }

    public function secret(#[SensitiveParameter] string|Closure|null $secret, string $header = 'X-Tabula-Signature'): static
    {
        $this->signingSecret = $secret;
        $this->signatureHeader = $header;

        return $this;
    }

    public function payload(Closure $builder): static
    {
        $this->payloadBuilder = $builder;

        return $this;
    }

    /**
     * @param  array<string, string>|Closure(mixed, Request): array<string, string>  $headers
     */
    public function headers(array|Closure $headers): static
    {
        $this->customHeaders = $headers;

        return $this;
    }

    public function timeout(int $seconds = 10): static
    {
        $this->timeoutSeconds = max(1, min(30, $seconds));

        return $this;
    }

    public function retry(int $times = 2, int $sleepMs = 100): static
    {
        $this->retryTimes = max(1, min(3, $times));
        $this->retrySleepMs = max(0, min(5000, $sleepMs));

        return $this;
    }

    /**
     * @param  array<mixed, mixed>  $headers
     * @param  list<string>  $reservedLowerNames
     * @return array<string, string>
     */
    private function sanitizeHeaders(#[SensitiveParameter] array $headers, array $reservedLowerNames): array
    {
        $safe = [];

        foreach ($headers as $name => $value) {
            if (! is_string($name) || ! is_string($value)) {
                continue;
            }

            if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                throw new InvalidArgumentException('Webhook header contains disallowed control characters.');
            }

            $trimmedName = trim($name);
            if ($trimmedName === '' || in_array(strtolower($trimmedName), $reservedLowerNames, true)) {
                continue;
            }

            $safe[$trimmedName] = $value;
        }

        return $safe;
    }

    private function isSensitiveHeaderName(string $lowerName, string $signatureHeaderLower): bool
    {
        if ($lowerName === $signatureHeaderLower) {
            return true;
        }

        if (in_array($lowerName, ['authorization', 'proxy-authorization', 'cookie', 'set-cookie', 'x-api-key', 'api-key'], true)) {
            return true;
        }

        return preg_match('/(?:secret|token|signature|auth|key|password|credential)/', $lowerName) === 1;
    }

    private function sanitizeUrlForDebug(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return '[INVALID_URL]';
        }

        $scheme = strtolower($parts['scheme']);
        $host = $parts['host'];
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $hasExtra = (isset($parts['path']) && $parts['path'] !== '')
            || isset($parts['query'])
            || isset($parts['fragment']);

        return $hasExtra
            ? "{$scheme}://{$host}{$port}/[REDACTED]"
            : "{$scheme}://{$host}{$port}";
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function buildPayload(mixed $target, array $input, Request $request, ActionContext $context): array
    {
        if ($this->payloadBuilder !== null) {
            return (array) ($this->payloadBuilder)($target, $input, $request, $context);
        }

        if ($target instanceof Collection) {
            return [
                'action' => $this->key,
                'row_keys' => $target->map(static fn (mixed $item): string => $context->encodeRowKey($item))->values()->all(),
                'input' => $input,
            ];
        }

        return [
            'action' => $this->key,
            'row_key' => $target !== null ? $context->encodeRowKey($target) : null,
            'input' => $input,
        ];
    }
}
