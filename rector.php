<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use RectorLaravel\Rector\ArrayDimFetch\ContainerArrayAccessToMethodCallRector;
use RectorLaravel\Rector\MethodCall\RedirectRouteToToRouteHelperRector;

// withPhpSets() without arguments reads the PHP version from composer.json (^8.3).
return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/module',
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    // Scripts that run on the test instance with its own autoloader.
    ->withSkip([__DIR__ . '/tests/Http/bin'])
    ->withCache(__DIR__ . '/.rector.cache')
    ->withPhpSets()
    ->withRules([
        // Use the methods of the container contract and the named route helper.
        ContainerArrayAccessToMethodCallRector::class,
        RedirectRouteToToRouteHelperRector::class,
    ]);
