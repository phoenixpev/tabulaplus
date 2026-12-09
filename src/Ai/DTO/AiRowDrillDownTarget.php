<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable live-resolved target row preview card and actor-scoped serialized TableRow payload.
 */
final readonly class AiRowDrillDownTarget
{
    /**
     * @param  list<array{key: string, label: string, value: string}>  $summaryCells
     * @param  list<array{key: string, label: string}>  $linkedTables
     * @param  array<string, mixed>  $row
     */
    public function __construct(
        public string $key,
        public string $primaryLabel,
        public array $summaryCells,
        public ?string $presentation,
        public ?string $detailTab,
        public ?string $detailTabLabel,
        public ?string $subTableKey,
        public ?string $subTableLabel,
        public array $linkedTables,
        public array $row,
    ) {}

    /**
     * @return array{
     *     key: string,
     *     primary_label: string,
     *     summary_cells: list<array{key: string, label: string, value: string}>,
     *     presentation: string|null,
     *     detail_tab: string|null,
     *     detail_tab_label: string|null,
     *     sub_table_key: string|null,
     *     sub_table_label: string|null,
     *     linked_tables: list<array{key: string, label: string}>,
     *     row: array<string, mixed>,
     * }
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'primary_label' => $this->primaryLabel,
            'summary_cells' => $this->summaryCells,
            'presentation' => $this->presentation,
            'detail_tab' => $this->detailTab,
            'detail_tab_label' => $this->detailTabLabel,
            'sub_table_key' => $this->subTableKey,
            'sub_table_label' => $this->subTableLabel,
            'linked_tables' => $this->linkedTables,
            'row' => $this->row,
        ];
    }
}
