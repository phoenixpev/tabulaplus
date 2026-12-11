<?php

declare(strict_types=1);

namespace Tabula\Http\Concerns;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\Ai\AiHistorySanitizer;
use Tabula\Ai\AiQueryProposalValidator;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Exceptions\AiTokenBudgetExceededException;
use Tabula\Exceptions\InvalidAiTriageHandoffTokenException;
use Tabula\Exceptions\TableQueryTimeoutException;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\Support\Bcp47Locale;
use Throwable;

/**
 * Shared execution wrapper, history sanitizer resolution, and HTTP error responses for AI table controllers.
 *
 * @internal
 */
trait HandlesAiControllerResponses
{
    /**
     * @return list<string>
     */
    protected static function responseLocaleRules(): array
    {
        return [
            'nullable',
            'string',
            'max:35',
            'regex:'.Bcp47Locale::BCP47_PATTERN,
        ];
    }

    /**
     * @param  Closure(): JsonResponse  $callback
     */
    protected function executeAiAction(Request $request, callable $callback, ?string $action = null): JsonResponse
    {
        if ($this->isEmbedRequest($request)) {
            return $this->aiNotFoundResponse();
        }

        try {
            return $callback();
        } catch (AiDriverUnavailableException|AiRateLimitException|AiTokenBudgetExceededException|AiProposalException|InvalidAiTriageHandoffTokenException|TableQueryTimeoutException $e) {
            return $e->render($request);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => 'validation_failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (NotFoundHttpException) {
            return $this->aiNotFoundResponse();
        } catch (AuthorizationException $e) {
            return $this->aiUnauthorizedResponse($request, $action ?? 'use the AI assistant', $e);
        }
    }

    private function resolveHistorySanitizer(): AiHistorySanitizer
    {
        if ($this->historySanitizer !== null) {
            return $this->historySanitizer;
        }

        $container = Container::getInstance();

        if ($container->bound(AiHistorySanitizer::class)) {
            return $container->make(AiHistorySanitizer::class);
        }

        return new AiHistorySanitizer($container->make(AiQueryProposalValidator::class));
    }

    private function isEmbedRequest(Request $request): bool
    {
        if ($request->attributes->get('tabula.embed') === true) {
            return true;
        }

        $routeName = $request->route()?->getName();

        return is_string($routeName) && ($routeName === 'embed' || str_ends_with($routeName, '.embed'));
    }

    private function aiNotFoundResponse(): JsonResponse
    {
        return response()->json([
            'message' => trans('tabula::tabula.errors.not_found'),
            'code' => 'not_found',
        ], 404);
    }

    protected function aiUnauthorizedResponse(
        ?Request $request = null,
        ?string $action = null,
        ?Throwable $exception = null,
    ): JsonResponse {
        return response()->json([
            'message' => UnauthorizedMessageResolver::resolve($request, $action, $exception),
            'code' => 'unauthorized',
        ], 403);
    }
}
