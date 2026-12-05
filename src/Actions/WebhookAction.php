<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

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

            $payload = $this->buildPayload($target, $input, $request, $context);
            $jsonBody = json_encode($payload, JSON_THROW_ON_ERROR);

            $headers = $this->customHeaders instanceof Closure
                ? (array) ($this->customHeaders)($target, $request)
                : $this->customHeaders;
            $headers['Content-Type'] = 'application/json';

            $secret = $this->signingSecret instanceof Closure
                ? ($this->signingSecret)($target, $request)
                : $this->signingSecret;

            if (is_string($secret) && $secret !== '') {
                $headers[$this->signatureHeader] = 'sha256='.hash_hmac('sha256', $jsonBody, $secret);
            }

            $client = Http::withHeaders($headers)
                ->timeout($this->timeoutSeconds)
                ->withBody($jsonBody, 'application/json');

            if ($this->retryTimes > 1) {
                $client = $client->retry($this->retryTimes, $this->retrySleepMs, throw: false);
            }

            $response = $client->send(strtoupper($this->httpMethod), $url);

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

    public function secret(string|Closure|null $secret, string $header = 'X-Tabula-Signature'): static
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
        $this->timeoutSeconds = max(1, $seconds);

        return $this;
    }

    public function retry(int $times = 2, int $sleepMs = 100): static
    {
        $this->retryTimes = max(1, $times);
        $this->retrySleepMs = max(0, $sleepMs);

        return $this;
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
