<?php

declare(strict_types=1);

namespace Tabula\Ai\Prompts;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;

/**
 * Fluent code-defined prompt template builder declared in AiConfig::prompts().
 */
class AiPromptTemplate
{
    protected string $title;

    protected ?string $description = null;

    protected ?string $category = null;

    protected string $target = 'query';

    protected string $template = '';

    protected ?string $mergeMode = null;

    /** @var list<AiPromptParameter> */
    protected array $parameters = [];

    protected bool $isPinned = false;

    protected bool|Closure $visible = true;

    final protected function __construct(
        protected readonly string $key,
        ?string $title = null,
    ) {
        $cleanKey = AiPromptInterpolator::sanitizePlainText($key);

        if ($cleanKey === '') {
            throw new InvalidArgumentException('AI prompt template key cannot be empty.');
        }

        $cleanTitle = $title !== null ? AiPromptInterpolator::sanitizePlainText($title) : '';
        $this->title = $cleanTitle !== '' ? mb_substr($cleanTitle, 0, 120) : Str::headline($cleanKey);
    }

    public static function make(string $key, ?string $title = null): static
    {
        return new static($key, $title);
    }

    public function title(string $title): static
    {
        $clean = AiPromptInterpolator::sanitizePlainText($title);

        if ($clean === '') {
            throw new InvalidArgumentException("AI prompt template [{$this->key}] title cannot be empty.");
        }

        $this->title = mb_substr($clean, 0, 120);

        return $this;
    }

    public function description(?string $description): static
    {
        if ($description === null) {
            $this->description = null;

            return $this;
        }

        $clean = AiPromptInterpolator::sanitizePlainText($description);
        $this->description = $clean !== '' ? mb_substr($clean, 0, 280) : null;

        return $this;
    }

    public function category(?string $category): static
    {
        if ($category === null) {
            $this->category = null;

            return $this;
        }

        $clean = AiPromptInterpolator::sanitizePlainText($category);
        $this->category = $clean !== '' ? mb_substr($clean, 0, 64) : null;

        return $this;
    }

    public function target(string $target): static
    {
        $normalized = strtolower(trim($target));

        if (! in_array($normalized, ['query', 'summarize'], true)) {
            throw new InvalidArgumentException("Invalid AI prompt template target [{$target}]. Expected 'query' or 'summarize'.");
        }

        $this->target = $normalized;

        return $this;
    }

    public function template(string $template): static
    {
        $this->template = AiPromptInterpolator::sanitizePlainText($template);

        return $this;
    }

    public function mergeMode(?string $mode): static
    {
        if ($mode === null) {
            $this->mergeMode = null;

            return $this;
        }

        $normalized = strtolower(trim($mode));

        if (! in_array($normalized, ['merge', 'replace'], true)) {
            throw new InvalidArgumentException("Invalid AI prompt mergeMode [{$mode}]. Expected 'merge', 'replace', or null.");
        }

        $this->mergeMode = $normalized;

        return $this;
    }

    /**
     * @param  list<AiPromptParameter>  $parameters
     */
    public function parameters(array $parameters): static
    {
        $validated = [];

        foreach ($parameters as $param) {
            if (! $param instanceof AiPromptParameter) {
                throw new InvalidArgumentException('All AI prompt template parameters must be instances of '.AiPromptParameter::class.'.');
            }

            $validated[] = $param;
        }

        $this->parameters = $validated;

        return $this;
    }

    public function pinned(bool $pinned = true): static
    {
        $this->isPinned = $pinned;

        return $this;
    }

    public function visible(bool|Closure $condition): static
    {
        $this->visible = $condition;

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getId(): string
    {
        return str_starts_with($this->key, 'code:') ? $this->key : "code:{$this->key}";
    }

    public function getTarget(): string
    {
        return $this->target;
    }

    public function isVisible(Request $request): bool
    {
        if (is_bool($this->visible)) {
            return $this->visible;
        }

        return $this->evaluateVisibilityCallback($this->visible, $request);
    }

    public function toTemplateData(): AiPromptTemplateData
    {
        $paramDefs = array_values(array_map(
            static fn (AiPromptParameter $param): array => $param->toDefinitionArray(),
            $this->parameters,
        ));

        return new AiPromptTemplateData(
            id: $this->getId(),
            title: $this->title,
            template: $this->template,
            target: $this->target,
            description: $this->description,
            category: $this->category,
            mergeMode: $this->target === 'summarize' ? null : $this->mergeMode,
            parameters: $paramDefs,
            source: 'code',
            scope: 'code',
            isPinned: $this->isPinned,
            canEdit: false,
            canDelete: false,
            ownerName: null,
        );
    }

    private function evaluateVisibilityCallback(Closure $callback, Request $request): bool
    {
        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) $callback();
        }

        $firstType = $params[0]->getType();

        if (count($params) >= 2) {
            if ($firstType instanceof ReflectionNamedType && ($firstType->getName() === Request::class || is_a($request, $firstType->getName()))) {
                return (bool) $callback($request, $request->user());
            }

            return (bool) $callback($request->user(), $request);
        }

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) $callback($request->user(), $request);
        }

        if ($firstType === null && $params[0]->getName() === 'user') {
            return (bool) $callback($request->user());
        }

        return (bool) $callback($request);
    }
}
