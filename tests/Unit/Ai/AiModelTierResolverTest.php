<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use InvalidArgumentException;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiModelTier;
use Tabula\Ai\AiModelTierResolver;
use Tabula\Tests\TestCase;

final class AiModelTierResolverTest extends TestCase
{
    public function test_returns_null_when_model_tiers_are_unconfigured(): void
    {
        $resolver = new AiModelTierResolver;
        $aiConfig = AiConfig::make();

        foreach ([
            'query',
            'summarize',
            'what_if_simulation',
            'outlier_investigation',
            'conditional_formatting',
            'formula_columns',
        ] as $capability) {
            $this->assertNull($resolver->resolve($aiConfig, $capability));
            $this->assertNull($aiConfig->modelFor($capability));
            $this->assertNull($resolver->resolveTierName($aiConfig, $capability));
        }

        $this->assertNull($resolver->resolve($aiConfig, '   '));
    }

    public function test_resolution_precedence_and_tier_expansion(): void
    {
        config()->set('tabula.ai.model_tiers', [
            'default' => 'gemini-default-model',
            'tiers' => [
                'routing' => 'gemini-routing-model',
                'fast' => 'gemini-fast-model',
                'reasoning' => 'gemini-reasoning-model',
            ],
            'capabilities' => [
                'query' => 'fast',
                'formula_columns' => 'gemini-formula-literal',
            ],
        ]);

        $resolver = new AiModelTierResolver;
        $base = AiConfig::make();

        // 1. capabilities.* overrides default tier
        $this->assertSame('gemini-fast-model', $resolver->resolve($base, 'query'));
        $this->assertSame('fast', $resolver->resolveTierName($base, 'query'));

        // 2. capabilities.* literal model id
        $this->assertSame('gemini-formula-literal', $resolver->resolve($base, 'formula_columns'));
        $this->assertSame('custom', $resolver->resolveTierName($base, 'formula_columns'));

        // 3. Built-in defaultFor(capability) -> tiers.*
        $this->assertSame('gemini-fast-model', $resolver->resolve($base, 'summarize'));
        $this->assertSame('fast', $resolver->resolveTierName($base, 'summarize'));
        $this->assertSame('gemini-reasoning-model', $resolver->resolve($base, 'what_if_simulation'));
        $this->assertSame('reasoning', $resolver->resolveTierName($base, 'what_if_simulation'));
        $this->assertSame('gemini-routing-model', $resolver->resolve($base, 'conditional_formatting'));
        $this->assertSame('routing', $resolver->resolveTierName($base, 'conditional_formatting'));

        // 4. Per-table AiConfig::modelTier() overrides global capabilities.*
        $overridden = AiConfig::make()
            ->modelTier('query', AiModelTier::Reasoning)
            ->modelTier('summarize', 'gemini-custom-summary');

        $this->assertSame('gemini-reasoning-model', $overridden->modelFor('query'));
        $this->assertSame('reasoning', $overridden->modelTierName('query'));
        $this->assertSame('gemini-custom-summary', $overridden->modelFor('summarize'));
        $this->assertSame('custom', $overridden->modelTierName('summarize'));

        // 5. Passing null clears the per-table override
        $overridden->modelTier('query', null);
        $this->assertNull($overridden->getModelTier('query'));
        $this->assertSame('gemini-fast-model', $overridden->modelFor('query'));
    }

    public function test_falls_back_to_default_when_default_tier_is_unmapped(): void
    {
        config()->set('tabula.ai.model_tiers', [
            'default' => 'gemini-global-default',
            'tiers' => [
                'routing' => null,
                'fast' => null,
                'reasoning' => null,
            ],
            'capabilities' => [],
        ]);

        $aiConfig = AiConfig::make()->modelTier('query', 'fast');

        $this->assertSame('gemini-global-default', $aiConfig->modelFor('query'));
        $this->assertSame('custom', $aiConfig->modelTierName('query'));
    }

    public function test_ignores_invalid_config_model_ids_at_runtime(): void
    {
        config()->set('tabula.ai.model_tiers', [
            'default' => 'invalid model id!',
            'tiers' => [
                'routing' => 'bad/model/name',
                'fast' => 'gemini-valid-fast',
                'reasoning' => '',
            ],
            'capabilities' => [
                'query' => 'invalid capability value!',
                'summarize' => 'fast',
            ],
        ]);

        $resolver = new AiModelTierResolver;
        $aiConfig = AiConfig::make();

        $this->assertNull($resolver->resolve($aiConfig, 'query'));
        $this->assertSame('gemini-valid-fast', $resolver->resolve($aiConfig, 'summarize'));
    }

    public function test_ai_config_model_tier_validates_capability_and_value(): void
    {
        $aiConfig = AiConfig::make();

        $this->expectException(InvalidArgumentException::class);
        $aiConfig->modelTier('bad-cap!', 'fast');
    }

    public function test_ai_config_model_tier_rejects_invalid_model_id(): void
    {
        $aiConfig = AiConfig::make();

        $this->expectException(InvalidArgumentException::class);
        $aiConfig->modelTier('query', 'not valid model!');
    }
}
