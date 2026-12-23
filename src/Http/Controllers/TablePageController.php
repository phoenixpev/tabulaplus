<?php

declare(strict_types=1);

namespace Tabula\Http\Controllers;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use ReflectionFunction;
use ReflectionNamedType;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Exceptions\FxRateUnavailableException;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Http\Concerns\InteractsWithTableRequests;
use Tabula\Routing\TableRouteDefinition;
use Tabula\Routing\TableRouteRegistry;

/**
 * Handles standalone Inertia page rendering for Route::table()->withPage(...) endpoints.
 */
final class TablePageController
{
    use InteractsWithTableRequests;

    public function __construct(
        private readonly TableRouteRegistry $registry,
    ) {}

    public function __invoke(Request $request): Response|Responsable
    {
        return $this->registry->dispatchAuthorized($request, function (AbstractTable $table, TableRouteDefinition $definition) use ($request): InertiaResponse|JsonResponse {
            if (! $definition->hasPage || $definition->inertiaComponent === null) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            $table = $this->registry->applyRoutePrefill($definition, $table, $request);

            try {
                $payload = $table->toInertiaProp($request);
            } catch (FxRateUnavailableException $e) {
                return $e->render($request);
            } catch (InvalidRowKeyException) {
                return $this->unauthorizedResponse($request, 'view this table');
            }

            $config = $table->resolveConfig();
            $propKey = $definition->inertiaPropKey
                ?? $config->getInertiaPropName()
                ?? "{$table->name()}Table";

            $extraProps = $definition->pageProps !== null
                ? $this->evaluatePageProps($definition->pageProps, $request, $table)
                : [];

            return Inertia::render($definition->inertiaComponent, [
                ...$extraProps,
                $propKey => $payload,
            ]);
        });
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, mixed>
     */
    private function evaluatePageProps(Closure $callback, Request $request, AbstractTable $table): array
    {
        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            $result = $callback();
        } else {
            $firstType = $params[0]->getType();

            if (! $firstType instanceof ReflectionNamedType || $firstType->getName() === Request::class) {
                $result = $callback($request);
            } else {
                $result = Container::getInstance()->call($callback, [
                    'request' => $request,
                    'table' => $table,
                ]);
            }
        }

        return is_array($result) ? $result : [];
    }
}
