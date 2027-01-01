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

/**
 * The tools that read BookStack accounts and roles in the application,
 * because BookStack has no REST route for them.
 */
const TOOLS_WITHOUT_REST_ROUTE = ['bookstack_content_permissions_choices_list', 'bookstack_my_account_read'];

/** @return array<string, list<string>> */
function toolsByRoute(): array
{
    $tools = [];
    foreach (Catalog::entries() as $entry) {
        $operation = $entry->operation;
        if (!in_array($operation->toolName, TOOLS_WITHOUT_REST_ROUTE, true)) {
            $tools[$operation->method . ' /api/' . $operation->path][] = $operation->toolName;
        }
    }

    return $tools;
}

it('keeps only the two account lookups outside the pinned REST routes', function (): void {
    $pinned = array_keys(pinnedRouteFields());
    $lookups = [];
    foreach (Catalog::entries() as $entry) {
        $operation = $entry->operation;
        if (in_array($operation->toolName, TOOLS_WITHOUT_REST_ROUTE, true)) {
            $lookups[] = $operation->toolName;
            expect($operation->accountLookup)->not->toBeNull($operation->toolName)
                ->and($pinned)->not->toContain($operation->method . ' /api/' . $operation->path);
        }
    }

    expect($lookups)->toBe(TOOLS_WITHOUT_REST_ROUTE);
});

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

/**
 * The rows of the tables of docs/routes.md, before and after the heading of
 * the tools without a REST route.
 *
 * @return list<list<list<string>>>
 */
function routeMatrixRows(): array
{
    $path = __DIR__ . '/../../../docs/routes.md';
    Assert::assertFileExists($path);
    $parts = explode("\n## Tools without a REST route\n", (string) file_get_contents($path));
    Assert::assertCount(2, $parts);

    return array_map(static function (string $part): array {
        $rows = [];
        foreach (explode("\n", $part) as $line) {
            if (str_starts_with($line, '| `')) {
                $cells = array_map(trim(...), explode('|', trim($line, "| \r\n")));
                Assert::assertNotContains('', $cells, $line);
                $rows[] = $cells;
            }
        }

        return $rows;
    }, $parts);
}

it('documents each pinned route once with its catalog tools and HTTP parity tests', function (): void {
    $catalog = toolsByRoute();
    $routes = [];

    foreach (routeMatrixRows()[0] as $cells) {
        Assert::assertCount(7, $cells);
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

it('documents each tool without a REST route once with its scopes and HTTP test', function (): void {
    $tools = [];

    foreach (routeMatrixRows()[1] as $cells) {
        Assert::assertCount(6, $cells);
        $tool = trim($cells[0], '`');
        $tools[] = $tool;
        $scopes = Catalog::find($tool)?->scope === 'mcp:read' ? '`mcp:read`' : '`mcp:read` + `' . Catalog::find($tool)?->scope . '`';
        Assert::assertSame($scopes, $cells[4], $tool);
        assertHttpExample(trim($cells[5], '`'));
    }

    Assert::assertSame(TOOLS_WITHOUT_REST_ROUTE, $tools);
});

it('gives in the route matrix the rights that list the choices of content permissions, without the guest account', function (): void {
    $permissions = array_column(routeMatrixRows()[1], 3, 0);

    Assert::assertSame('Manage users, or manage permissions on own or all items; never the guest account', $permissions['`bookstack_content_permissions_choices_list`'] ?? null);
});
