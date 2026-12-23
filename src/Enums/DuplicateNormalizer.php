<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Normalization strategy applied to values before exact duplicate matching.
 */
enum DuplicateNormalizer: string
{
    case Raw = 'raw';
    case LowerTrim = 'lower_trim';
    case Alphanumeric = 'alphanumeric';
    case EmailCanonical = 'email_canonical';
    case PhoneDigits = 'phone_digits';
    case Domain = 'domain';
}
