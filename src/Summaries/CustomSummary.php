<?php

declare(strict_types=1);

namespace Tabula\Summaries;

use Closure;

class CustomSummary extends Summarizer
{
    private Closure $resolver;

    private function __construct(string $key, string $label, Closure $resolver)
    {
        $this->key = $key;
        $this->label = $label;
        $this->resolver = $resolver;
    }

    public static function make(?string $key = null, ?string $label = null, ?Closure $resolver = null): static
    {
        return new static(
            $key ?? 'custom',
            $label ?? 'Custom',
            $resolver ?? static fn (): mixed => null,
        );
    }

    public function aggregateName(): string
    {
        return 'custom';
    }

    public function getResolver(): Closure
    {
        return $this->resolver;
    }
}
