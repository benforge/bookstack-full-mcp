<?php

declare(strict_types=1);

use BookStack\Http\ApiController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rules\Password;

/** @return array<string, mixed>|string */
function inventoryRule(string|Stringable|Password $rule): string|array
{
    return $rule instanceof Password ? ['password' => $rule->appliedRules()] : (string) $rule;
}

/** @return array<string, array{action: string, rules: array<string, mixed>}> */
function inventoryRoutes(): array
{
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! in_array('api', $route->middleware(), true)) {
            continue;
        }

        $controller = $route->getController();
        $action = $route->getActionName();
        if (! $controller instanceof ApiController) {
            throw new RuntimeException("Unsupported API action $action");
        }

        $rules = $controller->getValidationRules()[$route->getActionMethod()] ?? [];
        ksort($rules);
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes[$method . ' /' . $route->uri()] = [
                'action' => $action,
                'rules' => array_map(static fn (array $field): array => array_map(inventoryRule(...), $field), $rules),
            ];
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
