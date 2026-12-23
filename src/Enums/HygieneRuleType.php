<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Supported declarative data-hygiene rule types.
 */
enum HygieneRuleType: string
{
    case MissingRequired = 'missing_required';
    case StaleStatus = 'stale_status';
    case InvalidFormat = 'invalid_format';
    case OutlierRange = 'outlier_range';
    case BrokenRelation = 'broken_relation';
    case Custom = 'custom';
}
