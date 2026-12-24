<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Installation;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Script;

/*
 * The BookStack installer replaces the module folder. The settings, the keys
 * and the grants must survive, so existing clients keep working.
 * tests/Http/bin/data-loss-mutation.sh shows that this check fails when the
 * module data is lost.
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
    $shared = Fixtures::get()->pageId('shared');
    $readAfterInstall = Mcp::callTool($tokens->accessToken, 'bookstack_pages_read', ['id' => $shared]);

    $output = Script::run('reinstall-module.sh', [Fixtures::get()->instancePath(), $installation->moduleZip()]);

    $readAfterReplacement = Mcp::callTool($tokens->accessToken, 'bookstack_pages_read', ['id' => $shared]);
    $exchange = OAuth::exchange($pending['code'], $pending['verifier']);

    expect($output)->not->toContain('created');
    expect($output)->toContain('Replacing existing module')
        ->toContain('kept settings')
        ->toContain('kept encryption key')
        ->and(is_file($marker))->toBeFalse()
        ->and(is_file($installation->moduleFolder() . '/bookstack-module.json'))->toBeTrue()
        ->and(hash_file('sha256', $data . '/settings.json'))->toBe($settings)
        ->and(hash_file('sha256', $data . '/encryption.key'))->toBe($key)
        ->and($readAfterInstall->status)->toBe(200)
        ->and(Json::get($readAfterInstall->json(), 'result.isError'))->toBeFalse()
        ->and(Json::get($readAfterInstall->json(), 'result.structuredContent.id'))->toBe($shared)
        ->and($readAfterReplacement->status)->toBe(200)
        ->and(Json::get($readAfterReplacement->json(), 'result'))->toBe(Json::get($readAfterInstall->json(), 'result'))
        ->and(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(200)
        ->and(OAuth::refresh($tokens->refreshToken)->status)->toBe(200)
        ->and($exchange->status)->toBe(200);
});
