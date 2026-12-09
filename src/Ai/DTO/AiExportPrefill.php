<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable validated export pre-fill proposal hydrated into TableExportModal for human confirmation.
 */
final readonly class AiExportPrefill
{
    /**
     * @param  list<string>|null  $columns
     */
    public function __construct(
        public string $format,
        public string $scope = 'filtered',
        public ?array $columns = null,
        public ?string $xlsxLayout = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'format' => $this->format,
            'scope' => $this->scope,
        ];

        if ($this->columns !== null) {
            $data['columns'] = $this->columns;
        }

        if ($this->xlsxLayout !== null) {
            $data['xlsx_layout'] = $this->xlsxLayout;
        }

        return $data;
    }
}
