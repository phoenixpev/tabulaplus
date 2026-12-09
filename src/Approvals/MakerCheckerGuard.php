<?php

declare(strict_types=1);

namespace Tabula\Approvals;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\Exceptions\MakerCheckerViolationException;
use Tabula\Support\ScalarNormalizer;

/**
 * Standalone four-eyes (maker-checker) guard preventing creators, modifiers, or submitters from approving their own records.
 */
final class MakerCheckerGuard
{
    private ?string $creatorColumn = 'created_by';

    private ?string $modifierColumn = null;

    private ?Closure $makerResolver = null;

    private ?Closure $actorIdResolver = null;

    private bool $failClosedOnMissingMaker = false;

    private string|Closure|null $denialMessage = null;

    private ?Closure $breakGlassAuthorize = null;

    private bool $requireBreakGlassReason = true;

    private int $minBreakGlassReasonLength = 10;

    private function __construct() {}

    public static function make(): self
    {
        return new self;
    }

    public function creatorColumn(?string $column = 'created_by'): self
    {
        $this->creatorColumn = $column !== null && trim($column) !== '' ? trim($column) : null;

        return $this;
    }

    public function getCreatorColumn(): ?string
    {
        return $this->creatorColumn;
    }

    public function modifierColumn(?string $column = 'updated_by'): self
    {
        $this->modifierColumn = $column !== null && trim($column) !== '' ? trim($column) : null;

        return $this;
    }

    public function getModifierColumn(): ?string
    {
        return $this->modifierColumn;
    }

    /**
     * @param  Closure(mixed, Request): (array<int|string, mixed>|int|string|null)  $resolver
     */
    public function resolveMakers(Closure $resolver): self
    {
        $this->makerResolver = $resolver;

        return $this;
    }

    public function hasCustomMakerResolver(): bool
    {
        return $this->makerResolver !== null;
    }

    /**
     * @param  Closure(Request, mixed): mixed  $resolver
     */
    public function resolveActorId(Closure $resolver): self
    {
        $this->actorIdResolver = $resolver;

        return $this;
    }

    public function hasCustomActorIdResolver(): bool
    {
        return $this->actorIdResolver !== null;
    }

    public function failClosedOnMissingMaker(bool $enabled = true): self
    {
        $this->failClosedOnMissingMaker = $enabled;

        return $this;
    }

    public function isFailClosedOnMissingMaker(): bool
    {
        return $this->failClosedOnMissingMaker;
    }

    public function denialMessage(string|Closure $message): self
    {
        $this->denialMessage = $message;

        return $this;
    }

    public function allowBreakGlass(
        Closure $authorize,
        bool $requireReason = true,
        int $minReasonLength = 10,
    ): self {
        $this->breakGlassAuthorize = $authorize;
        $this->requireBreakGlassReason = $requireReason;
        $this->minBreakGlassReasonLength = max(1, $minReasonLength);

        return $this;
    }

    public function hasBreakGlass(): bool
    {
        return $this->breakGlassAuthorize !== null;
    }

    public function requiresBreakGlassReason(): bool
    {
        return $this->requireBreakGlassReason;
    }

    public function getMinBreakGlassReasonLength(): int
    {
        return $this->minBreakGlassReasonLength;
    }

