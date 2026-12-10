<?php

declare(strict_types=1);

namespace Tabula\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Tabula\AbstractTable;
use Tabula\Comments\CommentsConfig;
use Tabula\Comments\CommentService;
use Tabula\Query\TableQueryContext;
use Tabula\TableConfig;

/**
 * First-class filter for row/cell comment status, mentions, and unread watermarks with SQL EXISTS pushdown.
 *
 * @template TRow of Model = Model
 *
 * @extends Filter<TRow>
 */
class CommentsFilter extends Filter
{
    public const array ALL_MODES = [
        'unresolved',
        'resolved',
        'any',
        'none',
        'mentioned_me',
        'unread',
    ];

    /** @var list<string> */
    protected array $selectedModes = self::ALL_MODES;

    /** @var 'unresolved'|'mentioned_me'|null */
    protected ?string $booleanTarget = null;

    public static function make(string $key = 'comments', ?string $label = null): static
    {
        return new static($key, $label ?? trans('tabula::tabula.comments.title'));
    }

    public static function hasUnresolved(
        string $key = 'has_unresolved_comments',
        ?string $label = null,
    ): static {
        $instance = new static($key, $label ?? trans('tabula::tabula.comments.filter_has_unresolved'));
        $instance->booleanTarget = 'unresolved';

        return $instance;
    }

    public static function mentionedMe(
        string $key = 'mentioned_me',
        ?string $label = null,
    ): static {
        $instance = new static($key, $label ?? trans('tabula::tabula.comments.filter_mentioned_me'));
        $instance->booleanTarget = 'mentioned_me';

        return $instance;
    }

    /**
     * Restrict available select options to a subset of supported modes.
     *
     * @param  list<string>  $modes
     */
    public function modes(array $modes): static
    {
        $valid = array_flip(self::ALL_MODES);
        $filtered = [];

        foreach ($modes as $mode) {
            if (is_string($mode) && isset($valid[$mode]) && ! in_array($mode, $filtered, true)) {
                $filtered[] = $mode;
            }
        }

        if ($filtered !== []) {
            $this->selectedModes = $filtered;
        }

        return $this;
    }

    public function isBooleanMode(): bool
    {
        return $this->booleanTarget !== null;
    }

    public function getBooleanTarget(): ?string
    {
        return $this->booleanTarget;
    }

    public function type(): string
    {
        return $this->isBooleanMode() ? 'boolean' : 'select';
    }

    public function validationRules(Request $request): array
    {
        if ($this->booleanTarget === 'mentioned_me' && $request->user() === null) {
            return [
                '' => ['nullable', Rule::in([false, 0, '0', 'false'])],
            ];
        }

        if ($this->isBooleanMode()) {
            return [
                '' => ['nullable', Rule::in([true, false, 1, 0, '1', '0', 'true', 'false'])],
            ];
        }

        $values = $this->allowedModes($request, null);

        return [
            '' => ['nullable', 'string', Rule::in($values)],
        ];
    }

    public function validationRulesForTable(AbstractTable $table, Request $request, array $allFilterValues = []): array
    {
        if ($this->booleanTarget === 'mentioned_me' && $request->user() === null) {
            return [
                '' => ['nullable', Rule::in([false, 0, '0', 'false'])],
            ];
        }

        if ($this->isBooleanMode()) {
            return [
                '' => ['nullable', Rule::in([true, false, 1, 0, '1', '0', 'true', 'false'])],
            ];
        }

        $commentsConfig = $table->resolveConfig()->getCommentsConfig();
        $values = $this->allowedModes($request, $commentsConfig);

        return [
            '' => ['nullable', 'string', Rule::in($values)],
        ];
    }

    public function apply(Builder $query, mixed $value, TableQueryContext $context): void
    {
        if ($context->endpoint === 'embed' || $value === null || $value === '') {
            return;
        }

        if ($this->queryCallback !== null) {
            ($this->queryCallback)($query, $value, $context);

            return;
        }

        $commentsConfig = $context->config->getCommentsConfig();

        if ($this->booleanTarget !== null) {
            if (! $this->isTruthyToggle($value)) {
                return;
            }

            if ($this->booleanTarget === 'mentioned_me' && $context->request->user() === null) {
                return;
            }

            $mode = $this->booleanTarget;
        } else {
            if (! is_string($value) || ! in_array($value, $this->allowedModes($context->request, $commentsConfig), true)) {
                return;
            }

            $mode = $value;
        }

        CommentService::resolveInstance()->applyCommentsFilter(
            query: $query,
            table: $context->table,
            config: $context->config,
            request: $context->request,
            mode: $mode,
            endpoint: $context->endpoint,
        );
    }

    public function toSchema(Request $request): array
    {
        return $this->buildSchemaForComments($request, null);
    }

    /**
     * @return array<string, mixed>
     */
    public function toSchemaForTable(TableConfig $config, Request $request): array
    {
        return $this->buildSchemaForComments($request, $config->getCommentsConfig());
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSchemaForComments(Request $request, ?CommentsConfig $commentsConfig): array
    {
        $schema = parent::toSchema($request);

        if (! $this->isBooleanMode()) {
            $schema['options'] = $this->buildOptions($request, $commentsConfig);
        }

        return $schema;
    }

    /**
     * @return list<string>
     */
    private function allowedModes(Request $request, ?CommentsConfig $commentsConfig): array
    {
        $isGuest = $request->user() === null;
        $trackUnread = $commentsConfig !== null ? $commentsConfig->tracksUnread() : true;
        $allowed = [];

        foreach ($this->selectedModes as $mode) {
            if ($isGuest && ($mode === 'mentioned_me' || $mode === 'unread')) {
                continue;
            }

            if ($mode === 'unread' && ! $trackUnread) {
                continue;
            }

            $allowed[] = $mode;
        }

        return $allowed;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function buildOptions(Request $request, ?CommentsConfig $commentsConfig): array
    {
        $labels = [
            'unresolved' => trans('tabula::tabula.comments.filter_has_unresolved'),
            'resolved' => trans('tabula::tabula.comments.filter_has_resolved'),
            'any' => trans('tabula::tabula.comments.filter_has_any'),
            'none' => trans('tabula::tabula.comments.filter_has_none'),
            'mentioned_me' => trans('tabula::tabula.comments.filter_mentioned_me'),
            'unread' => trans('tabula::tabula.comments.filter_unread'),
        ];

        $options = [];

        foreach ($this->allowedModes($request, $commentsConfig) as $mode) {
            $options[] = [
                'value' => $mode,
                'label' => $labels[$mode] ?? $mode,
            ];
        }

        return $options;
    }

    private function isTruthyToggle(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value === 1;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true'], true);
        }

        return false;
    }
}
