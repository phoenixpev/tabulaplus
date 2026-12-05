<?php

declare(strict_types=1);

namespace Tabula\Summaries;

class Max extends Summarizer
{
    public function __construct(?string $label = null)
    {
        parent::__construct($label ?? 'Max');
    }

    public function aggregateName(): string
    {
        return 'max';
    }
}
