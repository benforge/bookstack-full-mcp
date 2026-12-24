<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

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
    ->withPhpSets();
