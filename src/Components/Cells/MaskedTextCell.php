<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Closure;
use Illuminate\Http\Request;
use Tabula\Columns\Column;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ComponentInteractionResult;

/**
 * Server-redacted sensitive cell component ("tabula:masked-text") obeying the zero-leak invariant.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends TextCell<TRow>
 */
class MaskedTextCell extends TextCell
{
    protected ?Closure $maskUsing = null;

    protected bool $revealable = false;

    protected bool|Closure $revealAuthorize = false;

    protected ?Closure $revealAuthorizeMany = null;

    protected int $autoHideSeconds = 15;

    protected bool $auditEvent = true;

    protected bool|Closure $exportUnmasked = false;

    public function component(): string
    {
        return 'tabula:masked-text';
    }

    public function maskUsing(Closure $callback): static
    {
        $this->maskUsing = $callback;

        return $this;
    }

    public function revealable(
        bool|Closure $authorize = true,
        int $autoHideSeconds = 15,
        bool $auditEvent = true,
    ): static {
        $this->revealable = true;
        $this->revealAuthorize = $authorize;
        $this->autoHideSeconds = max(1, $autoHideSeconds);
        $this->auditEvent = $auditEvent;

        return $this;
    }

    public function revealAuthorizeMany(Closure $callback): static
    {
        $this->revealAuthorizeMany = $callback;

        return $this;
    }

    public function exportUnmasked(bool|Closure $allow = true): static
    {
        $this->exportUnmasked = $allow;

        return $this;
    }

    public function isRevealable(): bool
    {
        return $this->revealable;
    }

    public function shouldAuditReveal(): bool
    {
        return $this->auditEvent;
    }

    public function getAutoHideSeconds(): int
    {
        return $this->autoHideSeconds;
    }

    public function allowsExportUnmasked(Request $request): bool
    {
        if (is_bool($this->exportUnmasked)) {
            return $this->exportUnmasked;
        }

        return (bool) ($this->exportUnmasked)($request);
    }

    /**
     * @return array{
     *     monospace: bool,
     *     copyable: bool,
     *     empty_text: string|null,
     *     revealable: bool,
     *     auto_hide_seconds: int,
     * }
     */
    public function schemaProps(Request $request): array
    {
        return [
            ...parent::schemaProps($request),
            'revealable' => $this->revealable,
            'auto_hide_seconds' => $this->autoHideSeconds,
        ];
    }

    /**
     * Zero-leak invariant: NEVER emits raw unmasked text during serialization.
     */
    public function serializeValue(mixed $value, mixed $row): ?string
    {
        $raw = parent::serializeValue($value, $row);

        if ($raw === null || $raw === '') {
            return null;
        }

        if ($this->maskUsing !== null) {
            return (string) ($this->maskUsing)($raw, $row);
        }

        $len = mb_strlen($raw, 'UTF-8');

        if ($len <= 4) {
            return str_repeat('•', $len);
        }

        return str_repeat('•', min(8, $len - 4)).mb_substr($raw, -4, null, 'UTF-8');
    }

    /**
     * @return list<ComponentInteraction<TRow>>
     */
    public function interactions(): array
    {
        if (! $this->revealable) {
            return [];
        }

        $interaction = ComponentInteraction::make('reveal')
            ->authorize($this->revealAuthorize)
            ->transactional(false)
            ->handle(function (mixed $row, array $payload, Request $request, ?Column $column): ComponentInteractionResult {
                $raw = $column !== null ? $column->extractValue($row) : null;
                $unmasked = parent::serializeValue($raw, $row);

                return ComponentInteractionResult::none()
                    ->meta(['revealed_value' => $unmasked]);
            });

        if ($this->revealAuthorizeMany !== null) {
            $interaction->authorizeMany($this->revealAuthorizeMany);
        }

        return [$interaction];
    }
}
