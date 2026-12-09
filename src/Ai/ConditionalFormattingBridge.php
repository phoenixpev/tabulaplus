<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Tabula\Contracts\AiFormattingFieldResolver;
use Tabula\Contracts\AiFormattingRuleSanitizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Decoupled runtime bridge inspecting optional FEAT-06 TableConfig hooks, field resolver, and rule sanitizer.
 */
final class ConditionalFormattingBridge
{
    private const string FEAT06_FIELD_RESOLVER = 'Tabula\\Formatting\\ConditionalFormattingFieldResolver';

    private const string FEAT06_RULE_SANITIZER = 'Tabula\\Formatting\\ConditionalFormattingSanitizer';

    private static bool $fakeUnavailable = false;

    /**
     * @internal
     */
    public static function fakeUnavailable(bool $unavailable = true): void
    {
        self::$fakeUnavailable = $unavailable;
    }

    /**
     * @internal
     */
    public static function resetForTesting(): void
    {
        self::$fakeUnavailable = false;
    }

    public function isFeaturePresent(): bool
    {
        if (self::$fakeUnavailable) {
            return false;
        }

        $container = Container::getInstance();

        $hasResolver = $container->bound(AiFormattingFieldResolver::class)
            || class_exists(self::FEAT06_FIELD_RESOLVER);

        $hasSanitizer = $container->bound(AiFormattingRuleSanitizer::class)
            || class_exists(self::FEAT06_RULE_SANITIZER);

        return $hasResolver && $hasSanitizer;
    }

    public function allowsConditionalFormatting(TableConfig $config): bool
    {
        return $this->boolConfigHook($config, 'allowsConditionalFormatting', false);
    }

    public function canManageConditionalFormatting(TableConfig $config, Request $request): bool
    {
        if (! $this->hasConfigHook($config, 'canManageConditionalFormatting')) {
            return false;
        }

        return (bool) $this->invokeConfigHook($config, 'canManageConditionalFormatting', [$request]);
    }

    public function getFormattingMaxRules(TableConfig $config): int
    {
        return $this->intConfigHook($config, 'getFormattingMaxRules', 20, 1, 50);
    }

    public function getFormattingMaxConditionDepth(TableConfig $config): int
    {
        return $this->intConfigHook($config, 'getFormattingMaxConditionDepth', 2, 1, 3);
    }

    public function getFormattingMaxPredicatesPerRule(TableConfig $config): int
    {
        return $this->intConfigHook($config, 'getFormattingMaxPredicatesPerRule', 10, 1, 25);
    }

    public function allowsFormattingRowScope(TableConfig $config): bool
    {
        return $this->boolConfigHook($config, 'allowsFormattingRowScope', true);
    }

    public function allowsFormattingCellScope(TableConfig $config): bool
    {
        return $this->boolConfigHook($config, 'allowsFormattingCellScope', true);
    }

    public function allowsFormattingColumnComparison(TableConfig $config): bool
    {
        return $this->boolConfigHook($config, 'allowsFormattingColumnComparison', true);
    }

    public function allowsFormattingCuratedPalette(TableConfig $config): bool
    {
        return $this->boolConfigHook($config, 'allowsFormattingCuratedPalette', true);
    }

    public function resolveFieldResolver(?AiFormattingFieldResolver $explicit = null): ?AiFormattingFieldResolver
    {
        if ($explicit !== null) {
            return $explicit;
        }

        if (self::$fakeUnavailable) {
            return null;
        }

        $container = Container::getInstance();

        if ($container->bound(AiFormattingFieldResolver::class)) {
            $bound = $container->make(AiFormattingFieldResolver::class);

            if ($bound instanceof AiFormattingFieldResolver) {
                return $bound;
            }
        }

        if (! class_exists(self::FEAT06_FIELD_RESOLVER)) {
            return null;
        }

        return new class($container) implements AiFormattingFieldResolver
        {
            public function __construct(private readonly Container $container) {}

            public function resolve(array $visibleColumns, TableBuilder $builder, Request $request): array
            {
                /** @var object $resolver */
                $resolver = $this->container->make('Tabula\\Formatting\\ConditionalFormattingFieldResolver');

                /** @var list<array<string, mixed>> $fields */
                $fields = $resolver->resolve($visibleColumns, $builder, $request);

                return $fields;
            }
        };
    }

    public function resolveRuleSanitizer(?AiFormattingRuleSanitizer $explicit = null): ?AiFormattingRuleSanitizer
    {
        if ($explicit !== null) {
            return $explicit;
        }

        if (self::$fakeUnavailable) {
            return null;
        }

        $container = Container::getInstance();

        if ($container->bound(AiFormattingRuleSanitizer::class)) {
            $bound = $container->make(AiFormattingRuleSanitizer::class);

            if ($bound instanceof AiFormattingRuleSanitizer) {
                return $bound;
            }
        }

        if (! class_exists(self::FEAT06_RULE_SANITIZER)) {
            return null;
        }

        return new class($container) implements AiFormattingRuleSanitizer
        {
            public function __construct(private readonly Container $container) {}

            public function validateOrFail(array $rawRules, TableConfig $config, array $visibleColumns, TableBuilder $builder): array
            {
                /** @var object $sanitizer */
                $sanitizer = $this->container->make('Tabula\\Formatting\\ConditionalFormattingSanitizer');

                /** @var list<array<string, mixed>> $validated */
                $validated = $sanitizer->validateOrFail($rawRules, $config, $visibleColumns, $builder);

                return $validated;
            }

            public function sanitizeForRead(array $rawRules, TableConfig $config, array $visibleColumns, TableBuilder $builder): array
            {
                /** @var object $sanitizer */
                $sanitizer = $this->container->make('Tabula\\Formatting\\ConditionalFormattingSanitizer');

                /** @var list<array<string, mixed>> $sanitized */
                $sanitized = $sanitizer->sanitizeForRead($rawRules, $config, $visibleColumns, $builder);

                return $sanitized;
            }
        };
    }

    private function hasConfigHook(TableConfig $config, string $method): bool
    {
        return method_exists($config, $method) || TableConfig::hasMacro($method);
    }

    private function boolConfigHook(TableConfig $config, string $method, bool $default): bool
    {
        if (! $this->hasConfigHook($config, $method)) {
            return $default;
        }

        return (bool) $this->invokeConfigHook($config, $method);
    }

    private function intConfigHook(TableConfig $config, string $method, int $default, int $min, int $max): int
    {
        if (! $this->hasConfigHook($config, $method)) {
            return $default;
        }

        $value = $this->invokeConfigHook($config, $method);
        $intVal = is_numeric($value) ? (int) $value : $default;

        return max($min, min($max, $intVal));
    }

    /**
     * @param  list<mixed>  $args
     */
    private function invokeConfigHook(TableConfig $config, string $method, array $args = []): mixed
    {
        if (TableConfig::hasMacro($method)) {
            return $config->__call($method, $args);
        }

        return $config->{$method}(...$args);
    }
}
