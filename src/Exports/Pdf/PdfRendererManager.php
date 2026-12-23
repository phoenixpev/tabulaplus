<?php

declare(strict_types=1);

namespace Tabula\Exports\Pdf;

use Illuminate\Container\Container;
use InvalidArgumentException;
use Tabula\Contracts\PdfRenderer;
use Tabula\Exports\Pdf\Renderers\DompdfRenderer;
use Tabula\Exports\Pdf\Renderers\GotenbergRenderer;
use Tabula\Exports\Pdf\Renderers\PurePhpPdfRenderer;
use Tabula\Security\Outbound\OutboundUrlGuard;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Tabula\TabulaManager;

/**
 * Resolves custom and built-in PdfRenderer instances (pure_php, dompdf, gotenberg) without per-request mutable state.
 */
final class PdfRendererManager extends AbstractDriverManager
{
    public function __construct(
        ?TabulaManager $tabula = null,
        private readonly ?OutboundUrlGuard $urlGuard = null,
    ) {
        parent::__construct($tabula);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function driver(?string $name = null, array $options = []): PdfRenderer
    {
        $pdfConfig = ContainerConfig::array('tabula.exports.drivers.pdf');
        $configuredRenderer = is_string($pdfConfig['renderer'] ?? null) ? $pdfConfig['renderer'] : 'pure_php';
        $rendererName = strtolower(trim($name ?? $configuredRenderer));

        if ($rendererName === '') {
            $rendererName = 'pure_php';
        }

        $nestedConfig = is_array($pdfConfig[$rendererName] ?? null) ? $pdfConfig[$rendererName] : [];
        $rendererConfig = array_merge($pdfConfig, $nestedConfig, $options);

        $custom = $this->resolveCustomExtension(
            $this->resolveTabulaManager()->pdfRendererExtensions(),
            $rendererName,
            PdfRenderer::class,
            'PDF renderer',
            $rendererConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($rendererName) {
            'pure_php' => new PurePhpPdfRenderer,
            'dompdf' => new DompdfRenderer(
                chroot: $this->resolveDompdfChroot($options, $nestedConfig),
            ),
            'gotenberg' => GotenbergRenderer::fromConfig(
                array_merge(
                    $nestedConfig,
                    is_array($options['gotenberg'] ?? null) ? $options['gotenberg'] : $options,
                ),
                $this->resolveUrlGuard(),
            ),
            default => throw new InvalidArgumentException("Unsupported PDF renderer [{$rendererName}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $dompdfConfig
     */
    private function resolveDompdfChroot(array $options, array $dompdfConfig): ?string
    {
        $candidate = $options['chroot'] ?? ($dompdfConfig['chroot'] ?? null);

        return is_string($candidate) && trim($candidate) !== '' ? trim($candidate) : null;
    }

    private function resolveUrlGuard(): OutboundUrlGuard
    {
        if ($this->urlGuard !== null) {
            return $this->urlGuard;
        }

        $container = Container::getInstance();

        if ($container->bound(OutboundUrlGuard::class)) {
            $guard = $container->make(OutboundUrlGuard::class);

            if ($guard instanceof OutboundUrlGuard) {
                return $guard;
            }
        }

        return new OutboundUrlGuard;
    }
}
