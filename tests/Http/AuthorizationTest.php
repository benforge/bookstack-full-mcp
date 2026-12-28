<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\CimdCache;
use BookStackFullMcp\Tests\Http\Support\CimdServer;
use BookStackFullMcp\Tests\Http\Support\Client;
use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Html;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\LogLines;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/**
 * A refused authorization request issues no code. It may answer with an error
 * page, or redirect to the redirect URI of the client with an error and the issuer.
 */
function expectRefusedAuthorization(HttpResponse $response, ?string $error = null, ?Client $client = null): void
{
    $client ??= Fixtures::get()->cimdClient();
    $location = $response->header('Location');
    $query = $response->locationQuery();

    if ($location === null) {
        expect($response->status)->toBeGreaterThanOrEqual(400)->toBeLessThan(500);

        return;
    }

    expect($location)->toStartWith($client->redirectUri . '?')
        ->and($query)->not->toHaveKey('code')
        ->and($query['iss'] ?? null)->toBe(Fixtures::get()->baseUrl());

    if ($error !== null) {
        expect($query['error'] ?? null)->toBe($error);
    }
}

/**
 * An error page without a redirect: the server could not trust the client or its redirect URI.
 */
function expectErrorPage(HttpResponse $response): void
{
    expect($response->header('Location'))->toBeNull()
        ->and($response->status)->toBeGreaterThanOrEqual(400)->toBeLessThan(500);
}

/**
 * @return array{url: string, verifier: string, state: string}
 */
function httpAuthorizationRequest(string $scope = OAuth::READ, ?Client $client = null): array
{
    $pkce = OAuth::pkce();
    $state = bin2hex(random_bytes(8));

    return [
        'url' => OAuth::authorizationUrl(['scope' => $scope, 'state' => $state, 'code_challenge' => $pkce['challenge']], $client),
        'verifier' => $pkce['verifier'],
        'state' => $state,
    ];
}

/**
 * @param array<string, string|null> $overrides
 */
function httpAuthorizationWith(array $overrides): HttpResponse
{
    return Browser::signedIn('writer')->get(OAuth::authorizationUrl($overrides + ['code_challenge' => OAuth::pkce()['challenge']]));
}

it('identifies a CIMD client served over HTTPS and returns the code with the state and the issuer', function (): void {
    $client = Fixtures::get()->cimdClient();
    $request = httpAuthorizationRequest();
    $authorization = OAuth::authorize('writer', $request['url']);
    $query = $authorization->response->locationQuery();

    expect($client->id)->toStartWith('https://')
        ->and($authorization->response->status)->toBe(302)
        ->and($authorization->response->header('Location'))->toStartWith($client->redirectUri . '?')
        ->and($query['code'] ?? null)->toBeString()
        ->and($query['state'] ?? null)->toBe($request['state'])
        ->and($query['iss'] ?? null)->toBe(Fixtures::get()->baseUrl())
        ->and($authorization->consentPage)->toContain('BookStack Full MCP test client')->toContain('mcp:read');
    expect($authorization->consentPage)->not->toContain('mcp:write');
});

it('identifies a preregistered client and accepts its localhost loopback redirect URI on another port', function (): void {
    $client = Fixtures::get()->preregisteredClient();
    $request = httpAuthorizationRequest(OAuth::READ, $client);
    $authorization = OAuth::authorize('writer', $request['url']);
    $code = OAuth::callback($authorization->response);
    $exchange = OAuth::exchange($code, $request['verifier'], [], $client);

    expect($client->redirectUri)->toStartWith('http://localhost:')
        ->and($authorization->response->header('Location'))->toStartWith($client->redirectUri . '?')
        ->and($authorization->consentPage)->toContain('BookStack Full MCP preregistered test client')
        ->and($exchange->status)->toBe(200)
        ->and(Json::get($exchange->json(), 'scope'))->toBe(OAuth::READ);
});

