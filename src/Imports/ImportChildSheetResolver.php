<?php

declare(strict_types=1);

namespace Tabula\Imports;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\XlsxChildColumn;
use Tabula\Exports\XlsxChildSheet;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Exports\XlsxMatrixConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\Support\SchemaColumnCache;
use Tabula\TableBuilder;
use Throwable;
use UnitEnum;
use WeakMap;

/**
 * Validates Rel_* / Matrix_* companion worksheets with sheet-qualified coordinates and executes transactional 1:N child syncs.
 *
 * @internal
 */
final class ImportChildSheetResolver
{
    private const int WHERE_IN_CHUNK_SIZE = 500;

    /** @var WeakMap<Closure, int> */
    private readonly WeakMap $scopeSignatureCache;

    /** @var array<string, bool> */
    private array $safeRelationCache = [];

    public function __construct(
        private readonly ImportRelationResolver $relationResolver = new ImportRelationResolver,
    ) {
        $this->scopeSignatureCache = new WeakMap;
    }

    /**
     * Remap extracted companion sheets using profile sheet_mappings (sheet_name => childOrMatrixKey).
     *
     * @param  array<string, mixed>  $companionSheets
     * @param  array<string, string>  $sheetMappings
     * @return array<string, mixed>
     */
    public function remapCompanionSheets(
        ImportConfig $importConfig,
        array $companionSheets,
        array $sheetMappings,
        Request $request,
    ): array {
        if ($sheetMappings === [] || $companionSheets === []) {
            return $companionSheets;
        }

        $childKeys = [];

        foreach ($importConfig->resolveChildSheets($request) as $cs) {
            $childKeys[$cs->getKey()] = true;
        }

        $matrixKeys = [];

        foreach ($importConfig->getMatrixConfigs() as $mc) {
            $matrixKeys[$mc->columnKey] = true;
        }

        /** @var array<string, array{sheet_name: string, headers: list<string>, rows: list<array<string, mixed>>}> $sheetsByName */
        $sheetsByName = [];

        foreach ((array) ($companionSheets['child'] ?? []) as $payload) {
            if (is_array($payload) && is_string($payload['sheet_name'] ?? null)) {
                $sheetsByName[mb_strtolower($payload['sheet_name'], 'UTF-8')] = $payload;
            }
        }

        foreach ((array) ($companionSheets['matrix'] ?? []) as $payload) {
            if (is_array($payload) && is_string($payload['sheet_name'] ?? null)) {
                $sheetsByName[mb_strtolower($payload['sheet_name'], 'UTF-8')] = $payload;
            }
        }

        foreach ((array) ($companionSheets['unmapped'] ?? []) as $payload) {
            if (is_array($payload) && is_string($payload['sheet_name'] ?? null)) {
                $sheetsByName[mb_strtolower($payload['sheet_name'], 'UTF-8')] = $payload;
            }
        }

        $childData = is_array($companionSheets['child'] ?? null) ? $companionSheets['child'] : [];
        $matrixData = is_array($companionSheets['matrix'] ?? null) ? $companionSheets['matrix'] : [];
        $remappedRoleBySheet = [];

        foreach ($sheetMappings as $sheetName => $targetKey) {
            $normName = mb_strtolower(trim((string) $sheetName), 'UTF-8');

            if ($normName === '' || ! isset($sheetsByName[$normName])) {
                continue;
            }

            $sourcePayload = $sheetsByName[$normName];

            if (isset($childKeys[$targetKey])) {
                $childData[$targetKey] = [
                    'sheet_name' => (string) $sourcePayload['sheet_name'],
                    'key' => $targetKey,
                    'headers' => array_values((array) ($sourcePayload['headers'] ?? [])),
                    'rows' => array_values((array) ($sourcePayload['rows'] ?? [])),
                ];
                $remappedRoleBySheet[$normName] = ['role' => 'child', 'target_key' => $targetKey, 'total_rows' => count((array) ($sourcePayload['rows'] ?? []))];
            } elseif (isset($matrixKeys[$targetKey])) {
                $matrixData[$targetKey] = [
                    'sheet_name' => (string) $sourcePayload['sheet_name'],
                    'column_key' => $targetKey,
                    'headers' => array_values((array) ($sourcePayload['headers'] ?? [])),
                    'rows' => array_values((array) ($sourcePayload['rows'] ?? [])),
                ];
                $remappedRoleBySheet[$normName] = ['role' => 'matrix', 'target_key' => $targetKey, 'total_rows' => count((array) ($sourcePayload['rows'] ?? []))];
            }
        }

        $detectedSheets = is_array($companionSheets['detected_sheets'] ?? null) ? $companionSheets['detected_sheets'] : [];

        foreach ($detectedSheets as $idx => $meta) {
            if (! is_array($meta) || ! is_string($meta['name'] ?? null)) {
                continue;
            }

            $normMeta = mb_strtolower($meta['name'], 'UTF-8');

            if (isset($remappedRoleBySheet[$normMeta])) {
                $info = $remappedRoleBySheet[$normMeta];
                $detectedSheets[$idx]['role'] = $info['role'];
                $detectedSheets[$idx]['target_key'] = $info['target_key'];
                $detectedSheets[$idx]['total_rows'] = $info['total_rows'];
                $detectedSheets[$idx]['valid_rows'] = $info['total_rows'];
                $detectedSheets[$idx]['invalid_rows'] = 0;
            }
        }

        $companionSheets['child'] = $childData;
        $companionSheets['matrix'] = $matrixData;
        $companionSheets['detected_sheets'] = $detectedSheets;

        return $companionSheets;
    }

