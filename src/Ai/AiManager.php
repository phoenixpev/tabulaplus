<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Container\Container;
use InvalidArgumentException;
use Tabula\Ai\Drivers\ArrayFakeAiDriver;
use Tabula\Ai\Drivers\GeminiAiDriver;
use Tabula\Ai\Drivers\NullAiDriver;
use Tabula\Contracts\AiModelOverridable;
use Tabula\Contracts\TableAiDriver;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Support\AbstractDriverManager;
use Tabula\TableConfig;

/**
 * Resolves built-in and custom TableAiDriver instances registered via Tabula::extendAiDriver() or config.
 */
final class AiManager extends AbstractDriverManager
{
    public function resolveDriverName(TableConfig $config): string
    {
        $configured = $config->getAiConfig()?->getDriver();

        if (is_string($configured) && trim($configured) !== '') {
            return strtolower(trim($configured));
        }

        $global = strtolower(trim($this->configString('tabula.ai.driver', 'null')));

        return $global !== '' ? $global : 'null';
    }

    public function driver(?string $name = null, ?string $modelOverride = null): TableAiDriver
    {
        $driverName = strtolower(trim($name ?? $this->configString('tabula.ai.driver', 'null')));

        if ($driverName === '') {
            $driverName = 'null';
        }

        $driverConfig = $this->driverConfig('tabula.ai.drivers', $driverName);

        $custom = $this->resolveCustomExtension(
            $this->resolveTabulaManager()->aiDriverExtensions(),
            $driverName,
            TableAiDriver::class,
            'AI driver',
            $driverConfig,
        );

        if ($custom !== null) {
            $driver = $custom;
        } else {
            $configuredClass = is_string($driverConfig['driver'] ?? null) ? $driverConfig['driver'] : null;

            if ($configuredClass !== null && $configuredClass !== '') {
                $resolved = Container::getInstance()->make($configuredClass);

                if (! $resolved instanceof TableAiDriver) {
                    throw new InvalidArgumentException(sprintf(
                        'Configured AI driver [%s] must implement %s.',
                        $configuredClass,
                        TableAiDriver::class,
                    ));
                }

                $driver = $resolved;
            } else {
                $driver = match ($driverName) {
                    'null' => new NullAiDriver,
                    'array', 'fake' => new ArrayFakeAiDriver,
                    'gemini' => $this->createGeminiDriver($driverConfig),
                    default => throw AiDriverUnavailableException::unconfigured($driverName),
                };
            }
        }

        if ($modelOverride !== null && trim($modelOverride) !== '' && $driver instanceof AiModelOverridable) {
            $driver = $driver->withModel(trim($modelOverride));
        }

        return $driver;
    }

    /**
     * @param  array<string, mixed>|null  $driverConfig
     */
    public function createGeminiDriver(?array $driverConfig = null): GeminiAiDriver
    {
        $config = $driverConfig ?? $this->driverConfig('tabula.ai.drivers', 'gemini');
        $configuredModel = is_string($config['model'] ?? null) && trim($config['model']) !== ''
            ? trim($config['model'])
            : 'gemini-3.5-flash-lite';

        return new GeminiAiDriver(
            apiKey: is_string($config['api_key'] ?? null) ? $config['api_key'] : '',
            model: $configuredModel,
            baseUrl: is_string($config['base_url'] ?? null) && trim($config['base_url']) !== ''
                ? $config['base_url']
                : 'https://generativelanguage.googleapis.com/v1beta',
            name: $this->nullableScalarString($config['name'] ?? null),
            projectName: $this->nullableScalarString($config['project_name'] ?? null),
            projectNumber: $this->nullableScalarString($config['project_number'] ?? null),
            timeoutSeconds: is_numeric($config['timeout_seconds'] ?? null) ? (int) $config['timeout_seconds'] : 20,
            connectTimeoutSeconds: is_numeric($config['connect_timeout_seconds'] ?? null) ? (int) $config['connect_timeout_seconds'] : 5,
            temperature: is_numeric($config['temperature'] ?? null) ? (float) $config['temperature'] : 0.1,
            maxOutputTokens: is_numeric($config['max_output_tokens'] ?? null) ? (int) $config['max_output_tokens'] : 2048,
        );
    }

    public function forTable(TableConfig $config): TableAiDriver
    {
        return $this->driver($this->resolveDriverName($config));
    }

    private function nullableScalarString(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
