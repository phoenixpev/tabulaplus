<?php

declare(strict_types=1);

namespace Tabula\Summaries;

class Average extends Summarizer
{
    public function __construct(?string $label = null)
    {
        parent::__construct($label ?? 'Avg');
    }

    public function aggregateName(): string
    {
        return 'avg';
    }
}
