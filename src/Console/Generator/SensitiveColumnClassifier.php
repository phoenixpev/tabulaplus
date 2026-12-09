<?php

declare(strict_types=1);

namespace Tabula\Console\Generator;

use Illuminate\Support\Str;

/**
 * Security-by-default column classifier enforcing hard-blocked credentials and redactable sensitive/PII rules.
 *
 * @internal
 */
final class SensitiveColumnClassifier
{
    public const string STATUS_ALLOWED = 'allowed';

    public const string STATUS_SENSITIVE = 'sensitive';

    public const string STATUS_HARD_BLOCKED = 'hard_blocked';

    /** @var list<string> */
    private const array HARD_BLOCKED_COLUMNS = [
        'password',
        'passwd',
        'passphrase',
        'password_hash',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'recovery_codes',
        'otp_secret',
        'mfa_secret',
        'pin',
        'pin_hash',
    ];

    /** @var list<string> */
    private const array SENSITIVE_EXACT_COLUMNS = [
        'token',
        'salt',
        'hash',
        'ssn',
        'social_security_number',
        'tax_id',
        'tin',
        'ein',
        'national_id',
        'passport_number',
        'drivers_license',
        'credit_card',
        'card_number',
        'cvv',
        'cvc',
        'bank_account_number',
        'routing_number',
        'iban',
        'swift_bic',
    ];

    private const string SENSITIVE_SUFFIX_REGEX = '/^(.*_)?(api_key|secret|secret_key|access_token|refresh_token|auth_token|bearer_token|private_key|signing_key|encryption_key|client_secret|webhook_secret|session_token|reset_token|verification_token)$/i';

    /**
     * @param  list<string>  $modelHidden
     * @param  list<string>  $extraPatterns
     * @return array{status: self::STATUS_*, reason: string}
     */
    public function classify(
        string $columnName,
        array $modelHidden = [],
        ?string $modelCast = null,
        array $extraPatterns = [],
    ): array {
        $lower = strtolower($columnName);

        if (in_array($lower, self::HARD_BLOCKED_COLUMNS, true)) {
            return [
                'status' => self::STATUS_HARD_BLOCKED,
                'reason' => "hard-blocked credential column \"{$columnName}\"",
            ];
        }

        if (preg_match(self::SENSITIVE_SUFFIX_REGEX, $columnName) === 1) {
            return [
                'status' => self::STATUS_SENSITIVE,
                'reason' => 'sensitive secret/token column pattern',
            ];
        }

        if (in_array($lower, self::SENSITIVE_EXACT_COLUMNS, true)) {
            return [
                'status' => self::STATUS_SENSITIVE,
                'reason' => 'sensitive PII / financial / credential column',
            ];
        }

        foreach ($modelHidden as $hiddenColumn) {
            if (strcasecmp($hiddenColumn, $columnName) === 0) {
                return [
                    'status' => self::STATUS_SENSITIVE,
                    'reason' => 'listed in model $hidden',
                ];
            }
        }

        if ($modelCast !== null && str_starts_with(strtolower($modelCast), 'encrypted')) {
            return [
                'status' => self::STATUS_SENSITIVE,
                'reason' => 'encrypted model cast',
            ];
        }

        foreach ($extraPatterns as $pattern) {
            if (! is_string($pattern) || trim($pattern) === '') {
                continue;
            }

            $trimmed = trim($pattern);

            if (preg_match('#^/.+/[imsxuADU]*$#', $trimmed) === 1) {
                if (@preg_match($trimmed, $columnName) === 1) {
                    return [
                        'status' => self::STATUS_SENSITIVE,
                        'reason' => "custom sensitive pattern \"{$trimmed}\"",
                    ];
                }

                continue;
            }

            if (str_contains($trimmed, '*') || str_contains($trimmed, '?')) {
                if (Str::is(strtolower($trimmed), $lower)) {
                    return [
                        'status' => self::STATUS_SENSITIVE,
                        'reason' => "custom sensitive pattern \"{$trimmed}\"",
                    ];
                }

                continue;
            }

            if (strcasecmp($trimmed, $columnName) === 0) {
                return [
                    'status' => self::STATUS_SENSITIVE,
                    'reason' => "custom sensitive column \"{$trimmed}\"",
                ];
            }
        }

        return [
            'status' => self::STATUS_ALLOWED,
            'reason' => '',
        ];
    }
}