it('accepts any port on a loopback redirect URI and keeps the rest of the URI exact', function (string $redirectUri, bool $accepted): void {
    $client = Fixtures::get()->cimdClient()->withRedirectUri($redirectUri);
    $response = Browser::signedIn('writer')->get(httpAuthorizationRequest(OAuth::READ, $client)['url']);

    if ($accepted) {
        expect($response->status)->toBe(200)
            ->and(Html::decisionForm($response->body, 'approve'))->not->toBeNull();

        return;
    }

    expectErrorPage($response);
})->with([
    'another loopback port' => ['http://127.0.0.1:61001/callback', true],
    'another loopback path' => ['http://127.0.0.1:61001/elsewhere', false],
    'HTTPS on the loopback address' => ['https://127.0.0.1:61001/callback', false],
    'the exact HTTPS redirect URI' => ['https://client.example.test/callback', true],
    'another port on the HTTPS redirect URI' => ['https://client.example.test:8443/callback', false],
    'an unregistered host' => ['https://attacker.example.test/callback', false],
]);

it('refuses client metadata that is not served over HTTPS', function (): void {
    expectErrorPage(httpAuthorizationWith([
        'client_id' => str_replace('https://', 'http://', Fixtures::get()->cimdClientId()),
    ]));
});

it('refuses client metadata of a native client with a plain HTTP redirect URI outside loopback, for each of its redirect URIs', function (string $redirectUri): void {
    $client = new Client(Fixtures::get()->cimdClientId('plain-http.json'), $redirectUri);

    expectErrorPage(Browser::signedIn('writer')->get(httpAuthorizationRequest(OAuth::READ, $client)['url']));
    expect(httpLastRefusal('plain-http.json'))->toContain('redirect_uris');
})->with([
    'the plain HTTP redirect URI' => ['http://client.example.test/callback'],
    'its loopback redirect URI' => ['http://127.0.0.1:53682/callback'],
]);

it('refuses the plain HTTP loopback exception to a client that the settings do not list as native, for each of its redirect URIs', function (string $document, string $redirectUri): void {
    $client = new Client(Fixtures::get()->cimdClientId($document), $redirectUri);

    expectErrorPage(Browser::signedIn('writer')->get(httpAuthorizationRequest(OAuth::READ, $client)['url']));
    expect(httpLastRefusal($document))->toContain('redirect_uris');
})->with([
    'a web client, its loopback redirect URI' => ['web.json', 'http://127.0.0.1:53682/callback'],
    'a web client, its exact loopback redirect URI' => ['web.json', 'http://127.0.0.1/callback'],
    'a web client, its HTTPS redirect URI' => ['web.json', 'https://client.example.test/callback'],
    'a document that says it is native' => ['self-native.json', 'http://127.0.0.1:53682/callback'],
    'a client_id that differs from a native one only by case' => ['Client.json', 'http://127.0.0.1:53682/callback'],
]);

it('accepts the exact HTTPS redirect URI of a web client and refuses a loopback redirect URI for it', function (bool $preregistered, string $redirectUri, bool $accepted): void {
    $client = $preregistered ? Fixtures::get()->webClient() : new Client(Fixtures::get()->cimdClientId('web-https.json'), $redirectUri);
    $response = Browser::signedIn('writer')->get(httpAuthorizationRequest(OAuth::READ, $client->withRedirectUri($redirectUri))['url']);

    if ($accepted) {
        expect($response->status)->toBe(200)
            ->and(Html::decisionForm($response->body, 'approve'))->not->toBeNull();

        return;
    }

    expectErrorPage($response);
})->with([
    'client metadata, the exact HTTPS redirect URI' => [false, 'https://client.example.test/callback', true],
    'client metadata, a loopback redirect URI' => [false, 'http://127.0.0.1:53682/callback', false],
    'a preregistered client, the exact HTTPS redirect URI' => [true, 'https://client.example.test/callback', true],
    'a preregistered client, the loopback redirect URI of the native client' => [true, 'http://localhost:49152/callback', false],
    'a preregistered client, an exact loopback redirect URI' => [true, 'http://localhost/callback', false],
]);

it('refuses client metadata whose client_id is not its own URL', function (): void {
    expectErrorPage(httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId('mismatch.json')]));
});

it('refuses client metadata that asks for a confidential client', function (): void {
    expectErrorPage(httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId('confidential.json')]));
});

function httpBookStackLog(): string
{
    return Fixtures::get()->instancePath() . '/storage/logs/laravel.log';
}