    /**
     * Validate and resolve Matrix_* companion worksheets so authoritative selections override Sheet 1 before primary validation.
     *
     * @param  list<array<string, mixed>>  $rawRows
     * @param  list<array<string, mixed>>  $mappedRows
     * @param  array<string, string>  $mapping
     * @param  array<string, mixed>  $companionSheets
     * @param  AbstractTable<mixed>|null  $table
     * @return array{
     *     matrix_overrides: array<int, array<string, list<string>>>,
     *     failed_primary_indices: array<int, true>,
     *     errors: list<array{sheet: string, row: int, field: string, message: string}>,
     *     rejected_rows: list<array{sheet: string, row_number: int, raw: array<string, mixed>, errors: string}>,
     *     sheet_stats: array<string, array{valid_rows: int, invalid_rows: int}>,
     *     unlinked_invalid_count: int,
     * }
     */
    public function resolveMatrixCompanions(
        ImportConfig $importConfig,
        array $rawRows,
        array $mappedRows,
        array $mapping,
        array $companionSheets,
        Request $request,
        ?AbstractTable $table = null,
    ): array {
        /** @var array<string, array{sheet_name: string, column_key: string, headers: list<string>, rows: list<array{row_number: int, raw: array<string, mixed>}>}> $matrixData */
        $matrixData = is_array($companionSheets['matrix'] ?? null) ? $companionSheets['matrix'] : [];

        if ($matrixData === []) {
            return [
                'matrix_overrides' => [],
                'failed_primary_indices' => [],
                'errors' => [],
                'rejected_rows' => [],
                'sheet_stats' => [],
                'unlinked_invalid_count' => 0,
            ];
        }

        $primarySheetName = (string) ($companionSheets['primary_sheet_name'] ?? 'Sheet1');
        $columnsByKey = [];

        foreach ($importConfig->getColumns() as $col) {
            $columnsByKey[$col->getKey()] = $col;
        }

        $matrixConfigByKey = [];

        foreach ($importConfig->getMatrixConfigs() as $mc) {
            $matrixConfigByKey[$mc->columnKey] = $mc;
        }

        $defaultParentKey = $importConfig->getEffectiveParentKey();
        $matrixOverrides = [];
        $failedPrimaryIndices = [];
        $errors = [];
        $rejectedRows = [];
        $sheetStats = [];
        $unlinkedInvalidCount = 0;

        foreach ($matrixData as $colKey => $sheetPayload) {
            $matrixCfg = $matrixConfigByKey[$colKey] ?? ($columnsByKey[$colKey]?->getMatrixConfig());

            if (! $matrixCfg instanceof XlsxMatrixConfig) {
                continue;
            }

            $actualSheetName = (string) $sheetPayload['sheet_name'];
            $headers = array_values(array_map('strval', (array) ($sheetPayload['headers'] ?? [])));
            $rows = is_array($sheetPayload['rows'] ?? null) ? $sheetPayload['rows'] : [];
            $parentKeyCol = $matrixCfg->parentKeyColumn ?? $defaultParentKey;
            $parentIndex = $this->buildPrimaryParentIndex($rawRows, $mappedRows, $mapping, $parentKeyCol);
            $colLabel = isset($columnsByKey[$colKey]) ? $columnsByKey[$colKey]->getLabel() : Str::headline($colKey);

            if ($headers === []) {
                $msg = 'Missing header row in matrix worksheet.';
                $errors[] = [
                    'sheet' => $actualSheetName,
                    'row' => 1,
                    'field' => $colKey,
                    'message' => $msg,
                ];
                $rejectedRows[] = [
                    'sheet' => $actualSheetName,
                    'row_number' => 1,
                    'raw' => [],
                    'errors' => "{$colKey}: {$msg}",
                ];
                $sheetStats[$actualSheetName] = ['valid_rows' => 0, 'invalid_rows' => 1];
                $unlinkedInvalidCount++;

                continue;
            }

            $parentHeader = $this->matchParentHeader($headers, $parentKeyCol, $columnsByKey[$parentKeyCol] ?? null) ?? $headers[0];
            $optionHeaders = [];

            foreach ($headers as $header) {
                if ($header === '' || $header === $parentHeader) {
                    continue;
                }

                $optionHeaders[] = $header;
            }

            $allowedOptions = $this->resolveAllowedMatrixOptions($matrixCfg, $importConfig, $columnsByKey[$colKey] ?? null, $table, $request, $optionHeaders);
            $invalidHeaderSet = [];
            $invalidHeaderMessages = [];
            $validOptionHeaders = [];

            foreach ($optionHeaders as $optHeader) {
                if ($allowedOptions !== null && ! isset($allowedOptions[$optHeader])) {
                    if (! isset($invalidHeaderSet[$optHeader])) {
                        $invalidHeaderSet[$optHeader] = true;
                        $msg = "Unknown {$colLabel} option '{$optHeader}'.";
                        $errors[] = [
                            'sheet' => $actualSheetName,
                            'row' => 1,
                            'field' => $optHeader,
                            'message' => $msg,
                        ];
                        $invalidHeaderMessages[] = "{$optHeader}: {$msg}";
                    }

                    continue;
                }

                $validOptionHeaders[] = $optHeader;
            }

            $validRowCount = 0;
            $invalidRowCount = 0;

            if ($invalidHeaderMessages !== []) {
                $nonEmptyHeaders = array_values(array_filter(
                    $headers,
                    static fn (string $h): bool => $h !== '',
                ));
                $rejectedRows[] = [
                    'sheet' => $actualSheetName,
                    'row_number' => 1,
                    'raw' => $nonEmptyHeaders !== [] ? (array_combine($nonEmptyHeaders, $nonEmptyHeaders) ?: []) : [],
                    'errors' => implode(' | ', $invalidHeaderMessages),
                ];
                $invalidRowCount = 1;
                $unlinkedInvalidCount++;
            }

            foreach ($rows as $rowEntry) {
                $rowNum = (int) $rowEntry['row_number'];
                $raw = (array) $rowEntry['raw'];
                $rawParentVal = $raw[$parentHeader] ?? null;
                $parentToken = ScalarNormalizer::toNullableString($rawParentVal, allowBool: false);
                $parentToken = $parentToken !== null ? trim($parentToken) : null;

                if ($parentToken === null || $parentToken === '') {
                    $msg = "Missing parent key '{$parentHeader}'.";
                    $errors[] = [
                        'sheet' => $actualSheetName,
                        'row' => $rowNum,
                        'field' => $parentKeyCol,
                        'message' => $msg,
                    ];
                    $rejectedRows[] = [
                        'sheet' => $actualSheetName,
                        'row_number' => $rowNum,
                        'raw' => $raw,
                        'errors' => "{$parentKeyCol}: {$msg}",
                    ];
                    $invalidRowCount++;
                    $unlinkedInvalidCount++;

                    continue;
                }

                if (! isset($parentIndex[$parentToken])) {
                    $msg = "Unknown parent key '{$parentToken}' in {$primarySheetName}.";
                    $errors[] = [
                        'sheet' => $actualSheetName,
                        'row' => $rowNum,
                        'field' => $parentKeyCol,
                        'message' => $msg,
                    ];
                    $rejectedRows[] = [
                        'sheet' => $actualSheetName,
                        'row_number' => $rowNum,
                        'raw' => $raw,
                        'errors' => "{$parentKeyCol}: {$msg}",
                    ];
                    $invalidRowCount++;
                    $unlinkedInvalidCount++;

                    continue;
                }

                $selected = [];
                $rowMessages = [];

                foreach ($validOptionHeaders as $optHeader) {
                    $cellVal = $raw[$optHeader] ?? '';

                    if ($matrixCfg->isTruthy($cellVal)) {
                        $selected[] = $optHeader;
                    } elseif (! $matrixCfg->isFalsy($cellVal)) {
                        $displayCell = ScalarNormalizer::toString($cellVal);
                        $msg = "Invalid toggle value '{$displayCell}' for option '{$optHeader}'.";
                        $errors[] = [
                            'sheet' => $actualSheetName,
                            'row' => $rowNum,
                            'field' => $optHeader,
                            'message' => $msg,
                        ];
                        $rowMessages[] = "{$optHeader}: {$msg}";
                    }
                }

                if ($rowMessages !== []) {
                    $rejectedRows[] = [
                        'sheet' => $actualSheetName,
                        'row_number' => $rowNum,
                        'raw' => $raw,
                        'errors' => implode(' | ', $rowMessages),
                    ];
                    $invalidRowCount++;

                    foreach ($parentIndex[$parentToken] as $pIdx) {
                        $failedPrimaryIndices[$pIdx] = true;
                    }

                    continue;
                }

                $validRowCount++;

                foreach ($parentIndex[$parentToken] as $pIdx) {
                    $matrixOverrides[$pIdx][$colKey] = array_values(array_unique($selected));
                }
            }

            $sheetStats[$actualSheetName] = [
                'valid_rows' => $validRowCount,
                'invalid_rows' => $invalidRowCount,
            ];
        }

        return [
            'matrix_overrides' => $matrixOverrides,
            'failed_primary_indices' => $failedPrimaryIndices,
            'errors' => $errors,
            'rejected_rows' => $rejectedRows,
            'sheet_stats' => $sheetStats,
            'unlinked_invalid_count' => $unlinkedInvalidCount,
        ];
    }

