<?php

declare(strict_types=1);

namespace App\Tables\Views;

use Illuminate\Http\Request;
use Tabula\Views\Modes\TableViewMode;

/**
 * Custom compact ledger view mode ("demo:compact-ledger") extending TableViewMode.
 */
final class CompactLedgerView extends TableViewMode
{
    protected bool $highlightBreached = true;

    protected bool $showMargin = true;

    public static function make(): static
    {
        return new self;
    }

    public function key(): string
    {
        return 'compact-ledger';
    }

    public function label(): string
    {
        return 'Compact Ledger';
    }

    public function component(): string
    {
        return 'demo:compact-ledger';
    }

    public function icon(): ?string
    {
        return $this->customIcon ?? 'list';
    }

    public function highlightBreached(bool $enabled = true): static
    {
        $this->highlightBreached = $enabled;

        return $this;
    }

    public function showMargin(bool $enabled = true): static
    {
        $this->showMargin = $enabled;

        return $this;
    }

    /**
     * @return array{highlight_breached: bool, show_margin: bool}
     */
    public function schemaProps(Request $request): array
    {
        return [
            'highlight_breached' => $this->highlightBreached,
            'show_margin' => $this->showMargin,
        ];
    }
}
