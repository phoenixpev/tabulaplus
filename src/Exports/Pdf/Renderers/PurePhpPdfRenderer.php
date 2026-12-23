<?php

declare(strict_types=1);

namespace Tabula\Exports\Pdf\Renderers;

use RuntimeException;
use Tabula\Contracts\PdfRenderer;
use Tabula\Exports\Pdf\PdfDocument;
use Tabula\Exports\Pdf\PdfLogoValidator;
use Throwable;

/**
 * Zero-dependency %PDF-1.4 tabular report renderer with exact xref offsets, branding, logos,
 * multi-page repeating headers, active-filter metadata, summaries, watermark, and Page X of Y.
 */
final class PurePhpPdfRenderer implements PdfRenderer
{
    /** @var array<string, array{0: float, 1: float}> Portrait dimensions in PostScript points (72 pt/in). */
    private const PAPER_SIZES = [
        'a4' => [595.28, 841.89],
        'letter' => [612.0, 792.0],
        'legal' => [612.0, 1008.0],
    ];

    private const MARGIN_LEFT = 36.0;

    private const MARGIN_RIGHT = 36.0;

    private const MARGIN_TOP = 34.0;

    private const MARGIN_BOTTOM = 42.0;

    private const CELL_PAD_X = 4.0;

    private const CELL_PAD_Y = 3.5;

    private const HEADER_FONT_SIZE = 7.5;

    private const HEADER_LINE_HEIGHT = 9.5;

    private const BODY_FONT_SIZE = 7.5;

    private const BODY_LINE_HEIGHT = 9.5;

    /** @var array<int, int> Helvetica regular character widths (1/1000 em) for ASCII 32..126. */
    private const HELVETICA_WIDTHS = [
        32 => 278, 33 => 278, 34 => 355, 35 => 556, 36 => 556, 37 => 889, 38 => 667, 39 => 191,
        40 => 333, 41 => 333, 42 => 389, 43 => 584, 44 => 278, 45 => 333, 46 => 278, 47 => 278,
        48 => 556, 49 => 556, 50 => 556, 51 => 556, 52 => 556, 53 => 556, 54 => 556, 55 => 556,
        56 => 556, 57 => 556, 58 => 278, 59 => 278, 60 => 584, 61 => 584, 62 => 584, 63 => 556,
        64 => 1015, 65 => 667, 66 => 667, 67 => 722, 68 => 722, 69 => 667, 70 => 611, 71 => 778,
        72 => 722, 73 => 278, 74 => 500, 75 => 667, 76 => 556, 77 => 833, 78 => 722, 79 => 778,
        80 => 667, 81 => 778, 82 => 722, 83 => 667, 84 => 611, 85 => 722, 86 => 667, 87 => 944,
        88 => 667, 89 => 667, 90 => 611, 91 => 278, 92 => 278, 93 => 278, 94 => 469, 95 => 556,
        96 => 333, 97 => 556, 98 => 556, 99 => 500, 100 => 556, 101 => 556, 102 => 278, 103 => 556,
        104 => 556, 105 => 222, 106 => 222, 107 => 500, 108 => 222, 109 => 833, 110 => 556, 111 => 556,
        112 => 556, 113 => 556, 114 => 333, 115 => 500, 116 => 278, 117 => 556, 118 => 500, 119 => 722,
        120 => 500, 121 => 500, 122 => 500, 123 => 334, 124 => 260, 125 => 334, 126 => 584,
    ];

    /** @var array<int, int> Helvetica-Bold character widths (1/1000 em) for ASCII 32..126. */
    private const HELVETICA_BOLD_WIDTHS = [
        32 => 278, 33 => 333, 34 => 474, 35 => 556, 36 => 556, 37 => 889, 38 => 722, 39 => 238,
        40 => 333, 41 => 333, 42 => 389, 43 => 584, 44 => 278, 45 => 333, 46 => 278, 47 => 278,
        48 => 556, 49 => 556, 50 => 556, 51 => 556, 52 => 556, 53 => 556, 54 => 556, 55 => 556,
        56 => 556, 57 => 556, 58 => 333, 59 => 333, 60 => 584, 61 => 584, 62 => 584, 63 => 611,
        64 => 975, 65 => 722, 66 => 722, 67 => 722, 68 => 722, 69 => 667, 70 => 611, 71 => 778,
        72 => 722, 73 => 278, 74 => 556, 75 => 722, 76 => 611, 77 => 833, 78 => 722, 79 => 778,
        80 => 667, 81 => 778, 82 => 722, 83 => 667, 84 => 611, 85 => 722, 86 => 667, 87 => 944,
        88 => 667, 89 => 667, 90 => 611, 91 => 333, 92 => 278, 93 => 333, 94 => 584, 95 => 556,
        96 => 333, 97 => 556, 98 => 611, 99 => 556, 100 => 611, 101 => 556, 102 => 333, 103 => 611,
        104 => 611, 105 => 278, 106 => 278, 107 => 556, 108 => 278, 109 => 889, 110 => 611, 111 => 611,
        112 => 611, 113 => 611, 114 => 389, 115 => 556, 116 => 333, 117 => 611, 118 => 556, 119 => 778,
        120 => 556, 121 => 556, 122 => 500, 123 => 389, 124 => 280, 125 => 389, 126 => 584,
    ];

