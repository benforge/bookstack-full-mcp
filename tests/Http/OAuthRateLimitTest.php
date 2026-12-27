<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\CimdCache;
use BookStackFullMcp\Tests\Http\Support\CimdServer;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Form;
use BookStackFullMcp\Tests\Http\Support\Html;
use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Script;

/*
 * The module limits the OAuth routes to 30 requests per minute for each client
 * address. Each test sends its requests from its own loopback address.
 *
 * The client of these requests has a document that the module refuses, so the
 * module reads the document again for each request that it does not limit.
 */

const OAUTH_LIMIT_DOCUMENT = 'mismatch.json';

function httpOAuthTokenRequest(): HttpResponse
{
    return OAuth::exchange('not-a-code', OAuth::pkce()['verifier'], ['client_id' => Fixtures::get()->cimdClientId(OAUTH_LIMIT_DOCUMENT)]);
}

function httpOAuthRevokeRequest(): HttpResponse
{
    return OAuth::revoke('not-a-token', 'access_token', Fixtures::get()->cimdClientId(OAUTH_LIMIT_DOCUMENT));
}

function httpOAuthAuthorizeRequest(): HttpResponse
{
    return Browser::signedIn('writer')->get(OAuth::authorizationUrl([
        'client_id' => Fixtures::get()->cimdClientId(OAUTH_LIMIT_DOCUMENT),
        'code_challenge' => OAuth::pkce()['challenge'],
    ]));
}

/**
 * A consent decision without a pending authorization: the module answers 400
 * when the limit lets it through.
 */
function httpOAuthDecisionRequest(): HttpResponse
{
    /** @var string|null $token */
    static $token = null;
    $browser = Browser::signedIn('writer');
    $token ??= Html::csrfToken($browser->get(Fixtures::get()->baseUrl() . '/')->body);

    return $browser->post(OAuth::endpoint('authorization_endpoint'), ['_token' => $token, 'decision' => 'approve']);
}

/**
 * Sends 30 requests, then a 31st one, from the address of the test. Then sends
 * one more request from another address.
 *
 * @param callable(): HttpResponse $send
 *
 * @return array{statuses: list<int>, limited: HttpResponse, limitedReads: int, other: HttpResponse}
 */
function httpOAuthLimitRun(callable $send): array
{
    $statuses = [];

    for ($request = 1; $request <= 30; ++$request) {
        $statuses[] = $send()->status;
    }

    $reads = CimdServer::reads(OAUTH_LIMIT_DOCUMENT);
    $limited = $send();
    $limitedReads = CimdServer::reads(OAUTH_LIMIT_DOCUMENT) - $reads;

    Http::useNewSourceAddress();

    return ['statuses' => $statuses, 'limited' => $limited, 'limitedReads' => $limitedReads, 'other' => $send()];
}

/**
 * @param array{statuses: list<int>, limited: HttpResponse, limitedReads: int, other: HttpResponse} $run
 */
function expectOAuthLimit(array $run): void
{
    $retryAfter = $run['limited']->header('Retry-After');

    expect($run['statuses'])->not->toContain(429)
        ->and($run['limited']->status)->toBe(429)
        ->and($retryAfter)->toMatch('/^[1-9][0-9]*$/')
        ->and((int) $retryAfter)->toBeLessThanOrEqual(60)
        ->and($run['limitedReads'])->toBe(0)
        ->and($run['other']->status)->not->toBe(429);
}

it('answers 429 with Retry-After to the 31st token request of one address in a minute, without reading the client metadata', function (): void {
    $before = CimdServer::reads(OAUTH_LIMIT_DOCUMENT);
    $run = httpOAuthLimitRun(httpOAuthTokenRequest(...));

    expectOAuthLimit($run);

    // The 30 requests under the limit and the request of the other address
    // each read the document.
    expect(CimdServer::readsAtLeast(OAUTH_LIMIT_DOCUMENT, $before + 31) - $before)->toBe(31);
});

it('answers 429 with Retry-After to the 31st revocation request of one address in a minute', function (): void {
    expectOAuthLimit(httpOAuthLimitRun(httpOAuthRevokeRequest(...)));
});