/**
 * The size of a log file at the start of the current test. The instance keeps
 * its logs between tests, so an earlier line must not count.
 *
 * @param array<string, int>|null $start The sizes of the log files at the start of the test.
 */
function httpLogStart(string $path, ?array $start = null): int
{
    /** @var array<string, int> $sizes */
    static $sizes = [];
    if ($start !== null) {
        $sizes = $start;
    }

    return $sizes[$path] ?? 0;
}

/**
 * The lines that a log file got since the start of the current test.
 *
 * @return list<string>
 */
function httpLinesOfTest(string $path): array
{
    return LogLines::after($path, httpLogStart($path));
}

beforeEach(function (): void {
    $sizes = [];
    foreach ([httpBookStackLog(), CimdServer::log()] as $path) {
        clearstatcache(true, $path);
        $sizes[$path] = is_file($path) ? (int) filesize($path) : 0;
    }

    httpLogStart('', $sizes);
});

/**
 * The last log line of the HTTPS metadata server of the checks for a document
 * in the current test. Waits for the line.
 *
 * @return array<mixed>
 */
function httpLastCimdTransferLine(string $document): array
{
    return CimdServer::lastTransfer(CimdServer::log(), httpLogStart(CimdServer::log()), $document);
}

/**
 * The last transfer of a document by the HTTPS metadata server of the checks.
 *
 * @return array{declared_size: bool, body_bytes_sent: int, complete: bool}
 */
function httpLastCimdTransfer(string $document): array
{
    $found = httpLastCimdTransferLine($document);

    return [
        'declared_size' => Json::get($found, 'declared_size') === true,
        'body_bytes_sent' => Json::int($found, 'body_bytes_sent'),
        'complete' => Json::get($found, 'complete') === true,
    ];
}

/**
 * The Accept-Encoding of the last request for a document and the content
 * coding of the response, as the HTTPS metadata server of the checks logs them.
 *
 * @return array{accept_encoding: mixed, content_encoding: mixed}
 */
function httpLastCimdCodings(string $document): array
{
    $found = httpLastCimdTransferLine($document);

    return ['accept_encoding' => $found['accept_encoding'] ?? null, 'content_encoding' => $found['content_encoding'] ?? null];
}

/**
 * The log line of the last refusal of a document by the module, with its reason.
 */
function httpLastRefusal(string $document): string
{
    return httpLastRefusalOf(Fixtures::get()->cimdClientId($document));
}

/**
 * The log line of the last refusal of a client by the module. The line gives
 * the origin and the path of the client_id.
 */
function httpLastRefusalOf(string $originAndPath): string
{
    $client = json_encode($originAndPath, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $reason = null;

    foreach (httpLinesOfTest(httpBookStackLog()) as $line) {
        if (str_contains($line, 'BookStack Full MCP: client refused') && str_contains($line, '"client":' . $client)) {
            $reason = $line;
        }
    }

    expect($reason)->not->toBeNull('The module logged no refusal of ' . $originAndPath);

    return (string) $reason;
}

/**
 * The body bytes that the stream returned to the client of the module for a
 * refused document. The module counts them and logs them with the reason of
 * the refusal. Unlike the server counter, this count excludes the bytes that
 * stay in the network, TLS and PHP stream buffers.
 */
function httpClientBytesRead(string $document): int
{
    $reason = httpLastRefusal($document);

    if (preg_match('/the client read (\d+) bytes/', $reason, $match) !== 1) {
        throw new RuntimeException('The refusal gives no count of the bytes read: ' . $reason);
    }

    return (int) $match[1];
}

it('reads client metadata of exactly 5120 bytes', function (): void {
    $response = httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId('limit.json')]);

    expect($response->status)->toBe(200)
        ->and(Html::decisionForm($response->body, 'approve'))->not->toBeNull()
        ->and(httpLastCimdTransfer('limit.json'))->toBe(['declared_size' => true, 'body_bytes_sent' => 5120, 'complete' => true]);
});

it('refuses client metadata of 5121 bytes', function (): void {
    expectErrorPage(httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId('over-limit.json')]));
    expect(httpLastCimdTransfer('over-limit.json'))->toBe(['declared_size' => true, 'body_bytes_sent' => 5121, 'complete' => true])
        ->and(httpClientBytesRead('over-limit.json'))->toBe(5121);
});

