<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Tables\ExtensionsShowcaseTable;
use Cron\CronExpression;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Tabula\Exports\ScheduledExport;
use Tabula\TabulaManager;

/**
 * Controller handling manual cache invalidation, signed public embeds, and scheduled-export previews.
 */
final class DemoExtensionsController extends Controller
{
    public function publicEmbed(): Response
    {
        return Inertia::render('Demo/PublicEmbed', [
            'embedUrl' => ExtensionsShowcaseTable::signedEmbedUrl(),
        ]);
    }

    public function scheduledExports(TabulaManager $tabula): Response
    {
        return Inertia::render('Demo/ScheduledExports', [
            'scheduledExportsPreview' => $this->scheduledExportsPreview($tabula),
        ]);
    }

    public function flushCache(Request $request): JsonResponse|RedirectResponse
    {
        ExtensionsShowcaseTable::flushCache();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => true]);
        }

        return redirect()->route('demo.extensions.page', status: 303);
    }

    /**
     * @return list<array{
     *     key: string,
     *     table: string,
     *     cron: string,
     *     timezone: string,
     *     format: string,
     *     scope: string,
     *     filename: string|null,
     *     delivery_target: string,
     *     next_run_at: string,
     * }>
     */
    public function scheduledExportsPreview(TabulaManager $tabula): array
    {
        $items = [];

        foreach ($tabula->scheduledExports() as $schedule) {
            if (! $schedule instanceof ScheduledExport) {
                continue;
            }

            $cron = new CronExpression($schedule->getCronExpression());
            $nextRun = $cron->getNextRunDate('now', 0, false, $schedule->getTimezone());

            $items[] = [
                'key' => $schedule->getKey(),
                'table' => class_basename($schedule->getTableClass()),
                'cron' => $schedule->getCronExpression(),
                'timezone' => $schedule->getTimezone(),
                'format' => $schedule->getFormat(),
                'scope' => $schedule->getScope(),
                'filename' => $schedule->getFilename(),
                'delivery_target' => $schedule->getDeliveryTarget(),
                'next_run_at' => $nextRun->format(DateTimeInterface::ATOM),
            ];
        }

        return $items;
    }
}
