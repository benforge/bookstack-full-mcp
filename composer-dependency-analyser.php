<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;

return (new Configuration())
    // The BookStack host provides these classes. stubs/bookstack.php gives their signatures to PHPStan.
    ->ignoreUnknownClassesRegex('~^BookStack\\\\~')
    // Scripts that run on the test instance with its own autoloader.
    ->addPathToExclude(__DIR__ . '/tests/Http/bin');