    /**
     * Validate Rel_* child worksheets, enforcing parent linkage, scoped child belongsTo lookups, and child validation rules.
     *
     * @param  list<array<string, mixed>>  $rawRows
     * @param  list<array<string, mixed>>  $mappedRows
     * @param  array<string, string>  $mapping
     * @param  array<string, mixed>  $companionSheets
     * @param  AbstractTable<mixed>|null  $table
     * @return array{
     *     child_payloads: array<int, array<string, list<array<string, mixed>>>>,
     *     external_parents: array<string, array<string, array<string, list<array<string, mixed>>>>>,
     *     failed_primary_indices: array<int, true>,
     *     errors: list<array{sheet: string, row: int, field: string, message: string}>,
     *     rejected_rows: list<array{sheet: string, row_number: int, raw: array<string, mixed>, errors: string}>,
     *     sheet_stats: array<string, array{valid_rows: int, invalid_rows: int}>,
     *     unlinked_invalid_count: int,
     * }
     */
    public function resolveChildCompanions(
        ImportConfig $importConfig,
        array $rawRows,
        array $mappedRows,
        array $mapping,
        array $companionSheets,
        Request $request,
        ?AbstractTable $table = null,
    ): array {
        /** @var array<string, array{sheet_name: string, key: string, headers: list<string>, rows: list<array{row_number: int, raw: array<string, mixed>}>}> $childData */
        $childData = is_array($companionSheets['child'] ?? null) ? $companionSheets['child'] : [];

        if ($childData === []) {
            return [
                'child_payloads' => [],
                'external_parents' => [],
                'failed_primary_indices' => [],
                'errors' => [],
                'rejected_rows' => [],
                'sheet_stats' => [],
                'unlinked_invalid_count' => 0,
            ];
        }

        $primarySheetName = (string) ($companionSheets['primary_sheet_name'] ?? 'Sheet1');
        $columnsByKey = [];

        foreach ($importConfig->getColumns() as $col) {
            $columnsByKey[$col->getKey()] = $col;
        }

        $childSheetsByKey = [];

        foreach ($importConfig->resolveChildSheets($request) as $cs) {
            $childSheetsByKey[$cs->getKey()] = $cs;
        }

        $defaultParentKey = $importConfig->getEffectiveParentKey();
        $childPayloads = [];
        $externalParents = [];
        $failedExternalParents = [];
        $failedPrimaryIndices = [];
        $errors = [];
        $rejectedRows = [];
        $sheetStats = [];
        $unlinkedInvalidCount = 0;

        foreach ($childData as $sheetKey => $sheetPayload) {
            $childSheet = $childSheetsByKey[$sheetKey] ?? null;

            if (! $childSheet instanceof XlsxChildSheet) {
                continue;
            }

            $actualSheetName = (string) $sheetPayload['sheet_name'];
            $headers = array_values(array_map('strval', (array) ($sheetPayload['headers'] ?? [])));
            $rows = is_array($sheetPayload['rows'] ?? null) ? $sheetPayload['rows'] : [];
            $parentKeyCol = $childSheet->getParentKeyColumn() ?? $defaultParentKey;
            $parentImportCol = $columnsByKey[$parentKeyCol] ?? null;
            $parentKeyLabel = $childSheet->resolveParentKeyHeader($parentKeyCol, $parentImportCol?->getLabel());
            $parentIndex = $this->buildPrimaryParentIndex($rawRows, $mappedRows, $mapping, $parentKeyCol);

            $parentHeader = $this->matchChildParentHeader($headers, $parentKeyCol, $parentImportCol, $childSheet);

            if ($parentHeader === null) {
                $msg = "Missing parent key column '{$parentKeyLabel}'.";
                $errors[] = [
                    'sheet' => $actualSheetName,
                    'row' => 1,
                    'field' => $parentKeyCol,
                    'message' => $msg,
                ];
                $rejectedRows[] = [
                    'sheet' => $actualSheetName,
                    'row_number' => 1,
                    'raw' => array_combine($headers, $headers) ?: [],
                    'errors' => "{$parentKeyCol}: {$msg}",
                ];
                $sheetStats[$actualSheetName] = ['valid_rows' => 0, 'invalid_rows' => 1];
                $unlinkedInvalidCount++;

                continue;
            }

            // Ensure every Sheet 1 row knows this valid Rel_* worksheet was present in the workbook (important for syncMode='replace' clearing to 0 items).
            foreach ($parentIndex as $indices) {
                foreach ($indices as $pIdx) {
                    $childPayloads[$pIdx][$sheetKey] ??= [];
                }
            }

            $columnHeaderMap = [];

            foreach ($childSheet->getColumns() as $childCol) {
                $attr = $childCol->getAttribute();
                $matched = $this->matchChildColumnHeader($headers, $childCol);

                if ($matched !== null) {
                    $columnHeaderMap[$attr] = $matched;
                }
            }

            // Collect candidate external parents for scoped DB lookup when allowed.
            $externalCandidateTokens = [];
            $transformedRows = [];

            foreach ($rows as $rowIdx => $rowEntry) {
                $raw = (array) $rowEntry['raw'];
                $rawParent = $raw[$parentHeader] ?? null;
                $parentToken = ScalarNormalizer::toNullableString($rawParent, allowBool: false);
                $parentToken = $parentToken !== null ? trim($parentToken) : '';

                if ($parentToken !== '' && ! isset($parentIndex[$parentToken])) {
                    $externalCandidateTokens[$parentToken] = $parentToken;
                }

                $childInput = [];
                $childRowErrors = [];

                foreach ($childSheet->getColumns() as $childCol) {
                    $attr = $childCol->getAttribute();
                    $hdr = $columnHeaderMap[$attr] ?? null;
                    $val = ($hdr !== null && array_key_exists($hdr, $raw)) ? $raw[$hdr] : null;

                    if ($val === '') {
                        $val = null;
                    }

                    if ($val === null && $childCol->hasDefault()) {
                        $val = $childCol->getDefault();
                    }

                    $transformer = $childCol->getTransformer();

                    if ($transformer !== null && ($val !== null || $childCol->isRequired())) {
                        try {
                            $val = $this->invokeChildTransformer($transformer, $val, $raw, $request);
                        } catch (Throwable $e) {
                            $childRowErrors[$attr][] = $e->getMessage();
                        }
                    }

                    $childInput[$attr] = $val;
                }

                $transformedRows[$rowIdx] = [
                    'row_number' => (int) $rowEntry['row_number'],
                    'raw' => $raw,
                    'parent_token' => $parentToken,
                    'input' => $childInput,
                    'errors' => $childRowErrors,
                ];
            }

            $scopedDbParents = [];

            if (
                $externalCandidateTokens !== []
                && $childSheet->getParentLinkMode() === 'workbook_or_scoped_db'
                && $table instanceof AbstractTable
            ) {
                $scopedDbParents = $this->fetchScopedDbParentTokens(
                    $table,
                    $parentKeyCol,
                    array_values($externalCandidateTokens),
                );
            }

            $prefetchedLookups = $this->prefetchChildValidationLookups(
                $childSheet,
                $columnsByKey[$sheetKey] ?? null,
                $transformedRows,
                $request,
            );

            $upsertBy = $childSheet->getUpsertBy();
            $validRowCount = 0;
            $invalidRowCount = 0;

            foreach ($transformedRows as $entry) {
                $rowNum = $entry['row_number'];
                $raw = $entry['raw'];
                $parentToken = $entry['parent_token'];
                $childInput = $entry['input'];
                $rowErrors = $entry['errors'];

                if ($parentToken === '') {
                    $rowErrors[$parentKeyCol][] = "Missing parent key '{$parentKeyLabel}'.";
                } elseif (! isset($parentIndex[$parentToken]) && ! isset($scopedDbParents[$parentToken])) {
                    $rowErrors[$parentKeyCol][] = "Unknown parent key '{$parentToken}' in {$primarySheetName}.";
                }

                $rules = [];

                foreach ($childSheet->getColumns() as $childCol) {
                    $attr = $childCol->getAttribute();
                    $rules[$attr] = $childCol->buildRules($childInput, $upsertBy);
                }

                $validator = Validator::make($childInput, $rules);

                if ($validator->fails()) {
                    foreach ($validator->errors()->messages() as $field => $messages) {
                        foreach ($messages as $msg) {
                            $rowErrors[$field][] = $msg;
                        }
                    }
                }

                // Child belongsTo scope & existence verification.
                foreach ($childSheet->getColumns() as $childCol) {
                    $attr = $childCol->getAttribute();

                    if (isset($rowErrors[$attr])) {
                        continue;
                    }

                    $spec = $childCol->getBelongsToSpec();

                    if ($spec === null || $spec->createIfMissing) {
                        continue;
                    }

                    $token = ScalarNormalizer::toNullableString($childInput[$attr] ?? null, allowBool: false);

                    if ($token === null || $token === '') {
                        continue;
                    }

                    if (! isset($prefetchedLookups['cols'][$attr][$token])) {
                        $rowErrors[$attr][] = "No matching {$childCol->getLabel()} found for '{$token}'.";
                    }
                }

                // Simple-values fallback check against primary ImportColumn belongsToMany relation spec.
                if ($childSheet->isSimpleValuesSheet()) {
                    $simpleAttr = (string) $childSheet->getSimpleValueAttribute();
                    $primaryCol = $columnsByKey[$sheetKey] ?? null;
                    $primarySpec = $primaryCol?->getRelationSpec();

                    if (
                        ! isset($rowErrors[$simpleAttr])
                        && $primarySpec !== null
                        && $primarySpec->kind === ImportRelationSpec::KIND_BELONGS_TO_MANY
                        && ! $primarySpec->createIfMissing
                    ) {
                        $token = ScalarNormalizer::toNullableString($childInput[$simpleAttr] ?? null, allowBool: false);

                        if ($token !== null && $token !== '' && ! isset($prefetchedLookups['simple_rel'][$token])) {
                            $rowErrors[$simpleAttr][] = "Unknown {$childSheet->getLabel()}: {$token}.";
                        }
                    }
                }

                if ($rowErrors !== []) {
                    $flatMessages = [];

                    foreach ($rowErrors as $field => $messages) {
                        foreach ($messages as $msg) {
                            $errors[] = [
                                'sheet' => $actualSheetName,
                                'row' => $rowNum,
                                'field' => (string) $field,
                                'message' => (string) $msg,
                            ];
                            $flatMessages[] = "{$field}: {$msg}";
                        }
                    }

                    $rejectedRows[] = [
                        'sheet' => $actualSheetName,
                        'row_number' => $rowNum,
                        'raw' => $raw,
                        'errors' => implode(' | ', $flatMessages),
                    ];
                    $invalidRowCount++;

                    if ($parentToken !== '' && isset($parentIndex[$parentToken])) {
                        foreach ($parentIndex[$parentToken] as $pIdx) {
                            $failedPrimaryIndices[$pIdx] = true;
                        }
                    } else {
                        if ($parentToken !== '' && isset($scopedDbParents[$parentToken])) {
                            $failedExternalParents[$parentKeyCol][$parentToken] = true;
                        }

                        $unlinkedInvalidCount++;
                    }

                    continue;
                }

                $validRowCount++;
                /** @var array<string, mixed> $validatedChild */
                $validatedChild = $validator->validated();

                if (isset($parentIndex[$parentToken])) {
                    foreach ($parentIndex[$parentToken] as $pIdx) {
                        $childPayloads[$pIdx][$sheetKey][] = $validatedChild;
                    }
                } elseif (isset($scopedDbParents[$parentToken])) {
                    $externalParents[$parentKeyCol][$parentToken][$sheetKey][] = $validatedChild;
                }
            }

            $sheetStats[$actualSheetName] = [
                'valid_rows' => $validRowCount,
                'invalid_rows' => $invalidRowCount,
            ];
        }

        foreach ($failedExternalParents as $pKeyCol => $tokens) {
            foreach (array_keys($tokens) as $failedToken) {
                unset($externalParents[$pKeyCol][$failedToken]);
            }

            if (isset($externalParents[$pKeyCol]) && $externalParents[$pKeyCol] === []) {
                unset($externalParents[$pKeyCol]);
            }
        }

        return [
            'child_payloads' => $childPayloads,
            'external_parents' => $externalParents,
            'failed_primary_indices' => $failedPrimaryIndices,
            'errors' => $errors,
            'rejected_rows' => $rejectedRows,
            'sheet_stats' => $sheetStats,
            'unlinked_invalid_count' => $unlinkedInvalidCount,
        ];
    }