    public function name(): string
    {
        return 'pure_php';
    }

    public function renderToFile(string $localPath, PdfDocument $document): void
    {
        $directory = dirname($localPath);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create PDF export directory [{$directory}].");
        }

        $pdf = $this->renderToString($document);
        $written = file_put_contents($localPath, $pdf);

        if ($written === false) {
            throw new RuntimeException("Unable to write PDF output to [{$localPath}].");
        }
    }

    public function renderToString(PdfDocument $document): string
    {
        $brand = $document->brand;
        [$pageWidth, $pageHeight] = $this->resolvePageSize($brand->getPaper(), $document->effectiveOrientation());
        $contentWidth = $pageWidth - self::MARGIN_LEFT - self::MARGIN_RIGHT;
        $minY = self::MARGIN_BOTTOM;

        $logo = $this->prepareLogoImage(
            PdfLogoValidator::validate(
                $brand->getLogoPath(),
                $brand->getAllowedLogoDirectories(),
                $brand->getMaxLogoBytes(),
            ),
        );

        $headers = array_values($document->headers);
        $columnCount = max(1, count($headers));

        /** @var list<list<string>> $rows */
        $rows = [];
        foreach ($document->rows as $row) {
            $normalized = [];
            $index = 0;

            foreach ($row as $cell) {
                $normalized[] = $this->normalizeCellValue($cell);
                $index++;
            }

            while ($index < $columnCount) {
                $normalized[] = '';
                $index++;
            }

            $rows[] = array_slice($normalized, 0, $columnCount);
        }

        $colWidths = $this->computeColumnWidths($headers, $rows, $contentWidth);
        $brandRgb = $brand->brandRgb();
        $accentRgb = $brand->accentRgb();
        $watermark = $document->effectiveWatermark();

        /** @var list<string> $pages */
        $pages = [];
        $currentStream = '';
        $y = $pageHeight - self::MARGIN_TOP;

        $startPage = function (bool $isFirst) use (
            &$currentStream,
            &$y,
            $pageWidth,
            $pageHeight,
            $contentWidth,
            $document,
            $brandRgb,
            $accentRgb,
            $logo,
            $watermark,
        ): void {
            $currentStream = '';
            $y = $pageHeight - self::MARGIN_TOP;

            if ($watermark !== null) {
                $currentStream .= $this->drawWatermark($watermark, $pageWidth, $pageHeight);
            }

            if ($isFirst) {
                $y = $this->drawFirstPageHeader($currentStream, $document, $contentWidth, $y, $brandRgb, $accentRgb, $logo);
                $y = $this->drawMetadataBlock($currentStream, $document, $contentWidth, $y, $accentRgb);
            } else {
                $y = $this->drawContinuationHeader($currentStream, $document, $contentWidth, $y, $brandRgb, $accentRgb);
            }

            $currentStream .= "0.000 0.000 0.000 rg\n";
        };

        $drawTableHeader = function () use (&$currentStream, &$y, $headers, $colWidths, $contentWidth, $brandRgb): void {
            $wrappedHeaders = [];
            $maxLines = 1;

            foreach ($headers as $i => $header) {
                $usable = max(8.0, $colWidths[$i] - (self::CELL_PAD_X * 2));
                $lines = $this->wrapText($header, $usable, self::HEADER_FONT_SIZE, bold: true);
                $wrappedHeaders[] = $lines;
                $maxLines = max($maxLines, count($lines));
            }

            $rowHeight = ($maxLines * self::HEADER_LINE_HEIGHT) + (self::CELL_PAD_Y * 2);
            $topY = $y;
            $bottomY = $y - $rowHeight;

            $currentStream .= $this->fillColor($brandRgb);
            $currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", self::MARGIN_LEFT, $bottomY, $contentWidth, $rowHeight);

            $currentStream .= "1.000 1.000 1.000 rg\n";
            $x = self::MARGIN_LEFT;

            foreach ($wrappedHeaders as $i => $lines) {
                $baselineY = $topY - self::CELL_PAD_Y - self::HEADER_FONT_SIZE;

                foreach ($lines as $line) {
                    $currentStream .= $this->drawTextLine('F2', self::HEADER_FONT_SIZE, $x + self::CELL_PAD_X, $baselineY, $line);
                    $baselineY -= self::HEADER_LINE_HEIGHT;
                }

                $x += $colWidths[$i];
            }

            $y = $bottomY;
        };

        $flushPage = function () use (&$pages, &$currentStream): void {
            $pages[] = $currentStream;
            $currentStream = '';
        };

        $startPage(true);
        $headerHeight = $this->measureHeaderHeight($headers, $colWidths);

        if ($y - $headerHeight < $minY) {
            $flushPage();
            $startPage(false);
        }

        if ($headers !== []) {
            $drawTableHeader();
        }

        if ($rows === []) {
            $emptyLines = $this->wrapText($document->effectiveEmptyMessage(), max(40.0, $contentWidth - 16.0), self::BODY_FONT_SIZE, bold: false);
            $emptyHeight = max(24.0, (count($emptyLines) * self::BODY_LINE_HEIGHT) + 12.0);

            if ($y - $emptyHeight < $minY) {
                $flushPage();
                $startPage(false);
                if ($brand->repeatsHeaders() && $headers !== []) {
                    $drawTableHeader();
                }
            }

            $bottomY = $y - $emptyHeight;
            $currentStream .= "0.973 0.980 0.988 rg\n";
            $currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", self::MARGIN_LEFT, $bottomY, $contentWidth, $emptyHeight);
            $currentStream .= "0.886 0.910 0.941 RG 0.5 w\n";
            $currentStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", self::MARGIN_LEFT, $bottomY, self::MARGIN_LEFT + $contentWidth, $bottomY);
            $currentStream .= "0.392 0.455 0.545 rg\n";

            $textY = $y - 10.0 - self::BODY_FONT_SIZE + 2.0;
            foreach ($emptyLines as $line) {
                $lineWidth = $this->measureTextWidth($line, self::BODY_FONT_SIZE, bold: false);
                $lineX = self::MARGIN_LEFT + max(4.0, ($contentWidth - $lineWidth) / 2.0);
                $currentStream .= $this->drawTextLine('F3', self::BODY_FONT_SIZE, $lineX, $textY, $line);
                $textY -= self::BODY_LINE_HEIGHT;
            }

            $y = $bottomY;
        } else {
            $maxBodyHeight = max(40.0, $pageHeight - self::MARGIN_TOP - self::MARGIN_BOTTOM - $headerHeight - 30.0);
            $maxLinesPerRow = max(1, (int) floor(($maxBodyHeight - (self::CELL_PAD_Y * 2)) / self::BODY_LINE_HEIGHT));

            foreach ($rows as $rowIndex => $row) {
                $wrappedCells = [];
                $maxLines = 1;

                foreach ($row as $i => $cellText) {
                    $usable = max(8.0, $colWidths[$i] - (self::CELL_PAD_X * 2));
                    $lines = $this->wrapText($cellText, $usable, self::BODY_FONT_SIZE, bold: false);
                    if (count($lines) > $maxLinesPerRow) {
                        $lines = array_slice($lines, 0, $maxLinesPerRow);
                    }
                    $wrappedCells[] = $lines;
                    $maxLines = max($maxLines, count($lines));
                }

                $rowHeight = ($maxLines * self::BODY_LINE_HEIGHT) + (self::CELL_PAD_Y * 2);

                if ($y - $rowHeight < $minY) {
                    $flushPage();
                    $startPage(false);
                    if ($brand->repeatsHeaders() && $headers !== []) {
                        $drawTableHeader();
                    }
                }

                $topY = $y;
                $bottomY = $y - $rowHeight;

                if ($rowIndex % 2 === 1) {
                    $currentStream .= "0.973 0.980 0.988 rg\n";
                    $currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", self::MARGIN_LEFT, $bottomY, $contentWidth, $rowHeight);
                }

                $currentStream .= "0.886 0.910 0.941 RG 0.4 w\n";
                $currentStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", self::MARGIN_LEFT, $bottomY, self::MARGIN_LEFT + $contentWidth, $bottomY);

                $currentStream .= "0.059 0.090 0.165 rg\n";
                $x = self::MARGIN_LEFT;

                foreach ($wrappedCells as $i => $lines) {
                    $baselineY = $topY - self::CELL_PAD_Y - self::BODY_FONT_SIZE;

                    foreach ($lines as $line) {
                        $currentStream .= $this->drawTextLine('F1', self::BODY_FONT_SIZE, $x + self::CELL_PAD_X, $baselineY, $line);
                        $baselineY -= self::BODY_LINE_HEIGHT;
                    }

                    $x += $colWidths[$i];
                }

                $y = $bottomY;
            }
        }

        if ($brand->includesSummaries() && $document->summaries !== []) {
            $summaryPairs = [];
            foreach ($document->summaries as $summary) {
                $summaryPairs[] = sprintf('%s: %s', $summary['label'], $summary['value']);
            }
            $summaryText = implode('   |   ', $summaryPairs);
            $summaryLines = $this->wrapText($summaryText, max(40.0, $contentWidth - 16.0), 8.0, bold: true);
            $summaryHeight = (count($summaryLines) * 11.0) + 12.0;

            if ($y - 10.0 - $summaryHeight < $minY) {
                $flushPage();
                $startPage(false);
            }

            $topY = $y - 10.0;
            $bottomY = $topY - $summaryHeight;

            $currentStream .= "0.945 0.961 0.976 rg\n";
            $currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", self::MARGIN_LEFT, $bottomY, $contentWidth, $summaryHeight);
            $currentStream .= $this->strokeColor($brandRgb)."1.2 w\n";
            $currentStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", self::MARGIN_LEFT, $topY, self::MARGIN_LEFT + $contentWidth, $topY);
            $currentStream .= "0.059 0.090 0.165 rg\n";

            $textY = $topY - 6.0 - 8.0;
            foreach ($summaryLines as $line) {
                $currentStream .= $this->drawTextLine('F2', 8.0, self::MARGIN_LEFT + 8.0, $textY, $line);
                $textY -= 11.0;
            }
        }

        $flushPage();

        // Append footer text and exact Page X of Y now that total page count is known.
        $totalPages = count($pages);
        $footerLabel = $brand->getFooterText() ?? $brand->getBrandName() ?? '';
        $showPageNumbers = $brand->showsPageNumbers();

        foreach ($pages as $index => $stream) {
            $pageNum = $index + 1;
            $footerLineY = self::MARGIN_BOTTOM - 14.0;
            $footerTextY = self::MARGIN_BOTTOM - 26.0;

            $footerStream = "0.820 0.851 0.890 RG 0.5 w\n";
            $footerStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", self::MARGIN_LEFT, $footerLineY, self::MARGIN_LEFT + $contentWidth, $footerLineY);
            $footerStream .= "0.392 0.455 0.545 rg\n";

            if ($footerLabel !== '') {
                $footerLines = $this->wrapText($footerLabel, max(60.0, $contentWidth - 90.0), 7.5, bold: false);
                $footerStream .= $this->drawTextLine('F1', 7.5, self::MARGIN_LEFT, $footerTextY, $footerLines[0]);
            }

            if ($showPageNumbers) {
                $pageLabel = sprintf('Page %d of %d', $pageNum, $totalPages);
                $labelWidth = $this->measureTextWidth($pageLabel, 7.5, bold: false);
                $footerStream .= $this->drawTextLine('F1', 7.5, self::MARGIN_LEFT + $contentWidth - $labelWidth, $footerTextY, $pageLabel);
            }

            $pages[$index] = $stream.$footerStream;
        }

        return $this->assemblePdf($pages, $pageWidth, $pageHeight, $document->effectiveTitle(), $logo);
    }

    /**
     * @return array{0: float, 1: float}
     */
    private function resolvePageSize(string $paper, string $orientation): array
    {
        [$w, $h] = self::PAPER_SIZES[$paper] ?? self::PAPER_SIZES['a4'];

        return $orientation === 'landscape' ? [$h, $w] : [$w, $h];
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $brandRgb
     * @param  array{0: float, 1: float, 2: float}  $accentRgb
     * @param  array<string, mixed>|null  $logo
     */
    private function drawFirstPageHeader(
        string &$stream,
        PdfDocument $document,
        float $contentWidth,
        float $y,
        array $brandRgb,
        array $accentRgb,
        ?array $logo,
    ): float {
        $brand = $document->brand;

        // Top accent bar.
        $stream .= $this->fillColor($accentRgb);
        $stream .= sprintf("%.2F %.2F %.2F 4.00 re f\n", self::MARGIN_LEFT, $y - 4.0, $contentWidth);
        $y -= 12.0;

        $headerTopY = $y;
        $textX = self::MARGIN_LEFT;
        $logoHeightUsed = 0.0;

        if ($logo !== null) {
            $maxH = 28.0;
            $maxW = 96.0;
            $scale = min($maxW / (float) $logo['width'], $maxH / (float) $logo['height']);
            $drawW = (float) $logo['width'] * $scale;
            $drawH = (float) $logo['height'] * $scale;
            $logoY = $headerTopY - $drawH;

            $stream .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /Im1 Do Q\n", $drawW, $drawH, self::MARGIN_LEFT, $logoY);
            $textX += $drawW + 10.0;
            $logoHeightUsed = $drawH;
        }

        $rightColumnWidth = ($document->generatedAt !== null && $document->generatedAt !== '') ? 130.0 : 0.0;
        $titleAreaWidth = max(80.0, (self::MARGIN_LEFT + $contentWidth - $rightColumnWidth) - $textX);

        $cursorY = $headerTopY;

        $brandName = $brand->getBrandName();
        if ($brandName !== null) {
            $stream .= $this->fillColor($accentRgb);
            $eyebrow = $this->wrapText(strtoupper($brandName), $titleAreaWidth, 7.0, bold: true);
            $stream .= $this->drawTextLine('F2', 7.0, $textX, $cursorY - 7.0, $eyebrow[0]);
            $cursorY -= 11.0;
        }

        $stream .= $this->fillColor($brandRgb);
        $titleLines = $this->wrapText($document->effectiveTitle(), $titleAreaWidth, 14.0, bold: true);
        foreach ($titleLines as $line) {
            $stream .= $this->drawTextLine('F2', 14.0, $textX, $cursorY - 13.0, $line);
            $cursorY -= 16.5;
        }

        $subtitle = $document->effectiveSubtitle();
        if ($subtitle !== null) {
            $stream .= "0.278 0.333 0.412 rg\n";
            $subLines = $this->wrapText($subtitle, $titleAreaWidth, 8.5, bold: false);
            foreach ($subLines as $line) {
                $stream .= $this->drawTextLine('F3', 8.5, $textX, $cursorY - 7.5, $line);
                $cursorY -= 11.0;
            }
        }

        if ($rightColumnWidth > 0.0 && $document->generatedAt !== null) {
            $stream .= "0.392 0.455 0.545 rg\n";
            $genText = 'Generated '.$document->generatedAt;
            $genWidth = $this->measureTextWidth($genText, 7.5, bold: false);
            $stream .= $this->drawTextLine('F1', 7.5, self::MARGIN_LEFT + $contentWidth - $genWidth, $headerTopY - 8.0, $genText);
        }

        $y = min($cursorY, $headerTopY - $logoHeightUsed) - 6.0;
        $stream .= $this->strokeColor($brandRgb)."1.2 w\n";
        $stream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", self::MARGIN_LEFT, $y, self::MARGIN_LEFT + $contentWidth, $y);

        return $y - 10.0;
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $brandRgb
     * @param  array{0: float, 1: float, 2: float}  $accentRgb
     */
    private function drawContinuationHeader(
        string &$stream,
        PdfDocument $document,
        float $contentWidth,
        float $y,
        array $brandRgb,
        array $accentRgb,
    ): float {
        $stream .= $this->fillColor($accentRgb);
        $stream .= sprintf("%.2F %.2F %.2F 2.50 re f\n", self::MARGIN_LEFT, $y - 2.5, $contentWidth);
        $y -= 13.0;

        $stream .= $this->fillColor($brandRgb);
        $titleLines = $this->wrapText($document->effectiveTitle(), $contentWidth - 80.0, 9.5, bold: true);
        $stream .= $this->drawTextLine('F2', 9.5, self::MARGIN_LEFT, $y, $titleLines[0]);

        $y -= 6.0;
        $stream .= $this->strokeColor($brandRgb)."0.6 w\n";
        $stream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", self::MARGIN_LEFT, $y, self::MARGIN_LEFT + $contentWidth, $y);

        return $y - 8.0;
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $accentRgb
     */
    private function drawMetadataBlock(
        string &$stream,
        PdfDocument $document,
        float $contentWidth,
        float $y,
        array $accentRgb,
    ): float {
        $parts = [];

        if ($document->brand->includesActiveFilters()) {
            foreach ($document->activeFilters as $filter) {
                $parts[] = sprintf('%s: %s', $filter['label'], $filter['value']);
            }
        }

        foreach ($document->effectiveMetadata() as $label => $value) {
            $parts[] = sprintf('%s: %s', $label, $value);
        }

        if ($parts === []) {
            return $y;
        }

        $text = implode('   |   ', $parts);
        $lines = $this->wrapText($text, max(40.0, $contentWidth - 16.0), 7.5, bold: false);
        $boxHeight = (count($lines) * 9.5) + 10.0;
        $bottomY = $y - $boxHeight;

        $stream .= "0.973 0.980 0.988 rg\n";
        $stream .= sprintf("%.2F %.2F %.2F %.2F re f\n", self::MARGIN_LEFT, $bottomY, $contentWidth, $boxHeight);
        $stream .= $this->fillColor($accentRgb);
        $stream .= sprintf("%.2F %.2F 2.50 %.2F re f\n", self::MARGIN_LEFT, $bottomY, $boxHeight);
        $stream .= "0.200 0.255 0.333 rg\n";

        $textY = $y - 5.0 - 7.5;
        foreach ($lines as $line) {
            $stream .= $this->drawTextLine('F1', 7.5, self::MARGIN_LEFT + 8.0, $textY, $line);
            $textY -= 9.5;
        }

        return $bottomY - 8.0;
    }

    private function drawWatermark(string $watermark, float $pageWidth, float $pageHeight): string
    {
        $fontSize = 42.0;
        $textWidth = $this->measureTextWidth($watermark, $fontSize, bold: true);

        // Rotate ~35 degrees centered across the page.
        $angle = deg2rad(35.0);
        $cos = cos($angle);
        $sin = sin($angle);
        $halfW = $textWidth / 2.0;
        $halfH = $fontSize * 0.3;

        $tx = ($pageWidth / 2.0) - ($halfW * $cos - $halfH * $sin);
        $ty = ($pageHeight / 2.0) - ($halfW * $sin + $halfH * $cos);

        return sprintf(
            "q\n0.880 0.880 0.880 rg\nBT /F2 %.2F Tf %.5F %.5F %.5F %.5F %.2F %.2F Tm (%s) Tj ET\nQ\n",
            $fontSize,
            $cos,
            $sin,
            -$sin,
            $cos,
            $tx,
            $ty,
            $this->encodePdfText($watermark),
        );
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     * @return list<float>
     */
    private function computeColumnWidths(array $headers, array $rows, float $contentWidth): array
    {
        $count = max(1, count($headers));
        if ($count === 1) {
            return [$contentWidth];
        }

        $sampleRows = array_slice($rows, 0, 50);
        $weights = [];

        for ($i = 0; $i < $count; $i++) {
            $maxLen = max(4, mb_strlen($this->transliterateToWinAnsi($headers[$i] ?? ''), 'Windows-1252'));

            foreach ($sampleRows as $row) {
                $cellLen = strlen($this->transliterateToWinAnsi($row[$i] ?? ''));
                if ($cellLen > $maxLen) {
                    $maxLen = $cellLen;
                }
            }

            // Soft-cap extreme outlier lengths so one description column doesn't starve numeric columns.
            $weights[] = min(40.0, max(6.0, (float) $maxLen));
        }

        $totalWeight = array_sum($weights);
        $minWidth = min(38.0, $contentWidth / (float) $count);
        $widths = [];

        foreach ($weights as $weight) {
            $widths[] = max($minWidth, ($weight / $totalWeight) * $contentWidth);
        }

        // Normalize so column widths sum strictly to $contentWidth.
        $sum = array_sum($widths);
        $factor = $sum > 0.0 ? ($contentWidth / $sum) : 1.0;

        for ($i = 0; $i < $count; $i++) {
            $widths[$i] *= $factor;
        }

        return $widths;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<float>  $colWidths
     */
    private function measureHeaderHeight(array $headers, array $colWidths): float
    {
        if ($headers === []) {
            return 0.0;
        }

        $maxLines = 1;
        foreach ($headers as $i => $header) {
            $usable = max(8.0, ($colWidths[$i] ?? 40.0) - (self::CELL_PAD_X * 2));
            $lines = $this->wrapText($header, $usable, self::HEADER_FONT_SIZE, bold: true);
            $maxLines = max($maxLines, count($lines));
        }

        return ($maxLines * self::HEADER_LINE_HEIGHT) + (self::CELL_PAD_Y * 2);
    }

    /**
     * @param  list<string>  $pages
     * @param  array{width: int, height: int, color_space: string, bits: int, filter: string, data: string, decode?: string}|null  $logo
     */
    private function assemblePdf(
        array $pages,
        float $pageWidth,
        float $pageHeight,
        string $title,
        ?array $logo,
    ): string {
        $objects = [];

        // Object 1: Catalog
        // Object 2: Pages
        // Object 3-5: Standard Type1 Fonts (/F1, /F2, /F3)
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>';

        $nextObjId = 6;
        $xObjectResource = '';

        if ($logo !== null) {
            $imageObjId = $nextObjId++;
            $decodeEntry = isset($logo['decode']) ? ' '.$logo['decode'] : '';
            $imageDict = sprintf(
                '<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /%s /BitsPerComponent %d%s /Filter /%s /Length %d >>',
                $logo['width'],
                $logo['height'],
                $logo['color_space'],
                $logo['bits'],
                $decodeEntry,
                $logo['filter'],
                strlen($logo['data']),
            );
            $objects[$imageObjId] = $imageDict."\nstream\n".$logo['data']."\nendstream";
            $xObjectResource = sprintf(' /XObject << /Im1 %d 0 R >>', $imageObjId);
        }

        $pageKids = [];
        foreach ($pages as $contentStream) {
            $contentObjId = $nextObjId++;
            $pageObjId = $nextObjId++;

            $objects[$contentObjId] = sprintf(
                "<< /Length %d >>\nstream\n%sendstream",
                strlen($contentStream),
                $contentStream,
            );

            $objects[$pageObjId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >>%s >> /Contents %d 0 R >>',
                $pageWidth,
                $pageHeight,
                $xObjectResource,
                $contentObjId,
            );

            $pageKids[] = "{$pageObjId} 0 R";
        }

        $infoObjId = $nextObjId++;
        $objects[$infoObjId] = sprintf(
            '<< /Title (%s) /Producer (TabulaPlus PurePhpPdfRenderer) /CreationDate (D:%sZ) >>',
            $this->encodePdfText($title),
            gmdate('YmdHis'),
        );

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', $pageKids), count($pageKids));

        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $maxObjId = array_key_last($objects) ?? 0;
        $xrefOffset = strlen($pdf);

        $pdf .= "xref\n";
        $pdf .= sprintf("0 %d\n", $maxObjId + 1);
        $pdf .= "0000000000 65535 f \n";

        for ($id = 1; $id <= $maxObjId; $id++) {
            $offset = $offsets[$id] ?? 0;
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        $pdf .= "trailer\n";
        $pdf .= sprintf("<< /Size %d /Root 1 0 R /Info %d 0 R >>\n", $maxObjId + 1, $infoObjId);
        $pdf .= "startxref\n";
        $pdf .= "{$xrefOffset}\n";
        $pdf .= "%%EOF\n";

        return $pdf;
    }

    /**
     * @param  array{mime: 'image/png'|'image/jpeg', bytes: string, width: int, height: int, data_uri: string}|null  $validated
     * @return array{width: int, height: int, color_space: string, bits: int, filter: string, data: string, decode?: string}|null
     */
    private function prepareLogoImage(?array $validated): ?array
    {
        if ($validated === null) {
            return null;
        }

        if ($validated['mime'] === 'image/jpeg') {
            $sof = $this->parseJpegSof($validated['bytes']);
            if ($sof === null) {
                return null;
            }

            $colorSpace = match ($sof['components']) {
                1 => 'DeviceGray',
                3 => 'DeviceRGB',
                4 => 'DeviceCMYK',
                default => null,
            };

            if ($colorSpace === null) {
                return null;
            }

            $result = [
                'width' => $sof['width'],
                'height' => $sof['height'],
                'color_space' => $colorSpace,
                'bits' => $sof['bits'],
                'filter' => 'DCTDecode',
                'data' => $validated['bytes'],
            ];

            if ($colorSpace === 'DeviceCMYK') {
                $result['decode'] = '/Decode [1 0 1 0 1 0 1 0]';
            }

            return $result;
        }

        // Convert validated PNG (<= 4MP) into raw RGB bytes compressed with FlateDecode via ext-gd.
        if (! function_exists('imagecreatefromstring') || ! function_exists('gzcompress')) {
            return null;
        }

        $source = @imagecreatefromstring($validated['bytes']);
        if ($source === false) {
            return null;
        }

        $isTrueColor = function_exists('imageistruecolor') ? imageistruecolor($source) : true;
        if (! $isTrueColor && function_exists('imagepalettetotruecolor') && imagepalettetotruecolor($source)) {
            $isTrueColor = true;
        }

        if (! $isTrueColor && ! function_exists('imagecolorsforindex')) {
            unset($source);

            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $rgbData = '';

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgba = imagecolorat($source, $x, $y);
                if ($isTrueColor) {
                    $alpha7 = ($rgba >> 24) & 0x7F; // 0 = opaque, 127 = transparent
                    $r = ($rgba >> 16) & 0xFF;
                    $g = ($rgba >> 8) & 0xFF;
                    $b = $rgba & 0xFF;
                } else {
                    $color = imagecolorsforindex($source, $rgba);
                    $alpha7 = $color['alpha'] & 0x7F; // 0 = opaque, 127 = transparent
                    $r = $color['red'] & 0xFF;
                    $g = $color['green'] & 0xFF;
                    $b = $color['blue'] & 0xFF;
                }

                if ($alpha7 > 0) {
                    $alpha = $alpha7 / 127.0;
                    $r = (int) round(($r * (1.0 - $alpha)) + (255.0 * $alpha));
                    $g = (int) round(($g * (1.0 - $alpha)) + (255.0 * $alpha));
                    $b = (int) round(($b * (1.0 - $alpha)) + (255.0 * $alpha));
                }

                $rgbData .= chr($r).chr($g).chr($b);
            }
        }

        unset($source);

        $compressed = gzcompress($rgbData, 6);
        if (! is_string($compressed)) {
            return null;
        }

        return [
            'width' => $width,
            'height' => $height,
            'color_space' => 'DeviceRGB',
            'bits' => 8,
            'filter' => 'FlateDecode',
            'data' => $compressed,
        ];
    }

    /**
     * @return array{width: int, height: int, bits: int, components: int}|null
     */
    private function parseJpegSof(string $bytes): ?array
    {
        $length = strlen($bytes);
        $offset = 2;

        while ($offset < $length - 1) {
            if (ord($bytes[$offset]) !== 0xFF) {
                $offset++;

                continue;
            }

            while ($offset < $length && ord($bytes[$offset]) === 0xFF) {
                $offset++;
            }

            if ($offset >= $length) {
                return null;
            }

            $marker = ord($bytes[$offset]);
            $offset++;

            if ($marker === 0xD9 || $marker === 0xDA) {
                return null;
            }

            if ($marker === 0xD8 || $marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                continue;
            }

            if ($offset + 2 > $length) {
                return null;
            }

            $segmentLength = (ord($bytes[$offset]) << 8) | ord($bytes[$offset + 1]);
            if ($segmentLength < 2 || $offset + $segmentLength > $length) {
                return null;
            }

            if (in_array($marker, [0xC0, 0xC1, 0xC2, 0xC3, 0xC9, 0xCA, 0xCB], true) && $segmentLength >= 8) {
                $bits = ord($bytes[$offset + 2]);
                $height = (ord($bytes[$offset + 3]) << 8) | ord($bytes[$offset + 4]);
                $width = (ord($bytes[$offset + 5]) << 8) | ord($bytes[$offset + 6]);
                $components = ord($bytes[$offset + 7]);

                if ($width < 1 || $height < 1 || $bits !== 8) {
                    return null;
                }

                return [
                    'width' => $width,
                    'height' => $height,
                    'bits' => $bits,
                    'components' => $components,
                ];
            }

            $offset += $segmentLength;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function wrapText(string $text, float $maxWidth, float $fontSize, bool $bold): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        $paragraphs = explode("\n", $normalized);
        $lines = [];

        foreach ($paragraphs as $paragraph) {
            $clean = trim($this->transliterateToWinAnsi($paragraph));

            if ($clean === '') {
                if (count($paragraphs) > 1) {
                    $lines[] = '';
                }

                continue;
            }

            $words = preg_split('/\s+/', $clean) ?: [$clean];
            $current = '';

            foreach ($words as $word) {
                $candidate = $current === '' ? $word : $current.' '.$word;

                if ($this->measureWinAnsiWidth($candidate, $fontSize, $bold) <= $maxWidth) {
                    $current = $candidate;

                    continue;
                }

                if ($current !== '') {
                    $lines[] = $current;
                    $current = '';
                }

                if ($this->measureWinAnsiWidth($word, $fontSize, $bold) <= $maxWidth) {
                    $current = $word;

                    continue;
                }

                // Hard-break single unbroken token exceeding column width.
                $chunk = '';
                $wordLen = strlen($word);
                for ($i = 0; $i < $wordLen; $i++) {
                    $char = $word[$i];
                    if ($chunk !== '' && $this->measureWinAnsiWidth($chunk.$char, $fontSize, $bold) > $maxWidth) {
                        $lines[] = $chunk;
                        $chunk = $char;
                    } else {
                        $chunk .= $char;
                    }
                }
                $current = $chunk;
            }

            if ($current !== '') {
                $lines[] = $current;
            }
        }

        return $lines !== [] ? $lines : [''];
    }

    private function measureTextWidth(string $utf8Text, float $fontSize, bool $bold): float
    {
        return $this->measureWinAnsiWidth($this->transliterateToWinAnsi($utf8Text), $fontSize, $bold);
    }

    private function measureWinAnsiWidth(string $winAnsi, float $fontSize, bool $bold): float
    {
        $table = $bold ? self::HELVETICA_BOLD_WIDTHS : self::HELVETICA_WIDTHS;
        $fallback = $bold ? 611 : 556;
        $total = 0;
        $len = strlen($winAnsi);

        for ($i = 0; $i < $len; $i++) {
            $byte = ord($winAnsi[$i]);
            $total += $table[$byte] ?? $fallback;
        }

        return ($total / 1000.0) * $fontSize;
    }

    private function drawTextLine(string $fontKey, float $fontSize, float $x, float $y, string $winAnsiLine): string
    {
        return sprintf(
            "BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
            $fontKey,
            $fontSize,
            $x,
            $y,
            $this->escapePdfLiteral($winAnsiLine),
        );
    }

    private function encodePdfText(string $utf8Text): string
    {
        return $this->escapePdfLiteral($this->transliterateToWinAnsi($utf8Text));
    }

    private function escapePdfLiteral(string $winAnsi): string
    {
        return str_replace(
            ['\\', '(', ')', "\r", "\n"],
            ['\\\\', '\\(', '\\)', '\\r', '\\n'],
            $winAnsi,
        );
    }

    private function transliterateToWinAnsi(string $text): string
    {
        $sanitized = str_replace("\t", '  ', $text);
        $sanitized = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $sanitized) ?? '';

        if ($sanitized === '') {
            return '';
        }

        // Preserve common symbols cleanly before iconv transliteration.
        $replacements = [
            "\u{2022}" => '*',
            "\u{2026}" => '...',
            "\u{2018}" => "'",
            "\u{2019}" => "'",
            "\u{201C}" => '"',
            "\u{201D}" => '"',
            "\u{2013}" => '-',
            "\u{2014}" => '--',
            "\u{2264}" => '<=',
            "\u{2265}" => '>=',
            "\u{2260}" => '!=',
            "\u{2192}" => '->',
            "\u{2190}" => '<-',
            "\u{00A0}" => ' ',
        ];
        $mapped = strtr($sanitized, $replacements);

        // Replace astral-plane symbols (e.g. emojis) safely before iconv so output stays clean.
        $mapped = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $mapped) ?? $mapped;

        if (function_exists('iconv')) {
            try {
                $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $mapped);
                if (is_string($converted)) {
                    return preg_replace('/[\x00-\x1F\x7F]/', '', $converted) ?? '';
                }
            } catch (Throwable) {
                // Fall through to ASCII-safe fallback.
            }
        }

        if (function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($mapped, 'Windows-1252', 'UTF-8');
            if (is_string($converted)) {
                return preg_replace('/[\x00-\x1F\x7F]/', '', $converted) ?? '';
            }
        }

        return preg_replace('/[^\x20-\x7E]/', '?', $mapped) ?? '';
    }

    private function normalizeCellValue(mixed $value): string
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

    /**
     * @param  array{0: float, 1: float, 2: float}  $rgb
     */
    private function fillColor(array $rgb): string
    {
        return sprintf("%.3F %.3F %.3F rg\n", $rgb[0], $rgb[1], $rgb[2]);
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $rgb
     */
    private function strokeColor(array $rgb): string
    {
        return sprintf("%.3F %.3F %.3F RG\n", $rgb[0], $rgb[1], $rgb[2]);
    }
}
