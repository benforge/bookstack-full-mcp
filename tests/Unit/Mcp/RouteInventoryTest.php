<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use PHPUnit\Framework\Assert;

/** @return list<string> */
function pinnedRoutes(): array
{
    $source = file_get_contents(__DIR__ . '/../../Fixtures/bookstack-api.json');
    Assert::assertIsString($source);
    $inventory = json_decode($source, true, flags: JSON_THROW_ON_ERROR);
    Assert::assertIsArray($inventory);
    Assert::assertSame('v26.12.1', $inventory['version']);
    Assert::assertIsArray($inventory['routes']);

    $routes = array_keys($inventory['routes']);
    Assert::assertContainsOnlyString($routes);

    return $routes;
}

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
    $expected = pinnedRoutes();
    $actual = array_keys(toolsByRoute());

    expect([
        'missing' => array_values(array_diff($expected, $actual)),
        'extra' => array_values(array_diff($actual, $expected)),
    ])->toBe(['missing' => [], 'extra' => []]);
});
