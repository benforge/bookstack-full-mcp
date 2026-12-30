<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use PHPUnit\Framework\Assert;

/** @return array<string, list<string>> */
function pinnedRouteFields(): array
{
    $source = file_get_contents(__DIR__ . '/../../Fixtures/bookstack-api.json');
    Assert::assertIsString($source);
    $inventory = json_decode($source, true, flags: JSON_THROW_ON_ERROR);
    Assert::assertIsArray($inventory);
    Assert::assertSame('v26.12.1', $inventory['version']);
    Assert::assertIsArray($inventory['routes']);

    $fields = [];
    foreach ($inventory['routes'] as $route => $definition) {
        Assert::assertIsString($route);
        Assert::assertIsArray($definition);
        Assert::assertIsArray($definition['rules']);
        $keys = array_keys($definition['rules']);
        Assert::assertContainsOnlyString($keys);
        $fields[$route] = array_map(static fn (string $key): string => explode('.', $key, 2)[0], $keys);
    }

    return $fields;
}

it('covers every top-level REST input across the tools for its route', function (): void {
    $properties = [];
    foreach (Catalog::entries() as $entry) {
        $route = $entry->operation->method . ' /api/' . $entry->operation->path;
        $properties[$route] ??= [];
        $properties[$route] += ($entry->schema)(new JsonSchemaTypeFactory());
    }

    $missing = [];
    foreach (pinnedRouteFields() as $route => $fields) {
        $missing[$route] = array_diff($fields, array_keys($properties[$route] ?? []));
    }

    expect(array_filter($missing, static fn (array $keys): bool => $keys !== []))->toBe([]);
});

/** @return array<string, list<string>> */
function toolsByRoute(): array
{
    $tools = [];
    foreach (Catalog::entries() as $entry) {
        $operation = $entry->operation;
        $tools[$operation->method . ' /api/' . $operation->path][] = $operation->toolName;
    }

    return $tools;
}

it('maps the catalog to exactly the pinned REST routes', function (): void {
    $expected = array_keys(pinnedRouteFields());
    $actual = array_keys(toolsByRoute());

    expect([
        'missing' => array_values(array_diff($expected, $actual)),
        'extra' => array_values(array_diff($actual, $expected)),
    ])->toBe(['missing' => [], 'extra' => []]);
});

function assertHttpExample(string $reference): void
{
    Assert::assertMatchesRegularExpression('/^[A-Za-z]+Test\.php: .+$/', $reference);
    [$file, $name] = explode(': ', $reference, 2);
    $path = __DIR__ . '/../../Http/' . $file;
    Assert::assertFileExists($path);
    $source = file_get_contents($path);
    Assert::assertIsString($source);
    Assert::assertMatchesRegularExpression("/^it\\('" . preg_quote($name, '/') . "',/m", $source, $reference);
}

it('documents each pinned route once with its catalog tools and HTTP parity tests', function (): void {
    $path = __DIR__ . '/../../../docs/routes.md';
    Assert::assertFileExists($path);
    $lines = file($path);
    Assert::assertIsArray($lines);
    $catalog = toolsByRoute();
    $routes = [];

    foreach ($lines as $line) {
        if (!str_starts_with($line, '| `')) {
            continue;
        }

        $cells = array_map(trim(...), explode('|', trim($line, "| \r\n")));
        Assert::assertCount(7, $cells, $line);
        Assert::assertNotContains('', $cells, $line);
        $route = trim($cells[0], '`');
        $routes[] = $route;
        Assert::assertArrayHasKey($route, $catalog);
        $tools = explode(', ', str_replace('`', '', $cells[1]));
        Assert::assertEqualsCanonicalizing($catalog[$route], $tools, $route);
        foreach (explode('<br>', $cells[6]) as $reference) {
            assertHttpExample(trim($reference, '`'));
        }
    }

    Assert::assertEqualsCanonicalizing(array_keys(pinnedRouteFields()), $routes);
});
