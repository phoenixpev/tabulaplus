<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;

/**
 * Strictly allowlisted Artisan command runner built atop the Function primitive.
 *
 * @template TRow of mixed = mixed
 *
 * @extends Action<TRow>
 */
class ArtisanAction extends Action
{
    protected ?string $fixedCommand = null;

    protected ?string $inputCommandField = null;

    /** @var list<string> */
    protected array $allowlistedCommands = [];

    /** @var array<string, mixed>|Closure */
    protected array|Closure $commandParameters = [];

    protected function setUp(): void
    {
        $this->icon = 'command-line';

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            $command = $this->fixedCommand;
            $fromInput = false;

            if ($this->inputCommandField !== null) {
                $candidate = $input[$this->inputCommandField] ?? null;

                if (is_string($candidate) && trim($candidate) !== '') {
                    $command = trim($candidate);
                    $fromInput = true;
                }
            }

            if ($command === null || trim($command) === '') {
                throw ValidationException::withMessages([
                    'command' => ['An allowlisted Artisan command is required.'],
                ]);
            }

            if (! $this->isCommandAllowed($command)) {
                if ($fromInput) {
                    throw ValidationException::withMessages([
                        $this->inputCommandField ?? 'command' => ["Artisan command [{$command}] is not allowlisted."],
                    ]);
                }

                throw new AuthorizationException("Artisan command [{$command}] is not allowlisted.");
            }

            $params = $this->commandParameters instanceof Closure
                ? (array) ($this->commandParameters)($target, $input, $request, $context)
                : $this->commandParameters;

            $exitCode = Artisan::call($command, $params);
            $output = trim(Artisan::output());

            if ($exitCode !== 0) {
                return ActionResult::error($output !== '' ? $output : "Command [{$command}] exited with code {$exitCode}.")
                    ->meta(['exit_code' => $exitCode, 'command' => $command, 'output' => $output]);
            }

            return ActionResult::success("Executed [{$command}] successfully.")
                ->clearSelection()
                ->noRefresh()
                ->meta(['exit_code' => $exitCode, 'command' => $command, 'output' => $output]);
        });
    }

    /**
     * @param  array<string, mixed>|Closure  $parameters
     */
    public function command(string $command, array|Closure $parameters = []): static
    {
        $trimmed = trim($command);
        $this->fixedCommand = $trimmed;
        $this->commandParameters = $parameters;

        if ($this->allowlistedCommands === [] && $trimmed !== '') {
            $this->allowlistedCommands = [$trimmed];
        }

        return $this;
    }

    /**
     * @param  list<string>  $commands
     */
    public function allowlist(array $commands): static
    {
        $this->allowlistedCommands = array_values(array_unique(array_filter(
            array_map(static fn (mixed $c): string => is_scalar($c) ? trim((string) $c) : '', $commands),
            static fn (string $c): bool => $c !== '',
        )));

        return $this;
    }

    public function commandFromInput(string $fieldName = 'command'): static
    {
        $this->inputCommandField = $fieldName;

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure  $parameters
     */
    public function parameters(array|Closure $parameters): static
    {
        $this->commandParameters = $parameters;

        return $this;
    }

    public function isCommandAllowed(string $command): bool
    {
        $configAllowed = config('tabula.actions.allowed_artisan_commands');

        if (is_array($configAllowed) && ! in_array($command, array_map('strval', $configAllowed), true)) {
            return false;
        }

        if ($this->allowlistedCommands === []) {
            return false;
        }

        return in_array($command, $this->allowlistedCommands, true);
    }
}
