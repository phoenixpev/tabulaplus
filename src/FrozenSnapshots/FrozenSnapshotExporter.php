<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots;

use Generator;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tabula\AbstractTable;
use Tabula\Contracts\FrozenSnapshotBlobStorage;
use Tabula\Events\FrozenSnapshotExported;
use Tabula\Exceptions\FrozenSnapshotConflictException;
use Tabula\Exceptions\FrozenSnapshotIntegrityException;
use Tabula\Exceptions\FrozenSnapshotLimitException;
use Tabula\Exports\ExportManager;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotVerificationResult;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotIntegrityStatus;
use Tabula\Security\ActorResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Tabula\TabulaManager;
use Throwable;

/**
 * Streams verified frozen snapshot datasets into CSV, XLSX, or pluggable PDF export drivers with a verification certificate header.
 */
final class FrozenSnapshotExporter
{
    public function __construct(
        private readonly FrozenSnapshotManager $manager,
        private readonly FrozenSnapshotSigner $signer,
        private readonly FrozenSnapshotReader $reader,
        private readonly ExportManager $exportManager,
        private readonly ActorResolver $actorResolver,
        private readonly ?TabulaManager $tabula = null,
    ) {}

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function export(
        AbstractTable $table,
        TableConfig $config,
        FrozenSnapshotConfig $frozenConfig,
        FrozenSnapshotRecord $record,
        Request $request,
        string $format,
    ): Response {
        if (! $record->status->isReadyForRead()) {
            throw FrozenSnapshotConflictException::notReady($record->status);
        }

        $blobs = $this->manager->blobsForConfig($frozenConfig);
        $integrity = $this->signer->verify($record, $blobs, verifyRowStream: true, request: $request);

        if ($integrity->status !== FrozenSnapshotIntegrityStatus::Verified) {
            throw FrozenSnapshotIntegrityException::fromVerification($integrity);
        }

        $normalizedFormat = strtolower(trim($format));
        $projection = $this->reader->resolveViewerProjection($table, $config, $frozenConfig, $record, $request);

        $headers = [];
        $columnKeys = [];

        foreach ($projection['columns'] as $col) {
            $columnKeys[] = (string) $col['key'];
            $headers[] = (string) ($col['label'] ?? $col['key']);
        }

        $rowGenerator = $this->buildRowGenerator($blobs, $record, $projection, $columnKeys);
        $metadataHeader = $frozenConfig->includesVerificationHeader()
            ? $this->buildVerificationCertificate($record, $integrity)
            : [];

        $filename = sprintf('%s-%s', $table->name(), $record->id);

        if ($normalizedFormat === 'pdf' && ! $this->hasPdfDriver()) {
            if (ContainerConfig::nullableString('tabula.frozen_snapshots.pdf_fallback') === 'html_print') {
                $this->dispatchExported($record, $request, 'pdf');

                return (new FrozenSnapshotHtmlPrintExporter)->render(
                    $record,
                    $integrity,
                    $headers,
                    $rowGenerator,
                    $request,
                );
            }

            throw FrozenSnapshotLimitException::unsupportedExportFormat('pdf');
        }

        $driver = $this->exportManager->driver($normalizedFormat, [
            'metadata_header' => $metadataHeader,
            'sanitize_formulas' => ContainerConfig::bool('tabula.exports.sanitize_formulas', true),
            'column_keys' => $columnKeys,
        ]);

        $this->dispatchExported($record, $request, $normalizedFormat);

        return $driver->stream($filename, $headers, $rowGenerator);
    }

    /**
     * @param  array<string, mixed>  $projection
     * @param  list<string>  $columnKeys
     * @return Generator<int, list<scalar|null>>
     */
    private function buildRowGenerator(
        FrozenSnapshotBlobStorage $blobs,
        FrozenSnapshotRecord $record,
        array $projection,
        array $columnKeys,
    ): Generator {
        foreach ($this->reader->streamBlobRows($blobs, $record) as $decodedRow) {
            $projected = $this->reader->projectRowForViewer($decodedRow, $projection);
            $cells = $projected['cells'];
            $rowOut = [];

            foreach ($columnKeys as $key) {
                $val = $cells[$key] ?? null;

                if ($val === null || is_scalar($val)) {
                    $rowOut[] = $val;
                } else {
                    $rowOut[] = json_encode($val, JSON_THROW_ON_ERROR);
                }
            }

            yield $rowOut;
        }
    }

    /**
     * @return list<list<scalar|null>>
     */
    private function buildVerificationCertificate(
        FrozenSnapshotRecord $record,
        FrozenSnapshotVerificationResult $integrity,
    ): array {
        $rows = [
            ['FROZEN SNAPSHOT VERIFICATION CERTIFICATE'],
            ['Snapshot ID', $record->id],
            ['Period Label', $record->periodLabel],
            ['Table Name', $record->tableName],
            ['Frozen At (UTC)', $record->frozenAt->utc()->toIso8601ZuluString()],
            ['Integrity Status', strtoupper($integrity->status->value)],
            ['Content Hash (SHA-256)', $record->contentHash],
            ['Signing Key ID', $record->signingKeyId],
            ['Signature Fingerprint', $record->signature !== null ? substr($record->signature, 0, 16) : null],
            ['Row Count', $record->rowCount],
        ];

        foreach ($record->signOffs as $signOff) {
            $summary = sprintf(
                '%s (%s) @ %s%s',
                $signOff->signerName,
                $signOff->signOffRole ?? 'signer',
                $signOff->signedAt->utc()->toIso8601ZuluString(),
                $signOff->attestationNote !== null ? ' — '.$signOff->attestationNote : '',
            );
            $rows[] = ['Sign-Off Attestation', $summary];
        }

        return $rows;
    }

    private function hasPdfDriver(): bool
    {
        $container = Container::getInstance();
        $tabula = $this->tabula ?? ($container->bound(TabulaManager::class) ? $container->make(TabulaManager::class) : null);

        if ($tabula !== null && isset($tabula->exportDriverExtensions()['pdf'])) {
            return true;
        }

        $configured = ContainerConfig::nullableString('tabula.exports.drivers.pdf.driver');

        return $configured !== null;
    }

    private function dispatchExported(FrozenSnapshotRecord $record, Request $request, string $format): void
    {
        if (! ContainerConfig::bool('tabula.observability.events', true)) {
            return;
        }

        $container = Container::getInstance();

        if (! $container->bound('events')) {
            return;
        }

        try {
            $container->make('events')->dispatch(new FrozenSnapshotExported(
                tableName: $record->tableName,
                snapshotId: $record->id,
                tenantScope: $record->tenantScope,
                actorId: $this->actorResolver->resolve($request),
                format: $format,
                rowCount: $record->rowCount,
            ));
        } catch (Throwable) {
        }
    }
}
