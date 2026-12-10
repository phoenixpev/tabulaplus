<?php

declare(strict_types=1);

namespace Tabula\Ai;

use InvalidArgumentException;
use Tabula\Support\ContainerConfig;

/**
 * Resolves the effective server-side AI model identifier and observability tier for one capability.
 */
final class AiModelTierResolver
{
    /** Gemini's model id grammar, mirrored from GeminiAiDriver::prepareRequestContext(). */
    public const string MODEL_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/';

    /**
     * Resolve the model id for one capability. Returns null to mean "leave the driver default alone".
     */
    public function resolve(AiConfig $aiConfig, string $capability, ?string $driverName = null): ?string
    {
        return $this->resolvePair($aiConfig, $capability)[0];
    }

    /**
     * Resolve the tier name for observability only.
     *
     * @return 'routing'|'fast'|'reasoning'|'custom'|null
     */
    public function resolveTierName(AiConfig $aiConfig, string $capability): ?string
    {
        return $this->resolvePair($aiConfig, $capability)[1];
    }

    /**
     * Validate global tabula.ai.model_tiers configuration.
     *
     * @throws InvalidArgumentException
     */
    public function validateGlobalConfiguration(): void
    {
        $rawConfig = ContainerConfig::get('tabula.ai.model_tiers');

        if ($rawConfig === null) {
            return;
        }

        if (! is_array($rawConfig)) {
            throw new InvalidArgumentException('Invalid [tabula.ai.model_tiers] configuration: expected array.');
        }

        if (array_key_exists('default', $rawConfig) && $rawConfig['default'] !== null) {
            if (! is_string($rawConfig['default'])) {
                throw new InvalidArgumentException('Invalid value configured at [tabula.ai.model_tiers.default].');
            }

            $trimmed = trim($rawConfig['default']);

            if ($trimmed !== '' && ! $this->isValidTierOrModel($trimmed)) {
                throw new InvalidArgumentException("Invalid model id or tier [{$trimmed}] configured at [tabula.ai.model_tiers.default].");
            }
        }

        if (array_key_exists('tiers', $rawConfig) && $rawConfig['tiers'] !== null) {
            if (! is_array($rawConfig['tiers'])) {
                throw new InvalidArgumentException('Invalid [tabula.ai.model_tiers.tiers] configuration: expected array.');
            }

            foreach ($rawConfig['tiers'] as $tierKey => $modelId) {
                if (AiModelTier::tryFromLoose((string) $tierKey) === null) {
                    throw new InvalidArgumentException("Unknown tier name [{$tierKey}] configured under [tabula.ai.model_tiers.tiers].");
                }

                if ($modelId === null) {
                    continue;
                }

                if (! is_string($modelId)) {
                    throw new InvalidArgumentException("Invalid model id configured at [tabula.ai.model_tiers.tiers.{$tierKey}].");
                }

                $trimmed = trim($modelId);

                if ($trimmed !== '' && preg_match(self::MODEL_PATTERN, $trimmed) !== 1) {
                    throw new InvalidArgumentException("Invalid model id [{$trimmed}] configured at [tabula.ai.model_tiers.tiers.{$tierKey}].");
                }
            }
        }

        if (array_key_exists('capabilities', $rawConfig) && $rawConfig['capabilities'] !== null) {
            if (! is_array($rawConfig['capabilities'])) {
                throw new InvalidArgumentException('Invalid [tabula.ai.model_tiers.capabilities] configuration: expected array.');
            }

            foreach ($rawConfig['capabilities'] as $cap => $value) {
                if (! is_string($cap) || preg_match('/^[a-z_]{2,32}$/', strtolower(trim($cap))) !== 1) {
                    throw new InvalidArgumentException("Invalid AI capability [{$cap}] configured under [tabula.ai.model_tiers.capabilities].");
                }

                if ($value === null) {
                    continue;
                }

                if (! is_string($value)) {
                    throw new InvalidArgumentException("Invalid model id or tier configured at [tabula.ai.model_tiers.capabilities.{$cap}].");
                }

                $trimmed = trim($value);

                if ($trimmed !== '' && ! $this->isValidTierOrModel($trimmed)) {
                    throw new InvalidArgumentException("Invalid model id or tier [{$trimmed}] configured at [tabula.ai.model_tiers.capabilities.{$cap}].");
                }
            }
        }
    }

    /**
     * Validate per-table AiConfig::getModelTiers() entries.
     *
     * @throws InvalidArgumentException
     */
    public function validateTableConfiguration(AiConfig $aiConfig): void
    {
        foreach ($aiConfig->getModelTiers() as $cap => $value) {
            $key = strtolower(trim((string) $cap));

            if (preg_match('/^[a-z_]{2,32}$/', $key) !== 1) {
                throw new InvalidArgumentException("Invalid AI capability [{$cap}] in table modelTiers.");
            }

            $trimmed = trim((string) $value);

            if ($trimmed === '' || ! $this->isValidTierOrModel($trimmed)) {
                throw new InvalidArgumentException("Invalid AI model tier or id [{$trimmed}] for capability [{$key}].");
            }
        }
    }

    /**
     * @return array{0: ?string, 1: 'routing'|'fast'|'reasoning'|'custom'|null}
     */
    private function resolvePair(AiConfig $aiConfig, string $capability): array
    {
        $capability = strtolower(trim($capability));

        if ($capability === '') {
            return [null, null];
        }

        $defaultTier = AiModelTier::defaultFor($capability);

        $candidates = [
            $aiConfig->getModelTier($capability),
            ContainerConfig::nullableString("tabula.ai.model_tiers.capabilities.{$capability}"),
            $defaultTier->value,
            ContainerConfig::nullableString('tabula.ai.model_tiers.default'),
        ];

        foreach ($candidates as $raw) {
            if ($raw === null) {
                continue;
            }

            $trimmed = trim($raw);

            if ($trimmed === '') {
                continue;
            }

            $tier = AiModelTier::tryFromLoose($trimmed);

            if ($tier !== null) {
                $mapped = ContainerConfig::nullableString("tabula.ai.model_tiers.tiers.{$tier->value}");
                $mapped = $mapped !== null ? trim($mapped) : null;

                if ($mapped !== null && preg_match(self::MODEL_PATTERN, $mapped) === 1) {
                    return [$mapped, $tier->value];
                }

                continue;
            }

            if (preg_match(self::MODEL_PATTERN, $trimmed) === 1) {
                return [$trimmed, 'custom'];
            }
        }

        return [null, null];
    }

    private function isValidTierOrModel(string $value): bool
    {
        return AiModelTier::tryFromLoose($value) !== null || preg_match(self::MODEL_PATTERN, $value) === 1;
    }
}
