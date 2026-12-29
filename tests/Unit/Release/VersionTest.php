<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Server;

/*
 * The MCP server gives clients the version of the module manifest, without
 * the "v" prefix of the tag. The first entry of the changelog describes the
 * version of the manifest.
 */

/** @return array<array-key, mixed> */
function moduleManifest(): array
{
    $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../../module/bookstack-module.json'), true, flags: JSON_THROW_ON_ERROR);

    return is_array($manifest) ? $manifest : [];
}

it('gives MCP clients the version of the module manifest', function (): void {
    $manifest = moduleManifest();
    $server = (new ReflectionProperty(Server::class, 'version'))->getDefaultValue();

    expect($manifest)->toHaveKey('version')
        ->and(is_string($server) ? 'v' . $server : $server)->toBe($manifest['version'] ?? null);
});

it('starts the changelog with the entry of the manifest version', function (): void {
    // A line of "##" alone, or with spaces only, is a level-2 heading with an empty title.
    preg_match('/^##(?:[ \t]+(.*))?$/m', (string) file_get_contents(__DIR__ . '/../../../CHANGELOG.md'), $heading);

    expect($heading[1] ?? '')->toBe(moduleManifest()['version'] ?? null);
});