it('stops reading oversized client metadata without a declared size during the transfer', function (): void {
    expectErrorPage(httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId('oversized.json')]));
    $transfer = httpLastCimdTransfer('oversized.json');

    // The client of the module read the limit plus one byte, no more.
    expect(httpClientBytesRead('oversized.json'))->toBe(5121);

    // The server could send more than the limit into the network buffers,
    // then the client closed the connection before the end of the 32 MiB body.
    expect($transfer['declared_size'])->toBeFalse()
        ->and($transfer['body_bytes_sent'])->toBeGreaterThan(5120)
        ->and($transfer['body_bytes_sent'])->toBeLessThan(32 * 1024 * 1024)
        ->and($transfer['complete'])->toBeFalse();
});

it('reads client metadata whose body stops for 1 s, within the response timeout', function (): void {
    $started = microtime(true);
    $response = httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId('slow-in-budget.json')]);

    expect($response->status)->toBe(200)
        ->and(Html::decisionForm($response->body, 'approve'))->not->toBeNull()
        ->and(microtime(true) - $started)->toBeGreaterThan(1.0)
        ->and(httpLastCimdTransfer('slow-in-budget.json'))->toMatchArray(['declared_size' => false, 'complete' => true]);
});

it('refuses client metadata whose last read starts before the response timeout and ends after it', function (): void {
    $started = microtime(true);
    expectErrorPage(httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId('slow-end.json')]));
    $elapsed = microtime(true) - $started;

    // The server sends parts of the body at 0 s and 3 s, then the last bytes
    // and the end of the stream at 7 s. The last read of the client starts
    // at 3 s and gets only the time left of the 5 s timeout, so the client
    // stops at 5 s and refuses the document.
    expect(httpLastRefusal('slow-end.json'))->toContain('the document takes longer than the response timeout')
        ->and($elapsed)->toBeGreaterThan(4.5)->toBeLessThan(6.5);
});

it('refuses client metadata whose response headers come after the response timeout', function (): void {
    $started = microtime(true);
    expectErrorPage(httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId('slow-headers.json')]));

    // The server sends the headers at 6 s. The client stops waiting at 5 s.
    expect(httpLastRefusal('slow-headers.json'))->toContain('the document takes longer than the response timeout')
        ->and(microtime(true) - $started)->toBeGreaterThan(4.5);
});

it('refuses client metadata whose response headers end after the response timeout, also when each read gets data in time', function (): void {
    $started = microtime(true);
    expectErrorPage(httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId('dripping-headers.json')]));
    $elapsed = microtime(true) - $started;

    // The server sends one header line per second, for 11 s. The client stops at 5 s.
    expect(httpLastRefusal('dripping-headers.json'))->toContain('the document takes longer than the response timeout')
        ->and($elapsed)->toBeGreaterThan(4.5)->toBeLessThan(6.0);
});

/**
 * The events that the slow metadata server of the checks logged after the
 * given size of its log (tests/Http/bin/cimd-slow-server.php).
 *
 * @return list<array<mixed>>
 */
function httpSlowCimdEvents(int $from): array
{
    $log = Fixtures::get()->runPath() . '/cimd-slow-transfers.jsonl';
    clearstatcache(true, $log);
    $lines = preg_split('/\R/', is_file($log) ? (string) file_get_contents($log, offset: $from) : '', flags: PREG_SPLIT_NO_EMPTY);
    $events = [];

    foreach ($lines === false ? [] : $lines as $line) {
        $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $events[] = is_array($event) ? $event : [];
    }

    return $events;
}

