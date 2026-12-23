<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Behavior when an exchange rate is missing for one or more currencies during FX normalization.
 */
enum FxFallbackBehavior: string
{
    case OmitUnconvertible = 'omit_unconvertible';
    case KeepNative = 'keep_native';
    case Fail = 'fail';
}
