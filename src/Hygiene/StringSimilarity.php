<?php

declare(strict_types=1);

namespace Tabula\Hygiene;

use Tabula\Enums\DuplicateBlockingStrategy;
use Tabula\Enums\DuplicateNormalizer;
use Tabula\Enums\FuzzyAlgorithm;

/**
 * Pure-PHP string normalization, blocking-key extraction, and fuzzy similarity metrics (zero external packages).
 */
final class StringSimilarity
{
    public static function normalize(string $value, DuplicateNormalizer $normalizer): string
    {
        return match ($normalizer) {
            DuplicateNormalizer::Raw => $value,
            DuplicateNormalizer::LowerTrim => self::normalizeLowerTrim($value),
            DuplicateNormalizer::Alphanumeric => self::normalizeAlphanumeric($value),
            DuplicateNormalizer::EmailCanonical => self::normalizeEmailCanonical($value),
            DuplicateNormalizer::PhoneDigits => self::normalizePhoneDigits($value),
            DuplicateNormalizer::Domain => self::normalizeDomain($value),
        };
    }

    public static function blockingKey(string $normalized, DuplicateBlockingStrategy $strategy): string
    {
        if ($normalized === '') {
            return '';
        }

        return match ($strategy) {
            DuplicateBlockingStrategy::Prefix3,
            DuplicateBlockingStrategy::TrigramIndex => self::extractPrefix3($normalized),
            DuplicateBlockingStrategy::FirstToken => self::extractFirstToken($normalized),
            DuplicateBlockingStrategy::Soundex => self::extractSoundex($normalized),
            DuplicateBlockingStrategy::EmailDomain => self::extractEmailDomain($normalized),
            DuplicateBlockingStrategy::PhoneLast4 => self::extractPhoneLast4($normalized),
        };
    }

    public static function score(string $a, string $b, FuzzyAlgorithm $algorithm): float
    {
        return match ($algorithm) {
            FuzzyAlgorithm::JaroWinkler => self::jaroWinkler($a, $b),
            FuzzyAlgorithm::DiceBigram => self::diceBigram($a, $b),
            FuzzyAlgorithm::Trigram => self::trigram($a, $b),
        };
    }

    public static function jaro(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }

        return self::jaroFromChars(self::splitChars($a), self::splitChars($b));
    }

    /**
     * @param  list<string>  $charsA
     * @param  list<string>  $charsB
     */
    private static function jaroFromChars(array $charsA, array $charsB): float
    {
        $lenA = count($charsA);
        $lenB = count($charsB);

        if ($lenA === 0 || $lenB === 0) {
            return 0.0;
        }

        $matchDistance = max(0, intdiv(max($lenA, $lenB), 2) - 1);
        $matchedA = array_fill(0, $lenA, false);
        $matchedB = array_fill(0, $lenB, false);
        $matches = 0;

        for ($i = 0; $i < $lenA; $i++) {
            $start = max(0, $i - $matchDistance);
            $end = min($i + $matchDistance + 1, $lenB);

            for ($j = $start; $j < $end; $j++) {
                if ($matchedB[$j] || $charsA[$i] !== $charsB[$j]) {
                    continue;
                }

                $matchedA[$i] = true;
                $matchedB[$j] = true;
                $matches++;

                break;
            }
        }

        if ($matches === 0) {
            return 0.0;
        }

        $k = 0;
        $transpositions = 0;

        for ($i = 0; $i < $lenA; $i++) {
            if (! $matchedA[$i]) {
                continue;
            }

            while (! $matchedB[$k]) {
                $k++;
            }

            if ($charsA[$i] !== $charsB[$k]) {
                $transpositions++;
            }

            $k++;
        }

        return (($matches / $lenA) + ($matches / $lenB) + (($matches - ($transpositions / 2.0)) / $matches)) / 3.0;
    }

    public static function jaroWinkler(string $a, string $b, float $prefixScale = 0.1): float
    {
        if ($a === $b) {
            return 1.0;
        }

        $charsA = self::splitChars($a);
        $charsB = self::splitChars($b);
        $jaro = self::jaroFromChars($charsA, $charsB);

        if ($jaro <= 0.0) {
            return 0.0;
        }

        $maxPrefix = min(4, count($charsA), count($charsB));
        $prefix = 0;

        for ($i = 0; $i < $maxPrefix; $i++) {
            if ($charsA[$i] !== $charsB[$i]) {
                break;
            }

            $prefix++;
        }

        $safeScale = max(0.0, min(0.25, $prefixScale));

        return min(1.0, $jaro + ($prefix * $safeScale * (1.0 - $jaro)));
    }

    public static function diceBigram(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }

        $charsA = self::splitChars($a);
        $charsB = self::splitChars($b);
        $lenA = count($charsA);
        $lenB = count($charsB);

        if ($lenA < 2 || $lenB < 2) {
            return 0.0;
        }

        $bigramsA = [];
        $bigramsB = [];

        for ($i = 0; $i < $lenA - 1; $i++) {
            $gram = $charsA[$i].$charsA[$i + 1];
            $bigramsA[$gram] = ($bigramsA[$gram] ?? 0) + 1;
        }

        for ($i = 0; $i < $lenB - 1; $i++) {
            $gram = $charsB[$i].$charsB[$i + 1];
            $bigramsB[$gram] = ($bigramsB[$gram] ?? 0) + 1;
        }

        $intersection = 0;

        foreach ($bigramsA as $gram => $countA) {
            if (isset($bigramsB[$gram])) {
                $intersection += min($countA, $bigramsB[$gram]);
            }
        }

        $total = ($lenA - 1) + ($lenB - 1);

        return (2.0 * $intersection) / $total;
    }

    /**
     * Set-based Jaccard similarity over pg_trgm-style word-padded UTF-8 trigrams.
     */
    public static function trigram(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }

        if ($a === '' || $b === '') {
            return 0.0;
        }

        $setA = self::paddedTrigrams($a);
        $setB = self::paddedTrigrams($b);

        if ($setA === [] && $setB === []) {
            return 1.0;
        }

        if ($setA === [] || $setB === []) {
            return 0.0;
        }

        $countA = count($setA);
        $countB = count($setB);

        if ($countA > $countB) {
            [$setA, $setB] = [$setB, $setA];
        }

        $intersection = 0;

        foreach ($setA as $gram => $_) {
            if (isset($setB[$gram])) {
                $intersection++;
            }
        }

        $union = $countA + $countB - $intersection;

        return $union > 0 ? $intersection / $union : 0.0;
    }

    private static function normalizeLowerTrim(string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($value));

        return mb_strtolower($collapsed ?? trim($value), 'UTF-8');
    }

    private static function normalizeAlphanumeric(string $value): string
    {
        $lower = mb_strtolower($value, 'UTF-8');
        $stripped = preg_replace('/[^\p{L}\p{N}]+/u', '', $lower);

        return $stripped ?? '';
    }

    private static function normalizeEmailCanonical(string $value): string
    {
        $lower = self::normalizeLowerTrim($value);
        $atPos = strrpos($lower, '@');

        if ($atPos === false || $atPos === 0 || $atPos === strlen($lower) - 1) {
            return $lower;
        }

        $local = substr($lower, 0, $atPos);
        $domain = substr($lower, $atPos + 1);

        $plusPos = strpos($local, '+');

        if ($plusPos !== false) {
            $local = substr($local, 0, $plusPos);
        }

        if ($domain === 'googlemail.com') {
            $domain = 'gmail.com';
        }

        if ($domain === 'gmail.com') {
            $local = str_replace('.', '', $local);
        }

        return $local !== '' ? "{$local}@{$domain}" : $lower;
    }

    private static function normalizePhoneDigits(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        if (strlen($digits) > 10 && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return $digits;
    }

    private static function normalizeDomain(string $value): string
    {
        $lower = self::normalizeLowerTrim($value);

        if ($lower === '') {
            return '';
        }

        if (str_contains($lower, '://')) {
            $host = parse_url($lower, PHP_URL_HOST);

            if (is_string($host) && $host !== '') {
                $lower = $host;
            }
        } elseif (str_contains($lower, '@')) {
            $atPos = strrpos($lower, '@');
            $lower = $atPos !== false ? substr($lower, $atPos + 1) : $lower;
        } else {
            $lower = (string) preg_split('/[\/?#]/', $lower, 2)[0];
        }

        $lower = rtrim(trim($lower), '.');

        if (str_starts_with($lower, 'www.')) {
            $lower = substr($lower, 4);
        }

        return $lower;
    }

    private static function extractPrefix3(string $normalized): string
    {
        $alnum = self::normalizeAlphanumeric($normalized);

        if ($alnum === '') {
            return '';
        }

        return mb_substr($alnum, 0, 3, 'UTF-8');
    }

    private static function extractFirstToken(string $normalized): string
    {
        $parts = preg_split('/\s+/u', trim($normalized), 2);
        $first = $parts[0] ?? '';

        return self::normalizeAlphanumeric($first);
    }

    private static function extractSoundex(string $normalized): string
    {
        $token = self::extractFirstToken($normalized);

        if ($token === '') {
            return '';
        }

        $ascii = false;

        if (function_exists('iconv')) {
            $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $token);
        }

        $letters = preg_replace('/[^A-Za-z]/', '', is_string($ascii) ? $ascii : $token) ?? '';

        if ($letters === '') {
            return '';
        }

        return soundex($letters);
    }

    private static function extractEmailDomain(string $normalized): string
    {
        $atPos = strrpos($normalized, '@');

        if ($atPos === false || $atPos === strlen($normalized) - 1) {
            return '';
        }

        return trim(mb_strtolower(substr($normalized, $atPos + 1), 'UTF-8'));
    }

    private static function extractPhoneLast4(string $normalized): string
    {
        $digits = self::normalizePhoneDigits($normalized);

        if (strlen($digits) < 4) {
            return '';
        }

        return substr($digits, -4);
    }

    /**
     * @return list<string>
     */
    private static function splitChars(string $value): array
    {
        if ($value === '') {
            return [];
        }

        $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);

        return is_array($chars) ? $chars : str_split($value);
    }

    /**
     * @return array<string, true>
     */
    private static function paddedTrigrams(string $value): array
    {
        $lower = mb_strtolower($value, 'UTF-8');
        $words = preg_split('/[^\p{L}\p{N}]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY);

        if (! is_array($words) || $words === []) {
            $words = [trim($lower)];
        }

        $trigrams = [];

        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }

            $chars = self::splitChars('  '.$word.' ');
            $count = count($chars);

            for ($i = 0; $i <= $count - 3; $i++) {
                $trigrams[$chars[$i].$chars[$i + 1].$chars[$i + 2]] = true;
            }
        }

        return $trigrams;
    }
}