it('refuses client metadata within 6 s when the TCP connection and the TLS handshake end late and the headers come slowly', function (): void {
    $log = Fixtures::get()->runPath() . '/cimd-slow-transfers.jsonl';
    clearstatcache(true, $log);
    $from = is_file($log) ? (int) filesize($log) : 0;
    $fields = OAuth::exchangeFields('not-a-code', OAuth::pkce()['verifier'], ['client_id' => Fixtures::get()->otherCimdClientId('slow_cimd')]);
    $endpoint = OAuth::endpoint('token_endpoint');

    // The server frees its accept queue 3.5 s after the trigger, so the TCP
    // connection ends about 4 s after the start. The TLS handshake starts 4 s
    // later, then the header lines come one per second. The 5 s timeout
    // counts from the start of the connection. The token request reads the
    // document as the authorization request does.
    touch(Fixtures::get()->runPath() . '/cimd-slow.trigger');
    $started = microtime(true);
    $response = Http::send('POST', $endpoint, ['Accept' => 'application/json'], $fields);
    $elapsed = microtime(true) - $started;
    $accepted = array_values(array_filter(httpSlowCimdEvents($from), static fn (array $event): bool => ($event['event'] ?? null) === 'accepted'));

    expectErrorPage($response);
    expect($elapsed)->toBeGreaterThan(4.5)->toBeLessThan(6.0)
        ->and(httpLastRefusalOf(Fixtures::get()->otherCimdClientId('slow_cimd')))->toContain('the document takes longer than the response timeout')
        ->and($accepted)->toHaveCount(1)
        ->and($accepted[0]['seconds_after_trigger'] ?? 0)->toBeGreaterThanOrEqual(3.5);
});

it('refuses incomplete client metadata, logs a stable reason and keeps nothing in the cache', function (string $document, string $reason): void {
    $before = CimdServer::reads($document);
    expectErrorPage(httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId($document)]));

    expect(CimdServer::readsAtLeast($document, $before + 1))->toBeGreaterThan($before)
        ->and(httpLastRefusal($document))->toContain('"reason":"Invalid client metadata: ' . $reason . '."')
        ->and(CimdCache::files(Fixtures::get()->cimdClientId($document)))->toBe([]);
})->with([
    'a body shorter than its Content-Length' => ['short-body.json', 'the response ends before the end of the document'],
    'the chunked transfer coding without its last chunk' => ['unterminated-chunked.json', 'the response ends before the end of the document'],
    'neither Content-Length nor the chunked transfer coding' => ['undelimited.json', 'the response has neither a Content-Length nor the chunked transfer coding'],
]);

it('reads client metadata sent with the chunked transfer coding', function (): void {
    $response = httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId('chunked.json')]);

    expect($response->status)->toBe(200)
        ->and(Html::decisionForm($response->body, 'approve'))->not->toBeNull()
        ->and(httpLastCimdTransfer('chunked.json'))->toMatchArray(['declared_size' => false, 'complete' => true]);
});

it('asks for client metadata without a content coding and reads it from an origin that also offers gzip', function (): void {
    $response = httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId('negotiated.json')]);

    // The server sends gzip to a request that accepts it, and to a request
    // without Accept-Encoding. It sends the plain JSON only for identity.
    expect(httpLastCimdCodings('negotiated.json'))->toBe(['accept_encoding' => 'identity', 'content_encoding' => null])
        ->and($response->status)->toBe(200)
        ->and(Html::decisionForm($response->body, 'approve'))->not->toBeNull()
        ->and(httpLastCimdTransfer('negotiated.json'))->toMatchArray(['complete' => true]);
});

it('refuses client metadata with a Content-Encoding header, keeps nothing in the cache and closes the connection before the body', function (string $document, string $coding): void {
    expectErrorPage(httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId($document)]));

    // The server waits up to 2 s for the client to close the connection
    // before it sends the body. The client closed it after the headers.
    expect(httpLastRefusal($document))->toContain('the document has a content coding, but the client asks for none')
        ->and(httpLastCimdCodings($document))->toBe(['accept_encoding' => 'identity', 'content_encoding' => $coding])
        ->and(httpLastCimdTransfer($document))->toBe(['declared_size' => true, 'body_bytes_sent' => 0, 'complete' => false])
        ->and(CimdCache::files(Fixtures::get()->cimdClientId($document)))->toBe([]);
})->with([
    'gzip' => ['gzip.json', 'gzip'],
    'deflate' => ['deflate.json', 'deflate'],
    'an empty Content-Encoding header' => ['empty-coding.json', ''],
]);

it('does not follow a redirect of the client metadata URL', function (): void {
    $before = CimdServer::reads('redirect.json');
    $targets = CimdServer::reads('redirect-target.json');

    expectErrorPage(httpAuthorizationWith(['client_id' => Fixtures::get()->cimdClientId('redirect.json')]));
    expect(CimdServer::readsAtLeast('redirect.json', $before + 1))->toBeGreaterThan($before)
        ->and(CimdServer::reads('redirect-target.json'))->toBe($targets);
});

