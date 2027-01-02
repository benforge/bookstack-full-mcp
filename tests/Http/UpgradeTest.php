<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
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
    $marker = markModuleForReplacement($installation);

    $tokens = OAuth::issue('writer', OAuth::READ);
    $pending = OAuth::code('writer', OAuth::READ);
    $shared = Fixtures::get()->pageId('shared');
    $readAfterInstall = Mcp::result(Mcp::callTool($tokens->accessToken, 'bookstack_pages_read', ['id' => $shared]));

    $output = Script::run('reinstall-module.sh', [Fixtures::get()->instancePath(), $installation->moduleZip()]);

    $readAfterReplacement = Mcp::result(Mcp::callTool($tokens->accessToken, 'bookstack_pages_read', ['id' => $shared]));
    $exchange = OAuth::exchange($pending['code'], $pending['verifier']);

    expectReplacedModuleFiles($installation, $output, $marker, $settings, $key);
    expect(Json::get($readAfterInstall, 'isError'))->toBeFalse()
        ->and(Json::get($readAfterInstall, 'structuredContent.id'))->toBe($shared)
        ->and($readAfterReplacement)->toBe($readAfterInstall)
        ->and(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(200)
        ->and(OAuth::refresh($tokens->refreshToken)->status)->toBe(200)
        ->and($exchange->status)->toBe(200);
});

/**
 * @param array<array-key, mixed> $settings
 */
function httpWriteSettings(string $file, array $settings): void
{
    file_put_contents($file, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
}

/*
 * Settings without native_client_ids let every client use a plain HTTP
 * loopback redirect URI. Settings with the list keep it for the exact
 * client_id values that it holds: the install step names another client.
 */
it('accepts a plain HTTP loopback redirect URI of a preregistered client without native_client_ids, and with the list only for its exact client_id', function (): void {
    $file = Installation::get()->dataPath() . '/settings.json';
    $current = (string) file_get_contents($file);
    $settings = json_decode($current, true, flags: JSON_THROW_ON_ERROR);
    $native = Fixtures::get()->preregisteredClient();
    $install = static fn (): string => Script::run('install-step.sh', [Fixtures::get()->instancePath()]);
    $authorize = static fn (): HttpResponse => Browser::signedIn('writer')->get(OAuth::authorizationUrl(['code_challenge' => OAuth::pkce()['challenge']], $native));
    $refusal = 'the redirect_uris of client "' . $native->id . '"';

    assert(is_array($settings));

    try {
        unset($settings['native_client_ids']);
        httpWriteSettings($file, $settings);
        $openOutput = $install();
        $open = $authorize();

        $refused = expectOtherNativeClientRejection($file, $settings, $install, $authorize, $refusal);

        $settings['native_client_ids'] = [$native->id];
        httpWriteSettings($file, $settings);
        $output = $install();
        $accepted = $authorize();
    } finally {
        file_put_contents($file, $current);
    }

    expectLoopbackUpgradeResults($refused, $openOutput, $open);
    expectLoopbackUpgradeResults($refused, $output, $accepted);
});

function markModuleForReplacement(Installation $installation): string
{
    $marker = $installation->moduleFolder() . '/replaced-by-the-installer';
    file_put_contents($marker, 'This file must disappear.');

    return $marker;
}

function expectLoopbackUpgradeResults(HttpResponse $refused, string $output, HttpResponse $accepted): void
{
    expect($refused->header('Location'))->toBeNull()
        ->and($refused->status)->toBeGreaterThanOrEqual(400)
        ->and($output)->toContain('kept settings')
        ->and($accepted->status)->toBe(200)
        ->and($accepted->body)->toContain('BookStack Full MCP preregistered test client');
}

function expectReplacedModuleFiles(Installation $installation, string $output, string $marker, string|false $settings, string|false $key): void
{
    $data = $installation->dataPath();
    expect($output)->not->toContain('created');
    expect($output)->toContain('Replacing existing module')
        ->toContain('kept settings')
        ->toContain('kept encryption key')
        ->and(is_file($marker))->toBeFalse()
        ->and(is_file($installation->moduleFolder() . '/bookstack-module.json'))->toBeTrue()
        ->and(hash_file('sha256', $data . '/settings.json'))->toBe($settings)
        ->and(hash_file('sha256', $data . '/encryption.key'))->toBe($key);
}

/**
 * @param array<array-key, mixed> $settings
 * @param Closure(): string $install
 * @param Closure(): HttpResponse $authorize
 */
function expectOtherNativeClientRejection(string $file, array $settings, Closure $install, Closure $authorize, string $refusal): HttpResponse
{
    // The client_id of the other preregistered client differs only by case.
    $settings['native_client_ids'] = [Fixtures::get()->webClient()->id];
    httpWriteSettings($file, $settings);

    expect($install)->toThrow(RuntimeException::class, $refusal);

    return $authorize();
}
