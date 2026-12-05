<?php

declare(strict_types=1);

namespace Tabula\Summaries;

class Count extends Summarizer
{
    public function __construct(?string $label = null)
    {
        parent::__construct($label ?? 'Count');
    }

    public function aggregateName(): string
    {
        return 'count';
    }
}
