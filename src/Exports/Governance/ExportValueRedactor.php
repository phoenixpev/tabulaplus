<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Closure;
use Illuminate\Http\Request;
use Tabula\Columns\Column;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Enums\RedactionStrategy;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Support\ContainerConfig;

/**
 * Stateless export cell redaction engine implementing Mask, PartialMask, keyed HMAC-SHA256 Hash, StaticPlaceholder, and custom Closure redactors.
 *
 * @internal
 */
final class ExportValueRedactor
{
    public static function apply(
        mixed $raw,
        string $strategy,
        mixed $row,
        Column $column,
        Request $request,
        ExportRedactionPlan $plan,
        ?ExportRedactionProfile $profile = null,
    ): mixed {
        if ($strategy === RedactionStrategy::Allow->value) {
            return $raw;
        }

        if ($strategy === RedactionStrategy::Omit->value) {
            return null;
        }

        if ($strategy === RedactionStrategy::StaticPlaceholder->value) {
            return $plan->placeholder;
        }

        if ($strategy === 'custom') {
            $closure = $profile?->getColumnRedactor($column->getKey());

            if ($closure === null) {
                $colRule = $column->getExportRedaction();
                $closure = $colRule instanceof Closure ? $colRule : null;
            }

            if ($closure === null) {
                return $plan->placeholder;
            }

            $result = $closure($raw, $row, $request);

            return is_scalar($result) || $result === null
                ? $result
                : json_encode($result, JSON_THROW_ON_ERROR);
        }

        if ($strategy === RedactionStrategy::Mask->value) {
            $component = $column->getComponent();

            if ($component instanceof MaskedTextCell) {
                return $component->serializeValue($raw, $row);
            }

            return self::maskValue($raw);
        }

        if ($strategy === RedactionStrategy::PartialMask->value) {
            return self::partialMaskValue($raw);
        }

        if ($strategy === RedactionStrategy::Hash->value) {
            return self::hashValue($raw, $plan->hashLength);
        }

        // Fail-closed: never emit raw plaintext for unknown strategies.
        return $plan->placeholder;
    }

    private static function maskValue(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $str = self::toScalarString($raw);

        if ($str === '') {
            return null;
        }

        $len = mb_strlen($str, 'UTF-8');

        if ($len <= 4) {
            return str_repeat('•', $len);
        }

        return str_repeat('•', min(8, $len - 4)).mb_substr($str, -4, null, 'UTF-8');
    }

    private static function partialMaskValue(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $str = self::toScalarString($raw);

        if ($str === '') {
            return null;
        }

        if (str_contains($str, '@')) {
            $parts = explode('@', $str, 2);

            if ($parts[0] !== '' && $parts[1] !== '') {
                $local = mb_substr($parts[0], 0, 1, 'UTF-8').'***';
                $domainParts = explode('.', $parts[1]);

                if (count($domainParts) >= 2 && $domainParts[0] !== '') {
                    $firstDomain = mb_substr($domainParts[0], 0, 1, 'UTF-8').'***';
                    $restDomain = implode('.', array_slice($domainParts, 1));

                    return "{$local}@{$firstDomain}.{$restDomain}";
                }

                return "{$local}@".mb_substr($parts[1], 0, 1, 'UTF-8').'***';
            }
        }

        $digitsOnly = preg_replace('/\D/', '', $str) ?? '';

        if (strlen($digitsOnly) >= 5 && preg_match('/^[+\d\s\-().]{7,}$/', $str) === 1) {
            $len = mb_strlen($str, 'UTF-8');

            return str_repeat('•', min(8, max(3, $len - 4))).mb_substr($str, -4, null, 'UTF-8');
        }

        $len = mb_strlen($str, 'UTF-8');

        if ($len <= 2) {
            return str_repeat('*', $len);
        }

        if ($len <= 4) {
            return mb_substr($str, 0, 1, 'UTF-8').str_repeat('*', $len - 1);
        }

        return mb_substr($str, 0, 1, 'UTF-8')
            .str_repeat('*', min(6, $len - 3))
            .mb_substr($str, -2, null, 'UTF-8');
    }

    private static function hashValue(mixed $raw, int $hashLength): ?string
    {
        if ($raw === null) {
            return null;
        }

        $str = self::toScalarString($raw);

        if ($str === '') {
            return '';
        }

        $configuredSalt = ContainerConfig::nullableString('tabula.exports.governance.hash_salt');
        $secret = $configuredSalt ?? ('tabula:export:redact:'.ContainerConfig::string('app.key', 'tabula-default-key'));
        $length = max(1, min(64, $hashLength));

        return substr(hash_hmac('sha256', $str, $secret), 0, $length);
    }

    private static function toScalarString(mixed $raw): string
    {
        $normalized = ExportValueExtractor::normalize($raw);

        if ($normalized === null) {
            return '';
        }

        if (is_bool($normalized)) {
            return $normalized ? 'true' : 'false';
        }

        if (is_scalar($normalized)) {
            return (string) $normalized;
        }

        return json_encode($normalized, JSON_THROW_ON_ERROR);
    }
}
