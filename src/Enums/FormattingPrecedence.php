<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Precedence mode resolving conflicts between PHP rowTone()/cellTone()/highlightWhen() and user conditional formatting rules.
 */
enum FormattingPrecedence: string
{
    case PhpWins = 'php_wins';
    case UserWins = 'user_wins';
}
