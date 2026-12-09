<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

use Tabula\Query\TableQueryState;

/**
 * Immutable validated target-row drill-down rule (cache-safe without row data or tb1_ keys).
 */
final readonly class AiRowDrillDownRule
{
    /**
     * @param  'open_detail'|'focus_link_bus'|'both'  $action
     * @param  list<string>  $targetLinkedTables
     * @param  array<string, mixed>  $rulePatch
     * @param  list<array{type: string, key: string, label: string, value_label: string}>  $ruleChips
     */
    public function __construct(
        public string $action,
        public ?string $detailTab,
        public ?string $subTableKey,
        public array $targetLinkedTables,
        public array $rulePatch,
        public TableQueryState $validatedQueryState,
        public array $ruleChips,
    ) {}

    /**
     * @return array{
     *     action: string,
     *     detail_tab: string|null,
     *     sub_table_key: string|null,
     *     target_linked_tables: list<string>,
     *     rule_chips: list<array{type: string, key: string, label: string, value_label: string}>,
     * }
     */
    public function toArray(): array
    {
        return [
            'action' => $this->action,
            'detail_tab' => $this->detailTab,
            'sub_table_key' => $this->subTableKey,
            'target_linked_tables' => $this->targetLinkedTables,
            'rule_chips' => $this->ruleChips,
        ];
    }

    /**
     * Cache-safe representation containing rule translation only (never resolved row data or tb1_ keys).
     *
     * @return array<string, mixed>
     */
    public function toCacheArray(): array
    {
        return [
            'action' => $this->action,
            'detail_tab' => $this->detailTab,
            'sub_table_key' => $this->subTableKey,
            'target_linked_tables' => $this->targetLinkedTables,
            'rule_patch' => $this->rulePatch,
            'validated_query_state' => $this->validatedQueryState->toArray(),
            'rule_chips' => $this->ruleChips,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromCachedArray(array $data, TableQueryState $validatedQueryState): self
    {
        $action = is_string($data['action'] ?? null)
            && in_array($data['action'], ['open_detail', 'focus_link_bus', 'both'], true)
            ? $data['action']
            : 'open_detail';

        $detailTab = is_string($data['detail_tab'] ?? null) && $data['detail_tab'] !== ''
            ? $data['detail_tab']
            : null;

        $subTableKey = is_string($data['sub_table_key'] ?? null) && $data['sub_table_key'] !== ''
            ? $data['sub_table_key']
            : null;

        /** @var list<string> $targetLinkedTables */
        $targetLinkedTables = is_array($data['target_linked_tables'] ?? null)
            ? array_values(array_filter(array_map('strval', $data['target_linked_tables']), static fn (string $v): bool => $v !== ''))
            : [];

        /** @var array<string, mixed> $rulePatch */
        $rulePatch = is_array($data['rule_patch'] ?? null) ? $data['rule_patch'] : [];

        /** @var list<array{type: string, key: string, label: string, value_label: string}> $ruleChips */
        $ruleChips = is_array($data['rule_chips'] ?? null) ? array_values($data['rule_chips']) : [];

        return new self(
            action: $action,
            detailTab: $detailTab,
            subTableKey: $subTableKey,
            targetLinkedTables: $targetLinkedTables,
            rulePatch: $rulePatch,
            validatedQueryState: $validatedQueryState,
            ruleChips: $ruleChips,
        );
    }
}