    /**
     * Batch-prefetch child belongsTo lookup models for a chunk before transactional persistence.
     *
     * @param  list<array<string, mixed>>  $chunkRows
     * @return array<string, mixed>
     */
    public function prefetchChunkLookups(
        ImportConfig $importConfig,
        array $chunkRows,
        Request $request,
        ?Model $rootModel,
    ): array {
        if ($chunkRows === [] || ! $rootModel instanceof Model) {
            return [];
        }

        $childSheetsByKey = [];

        foreach ($importConfig->resolveChildSheets($request) as $cs) {
            $childSheetsByKey[$cs->getKey()] = $cs;
        }

        if ($childSheetsByKey === []) {
            return [];
        }

        $columnsByKey = [];

        foreach ($importConfig->getColumns() as $col) {
            $columnsByKey[$col->getKey()] = $col;
        }

        /** @var array<string, array<string, array<int, array<string, mixed>>>> $rowsBySheetKey */
        $rowsBySheetKey = [];

        foreach ($chunkRows as $row) {
            $payload = $row['_child_sheets'] ?? null;

            if (! is_array($payload)) {
                continue;
            }

            foreach ($payload as $sheetKey => $items) {
                if (is_array($items) && $items !== []) {
                    $rowsBySheetKey[(string) $sheetKey][] = $items;
                }
            }
        }

        $belongsToMaps = [];
        $belongsToFks = [];
        $simpleRelMaps = [];

        foreach ($rowsBySheetKey as $sheetKey => $itemGroups) {
            $childSheet = $childSheetsByKey[$sheetKey] ?? null;

            if (! $childSheet instanceof XlsxChildSheet) {
                continue;
            }

            try {
                $rel = $this->resolveValidatedRelation($rootModel, $childSheet->getRelation(), [
                    HasMany::class,
                    MorphMany::class,
                    BelongsToMany::class,
                ]);
            } catch (Throwable) {
                continue;
            }

            $childPrototype = $rel->getRelated();

            foreach ($childSheet->getColumns() as $childCol) {
                $spec = $childCol->getBelongsToSpec();

                if ($spec === null) {
                    continue;
                }

                $attr = $childCol->getAttribute();
                $fk = $childCol->resolveBelongsToForeignKey($childPrototype);

                if ($fk !== null) {
                    $belongsToFks[$sheetKey][$attr] = $fk;
                }

                $tokens = [];

                foreach ($itemGroups as $items) {
                    foreach ($items as $childRow) {
                        $token = ScalarNormalizer::toNullableString($childRow[$attr] ?? null, allowBool: false);

                        if ($token !== null && $token !== '') {
                            $tokens[$token] = $token;
                        }
                    }
                }

                $belongsToMaps[$sheetKey][$attr] = [];

                if ($tokens === []) {
                    continue;
                }

                /** @var class-string<Model> $modelClass */
                $modelClass = $spec->modelClass;
                $targetProto = new $modelClass;
                $qualifiedLookup = $targetProto->qualifyColumn($spec->lookupColumn);

                foreach (array_chunk(array_values($tokens), self::WHERE_IN_CHUNK_SIZE) as $batch) {
                    $query = $modelClass::query();
                    $this->applyScope($query, $spec->scope, $request);

                    foreach ($query->whereIn($qualifiedLookup, $batch)->get() as $found) {
                        $norm = ScalarNormalizer::toNullableString($found->getAttribute($spec->lookupColumn));

                        if ($norm !== null && ! isset($belongsToMaps[$sheetKey][$attr][$norm])) {
                            $belongsToMaps[$sheetKey][$attr][$norm] = $found;
                        }
                    }
                }
            }

            if ($childSheet->isSimpleValuesSheet()) {
                $primaryCol = $columnsByKey[$sheetKey] ?? null;
                $primarySpec = $primaryCol?->getRelationSpec();

                if ($primarySpec !== null && $primarySpec->kind === ImportRelationSpec::KIND_BELONGS_TO_MANY) {
                    $simpleAttr = (string) $childSheet->getSimpleValueAttribute();
                    $tokens = [];

                    foreach ($itemGroups as $items) {
                        foreach ($items as $childRow) {
                            $token = ScalarNormalizer::toNullableString($childRow[$simpleAttr] ?? null, allowBool: false);

                            if ($token !== null && $token !== '') {
                                $tokens[$token] = $token;
                            }
                        }
                    }

                    $simpleRelMaps[$sheetKey] = [];

                    if ($tokens !== []) {
                        /** @var class-string<Model> $modelClass */
                        $modelClass = $primarySpec->modelClass;
                        $targetProto = new $modelClass;
                        $qualifiedLookup = $targetProto->qualifyColumn($primarySpec->lookupColumn);

                        foreach (array_chunk(array_values($tokens), self::WHERE_IN_CHUNK_SIZE) as $batch) {
                            $query = $modelClass::query();
                            $this->applyScope($query, $primarySpec->scope, $request);

                            foreach ($query->whereIn($qualifiedLookup, $batch)->get() as $found) {
                                $norm = ScalarNormalizer::toNullableString($found->getAttribute($primarySpec->lookupColumn));

                                if ($norm !== null && ! isset($simpleRelMaps[$sheetKey][$norm])) {
                                    $simpleRelMaps[$sheetKey][$norm] = $found->getKey();
                                }
                            }
                        }
                    }
                }
            }
        }

        return [
            'belongs_to_maps' => $belongsToMaps,
            'belongs_to_fks' => $belongsToFks,
            'simple_rel_maps' => $simpleRelMaps,
        ];
    }

