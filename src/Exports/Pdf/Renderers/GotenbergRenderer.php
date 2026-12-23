<?php

declare(strict_types=1);

namespace Tabula\Exports\Pdf\Renderers;

use Illuminate\Container\Container;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;
use Tabula\Contracts\PdfRenderer;
use Tabula\Exceptions\UnsafeOutboundUrlException;
use Tabula\Exports\Pdf\PdfDocument;
use Tabula\Exports\Pdf\PdfHtmlTemplateBuilder;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Security\Outbound\OutboundUrlPolicy;
use Tabula\Security\Outbound\ValidatedOutboundUrl;
use Throwable;

/**
 * Optional Gotenberg Chromium HTML-to-PDF renderer hardened with Tabula's shared OutboundUrlGuard.
 */
final class GotenbergRenderer implements PdfRenderer
{
    private const CONVERT_ENDPOINT = '/forms/chromium/convert/html';

    private const OVERSIZED_RESPONSE_MESSAGE = 'Gotenberg PDF response exceeds the maximum allowed byte size.';

    /** @var array<string, array{0: string, 1: string}> Paper dimensions in inches for Gotenberg. */
    private const PAPER_INCHES = [
        'a4' => ['8.27', '11.69'],
        'letter' => ['8.5', '11'],
        'legal' => ['8.5', '14'],
    ];

    /**
     * @param  list<string>|null  $allowedHosts
     * @param  list<int>|null  $allowedPorts
     */
    public function __construct(
        private readonly string $baseUrl,
        #[SensitiveParameter]
        private readonly ?string $authToken = null,
        private readonly int $timeoutSeconds = 30,
        private readonly bool $allowInsecureHttp = false,
        private readonly ?array $allowedHosts = null,
        private readonly ?array $allowedPorts = null,
        private readonly bool $allowPrivateNetworks = false,
        private readonly int $maxResponseBytes = 52_428_800,
        private readonly int $maxRetries = 1,
        private readonly int $retrySleepMs = 200,
        private readonly ?PdfHtmlTemplateBuilder $htmlBuilder = null,
        private readonly ?OutboundUrlGuard $urlGuard = null,
    ) {
        if (trim($this->baseUrl) === '') {
            throw new InvalidArgumentException('Gotenberg base URL must be configured.');
        }

        if ($this->maxResponseBytes < 1024) {
            throw new InvalidArgumentException('Gotenberg maxResponseBytes must be at least 1024 bytes.');
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config, ?OutboundUrlGuard $urlGuard = null): self
    {
        $baseUrl = $config['base_url'] ?? null;
        if (! is_string($baseUrl) || trim($baseUrl) === '') {
            throw new InvalidArgumentException('Gotenberg renderer requires [tabula.exports.drivers.pdf.gotenberg.base_url].');
        }

        $allowedHosts = null;
        if (isset($config['allowed_hosts']) && is_array($config['allowed_hosts'])) {
            $hosts = [];
            foreach ($config['allowed_hosts'] as $host) {
                if (is_string($host) && trim($host) !== '') {
                    $hosts[] = trim($host);
                }
            }
            $allowedHosts = $hosts;
        }

        $allowedPorts = null;
        if (isset($config['allowed_ports']) && is_array($config['allowed_ports'])) {
            $ports = [];
            foreach ($config['allowed_ports'] as $port) {
                if (is_numeric($port)) {
                    $ports[] = (int) $port;
                }
            }
            $allowedPorts = $ports;
        }

        $authToken = isset($config['auth_token']) && is_string($config['auth_token']) && $config['auth_token'] !== ''
            ? $config['auth_token']
            : null;

        return new self(
            baseUrl: $baseUrl,
            authToken: $authToken,
            timeoutSeconds: (int) ($config['timeout_seconds'] ?? 30),
            allowInsecureHttp: (bool) ($config['allow_insecure_http'] ?? false),
            allowedHosts: $allowedHosts,
            allowedPorts: $allowedPorts,
            allowPrivateNetworks: (bool) ($config['allow_private_networks'] ?? false),
            maxResponseBytes: (int) ($config['max_response_bytes'] ?? 52_428_800),
            maxRetries: (int) ($config['max_retries'] ?? 1),
            urlGuard: $urlGuard,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'baseUrl' => $this->sanitizeBaseUrlForDebug($this->baseUrl),
            'authToken' => $this->authToken !== null ? '[REDACTED]' : null,
            'timeoutSeconds' => $this->timeoutSeconds,
            'allowInsecureHttp' => $this->allowInsecureHttp,
            'allowedHosts' => $this->allowedHosts,
            'allowedPorts' => $this->allowedPorts,
            'allowPrivateNetworks' => $this->allowPrivateNetworks,
            'maxResponseBytes' => $this->maxResponseBytes,
            'maxRetries' => $this->maxRetries,
        ];
    }

    public function name(): string
    {
        return 'gotenberg';
    }

    public function renderToFile(string $localPath, PdfDocument $document): void
    {
        $validated = $this->validateEndpoint();
        $html = ($this->htmlBuilder ?? new PdfHtmlTemplateBuilder)->build($document);
        $directory = dirname($localPath);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create PDF export directory [{$directory}].");
        }

        try {
            $this->executeConvertRequest($validated, $html, $document, $localPath);
        } catch (Throwable $exception) {
            $this->deletePartialFile($localPath);

            throw $exception;
        }
    }

