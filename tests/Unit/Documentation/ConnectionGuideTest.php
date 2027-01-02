<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tests\Unit\OAuth\ScopeReach;

it('names every tool family of a scope in its sign-in description', function (string $scope): void {
    $families = ScopeReach::families($scope);
    expect($families)->not->toBeEmpty("The catalog must have tools for {$scope}.");

    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/connect.md');
    $description = preg_match('/^\h*-\h*`' . preg_quote($scope, '/') . '`(.+)$/m', $guide, $match) === 1 ? $match[1] : '';
    expect($description)->not->toBe('', "connect.md must describe {$scope} in a list item.");

    foreach ($families as $family) {
        expect($description)->toMatch('/\b' . preg_quote($family, '/') . '\b/i', "The {$scope} description must name {$family}.");
    }
})->with(array_keys(Scopes::descriptions()));

it('tells the user that a write approval can change content permissions or owners', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/connect.md');
    $approval = explode("\n## ", explode("\n## Give write access\n", $guide)[1] ?? '')[0];
    expect($approval)->toContain('change content permissions or owners');
});

it('tells in the write access item that the choices and the change of permissions and owner depend on the BookStack permissions of the account', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/connect.md');
    $write = preg_match('/^\h*-\h*`mcp:write`(.+)$/m', $guide, $match) === 1 ? $match[1] : '';

    expect($write)->toContain('The list and the change depend on the BookStack permissions of your account. See [the permissions that they need](use.md#read-and-change-content-permissions).');
});

it('names the two scopes of the first sign-in and links to their description', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/connect.md');
    $admin = explode("\n## ", explode("\n## Give administrative access\n", $guide)[1] ?? '')[0];

    expect($admin)->not->toContain('only read and write access to content');
    expect($admin)->toContain('At the first sign-in, the module suggests only `mcp:read` and `mcp:write`. See what they let the client do in step 2 of [Sign in](#sign-in).');
});
