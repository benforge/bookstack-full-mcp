<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Server;

/*
 * The MCP server gives clients the version of the module manifest, without
 * the "v" prefix of the tag.
 */

it('gives MCP clients the version of the module manifest', function (): void {
    $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../../module/bookstack-module.json'), true, flags: JSON_THROW_ON_ERROR);
    $server = (new ReflectionProperty(Server::class, 'version'))->getDefaultValue();

    expect($manifest)->toBeArray()->toHaveKey('version')
        ->and(is_string($server) ? 'v' . $server : $server)->toBe(is_array($manifest) ? $manifest['version'] : null);
});
