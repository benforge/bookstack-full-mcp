<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\CimdCache;
use BookStackFullMcp\Tests\Http\Support\CimdServer;
use BookStackFullMcp\Tests\Http\Support\Client;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\TokenSet;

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

it('exchanges a code without reading the expired client document', function (): void {
    $code = OAuth::code('writer', OAuth::READ);
    CimdCache::expire(Fixtures::get()->cimdClientId());
    $before = CimdServer::reads('client.json');

    $response = OAuth::exchange($code['code'], $code['verifier']);

    expect($response->status)->toBe(200)
        ->and($response->json())->toHaveKeys(['access_token', 'refresh_token'])
        ->and(CimdServer::reads('client.json'))->toBe($before);
});

it('rotates both tokens without reading the expired client document', function (): void {
    $client = new Client(Fixtures::get()->cimdClientId('cached.json'), Fixtures::get()->cimdClient()->redirectUri);
    $tokens = OAuth::issue('writer', OAuth::READ, $client);
    CimdCache::expire($client->id);
    $before = CimdServer::reads('cached.json');

    $response = OAuth::refresh($tokens->refreshToken, ['client_id' => $client->id]);

    expect($response->status)->toBe(200);
    $rotated = TokenSet::from($response->json());
    expect($rotated->accessToken)->not->toBe($tokens->accessToken)
        ->and($rotated->refreshToken)->not->toBe($tokens->refreshToken)
        ->and(CimdServer::reads('cached.json'))->toBe($before);
});

it('refuses a code from another client without reading either document', function (): void {
    $code = OAuth::code('writer', OAuth::READ);
    CimdCache::clear();
    $before = CimdServer::reads('client.json');
    $other = CimdServer::reads('cached.json');

    $response = OAuth::exchange($code['code'], $code['verifier'], ['client_id' => Fixtures::get()->cimdClientId('cached.json')]);

    expect($response->status)->toBe(400)
        ->and(CimdServer::reads('client.json'))->toBe($before)
        ->and(CimdServer::reads('cached.json'))->toBe($other)
        ->and($response->json())->toMatchArray(['error' => 'invalid_grant', 'hint' => 'The authorization code belongs to another client.']);
});

it('refuses a token request from an unlisted origin without reading the document', function (): void {
    $clientId = str_replace('127.0.0.1', 'localhost', Fixtures::get()->cimdClientId());
    $before = CimdServer::reads('client.json');

    $response = OAuth::exchange('not-a-code', OAuth::pkce()['verifier'], ['client_id' => $clientId]);

    expect($response->status)->toBe(401)
        ->and($response->json())->toMatchArray(['error' => 'invalid_client'])
        ->and(CimdServer::reads('client.json'))->toBe($before);
});
