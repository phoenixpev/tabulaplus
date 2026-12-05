<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Routing\TableRouteRegistry;
use Tabula\TableBuilder;

/**
 * Handles GET {uri}/filters/{filter}/options for searchable, asyncOptions, optionsFromQuery, and dependsOn cascading filters.
 */
final class TableFilterOptionsController
{
    public function __construct(
        private readonly TableRouteRegistry $registry,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        [, $table] = $this->registry->resolveAuthorizedTable($request);

        return $this->handleForTable($table, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function handleForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $filterKey = (string) $request->route('filter', '');
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request);

        $targetFilter = null;

        foreach ($builder->filters() as $filter) {
            if ($filter->getKey() === $filterKey && $filter->isVisible($request)) {
                $targetFilter = $filter;

                break;
            }
        }

        if ((! $targetFilter instanceof SelectFilter && ! $targetFilter instanceof MultiSelectFilter) || ! $targetFilter->supportsOptionsEndpoint()) {
            return response()->json([
                'message' => trans('tabula::tabula.errors.not_found'),
            ], 404);
        }

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'depends' => ['nullable', 'array'],
        ]);

        $search = is_string($validated['q'] ?? null) ? $validated['q'] : '';
        $page = isset($validated['page']) ? (int) $validated['page'] : 1;
        $perPage = isset($validated['per_page']) ? (int) $validated['per_page'] : 25;
        $depends = [];

        if (isset($validated['depends']) && is_array($validated['depends'])) {
            foreach ($validated['depends'] as $k => $v) {
                $depends[(string) $k] = $v === '' ? null : $v;
            }
        }

        $result = $targetFilter->fetchOptions(
            table: $table,
            request: $request,
            search: $search,
            page: $page,
            perPage: $perPage,
            depends: $depends,
        );

        return response()->json($result);
    }
}