    /**
     * @param  list<array{column: string, id: mixed, type?: ?string}>  $extraMakers
     */
    public function evaluate(Request $request, mixed $row, array $extraMakers = []): MakerCheckerResult
    {
        $user = $request->user();
        $rawActor = $this->actorIdResolver !== null
            ? ($this->actorIdResolver)($request, $row)
            : ($user?->getAuthIdentifier());

        $actorId = $this->normalizeId($rawActor);

        if ($actorId === null) {
            return new MakerCheckerResult(
                allowed: false,
                violatedColumns: ['actor'],
                reason: $this->resolveDenialMessage($request, $row, ['actor']),
                canBreakGlass: false,
                requireBreakGlassReason: $this->requireBreakGlassReason,
                minBreakGlassReasonLength: $this->minBreakGlassReasonLength,
                actorId: null,
                matchedMakerIds: [],
            );
        }

        $actorType = $user instanceof Model
            ? $user->getMorphClass()
            : ($user !== null ? $user::class : null);

        /** @var list<array{column: string, id: string, type: ?string}> $candidates */
        $candidates = [];

        if ($this->creatorColumn !== null) {
            $creatorVal = $this->normalizeId(data_get($row, $this->creatorColumn));

            if ($creatorVal !== null) {
                $candidates[] = ['column' => $this->creatorColumn, 'id' => $creatorVal, 'type' => null];
            }
        }

        if ($this->modifierColumn !== null) {
            $modifierVal = $this->normalizeId(data_get($row, $this->modifierColumn));

            if ($modifierVal !== null) {
                $candidates[] = ['column' => $this->modifierColumn, 'id' => $modifierVal, 'type' => null];
            }
        }

        if ($this->makerResolver !== null) {
            $resolved = ($this->makerResolver)($row, $request);
            $items = is_iterable($resolved) ? $resolved : [$resolved];

            foreach ($items as $k => $v) {
                $makerVal = $this->normalizeId($v);

                if ($makerVal !== null) {
                    $colLabel = is_string($k) && $k !== '' ? $k : 'custom_resolver';
                    $candidates[] = ['column' => $colLabel, 'id' => $makerVal, 'type' => null];
                }
            }
        }

        foreach ($extraMakers as $extra) {
            $extraVal = $this->normalizeId($extra['id'] ?? null);

            if ($extraVal !== null) {
                $extraType = isset($extra['type']) && is_string($extra['type']) && $extra['type'] !== ''
                    ? $extra['type']
                    : null;
                $candidates[] = [
                    'column' => $extra['column'],
                    'id' => $extraVal,
                    'type' => $extraType,
                ];
            }
        }

        if ($candidates === [] && $this->failClosedOnMissingMaker) {
            $cols = [$this->creatorColumn ?? 'maker'];

            return new MakerCheckerResult(
                allowed: false,
                violatedColumns: $cols,
                reason: $this->resolveDenialMessage($request, $row, $cols),
                canBreakGlass: $this->evaluateBreakGlass($request, $row),
                requireBreakGlassReason: $this->requireBreakGlassReason,
                minBreakGlassReasonLength: $this->minBreakGlassReasonLength,
                actorId: $actorId,
                matchedMakerIds: [],
            );
        }

        $violatedColumns = [];
        $matchedMakerIds = [];

        foreach ($candidates as $candidate) {
            if ($actorId !== $candidate['id']) {
                continue;
            }

            if ($candidate['type'] !== null && $actorType !== null && $actorType !== $candidate['type']) {
                continue;
            }

            if (! in_array($candidate['column'], $violatedColumns, true)) {
                $violatedColumns[] = $candidate['column'];
            }

            if (! in_array($candidate['id'], $matchedMakerIds, true)) {
                $matchedMakerIds[] = $candidate['id'];
            }
        }

        if ($violatedColumns !== []) {
            return new MakerCheckerResult(
                allowed: false,
                violatedColumns: $violatedColumns,
                reason: $this->resolveDenialMessage($request, $row, $violatedColumns),
                canBreakGlass: $this->evaluateBreakGlass($request, $row),
                requireBreakGlassReason: $this->requireBreakGlassReason,
                minBreakGlassReasonLength: $this->minBreakGlassReasonLength,
                actorId: $actorId,
                matchedMakerIds: $matchedMakerIds,
            );
        }

        return new MakerCheckerResult(
            allowed: true,
            violatedColumns: [],
            reason: null,
            canBreakGlass: false,
            requireBreakGlassReason: $this->requireBreakGlassReason,
            minBreakGlassReasonLength: $this->minBreakGlassReasonLength,
            actorId: $actorId,
            matchedMakerIds: [],
        );
    }

    /**
     * Enforces maker-checker result and validates break-glass override input under transaction lock.
     *
     * @param  array<string, mixed>  $input
     * @return array{used_break_glass: bool, reason: ?string}
     */
    public function enforceOrConsumeBreakGlass(array $input, MakerCheckerResult $result): array
    {
        if ($result->allowed) {
            return ['used_break_glass' => false, 'reason' => null];
        }

        if (! $result->canBreakGlass) {
            throw MakerCheckerViolationException::fromResult($result);
        }

        $breakGlassFlag = filter_var($input['break_glass'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (! $breakGlassFlag) {
            throw ValidationException::withMessages([
                'input.break_glass' => [$result->reason ?? trans('tabula::tabula.approvals.maker_checker_denied')],
            ]);
        }

        $reason = isset($input['break_glass_reason']) && is_string($input['break_glass_reason'])
            ? trim($input['break_glass_reason'])
            : '';

        $requireReason = $result->requireBreakGlassReason || $this->requireBreakGlassReason;
        $minLength = max($this->minBreakGlassReasonLength, $result->minBreakGlassReasonLength);

        if ($requireReason && mb_strlen($reason) < $minLength) {
            throw ValidationException::withMessages([
                'input.break_glass_reason' => [
                    trans('tabula::tabula.approvals.break_glass_reason_required', ['min' => $minLength]),
                ],
            ]);
        }

        return [
            'used_break_glass' => true,
            'reason' => $reason !== '' ? $reason : null,
        ];
    }

    private function evaluateBreakGlass(Request $request, mixed $row): bool
    {
        if ($this->breakGlassAuthorize === null) {
            return false;
        }

        return (bool) ($this->breakGlassAuthorize)($request, $row);
    }

    /**
     * @param  list<string>  $violatedColumns
     */
    private function resolveDenialMessage(Request $request, mixed $row, array $violatedColumns): string
    {
        if ($this->denialMessage instanceof Closure) {
            $resolved = ($this->denialMessage)($request, $row, $violatedColumns);

            if (is_string($resolved) && $resolved !== '') {
                return $resolved;
            }
        } elseif (is_string($this->denialMessage) && $this->denialMessage !== '') {
            return $this->denialMessage;
        }

        return trans('tabula::tabula.approvals.maker_checker_denied');
    }

    private function normalizeId(mixed $value): ?string
    {
        if ($value instanceof Model) {
            $value = $value->getKey();
        }

        $str = ScalarNormalizer::toNullableString($value, allowBool: false);

        return ($str !== null && $str !== '') ? $str : null;
    }
}
