<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\CatalogEntry;
use BookStackFullMcp\OAuth\Scopes;

it('names every tool family of a scope in its sign-in description', function (string $scope): void {
    $families = array_values(array_unique(array_map(
        static fn (CatalogEntry $entry): string => explode('/', $entry->operation->path)[0],
        array_filter(Catalog::entries(), static fn (CatalogEntry $entry): bool => $entry->scope === $scope),
    )));
    expect($families)->not->toBeEmpty("The catalog must have tools for {$scope}.");

    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/connect.md');
    $description = preg_match('/^\h*-\h*`' . preg_quote($scope, '/') . '`(.+)$/m', $guide, $match) === 1 ? $match[1] : '';
    expect($description)->not->toBe('', "connect.md must describe {$scope} in a list item.");

    foreach ($families as $family) {
        expect($description)->toMatch('/\b' . preg_quote($family, '/') . '\b/i', "The {$scope} description must name {$family}.");
    }
})->with(array_keys(Scopes::DESCRIPTIONS));
