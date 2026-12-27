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

it('reads a validated client metadata document once for several requests', function (): void {
    $before = CimdServer::reads('cached.json');
    $statuses = array_map(static fn (): int => httpMetadataAuthorization('cached.json')->status, range(1, 3));

    expect($statuses)->toBe([200, 200, 200])
        ->and(CimdServer::readsAtLeast('cached.json', $before + 1) - $before)->toBe(1);
});

/**
 * Asks for the authorization of a client until a request starts and ends in
 * the same second of the clock. Gives this second and the expiry time of the
 * cached document. The module writes the document during the request, so it
 * computes the expiry time from this second.
 *
 * @return array{written: int, expires: int}
 */
function httpMetadataCachedInOneSecond(string $document): array
{
    $clientId = Fixtures::get()->cimdClientId($document);

    for ($attempt = 1; $attempt <= 5; ++$attempt) {
        // Starts 10 ms after the start of the next second.
        usleep(1_010_000 - (int) (fmod(microtime(true), 1.0) * 1_000_000));
        $started = (int) microtime(true);
        $status = httpMetadataAuthorization($document)->status;

        if ($status !== 200) {
            throw new RuntimeException(sprintf('The authorization request of %s gave HTTP %d.', $document, $status));
        }

        if ((int) microtime(true) === $started) {
            return ['written' => $started, 'expires' => CimdCache::expiresAt($clientId)];
        }

        CimdCache::expire($clientId);
    }

    throw new RuntimeException('No authorization request ended in the second where it started.');
}

it('keeps a validated client metadata document for exactly 5 minutes', function (): void {
    $entry = httpMetadataCachedInOneSecond('cached.json');

    expect($entry['expires'] - $entry['written'])->toBe(300);
});

it('reads the client metadata document again when its cache entry expires', function (): void {
    $clientId = Fixtures::get()->cimdClientId('cached.json');
    $before = CimdServer::reads('cached.json');

    expect(httpMetadataAuthorization('cached.json')->status)->toBe(200);
    CimdCache::expire($clientId);

    expect(httpMetadataAuthorization('cached.json')->status)->toBe(200)
        ->and(CimdServer::readsAtLeast('cached.json', $before + 2) - $before)->toBe(2)
        ->and(CimdCache::secondsLeft($clientId))->toBeGreaterThan(290);
});

it('reads a refused client metadata document again at each request', function (): void {
    $before = CimdServer::reads('mismatch.json');

    httpMetadataAuthorization('mismatch.json');
    httpMetadataAuthorization('mismatch.json');

    expect(CimdServer::readsAtLeast('mismatch.json', $before + 2) - $before)->toBe(2)
        ->and(CimdCache::files(Fixtures::get()->cimdClientId('mismatch.json')))->toBe([]);
});
