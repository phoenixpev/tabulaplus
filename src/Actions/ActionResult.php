<?php

declare(strict_types=1);

namespace Tabula\Actions;

/**
 * Standardized outcome returned by executable PHP actions.
 */
final class ActionResult
{
    private bool $ok;

    private string $status;

    private ?string $message = null;

    private string $refresh = 'table';

    private bool $clearSelection = false;

    private ?string $redirect = null;

    private ?string $download = null;

    private mixed $row = null;

    /** @var array<string, mixed> */
    private array $meta = [];

    /** @var array{label: string, ttl_seconds: int, handler: string, payload: array<string, mixed>}|null */
    private ?array $undo = null;

    private function __construct(bool $ok, string $status, ?string $message = null)
    {
        $this->ok = $ok;
        $this->status = $status;
        $this->message = $message;
    }

    public static function success(?string $message = null): self
    {
        return new self(true, 'success', $message);
    }

    public static function info(?string $message = null): self
    {
        return new self(true, 'info', $message);
    }

    public static function warning(?string $message = null): self
    {
        return new self(true, 'warning', $message);
    }

    public static function error(?string $message = null): self
    {
        return new self(false, 'error', $message);
    }

    public function message(?string $message): self
    {
        $this->message = $message;

        return $this;
    }

    public function refreshTable(): self
    {
        $this->refresh = 'table';

        return $this;
    }

    public function refreshRow(mixed $row = null): self
    {
        $this->refresh = 'row';
        $this->row = $row;

        return $this;
    }

    public function refreshDetail(): self
    {
        $this->refresh = 'detail';

        return $this;
    }

    public function noRefresh(): self
    {
        $this->refresh = 'none';

        return $this;
    }

    public function clearSelection(bool $clear = true): self
    {
        $this->clearSelection = $clear;

        return $this;
    }

    public function redirect(?string $url): self
    {
        $this->redirect = $url;

        return $this;
    }

    public function download(?string $url): self
    {
        $this->download = $url;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function meta(array $meta): self
    {
        $this->meta = array_merge($this->meta, $meta);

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

    public function isOk(): bool
    {
        return $this->ok;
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

    public function shouldClearSelection(): bool
    {
        return $this->clearSelection;
    }

    public function getRedirect(): ?string
    {
        return $this->redirect;
    }

    public function getDownload(): ?string
    {
        return $this->download;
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
     * @param  array{token: string, label: string, expires_at: string}|null  $serializedUndo
     * @param  array<string, mixed>|null  $serializedRow
     * @return array{
     *     ok: bool,
     *     status: string,
     *     message: string|null,
     *     refresh: string,
     *     clear_selection: bool,
     *     redirect: string|null,
     *     download: string|null,
     *     undo: array{token: string, label: string, expires_at: string}|null,
     *     row: array<string, mixed>|null,
     *     meta: array<string, mixed>,
     * }
     */
    public function toArray(?array $serializedUndo = null, ?array $serializedRow = null): array
    {
        return [
            'ok' => $this->ok,
            'status' => $this->status,
            'message' => $this->message,
            'refresh' => $this->refresh,
            'clear_selection' => $this->clearSelection,
            'redirect' => $this->redirect,
            'download' => $this->download,
            'undo' => $serializedUndo,
            'row' => $serializedRow,
            'meta' => $this->meta,
        ];
    }
}
