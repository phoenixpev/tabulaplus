<?php

declare(strict_types=1);

namespace Tabula\Enums;

enum DetailPresentation: string
{
    case Modal = 'modal';
    case Inline = 'inline';
    case SlideOver = 'slide_over';
}