    public function renderToString(PdfDocument $document): string
    {
        $validated = $this->validateEndpoint();
        $html = ($this->htmlBuilder ?? new PdfHtmlTemplateBuilder)->build($document);

        return $this->executeConvertRequest($validated, $html, $document, null);
    }

    private function executeConvertRequest(
        ValidatedOutboundUrl $validated,
        string $html,
        PdfDocument $document,
        ?string $sinkPath,
    ): string {
        [$paperWidth, $paperHeight] = self::PAPER_INCHES[$document->brand->getPaper()] ?? self::PAPER_INCHES['a4'];
        $isLandscape = $document->effectiveOrientation() === 'landscape';

        $timeout = max(1, min($this->timeoutSeconds, 120));
        $connectTimeout = min(10, $timeout);
        $retries = max(0, min($this->maxRetries, 3));
        $maxResponseBytes = $this->maxResponseBytes;
        $attempts = 0;

        while (true) {
            $attempts++;

            $options = array_merge($validated->httpClientOptions(), [
                'on_headers' => static function (ResponseInterface $psrResponse) use ($maxResponseBytes): void {
                    $length = trim($psrResponse->getHeaderLine('Content-Length'));
                    if ($length !== '' && ctype_digit($length) && (int) $length > $maxResponseBytes) {
                        throw new RuntimeException(self::OVERSIZED_RESPONSE_MESSAGE);
                    }
                },
                'progress' => static function (int|float $downloadTotal, int|float $downloadedBytes) use ($maxResponseBytes): void {
                    if ($downloadTotal > $maxResponseBytes || $downloadedBytes > $maxResponseBytes) {
                        throw new RuntimeException(self::OVERSIZED_RESPONSE_MESSAGE);
                    }
                },
            ]);

            if ($sinkPath !== null) {
                $options['sink'] = $sinkPath;
            }

            try {
                $pending = Http::withOptions($options)
                    ->timeout($timeout)
                    ->connectTimeout($connectTimeout)
                    ->accept('application/pdf')
                    ->attach('files', $html, 'index.html');

                if ($this->authToken !== null && $this->authToken !== '') {
                    $pending = $pending->withToken($this->authToken);
                }

                $response = $pending->post($validated->url, [
                    'paperWidth' => $paperWidth,
                    'paperHeight' => $paperHeight,
                    'landscape' => $isLandscape ? 'true' : 'false',
                    'marginTop' => '0.5',
                    'marginBottom' => '0.5',
                    'marginLeft' => '0.45',
                    'marginRight' => '0.45',
                    'printBackground' => 'true',
                    'preferCssPageSize' => 'true',
                ]);
            } catch (Throwable $exception) {
                $cursor = $exception;
                while ($cursor !== null) {
                    if ($cursor instanceof UnsafeOutboundUrlException) {
                        if ($sinkPath !== null) {
                            $this->deletePartialFile($sinkPath);
                        }

                        throw $cursor;
                    }

                    if ($cursor->getMessage() === self::OVERSIZED_RESPONSE_MESSAGE) {
                        if ($sinkPath !== null) {
                            $this->deletePartialFile($sinkPath);
                        }

                        throw new RuntimeException(self::OVERSIZED_RESPONSE_MESSAGE);
                    }

                    $cursor = $cursor->getPrevious();
                }

                if ($sinkPath !== null) {
                    $this->deletePartialFile($sinkPath);
                }

                if ($exception instanceof ConnectionException) {
                    if ($attempts <= $retries) {
                        $this->sleepBeforeRetry($attempts, null);

                        continue;
                    }

                    throw new RuntimeException('Gotenberg PDF service connection failed.');
                }

                throw new RuntimeException('Gotenberg PDF conversion failed.');
            }

            $status = $response->status();
            if (($status === 429 || $status >= 500) && $attempts <= $retries) {
                $retryAfterMs = $this->parseRetryAfterMs($response->header('Retry-After'));
                unset($response);
                if ($sinkPath !== null) {
                    $this->deletePartialFile($sinkPath);
                }

                $this->sleepBeforeRetry($attempts, $retryAfterMs);

                continue;
            }

            if (! $response->successful()) {
                unset($response);
                if ($sinkPath !== null) {
                    $this->deletePartialFile($sinkPath);
                }

                throw new RuntimeException(sprintf('Gotenberg PDF conversion failed with HTTP status %d.', $status));
            }

            $contentLengthHeader = $response->header('Content-Length');
            if (is_string($contentLengthHeader) && ctype_digit(trim($contentLengthHeader))) {
                if ((int) trim($contentLengthHeader) > $maxResponseBytes) {
                    unset($response);
                    if ($sinkPath !== null) {
                        $this->deletePartialFile($sinkPath);
                    }

                    throw new RuntimeException(self::OVERSIZED_RESPONSE_MESSAGE);
                }
            }

            if ($sinkPath !== null) {
                unset($response);
                clearstatcache(true, $sinkPath);
                $fileSize = is_file($sinkPath) ? filesize($sinkPath) : false;

                if ($fileSize === false || $fileSize > $maxResponseBytes) {
                    $this->deletePartialFile($sinkPath);

                    throw new RuntimeException(
                        $fileSize === false
                            ? "Unable to write PDF output to [{$sinkPath}]."
                            : self::OVERSIZED_RESPONSE_MESSAGE,
                    );
                }

                $handle = @fopen($sinkPath, 'rb');
                $magic = $handle !== false ? fread($handle, 5) : false;
                if ($handle !== false) {
                    fclose($handle);
                }

                if ($magic !== '%PDF-') {
                    $this->deletePartialFile($sinkPath);

                    throw new RuntimeException('Gotenberg PDF service returned a response that is not a valid PDF.');
                }

                return '';
            }

            $body = $response->body();
            if (strlen($body) > $maxResponseBytes) {
                throw new RuntimeException(self::OVERSIZED_RESPONSE_MESSAGE);
            }

            if (! str_starts_with($body, '%PDF-')) {
                throw new RuntimeException('Gotenberg PDF service returned a response that is not a valid PDF.');
            }

            return $body;
        }
    }

