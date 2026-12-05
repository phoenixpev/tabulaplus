<?php

declare(strict_types=1);

namespace Tabula\Summaries;

class Min extends Summarizer
{
    public function __construct(?string $label = null)
    {
        parent::__construct($label ?? 'Min');
    }

    public function aggregateName(): string
    {
        return 'min';
    }
}
