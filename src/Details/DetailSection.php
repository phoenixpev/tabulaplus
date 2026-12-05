<?php

declare(strict_types=1);

namespace Tabula\Details;

/**
 * Immutable section block serialized inside a RowDetail payload.
 */
final readonly class DetailSection
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public string $key,
        public ?string $title,
        public string $type,
        public array $data,
    ) {}

    /**
     * @return array{
     *     key: string,
     *     title?: string,
     *     type: string,
     *     data: array<string, mixed>,
     * }
     */
    public function toArray(): array
    {
        $payload = [
            'key' => $this->key,
            'type' => $this->type,
            'data' => $this->data,
        ];

        if ($this->title !== null && $this->title !== '') {
            $payload['title'] = $this->title;
        }

        return $payload;
    }
}
