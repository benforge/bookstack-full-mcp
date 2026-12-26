<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\CatalogEntry;
use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tests\Unit\OAuth\ScopeReach;

it('names on the consent page every item type, action and destination of a scope', function (string $scope): void {
    $words = [...ScopeReach::families($scope), ...ScopeReach::actions($scope), ...ScopeReach::destinations($scope)];
    expect(ScopeReach::families($scope))->not->toBeEmpty("The catalog must have tools for {$scope}.");

    foreach ($words as $word) {
        expect(Scopes::DESCRIPTIONS[$scope])->toMatch('/\b' . preg_quote($word, '/') . '\b/i', "The {$scope} description must name {$word}.");
    }
})->with(array_keys(Scopes::DESCRIPTIONS));

it('gives each action of a scope exactly its catalog item types in the first sentence of the consent text', function (string $scope): void {
    $catalog = ScopeReach::familiesByAction($scope);
    $stated = ScopeReach::familiesByActionIn($scope, Scopes::DESCRIPTIONS[$scope]);
    $errors = [];

    foreach (array_keys($stated + $catalog) as $action) {
        foreach (array_diff($stated[$action] ?? [], $catalog[$action] ?? []) as $family) {
            $errors[] = $action === ''
                ? "The {$scope} description names {$family} without an action."
                : "The {$scope} description gives {$action} to {$family}, but the catalog has no {$action} tool for {$family}.";
        }

        foreach (array_diff($catalog[$action] ?? [], $stated[$action] ?? []) as $family) {
            $errors[] = "The {$scope} description must give {$action} to {$family}, as the catalog does.";
        }
    }

    expect($errors)->toBe([]);
})->with(array_keys(Scopes::DESCRIPTIONS));

it('reaches every tool of the catalog from the action that starts its title', function (CatalogEntry $entry): void {
    $reached = array_filter(
        ScopeReach::familiesByAction($entry->scope),
        static fn (array $families, string $action): bool => preg_match('/^' . preg_quote($action, '/') . '\b/i', $entry->title) === 1
            && array_filter($families, static fn (string $family): bool => str_starts_with($entry->operation->path . '/', $family . '/')) !== [],
        ARRAY_FILTER_USE_BOTH,
    );

    expect($reached)->not->toBeEmpty("The scope reach must include {$entry->operation->toolName}.");
})->with(static fn (): array => array_column(array_map(static fn (CatalogEntry $entry): array => [$entry->operation->toolName, $entry], Catalog::entries()), 1, 0));

it('sends the content of each deletion tool of the catalog to a destination of its scope', function (): void {
    $deletions = array_filter(Catalog::entries(), static fn (CatalogEntry $entry): bool => $entry->operation->method === 'DELETE');
    expect($deletions)->not->toBeEmpty('The catalog must have deletion tools.');

    foreach ($deletions as $entry) {
        $named = array_filter(
            ScopeReach::destinations($entry->scope),
            static fn (string $destination): bool => str_contains(strtolower($entry->description), 'to the ' . $destination),
        );
        expect($named)->not->toBeEmpty("The scope reach must include the destination of {$entry->operation->toolName}.");
    }
});
