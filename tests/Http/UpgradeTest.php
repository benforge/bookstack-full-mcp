<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Installation;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Script;

/*
 * The BookStack installer replaces the module folder. The settings, the keys
 * and the grants must survive, so existing clients keep working.
 */
it('keeps the settings, the keys and the grants when the installer replaces the module folder', function (): void {
    $installation = Installation::get();
    $data = $installation->dataPath();
    $settings = hash_file('sha256', $data . '/settings.json');
    $key = hash_file('sha256', $data . '/encryption.key');
    $marker = $installation->moduleFolder() . '/replaced-by-the-installer';
    file_put_contents($marker, 'This file must disappear.');

    $tokens = OAuth::issue('writer', OAuth::READ);
    $pending = OAuth::code('writer', OAuth::READ);

    $output = Script::run('reinstall-module.sh', [Fixtures::get()->instancePath(), $installation->moduleZip()]);

    $exchange = OAuth::exchange($pending['code'], $pending['verifier']);

    expect($output)->not->toContain('created');
    expect($output)->toContain('Replacing existing module')
        ->toContain('kept settings')
        ->toContain('kept encryption key')
        ->and(is_file($marker))->toBeFalse()
        ->and(is_file($installation->moduleFolder() . '/bookstack-module.json'))->toBeTrue()
        ->and(hash_file('sha256', $data . '/settings.json'))->toBe($settings)
        ->and(hash_file('sha256', $data . '/encryption.key'))->toBe($key)
        ->and(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(200)
        ->and(OAuth::refresh($tokens->refreshToken)->status)->toBe(200)
        ->and($exchange->status)->toBe(200);
});