/**
 * The number of transfers by the HTTPS metadata server that nothing trusts.
 * The log keeps the transfers of earlier tests and runs on the same instance.
 */
function httpCimdUntrustedTransferCount(): int
{
    $file = Fixtures::get()->runPath() . '/cimd-untrusted-transfers.jsonl';

    return is_file($file) ? substr_count((string) file_get_contents($file), "\n") : 0;
}

it('refuses client metadata from an allowed origin whose certificate the instance does not trust', function (): void {
    $transfers = httpCimdUntrustedTransferCount();

    expectErrorPage(httpAuthorizationWith(['client_id' => Fixtures::get()->otherCimdClientId('untrusted_cimd')]));

    // The TLS handshake fails, so the server never receives the request.
    expect(httpCimdUntrustedTransferCount())->toBe($transfers);
});

it('logs the origin and the path of a refused client, without its query, fragment or user information', function (string $prefix, string $suffix): void {
    $origin = Fixtures::get()->cimdClientId('');
    $clientId = str_replace('https://', 'https://' . $prefix, $origin) . 'mismatch.json' . $suffix;

    expectErrorPage(httpAuthorizationWith(['client_id' => $clientId]));

    expect(httpLastRefusal('mismatch.json'))->not->toContain('secret-value');
})->with([
    'query' => ['', '?token=secret-value'],
    'fragment' => ['', '#secret-value'],
    'query and fragment' => ['', '?a=secret-value#secret-value'],
    'user information' => ['user:secret-value@', ''],
]);

it('logs a stable reason without the message of the transport', function (): void {
    $clientId = Fixtures::get()->otherCimdClientId('untrusted_cimd');

    expectErrorPage(httpAuthorizationWith(['client_id' => $clientId]));

    expect(httpLastRefusalOf($clientId))->toContain('"reason":"Invalid client metadata: the metadata document cannot be fetched."');
});

it('logs no identifier for a refused client that is not a URL', function (): void {
    expectErrorPage(httpAuthorizationWith(['client_id' => 'unknown-secret-value']));

    $lines = array_filter(httpLinesOfTest(httpBookStackLog()), static fn (string $line): bool => str_contains($line, 'BookStack Full MCP: client refused'));

    expect($lines)->toHaveCount(1)
        ->and(implode("\n", $lines))->toContain('"client":null')
        ->and(implode("\n", $lines))->not->toContain('secret-value');
});

it('refuses client metadata from an origin outside the allow list', function (): void {
    $clientId = str_replace('127.0.0.1', 'localhost', Fixtures::get()->cimdClientId());

    expectErrorPage(httpAuthorizationWith(['client_id' => $clientId]));

    // The module refuses the origin before any connection.
    expect(httpLastRefusalOf($clientId))->toContain('"reason":"not a preregistered client nor an HTTPS metadata URL of an allowed origin"');
});

it('refuses an unknown client that is neither a metadata URL nor preregistered', function (): void {
    expectErrorPage(httpAuthorizationWith(['client_id' => 'unknown-client']));
});

it('refuses an authorization request without PKCE', function (): void {
    expectRefusedAuthorization(Browser::signedIn('writer')->get(OAuth::authorizationUrl(['code_challenge_method' => null])));
});

it('refuses the plain PKCE method', function (): void {
    expectRefusedAuthorization(httpAuthorizationWith([
        'code_challenge' => OAuth::pkce()['verifier'],
        'code_challenge_method' => 'plain',
    ]));
});

it('refuses an authorization request without a resource or for an unknown resource', function (?string $resource): void {
    expectRefusedAuthorization(httpAuthorizationWith(['resource' => $resource]));
})->with([
    'no resource' => [null],
    'another resource' => ['https://other.example.test/mcp'],
]);

it('refuses a scope that the server does not publish', function (): void {
    expectRefusedAuthorization(httpAuthorizationWith(['scope' => 'mcp:use']), 'invalid_scope');
});

