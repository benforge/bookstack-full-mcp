<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;

return (new Configuration())
    // Scripts that run on the test instance with its own autoloader.
    ->addPathToExclude(__DIR__ . '/tests/Http/bin');
