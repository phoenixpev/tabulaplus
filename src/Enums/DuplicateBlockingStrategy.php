<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Pre-filtering blocking key strategy keeping fuzzy duplicate matching O(N * W).
 */
enum DuplicateBlockingStrategy: string
{
    case Prefix3 = 'prefix_3';
    case FirstToken = 'first_token';
    case Soundex = 'soundex';
    case EmailDomain = 'email_domain';
    case PhoneLast4 = 'phone_last4';
    case TrigramIndex = 'trigram_index';
}