it('returns access_denied with the state and the issuer when the user denies consent', function (): void {
    $request = httpAuthorizationRequest();
    $authorization = OAuth::authorize('writer', $request['url'], 'deny');

    expect($authorization->response->status)->toBe(302);
    expectRefusedAuthorization($authorization->response, 'access_denied');
    expect($authorization->response->locationQuery()['state'] ?? null)->toBe($request['state']);
});

it('keeps the native CSRF protection on the consent form', function (): void {
    $browser = Browser::signedIn('writer');
    $page = $browser->get(httpAuthorizationRequest()['url']);
    $form = Html::decisionForm($page->body, 'approve');

    expect($page->status)->toBe(200)
        ->and($form)->not->toBeNull();

    if ($form !== null) {
        expect($browser->submit($form->without('_token'))->status)->toBe(419);
    }
});

it('keeps the 10 most recent pending consents of a session, and refuses a decision on an older one without a code', function (): void {
    Browser::forget('writer');
    $browser = Browser::signedIn('writer');
    $forms = [];
    foreach (range(1, 11) as $display) {
        $page = $browser->get(httpAuthorizationRequest()['url']);
        expect($page->status)->toBe(200, sprintf('Display %d of the consent page.', $display));
        $forms[] = Html::decisionForm($page->body, 'approve') ?? throw new RuntimeException('No approve form on the consent page.');
    }

    $oldest = $browser->submit($forms[0]);
    $decisions = array_map($browser->submit(...), array_slice($forms, 1));
    Browser::forget('writer');

    expect($oldest->status)->toBe(400)
        ->and(Json::get($oldest->json(), 'error'))->toBe('invalid_request')
        ->and($oldest->header('Location'))->toBeNull();
    foreach ($decisions as $decision) {
        expect($decision->status)->toBe(302)
            ->and($decision->locationQuery())->toHaveKey('code');
    }
});

it('asks an anonymous visitor to sign in to BookStack before consent', function (): void {
    $response = Browser::anonymous()->get(httpAuthorizationRequest()['url']);

    expect($response->status)->toBe(302)
        ->and($response->header('Location'))->toBe(Fixtures::get()->baseUrl() . '/login');
});

/**
 * Runs the check with the public access of BookStack on, then restores the
 * setting. With public access, the "auth" group of BookStack lets a visitor
 * without an account through.
 */
function httpWithPublicAccess(Closure $check): void
{
    $previous = Database::rows('settings', ['setting_key' => 'app-public'])[0]['value'] ?? null;
    Database::setting('app-public', 'true');

    try {
        $check();
    } finally {
        Database::setting('app-public', is_string($previous) ? $previous : null);
    }
}

/**
 * The query parameters of a URL, sorted by name. Laravel sorts them in the
 * URL that it keeps for the redirect after the sign-in.
 *
 * @return array<array-key, mixed>
 */
function httpSortedQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    ksort($query);

    return $query;
}

/**
 * Signs a visitor in through the BookStack login form, and returns the URL
 * that BookStack sends the visitor back to.
 */
function httpSignInVisitor(Browser $browser, string $token, string $user): string
{
    $fixtures = Fixtures::get();
    $login = $browser->post($fixtures->baseUrl() . '/login', [
        '_token' => $token,
        'email' => $fixtures->email($user),
        'password' => $fixtures->password($user),
    ]);

    expect($login->status)->toBe(302);

    return (string) $login->header('Location');
}

/**
 * Sends the decision form of a visitor who has no pending authorization.
 */
function httpVisitorDecision(Browser $browser, string $token): HttpResponse
{
    return $browser->post(OAuth::endpoint('authorization_endpoint'), [
        '_token' => $token,
        'authorization' => bin2hex(random_bytes(20)),
        'decision' => 'approve',
    ]);
}

function httpAccountName(string $user): string
{
    $name = Database::rows('users', ['id' => Fixtures::get()->userId($user)])[0]['name'] ?? null;

    return is_string($name) ? $name : '';
}

