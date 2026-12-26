<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\CimdCache;
use BookStackFullMcp\Tests\Http\Support\CimdServer;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * The module keeps a validated client metadata document for 5 minutes in the
 * BookStack cache. It does not keep a refused document.
 */

function httpMetadataAuthorization(string $document): HttpResponse
{
    return Browser::signedIn('writer')->get(OAuth::authorizationUrl([
        'client_id' => Fixtures::get()->cimdClientId($document),
        'code_challenge' => OAuth::pkce()['challenge'],
    ]));
}

beforeEach(function (): void {
    CimdCache::forget(Fixtures::get()->cimdClientId('cached.json'));
});

it('reads a validated client metadata document once for several requests', function (): void {
    $before = CimdServer::reads('cached.json');
    $statuses = array_map(static fn (): int => httpMetadataAuthorization('cached.json')->status, range(1, 3));

    expect($statuses)->toBe([200, 200, 200])
        ->and(CimdServer::reads('cached.json') - $before)->toBe(1);
});

it('keeps a validated client metadata document for 5 minutes', function (): void {
    expect(httpMetadataAuthorization('cached.json')->status)->toBe(200)
        ->and(CimdCache::secondsLeft(Fixtures::get()->cimdClientId('cached.json')))->toBeGreaterThan(290)->toBeLessThanOrEqual(300);
});

it('reads the client metadata document again when its cache entry expires', function (): void {
    $clientId = Fixtures::get()->cimdClientId('cached.json');
    $before = CimdServer::reads('cached.json');

    expect(httpMetadataAuthorization('cached.json')->status)->toBe(200);
    CimdCache::expire($clientId);

    expect(httpMetadataAuthorization('cached.json')->status)->toBe(200)
        ->and(CimdServer::reads('cached.json') - $before)->toBe(2)
        ->and(CimdCache::secondsLeft($clientId))->toBeGreaterThan(290);
});

it('reads a refused client metadata document again at each request', function (): void {
    $before = CimdServer::reads('mismatch.json');

    httpMetadataAuthorization('mismatch.json');
    httpMetadataAuthorization('mismatch.json');

    expect(CimdServer::reads('mismatch.json') - $before)->toBe(2)
        ->and(CimdCache::files(Fixtures::get()->cimdClientId('mismatch.json')))->toBe([]);
});
