<?php

declare(strict_types=1);

namespace Tabula\Ai\Evals;

use InvalidArgumentException;
use JsonException;

/**
 * Strict JSON dataset loader and PHPUnit data-provider bridge for Tabula AI golden prompt evaluations.
 */
final class AiEvalDataset
{
    /** @var list<string> */
    public const array CANONICAL_CAPABILITIES = [
        'query',
        'summarize',
        'import_assist',
        'pin_rows',
        'compare_rows',
        'action_propose',
        'batch_edits',
        'conditional_formatting',
        'formula_columns',
        'saved_views',
        'quick_create',
        'outlier_investigation',
        'what_if_simulation',
        'row_drill_down',
        'approval_triage',
        'diagnostics',
        'chart_composer',
    ];

    /** @var list<string> */
    private const array TOP_LEVEL_KEYS = ['name', 'version', 'cases'];

    /** @var list<string> */
    private const array CASE_KEYS = ['id', 'table', 'capability', 'prompt', 'fake', 'expect'];

    /**
     * @param  list<AiEvalCase>  $cases
     */
    public function __construct(
        public readonly string $name,
        public readonly array $cases,
    ) {}

    /**
     * @throws InvalidArgumentException on malformed JSON, unknown keys, missing required keys, or duplicate ids
     */
    public static function fromFile(string $path): self
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("AI eval dataset file [{$path}] does not exist or is not readable.");
        }

        $raw = file_get_contents($path);

        if ($raw === false) {
            throw new InvalidArgumentException("Unable to read AI eval dataset file [{$path}].");
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException("Malformed JSON in AI eval dataset [{$path}]: {$e->getMessage()}", 0, $e);
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException("AI eval dataset [{$path}] must decode to a JSON object.");
        }

        $unknownTopKeys = array_diff(array_keys($decoded), self::TOP_LEVEL_KEYS);

        if ($unknownTopKeys !== []) {
            throw new InvalidArgumentException(sprintf(
                'AI eval dataset [%s] contains unknown top-level key(s): %s.',
                $path,
                implode(', ', $unknownTopKeys),
            ));
        }

        $name = $decoded['name'] ?? null;

        if (! is_string($name) || trim($name) === '') {
            throw new InvalidArgumentException("AI eval dataset [{$path}] must define a non-empty string 'name'.");
        }

        if (($decoded['version'] ?? null) !== 1) {
            throw new InvalidArgumentException("AI eval dataset [{$path}] must have 'version' equal to 1.");
        }

        $rawCases = $decoded['cases'] ?? null;

        if (! is_array($rawCases) || ! array_is_list($rawCases)) {
            throw new InvalidArgumentException("AI eval dataset [{$path}] must define a 'cases' list.");
        }

        $cases = [];
        $seenIds = [];

        foreach ($rawCases as $index => $rawCase) {
            if (! is_array($rawCase) || array_is_list($rawCase)) {
                throw new InvalidArgumentException("AI eval case at index [{$index}] in [{$path}] must be an object.");
            }

            $unknownCaseKeys = array_diff(array_keys($rawCase), self::CASE_KEYS);

            if ($unknownCaseKeys !== []) {
                throw new InvalidArgumentException(sprintf(
                    'AI eval case at index [%d] in [%s] contains unknown key(s): %s.',
                    $index,
                    $path,
                    implode(', ', $unknownCaseKeys),
                ));
            }

            foreach (['id', 'table', 'capability'] as $requiredStringKey) {
                $val = $rawCase[$requiredStringKey] ?? null;

                if (! is_string($val) || trim($val) === '') {
                    throw new InvalidArgumentException(
                        "AI eval case at index [{$index}] in [{$path}] is missing required string '{$requiredStringKey}'."
                    );
                }
            }

            if (! array_key_exists('prompt', $rawCase) || (! is_string($rawCase['prompt']) && ! is_int($rawCase['prompt']) && ! is_float($rawCase['prompt']))) {
                throw new InvalidArgumentException(
                    "AI eval case at index [{$index}] in [{$path}] must provide a scalar 'prompt'."
                );
            }

            $prompt = (string) $rawCase['prompt'];

            if (trim($prompt) === '') {
                throw new InvalidArgumentException(
                    "AI eval case at index [{$index}] in [{$path}] has an empty 'prompt'."
                );
            }

            /** @var string $id */
            $id = trim((string) $rawCase['id']);

            if (isset($seenIds[$id])) {
                throw new InvalidArgumentException("Duplicate AI eval case id [{$id}] in [{$path}].");
            }

            $seenIds[$id] = true;

            $fake = $rawCase['fake'] ?? [];

            if (! is_array($fake)) {
                throw new InvalidArgumentException("AI eval case [{$id}] 'fake' must be an object.");
            }

            $expect = $rawCase['expect'] ?? [];

            if (! is_array($expect)) {
                throw new InvalidArgumentException("AI eval case [{$id}] 'expect' must be an object.");
            }

            /** @var array<string, mixed> $fake */
            /** @var array<string, mixed> $expect */
            $cases[] = new AiEvalCase(
                id: $id,
                table: trim((string) $rawCase['table']),
                capability: trim((string) $rawCase['capability']),
                prompt: $prompt,
                fake: $fake,
                expect: $expect,
            );
        }

        return new self(trim($name), $cases);
    }

    /**
     * @return list<self>
     *
     * @throws InvalidArgumentException
     */
    public static function fromPath(string $path): array
    {
        if (is_file($path)) {
            return [self::fromFile($path)];
        }

        if (! is_dir($path)) {
            throw new InvalidArgumentException("AI eval dataset path [{$path}] does not exist.");
        }

        $files = glob(rtrim($path, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'*.json');

        if ($files === false || $files === []) {
            throw new InvalidArgumentException("No *.json AI eval datasets found in [{$path}].");
        }

        sort($files, SORT_STRING);

        return array_map(static fn (string $file): self => self::fromFile($file), $files);
    }

    /**
     * @param  list<string>  $tables
     * @param  list<string>  $capabilities
     * @return list<AiEvalCase>
     */
    public function filter(array $tables = [], array $capabilities = []): array
    {
        $tableFilter = array_flip(array_map('strtolower', array_map('trim', $tables)));
        $capFilter = array_flip(array_map('strtolower', array_map('trim', $capabilities)));

        $filtered = [];

        foreach ($this->cases as $case) {
            if ($tableFilter !== []) {
                $short = strtolower(class_basename($case->table));
                $raw = strtolower($case->table);

                if (! isset($tableFilter[$short]) && ! isset($tableFilter[$raw])) {
                    continue;
                }
            }

            if ($capFilter !== [] && ! isset($capFilter[strtolower($case->capability)])) {
                continue;
            }

            $filtered[] = $case;
        }

        return $filtered;
    }

    /**
     * PHPUnit data provider bridge.
     *
     * @return iterable<string, array{AiEvalCase}>
     */
    public function asDataProvider(): iterable
    {
        foreach ($this->cases as $case) {
            yield $case->id => [$case];
        }
    }
}
