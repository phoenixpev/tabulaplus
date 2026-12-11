<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Grouping\RowGroup;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableBuilder;
use Tabula\TableContext;

/**
 * Handles signed read-only public embed requests on GET {uri}/embed, stripping all mutations and sensitive cells.
 */
final class TableEmbedController
{
    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly TableRequestValidator $validator,
        private readonly TableQueryEngine $engine,
        private readonly TablePayloadSerializer $serializer,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $mismatch = $this->registry->contractMismatchResponse($request);

        if ($mismatch !== null) {
            return $mismatch;
        }

        $routeName = $request->route()?->getName();
        $definition = $this->registry->findByRouteName($routeName);

        if ($definition === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        /** @var AbstractTable<mixed> $table */
        $table = Container::getInstance()->make($definition->tableClass);
        $table = $table
            ->withContext(TableContext::fromRequest($request))
            ->forRoutePrefix($definition->routeNamePrefix);

        return $this->handleForTable($table, $request);
    }

    /**
     * Execute a read-only embed request for an authorized table configuration.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function handleForTable(AbstractTable $table, Request $request): JsonResponse
    {
        $config = $table->resolveConfig();

        if (! $config->allowsPublicEmbed()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if (! URL::hasValidSignature($request, absolute: false) && ! URL::hasValidSignature($request, absolute: true)) {
            return response()->json([
                'message' => UnauthorizedMessageResolver::resolve($request, 'view embedded table data'),
            ], 403);
        }

        $snapshotParam = $request->query('snapshot');
        $snapshotId = is_string($snapshotParam) && trim($snapshotParam) !== '' ? trim($snapshotParam) : null;
        $authorizeSnapshot = $config->getEmbedAuthorizeSnapshot();

        if ($authorizeSnapshot !== null && ! (bool) $authorizeSnapshot($request, $snapshotId)) {
            return response()->json([
                'message' => UnauthorizedMessageResolver::resolve($request, 'view embedded table data'),
            ], 403);
        }

        $builder = TableBuilder::resolve($table, $config, $request);

        $state = $this->validator->validate($table, $config, $request, isWebPageVisit: false);

        if ($config->shouldEmbedStripSensitiveColumns()) {
            $sensitiveTargets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
            $sensitiveKeys = $sensitiveTargets['keys'];
            $sensitiveAttributes = $sensitiveTargets['attributes'];

            if ($sensitiveAttributes !== []) {
                foreach ($state->sort as $sortClause) {
                    if (isset($sensitiveKeys[$sortClause->column]) || TableQueryEngine::matchesSensitiveTarget($sortClause->column, $sensitiveAttributes)) {
                        throw ValidationException::withMessages([
                            'sort' => ["Sorting by sensitive column [{$sortClause->column}] is not permitted in public embeds."],
                        ]);
                    }
                }

                if ($state->groupBy !== null && $state->groupBy !== '') {
                    $matchedGroup = null;

                    foreach ($builder->groupByOptions() as $group) {
                        if ($group instanceof RowGroup && $group->getKey() === $state->groupBy) {
                            $matchedGroup = $group;

                            break;
                        }
                    }

                    if (TableQueryEngine::matchesSensitiveTarget($state->groupBy, $sensitiveAttributes)
                        || ($matchedGroup !== null && (
                            TableQueryEngine::matchesSensitiveTarget($matchedGroup->getColumn(), $sensitiveAttributes)
                            || TableQueryEngine::matchesSensitiveTarget($matchedGroup->getJsonPath(), $sensitiveAttributes)
                        ))) {
                        throw ValidationException::withMessages([
                            'group_by' => ["Grouping by sensitive column [{$state->groupBy}] is not permitted in public embeds."],
                        ]);
                    }
                }

                $filtersByKey = [];

                foreach ($builder->filters() as $filter) {
                    $filtersByKey[$filter->getKey()] = $filter;
                }

                foreach ($state->filters as $filterKey => $filterValue) {
                    if ($filterValue === null || $filterValue === '' || $filterValue === []) {
                        continue;
                    }

                    $filter = $filtersByKey[$filterKey] ?? null;

                    if ($filter === null) {
                        continue;
                    }

                    if ($filter instanceof QueryBuilderFilter) {
                        if (is_array($filterValue) && $this->queryBuilderRuleTargetsSensitive($filterValue, $filter, $sensitiveAttributes)) {
                            throw ValidationException::withMessages([
                                "filters.{$filterKey}" => ["Filtering by sensitive column in [{$filterKey}] is not permitted in public embeds."],
                            ]);
                        }

                        continue;
                    }

                    if (TableQueryEngine::matchesSensitiveTarget($filter->getKey(), $sensitiveAttributes)
                        || TableQueryEngine::matchesSensitiveTarget($filter->getColumn(), $sensitiveAttributes)
                        || TableQueryEngine::matchesSensitiveTarget($filter->getJsonPath(), $sensitiveAttributes)) {
                        throw ValidationException::withMessages([
                            "filters.{$filterKey}" => ["Filtering by sensitive column [{$filterKey}] is not permitted in public embeds."],
                        ]);
                    }
                }

                if ($state->tab !== null && $state->tab !== '') {
                    foreach ($builder->tabs() as $tab) {
                        if ($tab->getKey() === $state->tab) {
                            $matchCol = $tab->getMatchColumn();

                            if ($matchCol !== null && TableQueryEngine::matchesSensitiveTarget($matchCol, $sensitiveAttributes)) {
                                throw ValidationException::withMessages([
                                    'tab' => ["Tab [{$state->tab}] targeting a sensitive column is not permitted in public embeds."],
                                ]);
                            }

                            break;
                        }
                    }
                }
            }
        }

        try {
            $execution = $this->engine->execute($table, $config, $state, $request, ['endpoint' => 'embed']);
            $payload = $this->serializer->serialize($table, $config, $state, $execution, $request, includeSchema: true);
            $payload = $this->serializer->stripPayloadForEmbed($payload, $table, $config, $request, $request->fullUrl());
        } catch (InvalidRowKeyException) {
            return response()->json([
                'message' => UnauthorizedMessageResolver::resolve($request, 'access this row'),
            ], 403);
        }

        return response()->json($payload);
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, true>  $sensitiveAttributes
     */
    private function queryBuilderRuleTargetsSensitive(
        array $node,
        QueryBuilderFilter $filter,
        array $sensitiveAttributes,
    ): bool {
        $fieldsByKey = [];

        foreach ($filter->getFields() as $field) {
            $fieldsByKey[$field->getKey()] = $field;
        }

        return $this->ruleNodeTargetsSensitive($node, $fieldsByKey, $sensitiveAttributes);
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, RuleField>  $fieldsByKey
     * @param  array<string, true>  $sensitiveAttributes
     */
    private function ruleNodeTargetsSensitive(array $node, array $fieldsByKey, array $sensitiveAttributes): bool
    {
        $rules = $node['rules'] ?? null;

        if (! is_array($rules)) {
            return false;
        }

        foreach ($rules as $child) {
            if (! is_array($child)) {
                continue;
            }

            if (array_key_exists('rules', $child) || (array_key_exists('combinator', $child) && ! array_key_exists('field', $child))) {
                if ($this->ruleNodeTargetsSensitive($child, $fieldsByKey, $sensitiveAttributes)) {
                    return true;
                }

                continue;
            }

            $fieldKey = $child['field'] ?? null;

            if (! is_string($fieldKey) || $fieldKey === '') {
                continue;
            }

            $field = $fieldsByKey[$fieldKey] ?? null;

            if ($field !== null) {
                if (TableQueryEngine::matchesSensitiveTarget($field->getKey(), $sensitiveAttributes)
                    || TableQueryEngine::matchesSensitiveTarget($field->getColumn(), $sensitiveAttributes)
                    || TableQueryEngine::matchesSensitiveTarget($field->getJsonPath(), $sensitiveAttributes)) {
                    return true;
                }

                continue;
            }

            if (TableQueryEngine::matchesSensitiveTarget($fieldKey, $sensitiveAttributes)) {
                return true;
            }
        }

        return false;
    }
}
