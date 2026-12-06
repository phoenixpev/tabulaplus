<?php

declare(strict_types=1);

namespace Tabula\Imports;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Enums\ExecutionMode;
use Tabula\Jobs\ImportTableRowsJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Security\ActorResolver;
use Tabula\TableConfig;

/**
 * Executes sync or resumable chunked queued imports strictly scoped through $table->query() and fillScope().
 */
final class ImportExecutor
{
    public function __construct(
        private readonly ImportPreviewService $previewService,
        private readonly ActorResolver $actorResolver = new ActorResolver,
        private readonly ?TableRouteRegistry $routeRegistry = null,
        private readonly ImportRelationResolver $relationResolver = new ImportRelationResolver,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, string>  $mapping
     * @return array<string, mixed>
     */
    public function commit(
        AbstractTable $table,
        TableConfig $config,
        ImportConfig $importConfig,
        string $importToken,
        array $mapping,
        bool $skipInvalidRows,
        Request $request,
    ): array {
        $execute = function () use ($table, $config, $importConfig, $importToken, $mapping, $skipInvalidRows, $request): array {
            $metadata = $this->previewService->readMetadata($importToken);

            if ($metadata === null || ($metadata['table_name'] ?? null) !== $table->name()) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            $actorId = $this->actorResolver->resolve($request);

            if (($metadata['owner_id'] ?? null) !== $actorId) {
                throw new AccessDeniedHttpException(trans('tabula::tabula.errors.unauthorized'));
            }

            $currentStatus = $metadata['status'] ?? null;

            if ($currentStatus !== 'preview') {
                return [
                    'http_status' => 409,
                    'body' => [
                        'message' => trans('tabula::tabula.errors.import_already_committed'),
                        'code' => 'import_already_committed',
                        'status' => $currentStatus,
                    ],
                ];
            }

            /** @var list<string> $headers */
            $headers = array_values(array_map('strval', (array) ($metadata['headers'] ?? [])));

            /** @var list<array<string, mixed>> $rawRows */
            $rawRows = array_values((array) ($metadata['raw_rows'] ?? []));

            $evaluation = $this->previewService->evaluateRows($importConfig, $headers, $rawRows, $mapping, $request);
            $disk = $this->previewService->disk();
            $ttlMinutes = $this->previewService->ttlMinutes();
            $errorReportPath = $metadata['error_report_path'] ?? null;
            $errorReportUrl = $metadata['error_report_url'] ?? null;

            if ($evaluation['rejected_rows'] !== []) {
                $errorReportPath = $this->previewService->writeErrorReport($disk, $importToken, $headers, $evaluation['rejected_rows']);
                $errorReportUrl = $this->routeRegistry?->importErrorsSignedUrl($table, $config, $importToken, $ttlMinutes);
            }

            if ($evaluation['invalid_count'] > 0 && ! $skipInvalidRows) {
                $metadata['error_report_path'] = $errorReportPath;
                $metadata['error_report_url'] = $errorReportUrl;
                $this->previewService->writeMetadata($disk, $importToken, $metadata);

                $validationErrors = [];

                foreach ($evaluation['errors'] as $err) {
                    $validationErrors["rows.{$err['row']}.{$err['field']}"][] = $err['message'];
                }

                throw ValidationException::withMessages($validationErrors);
            }

            $validRows = $evaluation['valid_rows'];
            $validCount = count($validRows);
            $skippedCount = $evaluation['invalid_count'];

            $mode = $importConfig->getMode();
            $isQueued = $mode === ExecutionMode::Queued
                || ($mode === ExecutionMode::Auto && $validCount > $importConfig->getQueueThreshold());

            if (! $isQueued) {
                $imported = 0;
                $updated = 0;
                $chunkSize = max(1, $importConfig->getChunkSize());

                foreach (array_chunk($validRows, $chunkSize) as $chunk) {
                    DB::transaction(function () use ($table, $importConfig, $chunk, $request, &$imported, &$updated): void {
                        foreach ($chunk as $validatedRow) {
                            $action = $this->persistRow($table, $importConfig, $validatedRow, $request);

                            if ($action === 'updated') {
                                $updated++;
                            } else {
                                $imported++;
                            }
                        }
                    });
                }

                $metadata['status'] = 'completed';
                $metadata['processed_rows'] = $validCount;
                $metadata['total_rows'] = $validCount;
                $metadata['imported'] = $imported;
                $metadata['updated'] = $updated;
                $metadata['skipped'] = $skippedCount;
                $metadata['error_report_path'] = $errorReportPath;
                $metadata['error_report_url'] = $errorReportUrl;
                $metadata['raw_rows'] = [];
                $metadata['expires_at'] = CarbonImmutable::now()->addMinutes($ttlMinutes)->toIso8601String();
                $this->previewService->writeMetadata($disk, $importToken, $metadata);

                return [
                    'http_status' => 200,
                    'body' => [
                        'ok' => true,
                        'mode' => 'sync',
                        'imported' => $imported,
                        'updated' => $updated,
                        'skipped' => $skippedCount,
                        'error_report_url' => $errorReportUrl,
                    ],
                ];
            }

            $metadata['status'] = 'pending';
            $metadata['valid_rows_payload'] = $validRows;
            $metadata['raw_rows'] = [];
            $metadata['total_rows'] = $validCount;
            $metadata['processed_rows'] = 0;
            $metadata['imported'] = 0;
            $metadata['updated'] = 0;
            $metadata['skipped'] = $skippedCount;
            $metadata['next_offset'] = 0;
            $metadata['error_report_path'] = $errorReportPath;
            $metadata['error_report_url'] = $errorReportUrl;
            $metadata['expires_at'] = CarbonImmutable::now()->addMinutes($ttlMinutes)->toIso8601String();
            $this->previewService->writeMetadata($disk, $importToken, $metadata);

            $state = new TableQueryState(
                now: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                timezone: $config->resolveTimezone($request),
            );

            $executionContext = TableExecutionContext::capture(
                table: $table,
                config: $config,
                state: $state,
                request: $request,
                actorId: $actorId,
            );

            $job = new ImportTableRowsJob(
                importId: $importToken,
                executionContext: $executionContext,
                mapping: $mapping,
                skipInvalidRows: $skipInvalidRows,
                chunkSize: $importConfig->getChunkSize(),
            );

            if ($importConfig->getQueueConnection() !== null) {
                $job->onConnection($importConfig->getQueueConnection());
            }

            if ($importConfig->getQueue() !== null) {
                $job->onQueue($importConfig->getQueue());
            }

            dispatch($job);

            return [
                'http_status' => 202,
                'body' => [
                    'mode' => 'queued',
                    'import_id' => $importToken,
                    'status' => 'pending',
                    'status_url' => $this->routeRegistry?->importStatusUrl($table, $config, $importToken),
                    'poll_interval_ms' => 1500,
                ],
            ];
        };

        if (Container::getInstance()->bound('cache')) {
            /** @var array<string, mixed> */
            return Cache::lock("tabula:import:commit:{$importToken}", 10)->block(3, $execute);
        }

        return $execute();
    }

    /**
     * Persist a single validated import row strictly through $table->query() + fillScope().
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $validatedRow
     * @return 'imported'|'updated'
     */
    public function persistRow(
        AbstractTable $table,
        ImportConfig $importConfig,
        array $validatedRow,
        Request $request,
    ): string {
        $hasRelations = false;

        foreach ($importConfig->getColumns() as $column) {
            if ($column->hasRelationSpec()) {
                $hasRelations = true;

                break;
            }
        }

        $handler = $importConfig->getHandleRow();
        $rootModel = ($hasRelations || $handler === null) ? $table->query()->getModel() : null;
        $prepared = $hasRelations
            ? $this->relationResolver->prepareRow($importConfig, $validatedRow, $request, $rootModel)
            : ['attributes' => $validatedRow, 'post_save' => []];

        $scopeAttributes = $importConfig->resolveFillScope($request);
        $attributes = array_merge($prepared['attributes'], $scopeAttributes);
        $upsertBy = $importConfig->getUpsertBy();
        $existing = null;

        if ($upsertBy !== []) {
            $hasCompleteUpsertKeys = true;

            foreach ($upsertBy as $keyColumn) {
                if (! array_key_exists($keyColumn, $attributes) || ! is_scalar($attributes[$keyColumn]) || $attributes[$keyColumn] === null || $attributes[$keyColumn] === '') {
                    $hasCompleteUpsertKeys = false;

                    break;
                }
            }

            if ($hasCompleteUpsertKeys) {
                $lookupQuery = $table->query();

                foreach ($upsertBy as $keyColumn) {
                    $qualified = $lookupQuery->getModel()->qualifyColumn($keyColumn);
                    $lookupQuery->where($qualified, $attributes[$keyColumn]);
                }

                $existing = $lookupQuery->first();
            }
        }

        $savedModel = null;

        if ($existing instanceof Model) {
            if ($handler !== null) {
                $handlerResult = $handler($attributes, $request, $existing);
                $savedModel = $handlerResult instanceof Model ? $handlerResult : $existing;
            } else {
                $existing->forceFill($attributes)->save();
                $savedModel = $existing;
            }
        } elseif ($handler !== null) {
            $handlerResult = $handler($attributes, $request, null);
            $savedModel = $handlerResult instanceof Model ? $handlerResult : null;
        } else {
            $modelClass = $rootModel !== null ? $rootModel::class : $table->query()->getModel()::class;
            /** @var Model $model */
            $model = new $modelClass;
            $model->forceFill($attributes)->save();
            $savedModel = $model;
        }

        $wasUpdated = $existing instanceof Model
            || ($savedModel instanceof Model && ! $savedModel->wasRecentlyCreated);

        if ($savedModel instanceof Model && $prepared['post_save'] !== []) {
            $this->relationResolver->applyPostSave($savedModel, $prepared['post_save'], $wasUpdated, $attributes, $request);
        }

        $afterRow = $importConfig->getAfterRow();

        if ($afterRow !== null && $savedModel instanceof Model) {
            $afterRow($savedModel, $validatedRow, $request, $wasUpdated);
        }

        return $existing instanceof Model ? 'updated' : 'imported';
    }
}