    private function validateEndpoint(): ValidatedOutboundUrl
    {
        $trimmedBase = trim($this->baseUrl);
        $parts = parse_url($trimmedBase);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new UnsafeOutboundUrlException('Gotenberg base URL is malformed.', 'invalid_url');
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new UnsafeOutboundUrlException(
                'Gotenberg base URL must not contain query strings or fragments.',
                'invalid_url',
            );
        }

        $endpoint = rtrim($trimmedBase, '/').self::CONVERT_ENDPOINT;

        $policy = new OutboundUrlPolicy(
            requireHttps: ! $this->allowInsecureHttp,
            allowedSchemes: $this->allowInsecureHttp ? ['http', 'https'] : ['https'],
            allowedPorts: $this->allowedPorts ?? ($this->allowInsecureHttp ? [80, 443] : [443]),
            allowedHosts: $this->allowedHosts ?? [],
            allowPrivateNetworks: $this->allowPrivateNetworks,
            allowRedirects: false,
            maxRedirects: 0,
        );

        $guard = $this->urlGuard ?? $this->resolveUrlGuard();

        return $guard->validate($endpoint, $policy);
    }

    private function resolveUrlGuard(): OutboundUrlGuard
    {
        $container = Container::getInstance();

        if ($container->bound(OutboundUrlGuard::class)) {
            $guard = $container->make(OutboundUrlGuard::class);
            if ($guard instanceof OutboundUrlGuard) {
                return $guard;
            }
        }

        return new OutboundUrlGuard;
    }

    private function sanitizeBaseUrlForDebug(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return '[INVALID_URL]';
        }

        $scheme = strtolower($parts['scheme']);
        $host = $parts['host'];
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = isset($parts['path']) && is_string($parts['path']) ? $parts['path'] : '';

        return "{$scheme}://{$host}{$port}{$path}";
    }

    private function deletePartialFile(string $localPath): void
    {
        clearstatcache(true, $localPath);
        if (is_file($localPath)) {
            @unlink($localPath);
        }
    }

    private function parseRetryAfterMs(string $header): ?int
    {
        $trimmed = trim($header);
        if ($trimmed === '') {
            return null;
        }

        if (is_numeric($trimmed)) {
            return min(5000, max(0, (int) ceil(((float) $trimmed) * 1000)));
        }

        $timestamp = strtotime($trimmed);
        if ($timestamp === false) {
            return null;
        }

        return min(5000, max(0, ($timestamp - time()) * 1000));
    }

    private function sleepBeforeRetry(int $attempt, ?int $retryAfterMs = null): void
    {
        if ($retryAfterMs !== null) {
            $delayMs = min(5000, max(0, $retryAfterMs));
        } else {
            $baseMs = max(0, min($this->retrySleepMs, 5000));
            if ($baseMs === 0) {
                return;
            }

            $exponentialMs = min(5000, $baseMs * (2 ** max(0, $attempt - 1)));
            $jitterMs = random_int(0, min(100, $exponentialMs));
            $delayMs = min(5000, $exponentialMs + $jitterMs);
        }

        if ($delayMs > 0) {
            usleep($delayMs * 1000);
        }
    }
}
