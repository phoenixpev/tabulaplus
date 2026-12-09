<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Http\Request;
use Tabula\Ai\Formulas\FormulaBridgeConfig;

/**
 * Allows standalone tables or TablePlugins to declare formula management config
 * without hard-coupling to FEAT-08 classes.
 */
interface ProvidesFormulaBridgeConfig
{
    public function resolveFormulaBridgeConfig(Request $request): ?FormulaBridgeConfig;
}
