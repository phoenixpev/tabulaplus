<?php

declare(strict_types=1);

namespace Tabula\Exports\Pdf;

/**
 * Builds hardened, CSP-locked HTML5 templates for optional HTML-to-PDF renderers (Dompdf, Gotenberg).
 */
final class PdfHtmlTemplateBuilder
{
    public function build(PdfDocument $document): string
    {
        $brand = $document->brand;
        $paper = $brand->getPaper();
        $orientation = $document->effectiveOrientation();
        $brandColor = PdfBrandConfig::validateHexColor($brand->getBrandColor(), 'brand_color');
        $accentColor = PdfBrandConfig::validateHexColor($brand->getAccentColor(), 'accent_color');
        $logo = PdfLogoValidator::validate(
            $brand->getLogoPath(),
            $brand->getAllowedLogoDirectories(),
            $brand->getMaxLogoBytes(),
        );

        $title = $this->escape($document->effectiveTitle());
        $subtitle = $document->effectiveSubtitle();
        $brandName = $brand->getBrandName();
        $watermark = $document->effectiveWatermark();
        $footerText = $brand->getFooterText() ?? $brandName ?? '';
        $generatedAt = $document->generatedAt;
        $metadata = $document->effectiveMetadata();

        $repeatHeadersRule = $brand->repeatsHeaders()
            ? 'thead { display: table-header-group; }'
            : 'thead { display: table-row-group; }';

        $pageCounterCss = $brand->showsPageNumbers()
            ? 'content: "Page " counter(page) " of " counter(pages);'
            : 'content: "";';

        $footerCss = sprintf(
            'content: "%s";',
            $this->escapeCssString($footerText),
        );

        $logoHtml = $logo !== null
            ? sprintf(
                '<img src="%s" alt="" class="brand-logo" />',
                $this->escape($logo['data_uri']),
            )
            : '';

        $brandNameHtml = $brandName !== null
            ? sprintf('<div class="brand-eyebrow">%s</div>', $this->escape($brandName))
            : '';

        $subtitleHtml = $subtitle !== null
            ? sprintf('<div class="report-subtitle">%s</div>', $this->escape($subtitle))
            : '';

        $generatedHtml = $generatedAt !== null && $generatedAt !== ''
            ? sprintf('<div class="generated-at">Generated %s</div>', $this->escape($generatedAt))
            : '';

        $filtersHtml = $this->buildFiltersHtml($document, $metadata);
        $tableHtml = $this->buildTableHtml($document);
        $summariesHtml = $this->buildSummariesHtml($document);

        $watermarkHtml = $watermark !== null
            ? sprintf('<div class="watermark">%s</div>', $this->escape($watermark))
            : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:;">
<title>{$title}</title>
<style>
  @page {
    size: {$paper} {$orientation};
    margin: 14mm 12mm 16mm 12mm;
    @bottom-left {
      {$footerCss}
      font-family: Helvetica, Arial, sans-serif;
      font-size: 7.5pt;
      color: #64748b;
    }
    @bottom-right {
      {$pageCounterCss}
      font-family: Helvetica, Arial, sans-serif;
      font-size: 7.5pt;
      color: #64748b;
    }
  }
  * { box-sizing: border-box; }
  body {
    margin: 0;
    padding: 0;
    font-family: Helvetica, Arial, sans-serif;
    font-size: 8.5pt;
    line-height: 1.35;
    color: #0f172a;
    background: #ffffff;
  }
  .accent-bar {
    height: 4pt;
    background: {$accentColor};
    margin-bottom: 10pt;
  }
  .report-header {
    width: 100%;
    border-collapse: collapse;
    border-bottom: 1.5pt solid {$brandColor};
    margin-bottom: 10pt;
    padding-bottom: 8pt;
  }
  .report-header td {
    border: none;
    padding: 0 0 8pt 0;
    vertical-align: middle;
  }
  .brand-logo {
    max-height: 28pt;
    max-width: 110pt;
    display: block;
    margin-right: 10pt;
  }
  .brand-eyebrow {
    font-size: 7.5pt;
    font-weight: bold;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: {$accentColor};
    margin-bottom: 2pt;
  }
  .report-title {
    margin: 0;
    font-size: 16pt;
    font-weight: bold;
    color: {$brandColor};
    line-height: 1.2;
  }
  .report-subtitle {
    margin-top: 2pt;
    font-size: 9pt;
    color: #475569;
  }
  .generated-at {
    text-align: right;
    font-size: 7.5pt;
    color: #64748b;
    white-space: nowrap;
  }
  .meta-block {
    margin: 0 0 10pt 0;
    padding: 6pt 8pt;
    background: #f8fafc;
    border: 0.5pt solid #e2e8f0;
    border-left: 2.5pt solid {$accentColor};
    font-size: 7.5pt;
    color: #334155;
  }
  .meta-item {
    display: inline-block;
    margin-right: 10pt;
  }
  table.data-table {
    width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
  }
  {$repeatHeadersRule}
  table.data-table th {
    background: {$brandColor};
    color: #ffffff;
    font-weight: bold;
    text-align: left;
    padding: 5pt 6pt;
    font-size: 7.5pt;
    border: 0.5pt solid {$brandColor};
    word-wrap: break-word;
    overflow-wrap: break-word;
  }
  table.data-table td {
    padding: 4pt 6pt;
    border-bottom: 0.5pt solid #e2e8f0;
    vertical-align: top;
    font-size: 7.5pt;
    word-wrap: break-word;
    overflow-wrap: break-word;
  }
  table.data-table tbody tr:nth-child(even) td {
    background: #f8fafc;
  }
  table.data-table tr {
    page-break-inside: avoid;
  }
  .empty-row {
    text-align: center;
    font-style: italic;
    color: #64748b;
    padding: 14pt 8pt;
  }
  .summary-box {
    margin-top: 10pt;
    padding: 7pt 9pt;
    background: #f1f5f9;
    border-top: 1.5pt solid {$brandColor};
    page-break-inside: avoid;
    font-size: 8pt;
  }
  .summary-item {
    display: inline-block;
    margin-right: 14pt;
    color: #0f172a;
  }
  .summary-label {
    color: #475569;
    font-weight: normal;
  }
  .watermark {
    position: fixed;
    top: 42%;
    left: 10%;
    width: 80%;
    text-align: center;
    font-size: 46pt;
    font-weight: bold;
    color: #0f172a;
    opacity: 0.07;
    transform: rotate(-32deg);
    z-index: -1;
    letter-spacing: 0.08em;
  }
</style>
</head>
<body>
  {$watermarkHtml}
  <div class="accent-bar"></div>
  <table class="report-header">
    <tr>
      <td style="width: 1%;">{$logoHtml}</td>
      <td>
        {$brandNameHtml}
        <h1 class="report-title">{$title}</h1>
        {$subtitleHtml}
      </td>
      <td style="width: 22%; vertical-align: top;">{$generatedHtml}</td>
    </tr>
  </table>
  {$filtersHtml}
  {$tableHtml}
  {$summariesHtml}
</body>
</html>
HTML;
    }

