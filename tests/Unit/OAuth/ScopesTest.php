<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tests\Unit\OAuth\ScopeReach;

it('names on the consent page every item type, action and destination of a scope', function (string $scope): void {
    $words = [...ScopeReach::families($scope), ...ScopeReach::actions($scope), ...ScopeReach::destinations($scope)];
    expect(ScopeReach::families($scope))->not->toBeEmpty("The catalog must have tools for {$scope}.");

    foreach ($words as $word) {
        expect(Scopes::DESCRIPTIONS[$scope])->toMatch('/\b' . preg_quote($word, '/') . '\b/i', "The {$scope} description must name {$word}.");
    }
})->with(array_keys(Scopes::DESCRIPTIONS));

it('finds the item types, actions and destinations of each scope in the catalog', function (): void {
    expect(ScopeReach::families(Scopes::READ))->toBe(['pages', 'chapters', 'books', 'shelves', 'search', 'tags'])
        ->and(ScopeReach::actions(Scopes::READ))->toBe(['list', 'read', 'export', 'search'])
        ->and(ScopeReach::destinations(Scopes::READ))->toBe([])
        ->and(ScopeReach::families(Scopes::WRITE))->toBe(['pages', 'chapters', 'books', 'shelves'])
        ->and(ScopeReach::actions(Scopes::WRITE))->toBe(['create', 'update', 'move', 'delete'])
        ->and(ScopeReach::destinations(Scopes::WRITE))->toBe(['recycle bin']);
});