    /**
     * Synchronize all companion child-sheet payloads for a single saved parent model inside the active transaction.
     *
     * @param  array<string, list<array<string, mixed>>>  $childSheetsPayload
     * @param  array<string, mixed>  $rootScopeAttributes
     * @param  array<string, mixed>  $chunkContext
     */
    public function syncAllForParent(
        Model $parent,
        ImportConfig $importConfig,
        array $childSheetsPayload,
        bool $wasUpdated,
        array $rootScopeAttributes,
        Request $request,
        array &$chunkContext = [],
    ): void {
        if ($childSheetsPayload === []) {
            return;
        }

        $childSheetsByKey = [];

        foreach ($importConfig->resolveChildSheets($request) as $cs) {
            $childSheetsByKey[$cs->getKey()] = $cs;
        }

        $columnsByKey = [];

        foreach ($importConfig->getColumns() as $col) {
            $columnsByKey[$col->getKey()] = $col;
        }

        foreach ($childSheetsPayload as $sheetKey => $childRows) {
            $childSheet = $childSheetsByKey[$sheetKey] ?? null;

            if (! $childSheet instanceof XlsxChildSheet || ! is_array($childRows)) {
                continue;
            }

            $this->syncForParent(
                parent: $parent,
                childSheet: $childSheet,
                childRows: array_values($childRows),
                wasUpdated: $wasUpdated,
                rootScopeAttributes: $rootScopeAttributes,
                request: $request,
                primaryImportColumn: $columnsByKey[$sheetKey] ?? null,
                chunkContext: $chunkContext,
            );
        }
    }

    /**
     * Execute replace/append/upsert synchronization for a single XlsxChildSheet relation on a parent model.
     *
     * @param  list<array<string, mixed>>  $childRows
     * @param  array<string, mixed>  $rootScopeAttributes
     * @param  array<string, mixed>  $chunkContext
     */
    public function syncForParent(
        Model $parent,
        XlsxChildSheet $childSheet,
        array $childRows,
        bool $wasUpdated,
        array $rootScopeAttributes,
        Request $request,
        ?ImportColumn $primaryImportColumn = null,
        array &$chunkContext = [],
    ): void {
        $relation = $childSheet->getRelation();
        $rel = $this->resolveValidatedRelation($parent, $relation, [
            HasMany::class,
            MorphMany::class,
            BelongsToMany::class,
        ]);

        if ($rel instanceof BelongsToMany) {
            $this->syncBelongsToManyChildSheet(
                rel: $rel,
                childSheet: $childSheet,
                childRows: $childRows,
                primaryImportColumn: $primaryImportColumn,
                request: $request,
                chunkContext: $chunkContext,
            );

            $parent->unsetRelation($relation);

            return;
        }

        /** @var HasMany<Model, Model>|MorphMany<Model, Model> $rel */
        $childPrototype = $rel->getRelated();
        $childTableColumns = SchemaColumnCache::getNullableColumns(
            $childPrototype->getConnection(),
            $childPrototype->getTable(),
        );

        $inheritedRootScope = [];

        if ($childTableColumns !== []) {
            foreach ($rootScopeAttributes as $k => $v) {
                if (isset($childTableColumns[strtolower((string) $k)])) {
                    $inheritedRootScope[(string) $k] = $v;
                }
            }
        }

        $childFillScope = $childSheet->resolveFillScope($request, $parent);
        $childCreateDefaults = $childSheet->resolveCreateDefaults($request, $parent);

        $sheetKey = $childSheet->getKey();
        $resolvedChildRows = [];
        $belongsToFkByAttr = [];

        foreach ($childRows as $childRow) {
            $attrs = $childRow;

            foreach ($childSheet->getColumns() as $childCol) {
                $spec = $childCol->getBelongsToSpec();

                if ($spec === null) {
                    continue;
                }

                $attr = $childCol->getAttribute();
                $fk = $chunkContext['belongs_to_fks'][$sheetKey][$attr]
                    ?? $childCol->resolveBelongsToForeignKey($childPrototype)
                    ?? $attr;
                $belongsToFkByAttr[$attr] = $fk;

                $rawVal = $attrs[$attr] ?? null;

                if ($attr !== $fk) {
                    unset($attrs[$attr]);
                }

                if ($rawVal === null || $rawVal === '') {
                    $attrs[$fk] = null;

                    continue;
                }

                $related = $this->resolveOrCreateChildBelongsTo(
                    childSheetKey: $sheetKey,
                    childCol: $childCol,
                    spec: $spec,
                    rawValue: $rawVal,
                    childRowAttributes: $childRow,
                    request: $request,
                    chunkContext: $chunkContext,
                );

                $attrs[$fk] = $related->getKey();
            }

            $resolvedChildRows[] = $attrs;
        }

        $protectedParentFk = $rel->getForeignKeyName();
        $protectedMorphType = $rel instanceof MorphMany ? $rel->getMorphType() : null;
        $syncMode = $childSheet->getSyncMode();

        if ($syncMode === 'replace') {
            if ($wasUpdated) {
                $rel->delete();
            }

            foreach ($resolvedChildRows as $attrs) {
                $createAttrs = array_merge($childCreateDefaults, $attrs, $inheritedRootScope, $childFillScope);
                $this->createRelatedChild($rel, $createAttrs, $protectedParentFk, $protectedMorphType);
            }

            $parent->unsetRelation($relation);

            return;
        }

        if ($syncMode === 'append') {
            foreach ($resolvedChildRows as $attrs) {
                $createAttrs = array_merge($childCreateDefaults, $attrs, $inheritedRootScope, $childFillScope);
                $this->createRelatedChild($rel, $createAttrs, $protectedParentFk, $protectedMorphType);
            }

            $parent->unsetRelation($relation);

            return;
        }

        // Upsert mode: match existing children in memory against mapped upsertBy keys.
        $rawUpsertBy = $childSheet->getUpsertBy();

        if ($rawUpsertBy === []) {
            foreach ($resolvedChildRows as $attrs) {
                $createAttrs = array_merge($childCreateDefaults, $attrs, $inheritedRootScope, $childFillScope);
                $this->createRelatedChild($rel, $createAttrs, $protectedParentFk, $protectedMorphType);
            }

            $parent->unsetRelation($relation);

            return;
        }

        $upsertCols = array_map(
            static fn (string $col): string => $belongsToFkByAttr[$col] ?? $col,
            $rawUpsertBy,
        );

        $existingChildren = $rel->get();
        /** @var array<string, Model> $existingByTuple */
        $existingByTuple = [];

        foreach ($existingChildren as $existingChild) {
            $tuple = $this->buildChildUpsertTuple($existingChild, $upsertCols);

            if ($tuple !== null && ! isset($existingByTuple[$tuple])) {
                $existingByTuple[$tuple] = $existingChild;
            }
        }

        $retainedKeys = [];

        foreach ($resolvedChildRows as $attrs) {
            $updateAttrs = array_merge($attrs, $inheritedRootScope, $childFillScope);
            $tuple = $this->buildArrayUpsertTuple($updateAttrs, $upsertCols);

            if ($tuple !== null && isset($existingByTuple[$tuple])) {
                $existingModel = $existingByTuple[$tuple];
                unset($updateAttrs[$protectedParentFk]);

                if ($protectedMorphType !== null) {
                    unset($updateAttrs[$protectedMorphType]);
                }

                $existingModel->forceFill($updateAttrs)->save();
                $retainedKeys[] = $existingModel->getKey();

                continue;
            }

            $createAttrs = array_merge($childCreateDefaults, $attrs, $inheritedRootScope, $childFillScope);
            $newChild = $this->createRelatedChild($rel, $createAttrs, $protectedParentFk, $protectedMorphType);

            if ($tuple !== null) {
                $existingByTuple[$tuple] = $newChild;
            }

            $retainedKeys[] = $newChild->getKey();
        }

        if ($childSheet->shouldPruneMissing() && $existingChildren->isNotEmpty()) {
            $pruneQuery = $parent->{$relation}();

            if ($retainedKeys !== []) {
                $pruneQuery->whereNotIn(
                    $childPrototype->qualifyColumn($childPrototype->getKeyName()),
                    array_values(array_unique($retainedKeys, SORT_REGULAR)),
                );
            }

            $pruneQuery->delete();
        }

        $parent->unsetRelation($relation);
    }

