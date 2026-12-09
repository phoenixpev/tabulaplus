<?php

declare(strict_types=1);

namespace Tabula\Ai\Prompts\Stores;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Tabula\Ai\Prompts\AiPromptTemplateData;
use Tabula\Contracts\AiPromptLibraryStore;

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
        throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
    }

    public function updateTemplate(Request $request, string $tableName, string $templateId, AiPromptTemplateData $template): AiPromptTemplateData
    {
        throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
    }

    public function deleteTemplate(Request $request, string $tableName, string $templateId): void
    {
        throw new AuthorizationException(trans('tabula::tabula.errors.unauthorized'));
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
