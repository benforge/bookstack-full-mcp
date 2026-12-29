<?php

declare(strict_types=1);

use BookStack\Http\ApiController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Illuminate\Validation\Rules\Password;

/** @return array<string, mixed>|string */
function inventoryRule(string|object $rule): string|array
{
    if ($rule instanceof Password) {
        return ['password' => $rule->appliedRules()];
    }

    if (is_string($rule) || $rule instanceof Stringable) {
        return (string) $rule;
    }

    $message = 'Unsupported validation rule: ' . $rule::class . PHP_EOL;
    fwrite(STDERR, $message);
    $summary = getenv('GITHUB_STEP_SUMMARY');
    if ($summary !== false && $summary !== '') {
        file_put_contents($summary, $message, FILE_APPEND);
    }

    exit(1);
}

/** @return array<string, mixed> */
function inventoryRules(Route $route): array
{
    $controller = $route->getController();
    if (! $controller instanceof ApiController) {
        throw new RuntimeException('Unsupported API action ' . $route->getActionName());
    }

    $rules = $controller->getValidationRules()[$route->getActionMethod()] ?? [];
    ksort($rules);

    return array_map(static fn (array $field): array => array_map(inventoryRule(...), $field), $rules);
}

/** @return array<string, array{action: string, rules: array<string, mixed>}> */
function inventoryRoutes(): array
{
    $routes = [];
    foreach (Routes::getRoutes()->getRoutes() as $route) {
        if (! in_array('api', $route->middleware(), true)) {
            continue;
        }

        $contract = ['action' => $route->getActionName(), 'rules' => inventoryRules($route)];
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes[$method . ' /' . $route->uri()] = $contract;
        }
    }

    if ($routes === []) {
        throw new RuntimeException('No BookStack API routes.');
    }

    ksort($routes);

    return $routes;
}

$root = realpath($argv[1] ?? '');
if (! isset($argv[1]) || $root === false || ! chdir($root)) {
    throw new RuntimeException('Cannot open BookStack.');
}

require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
if (! $app instanceof Application) {
    throw new RuntimeException('Cannot load BookStack.');
}

$app->make(Kernel::class)->bootstrap();
$files = [];
foreach (['app/Api/ApiTokenGuard.php', 'app/Http/Middleware/ApiAuthenticate.php', 'app/Users/UserRepo.php'] as $path) {
    $files[$path] = is_file($path) ? hash_file('sha256', $path) : null;
}

$version = file_get_contents('version');
if ($version === false) {
    throw new RuntimeException('Missing BookStack version.');
}

echo json_encode([
    'version' => trim($version),
    'routes' => inventoryRoutes(),
    'files' => $files,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
