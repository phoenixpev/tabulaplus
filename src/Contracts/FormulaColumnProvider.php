<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Formulas\FormulaColumnDefinition;

/**
 * Contract for persistence and tenant schema fingerprinting of user/tenant-defined formula columns.
 */
interface FormulaColumnProvider
{
    /**
     * Return active formula column definitions visible to the current request/tenant.
     *
     * @param  AbstractTable<mixed>  $table
     * @return list<FormulaColumnDefinition>
     */
    public function formulasFor(AbstractTable $table, Request $request): array;

    /**
     * Return a deterministic fingerprint for cache and schema drift isolation.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function fingerprintFor(AbstractTable $table, Request $request): string;

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function create(AbstractTable $table, Request $request, FormulaColumnDefinition $definition): FormulaColumnDefinition;

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function update(AbstractTable $table, Request $request, string $id, FormulaColumnDefinition $definition): FormulaColumnDefinition;

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function delete(AbstractTable $table, Request $request, string $id): void;
}
