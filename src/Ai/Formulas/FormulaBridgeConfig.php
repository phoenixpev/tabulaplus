<?php

declare(strict_types=1);

namespace Tabula\Ai\Formulas;

/**
 * Decoupled, immutable formula-management configuration adapted from FEAT-08 or ProvidesFormulaBridgeConfig plugins.
 */
final readonly class FormulaBridgeConfig
{
    /**
     * @param  list<string>  $excludedColumns
     * @param  list<string>|null  $allowedReferenceColumns
     */
    public function __construct(
        public bool $authorizedToManage = false,
        public bool $allowSqlCompilation = false,
        public array $excludedColumns = [],
        public ?array $allowedReferenceColumns = null,
        public int $maxColumns = 10,
        public int $maxExpressionLength = 1024,
        public int $maxAstDepth = 12,
        public int $maxAstNodes = 64,
        public int $maxStringLength = 4096,
        public ?object $nativeConfig = null,
    ) {}
}
