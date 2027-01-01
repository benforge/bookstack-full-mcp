<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;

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

function loadBookStackFixture(string $instance): Application
{
    require_once $instance . '/vendor/autoload.php';
    $app = require $instance . '/bootstrap/app.php';
    if (! $app instanceof Application) {
        throw new RuntimeException('BookStack did not return a Laravel application.');
    }

    return $app;
}

function bootBookStackFixture(string $instance): Application
{
    $app = loadBookStackFixture($instance);
    $app->make(ConsoleKernel::class)->bootstrap();

    set_exception_handler(static function (Throwable $exception): never {
        fwrite(STDERR, $exception::class . ': ' . $exception->getMessage() . PHP_EOL);
        exit(1);
    });

    return $app;
}
