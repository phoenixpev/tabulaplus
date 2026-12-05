<?php

declare(strict_types=1);

namespace Tabula\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Tabula\Tabula;
use Tabula\TabulaServiceProvider;

abstract class TestCase extends Orchestra
{
    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            TabulaServiceProvider::class,
        ];
    }

    /**
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        return [
            'Tabula' => Tabula::class,
        ];
    }
}
