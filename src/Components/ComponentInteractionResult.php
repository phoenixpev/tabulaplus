<?php

declare(strict_types=1);

namespace Tabula\Components;

/**
 * Typed response returned by a ComponentInteraction handler.
 */
final class ComponentInteractionResult
{
    private string $status = 'success';

    private ?string $message = null;

    /** @var array<string, mixed> */
    private array $meta = [];

    /** @var array{label: string, ttl_seconds: int, handler: string, payload: array<string, mixed>}|null */
    private ?array $undo = null;

    private function __construct(
        private readonly string $refresh,
        private readonly mixed $row = null,
    ) {}

    public static function updated(mixed $row = null): self
    {
        return new self('row', $row);
    }

    public static function refreshTable(): self
    {
        return new self('table');
    }

    public static function none(): self
    {
        return new self('none');
    }

    public function message(?string $text): self
    {
        $this->message = $text;

        return $this;
    }

    public function status(string $status): self
    {
        $this->status = in_array($status, ['success', 'info', 'warning'], true)
            ? $status
            : 'success';

        return $this;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function meta(array $data): self
    {
        $this->meta = array_merge($this->meta, $data);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function undoable(
        string $label,
        int $ttlSeconds,
        string $handler,
        array $payload = [],
    ): self {
        $this->undo = [
            'label' => $label,
            'ttl_seconds' => max(1, $ttlSeconds),
            'handler' => $handler,
            'payload' => $payload,
        ];

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function getRefresh(): string
    {
        return $this->refresh;
    }

    public function getRow(): mixed
    {
        return $this->row;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    /**
     * @return array{label: string, ttl_seconds: int, handler: string, payload: array<string, mixed>}|null
     */
    public function getUndo(): ?array
    {
        return $this->undo;
    }

    /**
     * @param  array<string, mixed>|null  $serializedRow
     * @param  array{token: string, label: string, expires_at: string}|null  $serializedUndo
     * @return array{
     *     ok: bool,
     *     status: string,
     *     message: string|null,
     *     refresh: string,
     *     row: array<string, mixed>|null,
     *     undo: array{token: string, label: string, expires_at: string}|null,
     *     meta: array<string, mixed>,
     * }
     */
    public function toArray(?array $serializedRow = null, ?array $serializedUndo = null): array
    {
        return [
            'ok' => true,
            'status' => $this->status,
            'message' => $this->message,
            'refresh' => $this->refresh,
            'row' => $serializedRow,
            'undo' => $serializedUndo,
            'meta' => $this->meta,
        ];
    }
}
