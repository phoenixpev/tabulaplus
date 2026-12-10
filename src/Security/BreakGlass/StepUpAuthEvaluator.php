<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\Columns\Column;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Evaluates recent step-up authentication freshness for break-glass PII reveals.
 */
final class StepUpAuthEvaluator
{
    /**
     * @param  Column<mixed>|null  $column
     * @return array{passed: bool, reauth_url: ?string}
     */
    public function evaluate(
        BreakGlassRevealConfig $config,
        Request $request,
        mixed $row = null,
        ?Column $column = null,
    ): array {
        if (! $config->requiresRecentAuth()) {
            return ['passed' => true, 'reauth_url' => null];
        }

        $reauthUrl = $this->resolveSafeReauthUrl($config);
        $resolved = $this->resolveConfirmation($config, $request, $row, $column);

        if (is_bool($resolved)) {
            return [
                'passed' => $resolved,
                'reauth_url' => $resolved ? null : $reauthUrl,
            ];
        }

        $confirmedAtTs = $this->normalizeTimestamp($resolved);

        if ($confirmedAtTs === null) {
            return ['passed' => false, 'reauth_url' => $reauthUrl];
        }

        $nowTs = CarbonImmutable::now('UTC')->getTimestamp();
        $age = $nowTs - $confirmedAtTs;
        $maxAge = $config->getStepUpMaxAgeSeconds();
        $passed = $age >= 0 && $age <= $maxAge;

        return [
            'passed' => $passed,
            'reauth_url' => $passed ? null : $reauthUrl,
        ];
    }

    /**
     * @param  Column<mixed>|null  $column
     */
    private function resolveConfirmation(
        BreakGlassRevealConfig $config,
        Request $request,
        mixed $row,
        ?Column $column,
    ): mixed {
        $columnResolver = $config->getConfirmedAtResolver();

        if ($columnResolver !== null) {
            return $columnResolver($request, $row, $column);
        }

        $configuredResolver = ContainerConfig::get('tabula.security.break_glass.step_up.confirmed_at_resolver');

        if ($configuredResolver instanceof Closure) {
            return $configuredResolver($request, $row, $column);
        }

        if (is_string($configuredResolver) && trim($configuredResolver) !== '') {
            $instance = Container::getInstance()->make(trim($configuredResolver));

            if (is_callable($instance)) {
                return $instance($request, $row, $column);
            }
        }

        if (is_callable($configuredResolver)) {
            return $configuredResolver($request, $row, $column);
        }

        if ($request->hasSession()) {
            return $request->session()->get('auth.password_confirmed_at');
        }

        return null;
    }

    private function normalizeTimestamp(mixed $value): ?int
    {
        if ($value instanceof DateTimeInterface) {
            return $value->getTimestamp();
        }

        if (is_int($value) || is_float($value)) {
            $ts = (int) $value;

            return $ts > 0 ? $ts : null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '') {
                return null;
            }

            if (ctype_digit($trimmed)) {
                $ts = (int) $trimmed;

                return $ts > 0 ? $ts : null;
            }

            try {
                return CarbonImmutable::parse($trimmed, 'UTC')->getTimestamp();
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function resolveSafeReauthUrl(BreakGlassRevealConfig $config): ?string
    {
        $raw = $config->getReauthUrl();

        if ($raw === null && Route::has('password.confirm')) {
            $raw = route('password.confirm');
        }

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, '//')) {
            return $trimmed;
        }

        $scheme = parse_url($trimmed, PHP_URL_SCHEME);

        if (is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true)) {
            return $trimmed;
        }

        return null;
    }
}
