<?php

declare(strict_types=1);

namespace Tabula\Exports\Pdf\Renderers;

use InvalidArgumentException;
use RuntimeException;
use Tabula\Contracts\PdfRenderer;
use Tabula\Exceptions\MissingExportDependencyException;
use Tabula\Exports\Pdf\PdfDocument;
use Tabula\Exports\Pdf\PdfHtmlTemplateBuilder;

/**
 * Optional Dompdf HTML-to-PDF renderer with hardened security options (no remote fetches, PHP, or JS).
 */
final class DompdfRenderer implements PdfRenderer
{
    public function __construct(
        private readonly ?PdfHtmlTemplateBuilder $htmlBuilder = null,
        private readonly ?string $chroot = null,
    ) {}

    public function name(): string
    {
        return 'dompdf';
    }

    public function renderToFile(string $localPath, PdfDocument $document): void
    {
        $pdf = $this->renderToString($document);
        $directory = dirname($localPath);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create PDF export directory [{$directory}].");
        }

        $written = file_put_contents($localPath, $pdf);

        if ($written === false) {
            throw new RuntimeException("Unable to write PDF output to [{$localPath}].");
        }
    }

    public function renderToString(PdfDocument $document): string
    {
        $dompdfClass = 'Dompdf\\Dompdf';
        $optionsClass = 'Dompdf\\Options';

        if (! class_exists($dompdfClass) || ! class_exists($optionsClass)) {
            throw MissingExportDependencyException::forPdfRenderer('dompdf', 'dompdf/dompdf');
        }

        $html = ($this->htmlBuilder ?? new PdfHtmlTemplateBuilder)->build($document);
        $restrictedChroot = $this->resolveChroot();

        $options = new $optionsClass;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('isJavascriptEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isFontSubsettingEnabled', true);
        $options->set('chroot', $restrictedChroot);
        $options->set('tempDir', sys_get_temp_dir());

        $dompdf = new $dompdfClass($options);
        $dompdf->setPaper($document->brand->getPaper(), $document->effectiveOrientation());
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        $output = $dompdf->output();
        if (! is_string($output) || ! str_starts_with($output, '%PDF-')) {
            throw new RuntimeException('Dompdf renderer returned an invalid PDF payload.');
        }

        return $output;
    }

    private function resolveChroot(): string
    {
        if ($this->chroot !== null && $this->chroot !== '') {
            $real = realpath($this->chroot);
            if ($real === false || ! is_dir($real)) {
                throw new InvalidArgumentException(sprintf(
                    'Configured Dompdf chroot directory [%s] does not exist or is not a directory.',
                    $this->chroot,
                ));
            }

            return $real;
        }

        $temp = realpath(sys_get_temp_dir());

        return $temp !== false && is_dir($temp) ? $temp : sys_get_temp_dir();
    }
}