it('sends a visitor of a public BookStack to the sign-in, refuses the decision of the visitor, then shows the same consent after the sign-in', function (): void {
    httpWithPublicAccess(function (): void {
        $login = Fixtures::get()->baseUrl() . '/login';
        $url = httpAuthorizationRequest(OAuth::WRITE)['url'];
        $transfers = CimdServer::reads('client.json');
        $browser = Browser::anonymous();

        $visit = $browser->get($url);
        expect($visit->status)->toBe(302)
            ->and($visit->header('Location'))->toBe($login)
            ->and(CimdServer::reads('client.json'))->toBe($transfers);

        $token = Html::csrfToken($browser->get($login)->body);
        $decision = httpVisitorDecision($browser, $token);
        expect($decision->status)->toBe(400)
            ->and($decision->header('Location'))->toBeNull()
            ->and($decision->body)->toContain('No pending authorization.');

        $back = httpSignInVisitor($browser, $token, 'writer');
        expect(strtok($back, '?'))->toBe(strtok($url, '?'))
            ->and(httpSortedQuery($back))->toBe(httpSortedQuery($url));

        $page = $browser->get($back);
        expect(httpAccountName('writer'))->not->toBe('')
            ->and($page->status)->toBe(200)
            ->and($page->body)->toContain('signed in to BookStack as ' . htmlspecialchars(httpAccountName('writer')) . '.')
            ->and(Html::decisionForm($page->body, 'approve'))->not->toBeNull()
            ->and(CimdServer::readsAtLeast('client.json', $transfers + 1))->toBeGreaterThan($transfers);
    });
});

it('counts the visitor of a public BookStack in the request limit before the sign-in redirect, and answers 429 to the 31st request without a redirect or a metadata read', function (): void {
    httpWithPublicAccess(function (): void {
        $login = Fixtures::get()->baseUrl() . '/login';
        $url = httpAuthorizationRequest()['url'];
        $transfers = CimdServer::reads('client.json');
        $browser = Browser::anonymous();
        $redirects = [];

        for ($request = 1; $request <= 30; ++$request) {
            $visit = $browser->get($url);
            $redirects[] = [$visit->status, $visit->header('Location')];
        }

        $limited = $browser->get($url);

        expect($redirects)->toBe(array_fill(0, 30, [302, $login]))
            ->and($limited->status)->toBe(429)
            ->and($limited->header('Retry-After'))->toMatch('/^[1-9][0-9]*$/')
            ->and($limited->header('Location'))->toBeNull()
            ->and(CimdServer::reads('client.json'))->toBe($transfers);
    });
});

it('describes on the consent page each scope that the client asks for, and only these', function (string $scope): void {
    $page = Browser::signedIn('writer')->get(httpAuthorizationRequest($scope)['url']);
    $asked = explode(' ', $scope);

    expect($page->status)->toBe(200);

    foreach (Scopes::descriptions() as $name => $description) {
        $code = '<code>' . htmlspecialchars($name) . '</code>';
        if (in_array($name, $asked, true)) {
            expect($page->body)->toContain('<li>' . $code . ': ' . htmlspecialchars($description) . '</li>');
        } else {
            expect($page->body)->not->toContain($code);
        }
    }
})->with([
    'read' => [Scopes::READ],
    'write' => [Scopes::WRITE],
    'read and write' => [Scopes::READ . ' ' . Scopes::WRITE],
]);

/**
 * The same authorization response with another "iss" value, or without "iss".
 */
function httpWithIssuer(HttpResponse $response, ?string $issuer): HttpResponse
{
    $query = $response->locationQuery();
    unset($query['iss']);

    if ($issuer !== null) {
        $query['iss'] = $issuer;
    }

    $location = strtok((string) $response->header('Location'), '?') . '?' . http_build_query($query);

    return new HttpResponse($response->status, ['location' => [$location]] + $response->headers, $response->body);
}

it('makes the test client accept the expected issuer and refuse another issuer at the redirect URI', function (): void {
    $response = OAuth::authorize('writer', httpAuthorizationRequest()['url'])->response;
    $code = $response->locationQuery()['code'] ?? '';

    expect($code)->not->toBe('')
        ->and(OAuth::callback($response))->toBe($code)
        ->and(fn (): string => OAuth::callback(httpWithIssuer($response, 'http://127.0.0.1:8099')))->toThrow(RuntimeException::class, 'issuer')
        ->and(fn (): string => OAuth::callback(httpWithIssuer($response, null)))->toThrow(RuntimeException::class, 'issuer');
});
