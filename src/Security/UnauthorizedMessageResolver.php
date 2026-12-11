<?php

declare(strict_types=1);

namespace Tabula\Security;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Throwable;

final class UnauthorizedMessageResolver
{
    private const DEFAULT_UNAUTHORIZED = 'You do not have permission to perform this action.';

    private const DEFAULT_ACTION_PREFIX = 'You do not have permission to ';

    private const DEFAULT_GUEST_UNAUTHORIZED = 'Sign in required: guests do not have permission to perform this action.';

    private const DEFAULT_GUEST_ACTION_PREFIX = 'Sign in required: guests do not have permission to ';

    /**
     * Resolve a clear, contextual 403 authorization message.
     */
    public static function resolve(
        ?Request $request = null,
        ?string $action = null,
        ?Throwable $exception = null,
    ): string {
        $consumedDenial = $request !== null ? PolicyResolver::consumeLastDenialMessage($request) : null;

        $exceptionMessage = $exception !== null ? trim($exception->getMessage()) : '';
        if ($exceptionMessage !== '' && ! self::isGenericPlaceholder($exceptionMessage)) {
            return $exceptionMessage;
        }

        $policyMessage = $consumedDenial !== null ? trim($consumedDenial) : '';
        if ($policyMessage !== '' && ! self::isGenericPlaceholder($policyMessage)) {
            return $policyMessage;
        }

        $normalizedAction = $action !== null ? trim($action) : '';
        $hasAction = $normalizedAction !== '';
        $isGuest = $request?->user() === null;
        $isEnglish = self::isEnglishLocale();

        if ($isGuest) {
            if ($hasAction) {
                $translated = self::translate('tabula::tabula.errors.guest_action_unauthorized', [
                    'action' => $normalizedAction,
                ]);
                if ($translated !== null && ! self::isLaravelDefaultUnauthorized($translated)) {
                    return $translated;
                }

                if ($isEnglish) {
                    return self::DEFAULT_GUEST_ACTION_PREFIX.$normalizedAction.'.';
                }

                return self::translateNonPlaceholder('tabula::tabula.errors.guest_unauthorized')
                    ?? self::translateNonPlaceholder('tabula::tabula.errors.unauthorized')
                    ?? self::DEFAULT_GUEST_ACTION_PREFIX.$normalizedAction.'.';
            }

            $translated = self::translateNonPlaceholder('tabula::tabula.errors.guest_unauthorized');
            if ($translated !== null) {
                return $translated;
            }

            if ($isEnglish) {
                return self::DEFAULT_GUEST_UNAUTHORIZED;
            }

            return self::translateNonPlaceholder('tabula::tabula.errors.unauthorized')
                ?? self::DEFAULT_GUEST_UNAUTHORIZED;
        }

        if ($hasAction) {
            $translated = self::translate('tabula::tabula.errors.action_unauthorized', [
                'action' => $normalizedAction,
            ]);
            if ($translated !== null && ! self::isLaravelDefaultUnauthorized($translated)) {
                return $translated;
            }

            if ($isEnglish) {
                return self::DEFAULT_ACTION_PREFIX.$normalizedAction.'.';
            }

            return self::translateNonPlaceholder('tabula::tabula.errors.unauthorized')
                ?? self::DEFAULT_ACTION_PREFIX.$normalizedAction.'.';
        }

        $translated = self::translateNonPlaceholder('tabula::tabula.errors.unauthorized');

        return $translated ?? self::DEFAULT_UNAUTHORIZED;
    }

    /**
     * Build an AuthorizationException with a resolved contextual message.
     */
    public static function exception(
        ?Request $request = null,
        ?string $action = null,
        ?Throwable $exception = null,
    ): AuthorizationException {
        return new AuthorizationException(
            self::resolve($request, $action, $exception),
            previous: $exception,
        );
    }

    private static function isGenericPlaceholder(string $message): bool
    {
        $normalized = strtolower(trim($message));
        if ($normalized === '') {
            return true;
        }

        if (in_array($normalized, [
            'this action is unauthorized.',
            'this action is unauthorized',
            'unauthorized.',
            'unauthorized',
            strtolower(self::DEFAULT_UNAUTHORIZED),
            strtolower(self::DEFAULT_GUEST_UNAUTHORIZED),
        ], true)) {
            return true;
        }

        foreach (['tabula::tabula.errors.unauthorized', 'tabula::tabula.errors.guest_unauthorized'] as $key) {
            $translated = self::translate($key);
            if ($translated !== null && strtolower(trim($translated)) === $normalized) {
                return true;
            }
        }

        return false;
    }

    private static function isLaravelDefaultUnauthorized(string $message): bool
    {
        $normalized = strtolower(trim($message));

        return in_array($normalized, [
            'this action is unauthorized.',
            'this action is unauthorized',
            'unauthorized.',
            'unauthorized',
        ], true);
    }

    private static function translateNonPlaceholder(string $key): ?string
    {
        $translated = self::translate($key);
        if ($translated === null || self::isLaravelDefaultUnauthorized($translated)) {
            return null;
        }

        return $translated;
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function translate(string $key, array $replace = []): ?string
    {
        if (! function_exists('app') || ! app()->bound('translator')) {
            return null;
        }

        $translated = app('translator')->get($key, $replace);
        if (! is_string($translated)) {
            return null;
        }

        $trimmed = trim($translated);
        if ($trimmed === '' || $trimmed === $key) {
            return null;
        }

        return $trimmed;
    }

    private static function isEnglishLocale(): bool
    {
        if (! function_exists('app') || ! method_exists(app(), 'getLocale')) {
            return true;
        }

        $locale = strtolower((string) app()->getLocale());
        if ($locale === '') {
            return true;
        }

        return $locale === 'en'
            || str_starts_with($locale, 'en_')
            || str_starts_with($locale, 'en-');
    }
}
