<?php

declare(strict_types=1);

namespace Tabula\Summaries;

class Sum extends Summarizer
{
    public function __construct(?string $label = null)
    {
        parent::__construct($label ?? 'Total');
    }

    public function aggregateName(): string
    {
        return 'sum';
    }
}