    /**
     * @param  array<string, string>  $metadata
     */
    private function buildFiltersHtml(PdfDocument $document, array $metadata): string
    {
        $items = [];

        if ($document->brand->includesActiveFilters()) {
            foreach ($document->activeFilters as $filter) {
                $items[] = sprintf(
                    '<span class="meta-item"><strong>%s:</strong> %s</span>',
                    $this->escape($filter['label']),
                    $this->escape($filter['value']),
                );
            }
        }

        foreach ($metadata as $label => $value) {
            $items[] = sprintf(
                '<span class="meta-item"><strong>%s:</strong> %s</span>',
                $this->escape($label),
                $this->escape($value),
            );
        }

        if ($items === []) {
            return '';
        }

        return '<div class="meta-block">'.implode(' ', $items).'</div>';
    }

    private function buildTableHtml(PdfDocument $document): string
    {
        $headers = $document->headers;
        $columnCount = max(1, count($headers));

        $theadCells = '';
        foreach ($headers as $header) {
            $theadCells .= '<th>'.$this->escape($header).'</th>';
        }

        $tbodyRows = '';
        $rowCount = 0;

        foreach ($document->rows as $row) {
            $rowCount++;
            $cells = '';
            $index = 0;

            foreach ($row as $cell) {
                $cells .= '<td>'.$this->escape($this->formatCellValue($cell)).'</td>';
                $index++;
            }

            while ($index < $columnCount) {
                $cells .= '<td></td>';
                $index++;
            }

            $tbodyRows .= '<tr>'.$cells.'</tr>';
        }

        if ($rowCount === 0) {
            $tbodyRows = sprintf(
                '<tr><td colspan="%d" class="empty-row">%s</td></tr>',
                $columnCount,
                $this->escape($document->effectiveEmptyMessage()),
            );
        }

        return '<table class="data-table"><thead><tr>'.$theadCells.'</tr></thead><tbody>'.$tbodyRows.'</tbody></table>';
    }

    private function buildSummariesHtml(PdfDocument $document): string
    {
        if (! $document->brand->includesSummaries() || $document->summaries === []) {
            return '';
        }

        $items = [];
        foreach ($document->summaries as $summary) {
            $items[] = sprintf(
                '<span class="summary-item"><span class="summary-label">%s:</span> <strong>%s</strong></span>',
                $this->escape($summary['label']),
                $this->escape($summary['value']),
            );
        }

        return '<div class="summary-box">'.implode(' ', $items).'</div>';
    }

    private function formatCellValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function escapeCssString(string $value): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';

        return str_replace(
            ['\\', '"', '<', '>', '/'],
            ['\\\\', '\\"', '\\3c ', '\\3e ', '\\2f '],
            $clean,
        );
    }
}
