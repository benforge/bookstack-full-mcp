<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Installation;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

const HTTP_MODULE_TABLES = ['full_mcp_access_tokens', 'full_mcp_auth_codes', 'full_mcp_authorizations', 'full_mcp_refresh_tokens'];

it('creates no table at boot and installs the schema with an explicit and idempotent step', function (): void {
    $installation = Installation::get();

    expect($installation->tablesBeforeInstall())->toBe([])
        ->and($installation->firstInstallOutput())->toContain('created table full_mcp_auth_codes')
        ->toContain('created table full_mcp_access_tokens')
        ->toContain('created table full_mcp_refresh_tokens')
        ->toContain('created table full_mcp_authorizations')
        ->toContain('created encryption key')
        ->toContain('created settings')
        ->and($installation->secondInstallOutput())->toContain('kept settings')
        ->toContain('kept encryption key')
        ->and(Database::moduleTables())->toBe(HTTP_MODULE_TABLES);
    expect($installation->secondInstallOutput())->not->toContain('created');
});

it('keeps the module data outside the module folder, with private file modes', function (): void {
    $installation = Installation::get();
    $data = $installation->dataPath();

    expect(str_starts_with($data, $installation->moduleFolder()))->toBeFalse()
        ->and(fileperms($data) & 0777)->toBe(0700)
        ->and(fileperms($data . '/encryption.key') & 0777)->toBe(0600)
        ->and(fileperms($data . '/settings.json') & 0777)->toBe(0600);
});

it('boots with the route cache state of this run', function (): void {
    $cached = is_file(Fixtures::get()->instancePath() . '/bootstrap/cache/routes-v7.php');

    expect($cached)->toBe(Fixtures::get()->routesCached())
        ->and(Mcp::initialize(OAuth::token('writer', OAuth::READ)->accessToken, Mcp::CURRENT)->status)->toBe(200);
});

it('keeps the lock file of the host and installs only the packages that the host does not provide', function (): void {
    $installation = Installation::get();
    $moduleVendor = $installation->installedPackages($installation->moduleFolder());
    $hostVendor = $installation->installedPackages(Fixtures::get()->instancePath());

    expect(hash_file('sha256', Fixtures::get()->instancePath() . '/composer.lock'))->toBe($installation->baseLockHash())
        ->and(array_keys($moduleVendor))->toContain('laravel/mcp', 'league/oauth2-server')
        ->and($moduleVendor['laravel/mcp'] ?? null)->toBe('v1.4.0')
        ->and($moduleVendor['league/oauth2-server'] ?? null)->toBe('9.5.0')
        ->and(array_intersect(array_keys($moduleVendor), array_keys($hostVendor)))->toBe([]);
    expect(array_keys($moduleVendor))->not->toContain('pestphp/pest', 'phpstan/phpstan', 'rector/rector');
});
