<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Exchange-rate lookup granularity for multi-currency FX normalization.
 */
enum FxRateMode: string
{
    case Spot = 'spot';
    case TransactionDate = 'transaction_date';
}