it('answers 429 with Retry-After to the 31st authorization request of one address in a minute, without reading the client metadata', function (): void {
    $before = CimdServer::reads(OAUTH_LIMIT_DOCUMENT);
    $run = httpOAuthLimitRun(httpOAuthAuthorizeRequest(...));

    expectOAuthLimit($run);
    expect(CimdServer::readsAtLeast(OAUTH_LIMIT_DOCUMENT, $before + 31) - $before)->toBe(31);
});

/**
 * Start with an empty cache so each consent page reads the document.
 * Wait for its log line before counting reads for the decision.
 * Clear the cache again to remove the document and reset the request count.
 */
function httpOAuthPendingDecision(): Form
{
    CimdCache::clear();
    $before = CimdServer::reads('client.json');
    $page = Browser::signedIn('writer')->get(OAuth::authorizationUrl(['code_challenge' => OAuth::pkce()['challenge']]));
    $form = Html::decisionForm($page->body, 'approve') ?? throw new RuntimeException(sprintf('No consent form (HTTP %d).', $page->status));
    expect(CimdServer::readsAtLeast('client.json', $before + 1) - $before)->toBe(1);
    CimdCache::clear();

    return $form;
}

it('reads the client metadata for a pending consent decision under the limit, and answers 429 without a read above it', function (): void {
    $form = httpOAuthPendingDecision();
    $reads = CimdServer::reads('client.json');
    $accepted = Browser::signedIn('writer')->submit($form);
    $acceptedReads = CimdServer::readsAtLeast('client.json', $reads + 1) - $reads;

    $form = httpOAuthPendingDecision();
    for ($request = 1; $request <= 30; ++$request) {
        httpOAuthRevokeRequest();
    }

    $reads = CimdServer::reads('client.json');
    $limited = Browser::signedIn('writer')->submit($form);

    expect($accepted->status)->toBe(302)
        ->and($accepted->locationQuery()['code'] ?? null)->toBeString()
        ->and($acceptedReads)->toBe(1)
        ->and($limited->status)->toBe(429)
        ->and($limited->header('Retry-After'))->toMatch('/^[1-9][0-9]*$/')
        ->and(CimdServer::reads('client.json') - $reads)->toBe(0);
});

it('counts the requests of one address on all the OAuth routes together', function (): void {
    for ($request = 1; $request <= 10; ++$request) {
        httpOAuthTokenRequest();
        httpOAuthRevokeRequest();
        httpOAuthAuthorizeRequest();
    }

    expect(httpOAuthDecisionRequest()->status)->toBe(429);
});

it('lets exactly 30 of 60 simultaneous requests of one address through when several PHP workers serve them', function (): void {
    $request = ['POST', OAuth::endpoint('revocation_endpoint'), ['Accept' => 'application/json'], [
        'token' => 'not-a-token',
        'token_type_hint' => 'access_token',
        'client_id' => Fixtures::get()->preregisteredClient()->id,
    ]];

    // The instance has 4 PHP workers, which use the file cache of BookStack.
    $responses = Http::parallel(array_fill(0, 60, $request));
    $limited = array_values(array_filter($responses, static fn (HttpResponse $response): bool => $response->status === 429));
    $retryAfter = array_map(static fn (HttpResponse $response): string => (string) $response->header('Retry-After'), $limited);
    $statuses = array_count_values(array_map(static fn (HttpResponse $response): int => $response->status, $responses));

    // The revocation controller answers 200 to an unknown token.
    expect($statuses)->toBe([200 => 30, 429 => 30])
        ->and($retryAfter)->each->toMatch('/^[1-9][0-9]*$/');
});

it('answers 429 with Retry-After 1, without the controller, when the module cannot write the count of the address', function (): void {
    $address = Http::useNewSourceAddress();
    $before = CimdServer::reads(OAUTH_LIMIT_DOCUMENT);

    // A folder in the place of the cache file of the count makes each write
    // of the count fail.
    $entry = CimdCache::path(httpOAuthLimitKey($address));
    mkdir($entry, 0o700, true);
    $log = Fixtures::get()->instancePath() . '/storage/logs/laravel.log';
    clearstatcache(true, $log);
    $logSize = is_file($log) ? (int) filesize($log) : 0;

    try {
        $response = httpOAuthTokenRequest();
    } finally {
        rmdir($entry);
    }

    clearstatcache(true, $log);
    expect($response->status)->toBe(429)
        ->and($response->header('Retry-After'))->toBe('1')
        ->and(CimdServer::reads(OAUTH_LIMIT_DOCUMENT))->toBe($before)
        ->and((string) file_get_contents($log, offset: $logSize))->toContain(basename($entry) . '): Failed to open stream: Is a directory');
});

