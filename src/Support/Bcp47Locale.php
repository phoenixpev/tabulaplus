<?php

declare(strict_types=1);

namespace Tabula\Support;

/**
 * Stateless RFC 5646 BCP-47 locale validator/normalizer, RFC 4647 allowlist matcher,
 * script- and config-aware RTL detector, and BiDi override/control-byte sanitizer.
 */
final class Bcp47Locale
{
    public const string BCP47_PATTERN = '/^[a-zA-Z]{2,3}(?:-[a-zA-Z]{4})?(?:-(?:[a-zA-Z]{2}|\d{3}))?(?:-(?:[a-zA-Z0-9]{5,8}|\d[a-zA-Z0-9]{3}))*$/D';

    /** @var list<string> */
    private const array DEFAULT_RTL_LANGUAGES = [
        'ar', 'he', 'iw', 'fa', 'ur', 'ps', 'yi', 'ji', 'dv', 'ug', 'ckb', 'syr', 'nqo',
    ];

    /** @var list<string> */
    private const array RTL_SCRIPTS = [
        'Arab', 'Hebr', 'Syrc', 'Thaa', 'Nkoo', 'Adlm',
    ];

    public static function normalize(?string $locale): ?string
    {
        if ($locale === null) {
            return null;
        }

        // Preserve newlines so /D rejects newline-smuggling inputs rather than trimming them away.
        $clean = trim(str_replace('_', '-', self::stripUnsafeBidiAndControl($locale)), " \t");

        if ($clean === '' || strlen($clean) > 35 || preg_match(self::BCP47_PATTERN, $clean) !== 1) {
            return null;
        }

        $parts = explode('-', $clean);
        $canonical = [];

        foreach ($parts as $index => $part) {
            if ($index === 0) {
                $canonical[] = strtolower($part);
            } elseif (strlen($part) === 4 && ctype_alpha($part)) {
                $canonical[] = ucfirst(strtolower($part));
            } elseif (strlen($part) === 2 && ctype_alpha($part)) {
                $canonical[] = strtoupper($part);
            } else {
                $canonical[] = strtolower($part);
            }
        }

        return implode('-', $canonical);
    }

    /**
     * @param  array<mixed>  $locales
     * @return list<string>
     */
    public static function normalizeList(array $locales): array
    {
        $normalized = [];

        foreach ($locales as $locale) {
            if (! is_scalar($locale) || is_bool($locale)) {
                continue;
            }

            $tag = self::normalize((string) $locale);

            if ($tag !== null && ! in_array($tag, $normalized, true)) {
                $normalized[] = $tag;
            }
        }

        return $normalized;
    }

    public static function primaryLanguage(string $normalizedLocale): string
    {
        return strtolower(explode('-', $normalizedLocale)[0]);
    }

    /**
     * @param  list<string>  $allowlist  Pre-normalized BCP-47 tags
     */
    public static function matchesAllowlist(string $normalizedLocale, array $allowlist): bool
    {
        if ($allowlist === []) {
            return true;
        }

        $lowerCandidate = strtolower($normalizedLocale);
        $primary = self::primaryLanguage($normalizedLocale);

        foreach ($allowlist as $allowed) {
            $lowerAllowed = strtolower($allowed);

            if ($lowerCandidate === $lowerAllowed) {
                return true;
            }

            // Primary-language allowlist entry (e.g. 'ar') matches regional variants (e.g. 'ar-SA').
            if (! str_contains($lowerAllowed, '-') && $primary === $lowerAllowed) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve a normalized fallback locale from a table locale and optional BCP-47 allowlist.
     *
     * @param  list<string>  $allowlist
     */
    public static function resolveAllowedFallback(string $locale, array $allowlist): string
    {
        $normalized = self::normalize($locale) ?? 'en';

        if ($allowlist === [] || self::matchesAllowlist($normalized, $allowlist)) {
            return $normalized;
        }

        return array_values($allowlist)[0] ?? 'en';
    }

    /**
     * @param  list<string>|null  $configuredRtlLocales  From config('tabula.localization.rtl_locales')
     */
    public static function isRtl(string $locale, ?array $configuredRtlLocales = null): bool
    {
        $normalized = self::normalize($locale);

        if ($normalized === null) {
            return false;
        }

        $parts = explode('-', $normalized);

        // Explicit ISO 15924 script subtag takes highest precedence (e.g. ar-Latn -> LTR, ku-Arab -> RTL).
        if (isset($parts[1]) && strlen($parts[1]) === 4 && ctype_alpha($parts[1])) {
            return in_array($parts[1], self::RTL_SCRIPTS, true);
        }

        $primary = strtolower($parts[0]);
        $rtlSet = array_unique(array_merge(
            self::DEFAULT_RTL_LANGUAGES,
            array_map(
                static fn (string $l): string => strtolower(explode('-', str_replace('_', '-', trim($l)))[0]),
                $configuredRtlLocales ?? self::resolveConfiguredRtlLocales(),
            ),
        ));

        return in_array($primary, $rtlSet, true);
    }

    /**
     * @param  list<string>|null  $configuredRtlLocales
     * @return 'ltr'|'rtl'
     */
    public static function direction(string $locale, ?array $configuredRtlLocales = null): string
    {
        return self::isRtl($locale, $configuredRtlLocales) ? 'rtl' : 'ltr';
    }

    /**
     * @return list<string>
     */
    public static function resolveConfiguredRtlLocales(): array
    {
        $locales = ContainerConfig::get('tabula.localization.rtl_locales', ['ar', 'he', 'fa', 'ur']);

        if (! is_array($locales)) {
            return ['ar', 'he', 'fa', 'ur'];
        }

        return array_values(array_map('strval', $locales));
    }

    /**
     * Strip ASCII control bytes (except tab/newline/CR) and Unicode BiDi override/isolate controls
     * (U+202A-U+202E, U+2066-U+2069) to prevent Trojan Source UI spoofing.
     */
    public static function stripUnsafeBidiAndControl(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value);

        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        }

        return (string) $cleaned;
    }
}
