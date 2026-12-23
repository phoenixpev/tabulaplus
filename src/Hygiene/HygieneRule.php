<?php

declare(strict_types=1);

namespace Tabula\Hygiene;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\Enums\HygieneRuleType;
use Tabula\Enums\HygieneSeverity;

/**
 * Declarative data-hygiene rule supporting all six built-in rule types and safe fix descriptors.
 */
final class HygieneRule
{
    private const int MAX_REGEX_LENGTH = 256;

    /** @var list<string> */
    public const array BUILT_IN_FORMATS = [
        'email',
        'url',
        'e164_phone',
        'uuid',
        'iso_date',
        'iso_currency',
        'postal_code',
    ];

    private HygieneSeverity $severity;

    private ?string $column;

    private ?string $fixActionKey = null;

    private ?string $fixInlineColumn = null;

    private ?string $messageTemplate = null;

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $statuses
     */
    private function __construct(
        private readonly string $key,
        private readonly string $label,
        private readonly HygieneRuleType $type,
        HygieneSeverity $defaultSeverity,
        ?string $defaultColumn,
        private readonly array $columns = [],
        private readonly array $statuses = [],
        private readonly ?int $olderThanHours = null,
        private readonly ?string $timestampColumn = null,
        private readonly ?string $format = null,
        private readonly int|float|null $min = null,
        private readonly int|float|null $max = null,
        private readonly ?string $foreignKeyColumn = null,
        private readonly ?string $relationName = null,
        private readonly ?Closure $evaluator = null,
        private readonly ?Closure $queryScope = null,
    ) {
        $this->severity = $defaultSeverity;
        $this->column = $defaultColumn;
    }

