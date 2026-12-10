<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotVerificationResult;

/**
 * Built-in zero-dependency HTML print certificate exporter used when pdf_fallback is configured as 'html_print'.
 */
final class FrozenSnapshotHtmlPrintExporter
{
    /**
     * @param  list<string>  $headers
     * @param  iterable<list<scalar|null>>  $rows
     */
    public function render(
        FrozenSnapshotRecord $record,
        FrozenSnapshotVerificationResult $integrity,
        array $headers,
        iterable $rows,
        Request $request,
    ): Response {
        $esc = static fn (mixed $v): string => htmlspecialchars(
            $v === null ? '' : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8',
        );

        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>'
            .$esc($record->periodLabel).' — Frozen Snapshot</title>'
            .'<style>body{font-family:system-ui,sans-serif;margin:24px;color:#111827;}'
            .'table{width:100%;border-collapse:collapse;margin-top:16px;font-size:12px;}'
            .'th,td{border:1px solid #d1d5db;padding:6px 8px;text-align:left;}'
            .'th{background:#f3f4f6;}.cert{border:1px solid #10b981;background:#ecfdf5;padding:12px;border-radius:6px;margin-bottom:16px;font-size:12px;}'
            .'</style></head><body>';

        $html .= '<div class="cert">'
            .'<strong>FROZEN SNAPSHOT VERIFICATION CERTIFICATE</strong><br>'
            .'Snapshot ID: '.$esc($record->id).' | Period: '.$esc($record->periodLabel)
            .' | Frozen At (UTC): '.$esc($record->frozenAt->utc()->toIso8601ZuluString())
            .' | Integrity: '.$esc(strtoupper($integrity->status->value))
            .' | Content SHA-256: '.$esc($record->contentHash)
            .' | Signing Key: '.$esc($record->signingKeyId)
            .' | Rows: '.$esc($record->rowCount)
            .'</div>';

        $html .= '<table><thead><tr>';

        foreach ($headers as $header) {
            $html .= '<th>'.$esc($header).'</th>';
        }

        $html .= '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $html .= '<tr>';

            foreach ($row as $cell) {
                $html .= '<td>'.$esc($cell).'</td>';
            }

            $html .= '</tr>';
        }

        $html .= '</tbody></table></body></html>';

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }
}
