<?php

declare(strict_types=1);

namespace Tabula\Actions;

/**
 * Confirmation dialog schema shared across actions and component interactions.
 */
final class ActionConfirm
{
    public function __construct(
        private string $title,
        private string $message,
        private ?string $confirmLabel = null,
        private ?string $cancelLabel = null,
    ) {}

    public static function make(
        string $title,
        string $message,
        ?string $confirmLabel = null,
        ?string $cancelLabel = null,
    ): self {
        return new self($title, $message, $confirmLabel, $cancelLabel);
    }

    public function title(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function message(string $message): self
    {
        $this->message = $message;

        return $this;
    }

    public function confirmLabel(?string $label): self
    {
        $this->confirmLabel = $label;

        return $this;
    }

    public function cancelLabel(?string $label): self
    {
        $this->cancelLabel = $label;

        return $this;
    }

    /**
     * @return array{title: string, message: string, confirm_label?: string, cancel_label?: string}
     */
    public function toArray(): array
    {
        $data = [
            'title' => $this->title,
            'message' => $this->message,
        ];

        if ($this->confirmLabel !== null) {
            $data['confirm_label'] = $this->confirmLabel;
        }

        if ($this->cancelLabel !== null) {
            $data['cancel_label'] = $this->cancelLabel;
        }

        return $data;
    }
}