    /**
     * @param  string|list<string>  $columns
     */
    public static function missingRequired(string $key, string|array $columns, ?string $label = null): self
    {
        $trimmedKey = self::validateKey($key);
        $raw = is_string($columns) ? [$columns] : $columns;
        $normalized = [];

        foreach ($raw as $column) {
            if (! is_string($column) || trim($column) === '') {
                throw new InvalidArgumentException("Hygiene rule [{$trimmedKey}] contains an empty column name.");
            }

            $trimmed = trim($column);

            if (! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        if ($normalized === []) {
            throw new InvalidArgumentException("Hygiene rule [{$trimmedKey}] requires at least one column.");
        }

        return new self(
            key: $trimmedKey,
            label: self::resolveLabel($trimmedKey, $label),
            type: HygieneRuleType::MissingRequired,
            defaultSeverity: HygieneSeverity::Error,
            defaultColumn: $normalized[0],
            columns: $normalized,
        );
    }

    /**
     * @param  list<string>|string  $statuses
     */
    public static function staleStatus(
        string $key,
        string $statusColumn,
        array|string $statuses,
        int $olderThanHours,
        string $timestampColumn = 'updated_at',
        ?string $label = null,
    ): self {
        $trimmedKey = self::validateKey($key);
        $trimmedStatusCol = trim($statusColumn);
        $trimmedTsCol = trim($timestampColumn);

        if ($trimmedStatusCol === '' || $trimmedTsCol === '') {
            throw new InvalidArgumentException("Hygiene rule [{$trimmedKey}] requires non-empty status and timestamp columns.");
        }

        if ($olderThanHours < 1) {
            throw new InvalidArgumentException("Hygiene rule [{$trimmedKey}] olderThanHours must be >= 1.");
        }

        $rawStatuses = is_string($statuses) ? [$statuses] : $statuses;
        $normalizedStatuses = [];

        foreach ($rawStatuses as $status) {
            if (is_string($status) && $status !== '' && ! in_array($status, $normalizedStatuses, true)) {
                $normalizedStatuses[] = $status;
            }
        }

        if ($normalizedStatuses === []) {
            throw new InvalidArgumentException("Hygiene rule [{$trimmedKey}] requires at least one status value.");
        }

        return new self(
            key: $trimmedKey,
            label: self::resolveLabel($trimmedKey, $label),
            type: HygieneRuleType::StaleStatus,
            defaultSeverity: HygieneSeverity::Warning,
            defaultColumn: $trimmedStatusCol,
            columns: [$trimmedStatusCol],
            statuses: $normalizedStatuses,
            olderThanHours: $olderThanHours,
            timestampColumn: $trimmedTsCol,
        );
    }

    public static function invalidFormat(
        string $key,
        string $column,
        string $format,
        ?string $label = null,
    ): self {
        $trimmedKey = self::validateKey($key);
        $trimmedCol = trim($column);
        $trimmedFormat = trim($format);

        if ($trimmedCol === '') {
            throw new InvalidArgumentException("Hygiene rule [{$trimmedKey}] requires a non-empty column.");
        }

        if ($trimmedFormat === '') {
            throw new InvalidArgumentException("Hygiene rule [{$trimmedKey}] requires a built-in format name or valid PCRE regex.");
        }

        if (! in_array($trimmedFormat, self::BUILT_IN_FORMATS, true)) {
            if (strlen($trimmedFormat) > self::MAX_REGEX_LENGTH) {
                throw new InvalidArgumentException(
                    "Hygiene rule [{$trimmedKey}] regex exceeds maximum length of ".self::MAX_REGEX_LENGTH.' characters.',
                );
            }

            set_error_handler(static fn (): bool => true);

            try {
                $check = preg_match($trimmedFormat, '');
            } finally {
                restore_error_handler();
            }

            if ($check === false) {
                throw new InvalidArgumentException("Hygiene rule [{$trimmedKey}] has an unsupported format or invalid PCRE regex.");
            }

            self::assertNoNestedQuantifiers($trimmedFormat, $trimmedKey);
        }

        return new self(
            key: $trimmedKey,
            label: self::resolveLabel($trimmedKey, $label),
            type: HygieneRuleType::InvalidFormat,
            defaultSeverity: HygieneSeverity::Warning,
            defaultColumn: $trimmedCol,
            columns: [$trimmedCol],
            format: $trimmedFormat,
        );
    }

    public static function outlierRange(
        string $key,
        string $column,
        int|float|null $min = null,
        int|float|null $max = null,
        ?string $label = null,
    ): self {
        $trimmedKey = self::validateKey($key);
        $trimmedCol = trim($column);

        if ($trimmedCol === '') {
            throw new InvalidArgumentException("Hygiene rule [{$trimmedKey}] requires a non-empty column.");
        }

        if ($min === null && $max === null) {
            throw new InvalidArgumentException("Hygiene rule [{$trimmedKey}] requires at least one of min or max.");
        }

        if (($min !== null && ! is_finite((float) $min)) || ($max !== null && ! is_finite((float) $max))) {
            throw new InvalidArgumentException("Hygiene rule [{$trimmedKey}] bounds must be finite numbers.");
        }

        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException("Hygiene rule [{$trimmedKey}] min bound cannot exceed max bound.");
        }

        return new self(
            key: $trimmedKey,
            label: self::resolveLabel($trimmedKey, $label),
            type: HygieneRuleType::OutlierRange,
            defaultSeverity: HygieneSeverity::Warning,
            defaultColumn: $trimmedCol,
            columns: [$trimmedCol],
            min: $min,
            max: $max,
        );
    }

    public static function brokenRelation(
        string $key,
        string $foreignKeyColumn,
        string $relationName,
        ?string $label = null,
    ): self {
        $trimmedKey = self::validateKey($key);
        $trimmedFk = trim($foreignKeyColumn);
        $trimmedRelation = trim($relationName);

        if ($trimmedFk === '' || $trimmedRelation === '') {
            throw new InvalidArgumentException("Hygiene rule [{$trimmedKey}] requires non-empty foreignKeyColumn and relationName.");
        }

        return new self(
            key: $trimmedKey,
            label: self::resolveLabel($trimmedKey, $label),
            type: HygieneRuleType::BrokenRelation,
            defaultSeverity: HygieneSeverity::Error,
            defaultColumn: $trimmedFk,
            columns: [$trimmedFk],
            foreignKeyColumn: $trimmedFk,
            relationName: $trimmedRelation,
        );
    }

    /**
     * Evaluator receives ($row, $now) and returns true or a non-empty message string when an issue is detected,
     * or false/null when the row is healthy.
     *
     * @param  Closure(mixed, CarbonImmutable): (bool|string|null)  $evaluator
     */
    public static function custom(
        string $key,
        Closure $evaluator,
        ?Closure $queryScope = null,
        ?string $label = null,
    ): self {
        $trimmedKey = self::validateKey($key);

        return new self(
            key: $trimmedKey,
            label: self::resolveLabel($trimmedKey, $label),
            type: HygieneRuleType::Custom,
            defaultSeverity: HygieneSeverity::Warning,
            defaultColumn: null,
            evaluator: $evaluator,
            queryScope: $queryScope,
        );
    }

    public function severity(HygieneSeverity|string $severity): self
    {
        $this->severity = is_string($severity) ? HygieneSeverity::from($severity) : $severity;

        return $this;
    }

    public function column(?string $col): self
    {
        $trimmed = $col !== null ? trim($col) : '';
        $this->column = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function fixAction(?string $actionKey): self
    {
        $trimmed = $actionKey !== null ? trim($actionKey) : '';
        $this->fixActionKey = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function fixInlineEdit(?string $col): self
    {
        $trimmed = $col !== null ? trim($col) : '';
        $this->fixInlineColumn = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function message(string $template): self
    {
        $trimmed = trim($template);
        $this->messageTemplate = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getType(): HygieneRuleType
    {
        return $this->type;
    }

    public function getSeverity(): HygieneSeverity
    {
        return $this->severity;
    }

    public function getColumn(): ?string
    {
        return $this->column;
    }

    /**
     * @return list<string>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /**
     * @return list<string>
     */
    public function getStatuses(): array
    {
        return $this->statuses;
    }

    public function getOlderThanHours(): ?int
    {
        return $this->olderThanHours;
    }

    public function getTimestampColumn(): ?string
    {
        return $this->timestampColumn;
    }

    public function getFormat(): ?string
    {
        return $this->format;
    }

    public function getMin(): int|float|null
    {
        return $this->min;
    }

    public function getMax(): int|float|null
    {
        return $this->max;
    }

    public function getForeignKeyColumn(): ?string
    {
        return $this->foreignKeyColumn;
    }

    public function getRelationName(): ?string
    {
        return $this->relationName;
    }

    public function getEvaluator(): ?Closure
    {
        return $this->evaluator;
    }

    public function getQueryScope(): ?Closure
    {
        return $this->queryScope;
    }

    public function getFixActionKey(): ?string
    {
        return $this->fixActionKey;
    }

    public function getFixInlineColumn(): ?string
    {
        return $this->fixInlineColumn;
    }

    public function getMessageTemplate(): ?string
    {
        return $this->messageTemplate;
    }

    /**
     * @return array{key: string, label: string, type: string, severity: string, column: string|null}
     */
    public function toSchema(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type->value,
            'severity' => $this->severity->value,
            'column' => $this->column,
        ];
    }

    private static function validateKey(string $key): string
    {
        $trimmed = trim($key);

        if ($trimmed === '') {
            throw new InvalidArgumentException('HygieneRule key cannot be empty.');
        }

        return $trimmed;
    }

    private static function resolveLabel(string $key, ?string $label): string
    {
        return $label !== null && trim($label) !== '' ? trim($label) : Str::headline($key);
    }

    /**
     * Reject PCRE patterns containing nested repeating quantifiers susceptible to catastrophic backtracking (ReDoS).
     */
    private static function assertNoNestedQuantifiers(string $pattern, string $ruleKey): void
    {
        $delim = $pattern[0];
        $closeDelim = match ($delim) {
            '(' => ')',
            '[' => ']',
            '{' => '}',
            '<' => '>',
            default => $delim,
        };
        $isPaired = $delim !== $closeDelim;
        $depth = 1;
        $patternLen = strlen($pattern);
        $endIdx = $patternLen - 1;

        for ($i = 1; $i < $patternLen; $i++) {
            $ch = $pattern[$i];

            if ($ch === '\\') {
                $i++;

                continue;
            }

            if ($isPaired) {
                if ($ch === $delim) {
                    $depth++;
                } elseif ($ch === $closeDelim) {
                    $depth--;

                    if ($depth === 0) {
                        $endIdx = $i;

                        break;
                    }
                }
            } elseif ($ch === $closeDelim) {
                $endIdx = $i;

                break;
            }
        }

        $body = substr($pattern, 1, max(0, $endIdx - 1));
        $len = strlen($body);
        $inCharClass = false;
        $charClassMinCloseIdx = 0;
        $inQuoteLiteral = false;
        /** @var list<array{hasQuantifier: bool}> $groupStack */
        $groupStack = [['hasQuantifier' => false]];
        $i = 0;

        while ($i < $len) {
            $ch = $body[$i];

            if ($inQuoteLiteral) {
                if ($ch === '\\' && ($body[$i + 1] ?? '') === 'E') {
                    $inQuoteLiteral = false;
                    $i += 2;

                    continue;
                }

                $i++;

                continue;
            }

            if ($ch === '\\') {
                if (! $inCharClass && ($body[$i + 1] ?? '') === 'Q') {
                    $inQuoteLiteral = true;
                }

                $i += 2;

                continue;
            }

            if ($inCharClass) {
                if ($ch === ']' && $i > $charClassMinCloseIdx) {
                    $inCharClass = false;
                }

                $i++;

                continue;
            }

            if ($ch === '[') {
                $inCharClass = true;
                $charClassMinCloseIdx = ($body[$i + 1] ?? '') === '^' ? $i + 2 : $i + 1;
                $i++;

                continue;
            }

            if ($ch === '(') {
                if (($body[$i + 1] ?? '') === '?' && ($body[$i + 2] ?? '') === '#') {
                    $commentClose = $i + 3;

                    while ($commentClose < $len) {
                        if ($body[$commentClose] === '\\') {
                            $commentClose += 2;

                            continue;
                        }

                        if ($body[$commentClose] === ')') {
                            break;
                        }

                        $commentClose++;
                    }

                    $i = $commentClose + 1;

                    continue;
                }

                $groupStack[] = ['hasQuantifier' => false];
                $i++;

                continue;
            }

            if ($ch === ')') {
                $closedFrame = count($groupStack) > 1
                    ? array_pop($groupStack)
                    : ['hasQuantifier' => false];

                $quant = self::parseRegexQuantifierAt($body, $i + 1);

                if ($quant !== null) {
                    if ($closedFrame['hasQuantifier'] && $quant['isRepeating']) {
                        throw new InvalidArgumentException(
                            "Hygiene rule [{$ruleKey}] regex cannot contain nested quantifiers.",
                        );
                    }

                    $groupStack[count($groupStack) - 1]['hasQuantifier'] = true;
                    $i = $quant['endPos'];

                    continue;
                }

                if ($closedFrame['hasQuantifier']) {
                    $groupStack[count($groupStack) - 1]['hasQuantifier'] = true;
                }

                $i++;

                continue;
            }

            $quant = self::parseRegexQuantifierAt($body, $i);

            if ($quant !== null) {
                $groupStack[count($groupStack) - 1]['hasQuantifier'] = true;
                $i = $quant['endPos'];

                continue;
            }

            $i++;
        }
    }

    /**
     * @return array{endPos: int, isRepeating: bool}|null
     */
    private static function parseRegexQuantifierAt(string $body, int $pos): ?array
    {
        $ch = $body[$pos] ?? '';

        if ($ch === '') {
            return null;
        }

        if ($ch === '*' || $ch === '+' || $ch === '?') {
            $end = $pos + 1;
            $mod = $body[$end] ?? '';

            if ($mod === '?' || $mod === '+') {
                $end++;
            }

            return [
                'endPos' => $end,
                'isRepeating' => $ch !== '?',
            ];
        }

        if ($ch === '{' && preg_match('/^\{(\d+)(?:,(\d*))?\}[?+]?/', substr($body, $pos), $m) === 1) {
            $min = (int) $m[1];
            $max = ! isset($m[2]) ? $min : ($m[2] === '' ? PHP_INT_MAX : (int) $m[2]);

            return [
                'endPos' => $pos + strlen($m[0]),
                'isRepeating' => $max > 1,
            ];
        }

        return null;
    }
}
