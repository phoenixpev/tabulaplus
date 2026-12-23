<?php

declare(strict_types=1);

namespace Tabula\Fx;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;
use Tabula\Contracts\FxRateProvider;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Enums\FxRateMode;
use Tabula\Support\ContainerConfig;

/**
 * Declarative per-table configuration for opt-in multi-currency FX normalization.
 */
class FxConfig
{
    use Macroable;

    protected ?string $reportingCurrency = null;

    /** @var list<string> */
    protected array $allowedCurrencies = [];

    protected bool $allowNative = true;

    protected FxRateMode $rateMode = FxRateMode::Spot;

    protected FxFallbackBehavior $fallbackBehavior = FxFallbackBehavior::OmitUnconvertible;

    protected bool $allowUserToggle = true;

    protected bool|Closure $authorize = true;

    protected ?string $fxColumn = null;

    protected ?string $dateColumn = null;

    protected string|FxRateProvider|null $provider = null;

    protected bool $allowInEmbeds = false;

    protected bool $showNativeSubtitle = true;

    final protected function __construct()
    {
        $defaultCurrency = ContainerConfig::nullableString('tabula.fx.default_reporting_currency');

        if ($defaultCurrency !== null && FxRateKey::isValidCurrency($defaultCurrency)) {
            $this->reportingCurrency = FxRateKey::normalizeCurrency($defaultCurrency);
        }
    }

    public static function make(): static
    {
        return new static;
    }

    public function reportingCurrency(?string $currency): static
    {
        if ($currency === null || trim($currency) === '') {
            $this->reportingCurrency = null;

            return $this;
        }

        $this->reportingCurrency = FxRateKey::assertValidCurrency($currency);

        return $this;
    }

    /**
     * @param  list<string>  $currencies
     */
    public function allowedCurrencies(array $currencies): static
    {
        $resolved = [];
        $seen = [];

        foreach ($currencies as $currency) {
            $normalized = FxRateKey::assertValidCurrency($currency);

            if (isset($seen[$normalized])) {
                continue;
            }

            $seen[$normalized] = true;
            $resolved[] = $normalized;
        }

        $this->allowedCurrencies = $resolved;

        return $this;
    }

    public function allowNative(bool $allow = true): static
    {
        $this->allowNative = $allow;

        return $this;
    }

    public function rateMode(FxRateMode|string $mode): static
    {
        if ($mode instanceof FxRateMode) {
            $this->rateMode = $mode;

            return $this;
        }

        $parsed = FxRateMode::tryFrom(strtolower(trim($mode)));

        if ($parsed === null) {
            throw new InvalidArgumentException("Invalid FX rate mode [{$mode}].");
        }

        $this->rateMode = $parsed;

        return $this;
    }

    public function fallbackBehavior(FxFallbackBehavior|string $behavior): static
    {
        if ($behavior instanceof FxFallbackBehavior) {
            $this->fallbackBehavior = $behavior;

            return $this;
        }

        $parsed = FxFallbackBehavior::tryFrom(strtolower(trim($behavior)));

        if ($parsed === null) {
            throw new InvalidArgumentException("Invalid FX fallback behavior [{$behavior}].");
        }

        $this->fallbackBehavior = $parsed;

        return $this;
    }

    public function allowUserToggle(bool $allow = true): static
    {
        $this->allowUserToggle = $allow;

        return $this;
    }

    /**
     * @param  bool|Closure(Request): bool  $callback
     */
    public function authorize(bool|Closure $callback): static
    {
        $this->authorize = $callback;

        return $this;
    }

