<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\BulkAction;
use Tabula\Ai\DTO\AiSimulatableColumn;
use Tabula\Ai\DTO\AiWhatIfSpec;
use Tabula\Ai\Enums\AiWhatIfOperation;
use Tabula\Enums\ActionType;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Computes optional read-only filter_view, FEAT-15 batch_edit, and FEAT-14 bulk_action handoff availability
 * using decoupled method checks so FEAT-29 operates 100% standalone.
 */
final class AiWhatIfHandoffResolver
{
    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     filter_view: array{available: bool},
     *     batch_edit: array<string, mixed>,
     *     bulk_action: array<string, mixed>,
     * }
     */
    public function resolve(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        TableBuilder $builder,
        AiSimulatableColumn $targetColumn,
        AiWhatIfSpec $spec,
        int $totalAffectedRows,
        Request $request,
    ): array {
        $filterView = [
            'available' => $spec->scopePatch !== [],
        ];

        $batchEdit = $this->resolveBatchEditHandoff(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            targetColumn: $targetColumn,
            spec: $spec,
            totalAffectedRows: $totalAffectedRows,
            request: $request,
        );

        $bulkAction = $this->resolveBulkActionHandoff(
            table: $table,
            config: $config,
            aiConfig: $aiConfig,
            builder: $builder,
            targetColumn: $targetColumn,
            spec: $spec,
            totalAffectedRows: $totalAffectedRows,
            request: $request,
        );

        return [
            'filter_view' => $filterView,
            'batch_edit' => $batchEdit,
            'bulk_action' => $bulkAction,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    private function resolveBatchEditHandoff(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        AiSimulatableColumn $targetColumn,
        AiWhatIfSpec $spec,
        int $totalAffectedRows,
        Request $request,
    ): array {
        if (! $config->allowsBatchCellEditing()
            || ! method_exists($aiConfig, 'allowsBatchEdits')
            || ! $aiConfig->allowsBatchEdits()) {
            return [
                'available' => false,
                'prompt' => null,
                'reason_unavailable' => 'not_enabled',
            ];
        }

        if (! PolicyResolver::authorizeAi($aiConfig, 'batch_edits', $table, $config, $request)) {
            return [
                'available' => false,
                'prompt' => null,
                'reason_unavailable' => 'unauthorized',
            ];
        }

        if (! $targetColumn->editable) {
            return [
                'available' => false,
                'prompt' => null,
                'reason_unavailable' => 'column_not_editable',
            ];
        }

        if ($totalAffectedRows <= 0) {
            return [
                'available' => false,
                'prompt' => null,
                'reason_unavailable' => 'no_affected_rows',
            ];
        }

        return [
            'available' => true,
            'prompt' => $this->buildHandoffPrompt($targetColumn, $spec),
            'column_key' => $targetColumn->key,
            'scope_patch' => $spec->scopePatch,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    private function resolveBulkActionHandoff(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        TableBuilder $builder,
        AiSimulatableColumn $targetColumn,
        AiWhatIfSpec $spec,
        int $totalAffectedRows,
        Request $request,
    ): array {
        if (! method_exists($aiConfig, 'allowsBulkActions') || ! $aiConfig->allowsBulkActions()) {
            return [
                'available' => false,
                'prompt' => null,
                'reason_unavailable' => 'not_enabled',
            ];
        }

        if (! PolicyResolver::authorizeAi($aiConfig, 'bulk_actions', $table, $config, $request)) {
            return [
                'available' => false,
                'prompt' => null,
                'reason_unavailable' => 'unauthorized',
            ];
        }

        $hasAiCallableBulkAction = false;

        foreach ($this->flattenBulkActions($builder->bulkActions()) as $action) {
            if ($action instanceof BulkAction
                && method_exists($action, 'isAiCallable')
                && $action->isAiCallable()
                && $action->getType() === ActionType::Function
                && PolicyResolver::authorizeActionForSchema($action, $table, $config, $request)) {
                $hasAiCallableBulkAction = true;

                break;
            }
        }

        if (! $hasAiCallableBulkAction) {
            return [
                'available' => false,
                'prompt' => null,
                'reason_unavailable' => 'no_ai_callable_action',
            ];
        }

        if ($totalAffectedRows <= 0) {
            return [
                'available' => false,
                'prompt' => null,
                'reason_unavailable' => 'no_affected_rows',
            ];
        }

        return [
            'available' => true,
            'prompt' => $this->buildHandoffPrompt($targetColumn, $spec),
        ];
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $items
     * @return list<Action<mixed>>
     */
    private function flattenBulkActions(array $items): array
    {
        $flat = [];

        foreach ($items as $item) {
            if ($item instanceof ActionGroup) {
                foreach ($item->getActions() as $child) {
                    $flat[] = $child;
                }
            } else {
                $flat[] = $item;
            }
        }

        return $flat;
    }

    private function buildHandoffPrompt(AiSimulatableColumn $targetColumn, AiWhatIfSpec $spec): string
    {
        $action = match ($spec->operation) {
            AiWhatIfOperation::DiscountPercent => "Apply a {$spec->valueDecimal}% discount to {$targetColumn->label}",
            AiWhatIfOperation::MarkupPercent => "Apply a {$spec->valueDecimal}% markup to {$targetColumn->label}",
            AiWhatIfOperation::MultiplyPercent => "Scale {$targetColumn->label} to {$spec->valueDecimal}%",
            AiWhatIfOperation::AddConstant => "Adjust {$targetColumn->label} by {$spec->valueDecimal}",
            AiWhatIfOperation::SetConstant => "Set {$targetColumn->label} to {$spec->valueDecimal}",
            AiWhatIfOperation::CapMax => "Cap {$targetColumn->label} at {$spec->valueDecimal}",
            AiWhatIfOperation::FloorMin => "Set minimum {$targetColumn->label} to {$spec->valueDecimal}",
        };

        if ($spec->scopeChips !== []) {
            $chipDesc = implode(', ', array_map(
                static fn (array $chip): string => "{$chip['label']}: {$chip['value_label']}",
                $spec->scopeChips,
            ));

            return "{$action} for rows matching {$chipDesc}";
        }

        return $action;
    }
}