    /**
     * Persist external-parent child payloads (parents in scoped DB absent from Sheet 1) inside a transaction.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, array<string, array<string, list<array<string, mixed>>>>>  $externalParents
     */
    public function persistExternalParents(
        AbstractTable $table,
        ImportConfig $importConfig,
        array $externalParents,
        Request $request,
    ): void {
        if ($externalParents === []) {
            return;
        }

        $scopeAttributes = $importConfig->resolveFillScope($request);

        foreach ($externalParents as $parentKeyCol => $parentsByToken) {
            if (! is_array($parentsByToken) || $parentsByToken === []) {
                continue;
            }

            $baseQuery = $table->query();
            $qualifiedCol = $baseQuery->getModel()->qualifyColumn((string) $parentKeyCol);
            $resolvedModels = [];

            foreach (array_chunk(array_keys($parentsByToken), self::WHERE_IN_CHUNK_SIZE) as $batch) {
                foreach ((clone $baseQuery)->whereIn($qualifiedCol, $batch)->get() as $model) {
                    $norm = ScalarNormalizer::toNullableString($model->getAttribute((string) $parentKeyCol));

                    if ($norm !== null && ! isset($resolvedModels[$norm])) {
                        $resolvedModels[$norm] = $model;
                    }
                }
            }

            foreach ($parentsByToken as $token => $childSheetsPayload) {
                $parent = $resolvedModels[(string) $token] ?? null;

                if (! $parent instanceof Model) {
                    throw ValidationException::withMessages([
                        (string) $parentKeyCol => ["Unknown parent key '{$token}'."],
                    ]);
                }

                $dummyRows = [['_child_sheets' => $childSheetsPayload]];
                $chunkContext = $this->prefetchChunkLookups($importConfig, $dummyRows, $request, $parent);

                $this->syncAllForParent(
                    parent: $parent,
                    importConfig: $importConfig,
                    childSheetsPayload: $childSheetsPayload,
                    wasUpdated: true,
                    rootScopeAttributes: $scopeAttributes,
                    request: $request,
                    chunkContext: $chunkContext,
                );
            }
        }
    }

    /**
     * @param  BelongsToMany<Model, Model>  $rel
     * @param  list<array<string, mixed>>  $childRows
     * @param  array<string, mixed>  $chunkContext
     */
    private function syncBelongsToManyChildSheet(
        BelongsToMany $rel,
        XlsxChildSheet $childSheet,
        array $childRows,
        ?ImportColumn $primaryImportColumn,
        Request $request,
        array &$chunkContext,
    ): void {
        $simpleAttr = $childSheet->getSimpleValueAttribute() ?? $childSheet->getColumns()[0]->getAttribute();
        $firstCol = $childSheet->getColumns()[0] ?? null;
        $childSpec = $firstCol?->getBelongsToSpec();
        $primarySpec = $primaryImportColumn?->getRelationSpec();
        $sheetKey = $childSheet->getKey();
        $ids = [];

        if ($childSpec !== null && $firstCol !== null) {
            foreach ($childRows as $childRow) {
                $val = $childRow[$simpleAttr] ?? null;

                if ($val === null || $val === '') {
                    continue;
                }

                $related = $this->resolveOrCreateChildBelongsTo(
                    childSheetKey: $sheetKey,
                    childCol: $firstCol,
                    spec: $childSpec,
                    rawValue: $val,
                    childRowAttributes: $childRow,
                    request: $request,
                    chunkContext: $chunkContext,
                );
                $ids[] = $related->getKey();
            }
        } elseif ($primarySpec !== null && $primarySpec->kind === ImportRelationSpec::KIND_BELONGS_TO_MANY) {
            /** @var class-string<Model> $modelClass */
            $modelClass = $primarySpec->modelClass;
            $targetProto = new $modelClass;

            foreach ($childRows as $childRow) {
                $token = ScalarNormalizer::toNullableString($childRow[$simpleAttr] ?? null, allowBool: false);

                if ($token === null || $token === '') {
                    continue;
                }

                if (isset($chunkContext['simple_rel_maps'][$sheetKey][$token])) {
                    $ids[] = $chunkContext['simple_rel_maps'][$sheetKey][$token];

                    continue;
                }

                $query = $modelClass::query();
                $this->applyScope($query, $primarySpec->scope, $request);
                $found = $query->where($targetProto->qualifyColumn($primarySpec->lookupColumn), $token)->first();

                if ($found instanceof Model) {
                    $chunkContext['simple_rel_maps'][$sheetKey][$token] = $found->getKey();
                    $ids[] = $found->getKey();

                    continue;
                }

                if ($primarySpec->createIfMissing) {
                    $sheetDefaults = $childSheet->resolveCreateDefaults($request, $rel->getParent());
                    $specDefaults = $this->relationResolver->resolveCreateDefaults(
                        $primarySpec->createDefaults,
                        $token,
                        $childRow,
                        $request,
                    );
                    $defaults = array_merge($sheetDefaults, $specDefaults);
                    /** @var Model $created */
                    $created = new $modelClass;
                    $created->forceFill(array_merge($defaults, [$primarySpec->lookupColumn => $token]))->save();
                    $chunkContext['simple_rel_maps'][$sheetKey][$token] = $created->getKey();
                    $ids[] = $created->getKey();

                    continue;
                }

                throw ValidationException::withMessages([
                    $sheetKey => ["Unknown {$childSheet->getLabel()}: {$token}."],
                ]);
            }
        }

        $ids = array_values(array_unique($ids, SORT_REGULAR));

        if ($childSheet->getSyncMode() === 'append') {
            $rel->syncWithoutDetaching($ids);
        } else {
            $rel->sync($ids);
        }
    }

    /**
     * @param  HasMany<Model, Model>|MorphMany<Model, Model>  $rel
     * @param  array<string, mixed>  $createAttrs
     */
    private function createRelatedChild(
        HasMany|MorphMany $rel,
        array $createAttrs,
        string $protectedParentFk,
        ?string $protectedMorphType,
    ): Model {
        unset($createAttrs[$protectedParentFk]);

        if ($protectedMorphType !== null) {
            unset($createAttrs[$protectedMorphType]);
        }

        $child = $rel->make();
        $child->forceFill($createAttrs);
        $rel->save($child);

        return $child;
    }