    public function fxColumn(?string $column): static
    {
        $trimmed = $column !== null ? trim($column) : null;
        $this->fxColumn = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function dateColumn(?string $column): static
    {
        $trimmed = $column !== null ? trim($column) : null;
        $this->dateColumn = $trimmed !== '' ? $trimmed : null;

        return $this;
    }

    public function provider(string|FxRateProvider|null $provider): static
    {
        if (is_string($provider)) {
            $trimmed = trim($provider);
            $this->provider = $trimmed !== '' ? $trimmed : null;

            return $this;
        }

        $this->provider = $provider;

        return $this;
    }

    public function allowInEmbeds(bool $allow = false): static
    {
        $this->allowInEmbeds = $allow;

        return $this;
    }

    public function showNativeSubtitle(bool $show = true): static
    {
        $this->showNativeSubtitle = $show;

        return $this;
    }

    public function isAuthorized(Request $request): bool
    {
        if ($this->authorize instanceof Closure) {
            return (bool) ($this->authorize)($request);
        }

        return $this->authorize;
    }

    public function getReportingCurrency(): ?string
    {
        return $this->reportingCurrency;
    }

    /**
     * @return list<string>
     */
    public function getAllowedCurrencies(): array
    {
        return $this->allowedCurrencies;
    }

    /**
     * Return effective uppercase ISO-4217 allowed currencies, always including reportingCurrency when set.
     *
     * @return list<string>
     */
    public function getEffectiveAllowedCurrencies(): array
    {
        $allowed = $this->allowedCurrencies;

        if ($this->reportingCurrency !== null && ! in_array($this->reportingCurrency, $allowed, true)) {
            array_unshift($allowed, $this->reportingCurrency);
        }

        return $allowed;
    }

    /**
     * Allowed query-parameter values for `currency`, including `'native'` when enabled.
     *
     * @return list<string>
     */
    public function getAllowedCurrencyValues(): array
    {
        $values = $this->getEffectiveAllowedCurrencies();

        if ($this->allowNative) {
            array_unshift($values, 'native');
        }

        return $values;
    }

    public function allowsCurrency(string $currency): bool
    {
        $trimmed = trim($currency);

        if (strtolower($trimmed) === 'native') {
            return $this->allowNative;
        }

        return in_array(FxRateKey::normalizeCurrency($trimmed), $this->getEffectiveAllowedCurrencies(), true);
    }

    public function allowsNative(): bool
    {
        return $this->allowNative;
    }

    public function getRateMode(): FxRateMode
    {
        return $this->rateMode;
    }

    public function getFallbackBehavior(): FxFallbackBehavior
    {
        return $this->fallbackBehavior;
    }

    public function allowsUserToggle(): bool
    {
        return $this->allowUserToggle;
    }

    public function getFxColumn(): ?string
    {
        return $this->fxColumn;
    }

    public function getDateColumn(): ?string
    {
        return $this->dateColumn;
    }

    public function getProvider(): string|FxRateProvider|null
    {
        return $this->provider;
    }

    public function allowsInEmbeds(): bool
    {
        return $this->allowInEmbeds;
    }

    public function showsNativeSubtitle(): bool
    {
        return $this->showNativeSubtitle;
    }

    /**
     * @return array{
     *     enabled: true,
     *     default_currency: string|null,
     *     active_currency: string,
     *     allowed_currencies: list<string>,
     *     allow_native: bool,
     *     allow_user_toggle: bool,
     *     rate_mode: string,
     *     fallback_behavior: string,
     *     show_native_subtitle: bool,
     * }
     */
    public function toSchema(Request $request, ?string $activeCurrency = null): array
    {
        $resolvedActiveCurrency = $activeCurrency !== null && trim($activeCurrency) !== ''
            ? (strtolower(trim($activeCurrency)) === 'native' ? 'native' : FxRateKey::normalizeCurrency($activeCurrency))
            : ($this->reportingCurrency ?? 'native');

        return [
            'enabled' => true,
            'default_currency' => $this->reportingCurrency,
            'active_currency' => $resolvedActiveCurrency,
            'allowed_currencies' => $this->getEffectiveAllowedCurrencies(),
            'allow_native' => $this->allowNative,
            'allow_user_toggle' => $this->allowUserToggle,
            'rate_mode' => $this->rateMode->value,
            'fallback_behavior' => $this->fallbackBehavior->value,
            'show_native_subtitle' => $this->showNativeSubtitle,
        ];
    }
}
