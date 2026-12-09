<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Http\Request;
use Tabula\Ai\Prompts\AiPromptTemplateData;

/**
 * Pluggable persistence contract for user- and team-scoped AI prompt templates.
 */
interface AiPromptLibraryStore
{
    public function isWritable(): bool;

    /**
     * List all stored templates visible to the current actor for this table and tenant scope.
     *
     * @return list<AiPromptTemplateData>
     */
    public function listTemplates(Request $request, string $tableName): array;

    public function findTemplate(Request $request, string $tableName, string $templateId): ?AiPromptTemplateData;

    public function createTemplate(Request $request, string $tableName, AiPromptTemplateData $template): AiPromptTemplateData;

    public function updateTemplate(Request $request, string $tableName, string $templateId, AiPromptTemplateData $template): AiPromptTemplateData;

    public function deleteTemplate(Request $request, string $tableName, string $templateId): void;

    public function countOwnedTemplates(Request $request, string $tableName): int;

    public function countSharedTemplates(Request $request, string $tableName): int;
}