it('answers 429 with Retry-After when the count of the address stays locked for longer than 1 s', function (): void {
    $address = Http::useNewSourceAddress();
    $before = CimdServer::reads(OAUTH_LIMIT_DOCUMENT);
    Script::run('hold-limit-lock.php', [Fixtures::get()->instancePath(), $address]);

    $started = microtime(true);
    $response = httpOAuthTokenRequest();
    $elapsed = microtime(true) - $started;

    // The module waits 1 s for the lock, then refuses the request.
    expect($response->status)->toBe(429)
        ->and($response->header('Retry-After'))->toBe('1')
        ->and($elapsed)->toBeGreaterThan(0.95)->toBeLessThan(1.9)
        ->and(CimdServer::reads(OAUTH_LIMIT_DOCUMENT))->toBe($before);
});

function httpOAuthLimitKey(string $address): string
{
    return 'bookstack-full-mcp:oauth-limit:' . hash('sha256', $address);
}

/**
 * Writes the request count of a new address in the BookStack cache, then
 * sends a token request from this address. Tries again until the request
 * starts and ends in the same second of the clock. The entry stays in the
 * cache for 1 h, also after the end of its window: the file store computes
 * the expiry time of an entry from its own reading of the clock.
 *
 * @return array{second: int, key: string, response: HttpResponse, readsBefore: int}
 */
function httpOAuthLimitAfterEntry(int $hits, int $resetsIn): array
{
    $key = httpOAuthLimitKey(Http::useNewSourceAddress());

    for ($attempt = 1; $attempt <= 5; ++$attempt) {
        // Wait for earlier transfers outside the second that we measure.
        $reads = CimdServer::reads(OAUTH_LIMIT_DOCUMENT);
        // Starts 10 ms after the start of the next second.
        usleep(1_010_000 - (int) (fmod(microtime(true), 1.0) * 1_000_000));
        $second = (int) microtime(true);
        CimdCache::put($key, [$hits, $second + $resetsIn], $second + 3600);
        $response = httpOAuthTokenRequest();

        if ((int) microtime(true) === $second) {
            return ['second' => $second, 'key' => $key, 'response' => $response, 'readsBefore' => $reads];
        }
    }

    throw new RuntimeException('No token request ended in the second where it started.');
}

it('opens a new window of 60 s when the count of the address outlives the end of its window', function (int $hits, int $resetsIn): void {
    $run = httpOAuthLimitAfterEntry($hits, $resetsIn);

    // The token controller reads the client metadata document.
    expect($run['response']->status)->not->toBe(429)
        ->and(CimdServer::readsAtLeast(OAUTH_LIMIT_DOCUMENT, $run['readsBefore'] + 1) - $run['readsBefore'])->toBe(1)
        ->and(CimdCache::entry($run['key']))->toBe(['expires' => $run['second'] + 60, 'value' => [1, $run['second'] + 60]]);
})->with([
    '30 requests, window ends now' => [30, 0],
    '30 requests, window ended 5 s ago' => [30, -5],
    '29 requests, window ends now' => [29, 0],
    '29 requests, window ended 5 s ago' => [29, -5],
]);

it('answers 429 with Retry-After 1 to a request in the last second of a window with 30 requests', function (): void {
    $run = httpOAuthLimitAfterEntry(30, 1);

    expect($run['response']->status)->toBe(429)
        ->and($run['response']->header('Retry-After'))->toBe('1')
        ->and(CimdServer::reads(OAUTH_LIMIT_DOCUMENT) - $run['readsBefore'])->toBe(0)
        ->and(CimdCache::entry($run['key']))->toBe(['expires' => $run['second'] + 3600, 'value' => [30, $run['second'] + 1]]);
});