    /**
     * @param  array<string, mixed>  $childRowAttributes
     * @param  array<string, mixed>  $chunkContext
     */
    private function resolveOrCreateChildBelongsTo(
        string $childSheetKey,
        XlsxChildColumn $childCol,
        ImportRelationSpec $spec,
        mixed $rawValue,
        array $childRowAttributes,
        Request $request,
        array &$chunkContext,
    ): Model {
        $attr = $childCol->getAttribute();
        $token = ScalarNormalizer::toNullableString($rawValue, allowBool: false);

        if ($token !== null && isset($chunkContext['belongs_to_maps'][$childSheetKey][$attr][$token])) {
            return $chunkContext['belongs_to_maps'][$childSheetKey][$attr][$token];
        }

        /** @var class-string<Model> $modelClass */
        $modelClass = $spec->modelClass;
        $targetProto = new $modelClass;
        $query = $modelClass::query();
        $this->applyScope($query, $spec->scope, $request);

        $found = $query->where($targetProto->qualifyColumn($spec->lookupColumn), $rawValue)->first();

        if ($found instanceof Model) {
            if ($token !== null) {
                $chunkContext['belongs_to_maps'][$childSheetKey][$attr][$token] = $found;
            }

            return $found;
        }

        if ($spec->createIfMissing) {
            $defaults = $this->relationResolver->resolveCreateDefaults(
                $spec->createDefaults,
                $rawValue,
                $childRowAttributes,
                $request,
            );
            /** @var Model $created */
            $created = new $modelClass;
            $created->forceFill(array_merge($defaults, [$spec->lookupColumn => $rawValue]))->save();

            if ($token !== null) {
                $chunkContext['belongs_to_maps'][$childSheetKey][$attr][$token] = $created;
            }

            return $created;
        }

        $display = is_scalar($rawValue) ? (string) $rawValue : '';

        throw ValidationException::withMessages([
            $attr => ["No matching {$childCol->getLabel()} found for '{$display}'."],
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $rawRows
     * @param  list<array<string, mixed>>  $mappedRows
     * @param  array<string, string>  $mapping
     * @return array<string, list<int>>
     */
    private function buildPrimaryParentIndex(
        array $rawRows,
        array $mappedRows,
        array $mapping,
        string $parentKeyCol,
    ): array {
        $index = [];
        $mappedHeader = $mapping[$parentKeyCol] ?? null;

        foreach ($rawRows as $idx => $rawRow) {
            $val = $mappedRows[$idx][$parentKeyCol] ?? null;

            if (($val === null || $val === '') && $mappedHeader !== null && $mappedHeader !== '' && array_key_exists($mappedHeader, $rawRow)) {
                $val = $rawRow[$mappedHeader];
            }

            if (($val === null || $val === '') && array_key_exists($parentKeyCol, $rawRow)) {
                $val = $rawRow[$parentKeyCol];
            }

            $token = ScalarNormalizer::toNullableString($val, allowBool: false);

            if ($token !== null && trim($token) !== '') {
                $index[trim($token)][] = $idx;
            }
        }

        return $index;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<string>  $optionHeaders
     * @param  AbstractTable<mixed>|null  $table
     * @return array<string, true>|null
     */
    private function resolveAllowedMatrixOptions(
        XlsxMatrixConfig $matrixConfig,
        ImportConfig $importConfig,
        ?ImportColumn $importCol,
        ?AbstractTable $table,
        Request $request,
        array $optionHeaders,
    ): ?array {
        $colKey = $matrixConfig->columnKey;

        foreach ($importConfig->resolveLookupSheets($request) as $sheet) {
            if ($sheet->columnKey === $colKey) {
                return $this->extractLookupOptionSet($sheet);
            }
        }

        if ($importCol !== null && $importCol->hasLookupOptions()) {
            $options = $importCol->resolveLookupOptions($request);

            if (is_array($options)) {
                if ($options === []) {
                    return [];
                }

                $sheet = XlsxLookupSheet::make($colKey, 'Ref_MatrixTmp', $options);

                return $this->extractLookupOptionSet($sheet);
            }
        }

        if ($importCol !== null && $importCol->hasRelationSpec()) {
            $spec = $importCol->getRelationSpec();

            if ($spec !== null && in_array($spec->kind, [ImportRelationSpec::KIND_BELONGS_TO, ImportRelationSpec::KIND_BELONGS_TO_MANY], true)) {
                if ($spec->createIfMissing) {
                    return null;
                }

                if ($optionHeaders === []) {
                    return [];
                }

                /** @var class-string<Model> $modelClass */
                $modelClass = $spec->modelClass;
                $proto = new $modelClass;
                $qualLookup = $proto->qualifyColumn($spec->lookupColumn);
                $allowed = [];

                foreach (array_chunk($optionHeaders, self::WHERE_IN_CHUNK_SIZE) as $batch) {
                    $query = $modelClass::query();
                    $this->applyScope($query, $spec->scope, $request);

                    foreach ($query->whereIn($qualLookup, $batch)->pluck($qualLookup) as $foundVal) {
                        $norm = ScalarNormalizer::toNullableString($foundVal);

                        if ($norm !== null) {
                            $allowed[$norm] = true;
                        }
                    }
                }

                return $allowed;
            }
        }

        if ($table instanceof AbstractTable) {
            $exportConfig = $table->export();

            if ($exportConfig instanceof ExportConfig) {
                foreach ($exportConfig->resolveLookupSheets($request) as $expLookup) {
                    if ($expLookup->columnKey === $colKey) {
                        return $this->extractLookupOptionSet($expLookup);
                    }
                }
            }

            $builder = TableBuilder::resolve($table, $table->resolveConfig(), $request);
            $lookups = XlsxLookupSheet::resolveForColumns(
                columns: $builder->columns(),
                explicitSheets: [],
                request: $request,
                includeAutoLookups: true,
                allowedColumnKeys: [$colKey],
            );

            if (isset($lookups[0])) {
                return $this->extractLookupOptionSet($lookups[0]);
            }
        }

        return null;
    }

    /**
     * @return array<string, true>
     */
    private function extractLookupOptionSet(XlsxLookupSheet $sheet): array
    {
        $allowed = [];

        foreach ($sheet->rows as $row) {
            $norm = ScalarNormalizer::toNullableString($row[0] ?? null);

            if ($norm !== null && $norm !== '') {
                $allowed[$norm] = true;
            }
        }

        return $allowed;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  list<string>  $tokens
     * @return array<string, true>
     */
    private function fetchScopedDbParentTokens(AbstractTable $table, string $parentKeyCol, array $tokens): array
    {
        $baseQuery = $table->query();
        $qualifiedCol = $baseQuery->getModel()->qualifyColumn($parentKeyCol);
        $found = [];

        foreach (array_chunk($tokens, self::WHERE_IN_CHUNK_SIZE) as $batch) {
            foreach ((clone $baseQuery)->whereIn($qualifiedCol, $batch)->pluck($qualifiedCol) as $val) {
                $norm = ScalarNormalizer::toNullableString($val);

                if ($norm !== null) {
                    $found[trim($norm)] = true;
                }
            }
        }

        return $found;
    }

    /**
     * @param  list<array{input: array<string, mixed>}>  $transformedRows
     * @return array{cols: array<string, array<string, true>>, simple_rel: array<string, true>}
     */
    private function prefetchChildValidationLookups(
        XlsxChildSheet $childSheet,
        ?ImportColumn $primaryImportCol,
        array $transformedRows,
        Request $request,
    ): array {
        $cols = [];

        foreach ($childSheet->getColumns() as $childCol) {
            $spec = $childCol->getBelongsToSpec();

            if ($spec === null || $spec->createIfMissing) {
                continue;
            }

            $attr = $childCol->getAttribute();
            $tokens = [];

            foreach ($transformedRows as $entry) {
                $token = ScalarNormalizer::toNullableString($entry['input'][$attr] ?? null, allowBool: false);

                if ($token !== null && $token !== '') {
                    $tokens[$token] = $token;
                }
            }

            $cols[$attr] = [];

            if ($tokens === []) {
                continue;
            }

            /** @var class-string<Model> $modelClass */
            $modelClass = $spec->modelClass;
            $proto = new $modelClass;
            $qualLookup = $proto->qualifyColumn($spec->lookupColumn);

            foreach (array_chunk(array_values($tokens), self::WHERE_IN_CHUNK_SIZE) as $batch) {
                $query = $modelClass::query();
                $this->applyScope($query, $spec->scope, $request);

                foreach ($query->whereIn($qualLookup, $batch)->pluck($qualLookup) as $foundVal) {
                    $norm = ScalarNormalizer::toNullableString($foundVal);

                    if ($norm !== null) {
                        $cols[$attr][$norm] = true;
                    }
                }
            }
        }

        $simpleRel = [];

        if ($childSheet->isSimpleValuesSheet() && $primaryImportCol !== null) {
            $primarySpec = $primaryImportCol->getRelationSpec();

            if ($primarySpec !== null && $primarySpec->kind === ImportRelationSpec::KIND_BELONGS_TO_MANY && ! $primarySpec->createIfMissing) {
                $simpleAttr = (string) $childSheet->getSimpleValueAttribute();
                $tokens = [];

                foreach ($transformedRows as $entry) {
                    $token = ScalarNormalizer::toNullableString($entry['input'][$simpleAttr] ?? null, allowBool: false);

                    if ($token !== null && $token !== '') {
                        $tokens[$token] = $token;
                    }
                }

                if ($tokens !== []) {
                    /** @var class-string<Model> $modelClass */
                    $modelClass = $primarySpec->modelClass;
                    $proto = new $modelClass;
                    $qualLookup = $proto->qualifyColumn($primarySpec->lookupColumn);

                    foreach (array_chunk(array_values($tokens), self::WHERE_IN_CHUNK_SIZE) as $batch) {
                        $query = $modelClass::query();
                        $this->applyScope($query, $primarySpec->scope, $request);

                        foreach ($query->whereIn($qualLookup, $batch)->pluck($qualLookup) as $foundVal) {
                            $norm = ScalarNormalizer::toNullableString($foundVal);

                            if ($norm !== null) {
                                $simpleRel[$norm] = true;
                            }
                        }
                    }
                }
            }
        }

        return [
            'cols' => $cols,
            'simple_rel' => $simpleRel,
        ];
    }

    /**
     * @param  list<string>  $headers
     */
    private function matchParentHeader(array $headers, string $parentKeyCol, ?ImportColumn $parentCol): ?string
    {
        $candidates = [$parentKeyCol];

        if ($parentCol !== null) {
            $candidates[] = $parentCol->getLabel();
            $candidates = array_merge($candidates, $parentCol->getAliases());
        } else {
            $candidates[] = Str::headline($parentKeyCol);
        }

        return $this->findMatchingHeader($headers, $candidates);
    }

    /**
     * @param  list<string>  $headers
     */
    private function matchChildParentHeader(
        array $headers,
        string $parentKeyCol,
        ?ImportColumn $parentCol,
        XlsxChildSheet $childSheet,
    ): ?string {
        $candidates = [$parentKeyCol];

        if ($childSheet->getParentKeyHeader() !== null) {
            $candidates[] = $childSheet->getParentKeyHeader();
        }

        if ($parentCol !== null) {
            $candidates[] = $parentCol->getLabel();
            $candidates = array_merge($candidates, $parentCol->getAliases());
        } else {
            $candidates[] = Str::headline($parentKeyCol);
        }

        return $this->findMatchingHeader($headers, $candidates);
    }

    /**
     * @param  list<string>  $headers
     */
    private function matchChildColumnHeader(array $headers, XlsxChildColumn $childCol): ?string
    {
        $candidates = array_merge(
            [$childCol->getAttribute(), $childCol->getLabel()],
            $childCol->getAliases(),
        );

        return $this->findMatchingHeader($headers, $candidates);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<string>  $candidates
     */
    private function findMatchingHeader(array $headers, array $candidates): ?string
    {
        $normalizedHeaders = [];

        foreach ($headers as $header) {
            if ($header !== '') {
                $normalizedHeaders[$this->normalizeHeader($header)] = $header;
            }
        }

        foreach ($candidates as $candidate) {
            $norm = $this->normalizeHeader($candidate);

            if ($norm !== '' && isset($normalizedHeaders[$norm])) {
                return $normalizedHeaders[$norm];
            }
        }

        return null;
    }

    private function normalizeHeader(string $name): string
    {
        return strtolower((string) preg_replace('/[\s_-]+/', '', trim($name)));
    }

    /**
     * @param  array<string, mixed>  $rawRow
     */
    private function invokeChildTransformer(Closure $transformer, mixed $value, array $rawRow, Request $request): mixed
    {
        $params = (new ReflectionFunction($transformer))->getParameters();

        if (count($params) <= 1) {
            return $transformer($value);
        }

        if (count($params) === 2) {
            return $transformer($value, $rawRow);
        }

        return $transformer($value, $rawRow, $request);
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyScope(Builder $query, ?Closure $scope, Request $request): void
    {
        if ($scope === null) {
            return;
        }

        $signature = $this->scopeSignatureCache[$scope] ??= $this->detectScopeSignature($scope);

        if ($signature === 0) {
            $scope($query);
        } else {
            $scope($query, $request);
        }
    }

    private function detectScopeSignature(Closure $scope): int
    {
        $params = (new ReflectionFunction($scope))->getParameters();

        if (count($params) <= 1) {
            return 0;
        }

        $secondType = $params[1]->getType();

        if ($secondType instanceof ReflectionNamedType && ! is_a($secondType->getName(), Request::class, true)) {
            return 0;
        }

        if ($secondType === null && ! in_array($params[1]->getName(), ['request', 'req'], true)) {
            return 0;
        }

        return 1;
    }

    /**
     * @param  list<class-string<Relation<Model, Model, mixed>>>  $allowedTypes
     * @return Relation<Model, Model, mixed>
     */
    private function resolveValidatedRelation(Model $model, string $relation, array $allowedTypes): Relation
    {
        $class = $model::class;
        $safe = $this->safeRelationCache["{$class}|{$relation}"] ??= Column::isSafeRelationMethod($model, $relation);

        if (! $safe) {
            throw new InvalidArgumentException("Relation method [{$relation}] is not a safe Eloquent relation on {$class}.");
        }

        $rel = $model->{$relation}();

        foreach ($allowedTypes as $type) {
            if ($rel instanceof $type) {
                return $rel;
            }
        }

        throw new InvalidArgumentException("Relation [{$relation}] on {$class} does not return an expected relation type.");
    }

    /**
     * @param  list<string>  $columns
     */
    private function buildChildUpsertTuple(Model $model, array $columns): ?string
    {
        $parts = [];

        foreach ($columns as $col) {
            $val = $model->getAttribute($col);

            if ($val instanceof BackedEnum) {
                $val = $val->value;
            } elseif ($val instanceof UnitEnum) {
                $val = $val->name;
            }

            $norm = ScalarNormalizer::toNullableString($val);

            if ($norm === null || $norm === '') {
                return null;
            }

            $parts[] = $norm;
        }

        return json_encode($parts, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $columns
     */
    private function buildArrayUpsertTuple(array $attributes, array $columns): ?string
    {
        $parts = [];

        foreach ($columns as $col) {
            if (! array_key_exists($col, $attributes)) {
                return null;
            }

            $val = $attributes[$col];

            if ($val instanceof BackedEnum) {
                $val = $val->value;
            } elseif ($val instanceof UnitEnum) {
                $val = $val->name;
            }

            $norm = ScalarNormalizer::toNullableString($val);

            if ($norm === null || $norm === '') {
                return null;
            }

            $parts[] = $norm;
        }

        return json_encode($parts, JSON_THROW_ON_ERROR);
    }
}
