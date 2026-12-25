<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

/** @return list<string> */
function httpFixtureArguments(): array
{
    $arguments = $_SERVER['argv'] ?? [];

    return is_array($arguments) ? array_values(array_filter($arguments, is_string(...))) : [];
}

function httpFixtureArgument(int $position): string
{
    return httpFixtureArguments()[$position] ?? throw new InvalidArgumentException("Missing fixture argument $position.");
}

function bootBookStackFixture(string $instance, ?Request $request = null): Application
{
    require_once $instance . '/vendor/autoload.php';
    $app = require $instance . '/bootstrap/app.php';
    if (!$app instanceof Application) {
        throw new RuntimeException('BookStack did not return a Laravel application.');
    }

    if ($request === null) {
        $app->make(ConsoleKernel::class)->bootstrap();
    } else {
        $app->instance('request', $request);
        $app->make(HttpKernel::class)->bootstrap();
    }

    return $app;
}
