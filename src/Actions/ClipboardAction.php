<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Tabula\Enums\ActionType;

/**
 * Zero-round-trip frontend clipboard copy action preset ("frontend" primitive).
 *
 * @template TRow of mixed = mixed
 *
 * @extends Action<TRow>
 */
class ClipboardAction extends Action
{
    protected function setUp(): void
    {
        $this->type = ActionType::Frontend;
        $this->icon = 'clipboard';
        $this->copy('');
    }

    public function value(string|Closure $value, ?string $message = null): static
    {
        return $this->copy($value, $message);
    }

    public function text(string|Closure $value, ?string $message = null): static
    {
        return $this->copy($value, $message);
    }

    public function copyColumn(string $attribute, ?string $message = null): static
    {
        return $this->copy(
            static fn (mixed $row): string => (string) (data_get($row, $attribute) ?? ''),
            $message,
        );
    }
}
