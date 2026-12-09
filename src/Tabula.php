<?php

declare(strict_types=1);

namespace Tabula;

use Closure;
use Illuminate\Support\Facades\Facade;

/**
 * @method static TabulaManager extendPreferenceDriver(string $driver, Closure $callback)
 * @method static array<string, Closure> preferenceDriverExtensions()
 * @method static TabulaManager extendStateDriver(string $driver, Closure $callback)
 * @method static array<string, Closure> stateDriverExtensions()
 * @method static TabulaManager extendExportDriver(string $driver, Closure $callback)
 * @method static array<string, Closure> exportDriverExtensions()
 * @method static TabulaManager extendRowKeyEncoder(string $driver, Closure $callback)
 * @method static array<string, Closure> rowKeyEncoderExtensions()
 * @method static TabulaManager extendApprovalStore(string $driver, Closure $callback)
 * @method static array<string, Closure> approvalStoreExtensions()
 * @method static TabulaManager extendApprovalSubmissionDriver(string $driver, Closure $callback)
 * @method static array<string, Closure> approvalSubmissionDriverExtensions()
 * @method static int contractVersion()
 * @method static mixed config(?string $key = null, mixed $default = null)
 *
 * @see TabulaManager
 */
class Tabula extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return TabulaManager::class;
    }
}
