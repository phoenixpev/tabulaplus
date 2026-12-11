<?php

declare(strict_types=1);

namespace Tabula\Ai\Prompts\Stores;

use Illuminate\Http\Request;
use Tabula\Ai\Prompts\AiPromptTemplateData;
use Tabula\Contracts\AiPromptLibraryStore;
use Tabula\Security\UnauthorizedMessageResolver;

/**
 * Default zero-I/O prompt library store used when only code-defined templates are enabled.
 */
final class NullAiPromptLibraryStore implements AiPromptLibraryStore
{
    public function isWritable(): bool
    {
        return false;
    }

    public function listTemplates(Request $request, string $tableName): array
    {
        return [];
    }

    public function findTemplate(Request $request, string $tableName, string $templateId): ?AiPromptTemplateData
    {
        return null;
    }

    public function createTemplate(Request $request, string $tableName, AiPromptTemplateData $template): AiPromptTemplateData
    {
        throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
    }

    public function updateTemplate(Request $request, string $tableName, string $templateId, AiPromptTemplateData $template): AiPromptTemplateData
    {
        throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
    }

    public function deleteTemplate(Request $request, string $tableName, string $templateId): void
    {
        throw UnauthorizedMessageResolver::exception($request, 'manage AI prompt templates');
    }

    public function countOwnedTemplates(Request $request, string $tableName): int
    {
        return 0;
    }

    public function countSharedTemplates(Request $request, string $tableName): int
    {
        return 0;
    }
}
