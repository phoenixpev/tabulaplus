<?php

declare(strict_types=1);

namespace Tabula\Enums;

/**
 * Controls where filter controls render in the table UI.
 */
enum FilterLayout: string
{
    case Toolbar = 'toolbar';
    case Popover = 'popover';
    case HeaderRow = 'header_row';
    case Sidebar = 'sidebar';
}
