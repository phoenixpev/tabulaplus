<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tabula\Enums\ActionResultStatus;
use Throwable;

/**
 * Atomic sequential multi-step action pipeline executing ordered Action or Closure steps inside a DB transaction.
 *
 * @template TRow of mixed = mixed
 *
 * @extends Action<TRow>
 */
class PipelineAction extends Action
{
    /** @var list<Action|Closure> */
    protected array $steps = [];

    protected bool $stopOnFailure = true;

    protected ?string $successMessage = null;

    protected function setUp(): void
    {
        $this->icon = 'queue-list';

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            $runner = function () use ($target, $input, $request, $context): ActionResult {
                $results = [];

                foreach ($this->steps as $index => $step) {
                    $outcome = $this->executeStep($step, $target, $input, $request, $context);

                    if ($outcome instanceof ActionResult) {
                        $results[] = $outcome;

                        if ($this->stopOnFailure && (! $outcome->isOk() || $outcome->getStatus() === ActionResultStatus::Error->value)) {
                            throw new RuntimeException($outcome->getMessage() ?? "Pipeline step [{$index}] failed.");
                        }
                    }
                }

                $count = count($this->steps);
                $last = $results !== [] ? $results[array_key_last($results)] : null;
                $message = $this->successMessage ?? $last?->getMessage() ?? "Completed {$count} step(s).";

                return ActionResult::success($message)
                    ->clearSelection()
                    ->refreshTable()
                    ->meta(['steps_executed' => $count]);
            };

            if (! $this->transactional) {
                return $runner();
            }

            try {
                return DB::transaction($runner);
            } catch (Throwable $e) {
                if ($this->stopOnFailure) {
                    return ActionResult::error($e->getMessage())
                        ->noRefresh();
                }

                throw $e;
            }
        });
    }

    /**
     * @param  list<Action|Closure>  $steps
     */
    public function steps(array $steps): static
    {
        $this->steps = [];

        foreach ($steps as $step) {
            $this->step($step);
        }

        return $this;
    }

    public function step(Action|Closure $step): static
    {
        if (! $step instanceof Action && ! $step instanceof Closure) {
            throw new InvalidArgumentException('PipelineAction steps must be Action or Closure instances.');
        }

        $this->steps[] = $step;

        return $this;
    }

    public function continueOnError(bool $continue = true): static
    {
        $this->stopOnFailure = ! $continue;

        return $this;
    }

    public function message(?string $message): static
    {
        $this->successMessage = $message;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function executeStep(Action|Closure $step, mixed $target, array $input, Request $request, ActionContext $context): mixed
    {
        if ($step instanceof Action) {
            return $step->execute($target, $input, $request, $context);
        }

        return $target !== null
            ? $step($target, $input, $request, $context)
            : $step($input, $request, $context);
    }
}
