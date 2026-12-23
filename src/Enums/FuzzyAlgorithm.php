<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Portable pure-PHP fuzzy string similarity algorithm for duplicate candidate detection.
 */
enum FuzzyAlgorithm: string
{
    case JaroWinkler = 'jaro_winkler';
    case DiceBigram = 'dice_bigram';
    case Trigram = 'trigram';
}
