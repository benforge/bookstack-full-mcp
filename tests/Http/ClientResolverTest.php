<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\CimdCache;
use BookStackFullMcp\Tests\Http\Support\CimdServer;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * The module checks a cached client metadata document again at each use. A
 * cached copy that no longer passes the checks, for example after a change
 * of the settings, is not used: the module reads the document again.
 */

it('reads the client metadata document again when its cached copy no longer passes the checks', function (): void {
    $clientId = Fixtures::get()->cimdClientId('cached.json');
    $key = 'bookstack-full-mcp:client-metadata:' . hash('sha256', $clientId);
    $stale = (string) json_encode([
        'client_id' => Fixtures::get()->cimdClientId('client.json'),
        'client_name' => 'Stale copy',
        'redirect_uris' => ['https://client.example.test/callback'],
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    CimdCache::put($key, $stale, time() + 300);
    $before = CimdServer::reads('cached.json');

    $response = Browser::signedIn('writer')->get(OAuth::authorizationUrl([
        'client_id' => $clientId,
        'code_challenge' => OAuth::pkce()['challenge'],
    ]));
    $cached = CimdCache::entry($key)['value'] ?? null;

    expect($response->status)->toBe(200)
        ->and($response->body)->not->toContain('Stale copy')
        ->and(CimdServer::readsAtLeast('cached.json', $before + 1) - $before)->toBe(1)
        ->and(is_string($cached) ? json_decode($cached, true, flags: JSON_THROW_ON_ERROR)['client_id'] ?? null : null)->toBe($clientId);
});
