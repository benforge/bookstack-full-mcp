<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Server;

/*
 * The MCP server gives clients the version of the module manifest, without
 * the "v" prefix of the tag. The first entry of the changelog describes the
 * version of the manifest.
 */

function manifestVersion(): mixed
{
    $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../../module/bookstack-module.json'), true, flags: JSON_THROW_ON_ERROR);

    return is_array($manifest) ? $manifest['version'] ?? null : null;
}

it('gives MCP clients the version of the module manifest', function (): void {
    $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../../module/bookstack-module.json'), true, flags: JSON_THROW_ON_ERROR);
    $server = (new ReflectionProperty(Server::class, 'version'))->getDefaultValue();

    expect($manifest)->toBeArray()->toHaveKey('version')
        ->and(is_string($server) ? 'v' . $server : $server)->toBe(is_array($manifest) ? $manifest['version'] : null);
});

it('starts the changelog with the entry of the manifest version', function (): void {
    preg_match('/^## (.*)$/m', (string) file_get_contents(__DIR__ . '/../../../CHANGELOG.md'), $heading);

    expect($heading[1] ?? null)->toBe(manifestVersion());
});
