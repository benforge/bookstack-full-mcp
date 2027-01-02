<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\CimdServer;
use BookStackFullMcp\Tests\Http\Support\Client;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Installation;
use BookStackFullMcp\Tests\Http\Support\LogLines;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * Without client_metadata_origins, the module reads the metadata document of
 * any HTTPS origin whose host has no internal address. Without
 * native_client_ids, every client can use a plain HTTP loopback redirect URI.
 * The module reads the settings file again at each request.
 */

/**
 * Runs a check with changed module settings. The settings come back when the
 * check ends.
 *
 * @template T
 *
 * @param Closure(array<array-key, mixed>): array<array-key, mixed> $change
 * @param Closure(): T $check
 *
 * @return T
 */
function openClientsWithSettings(Closure $change, Closure $check): mixed
{
    $file = Installation::get()->dataPath() . '/settings.json';
    $original = (string) file_get_contents($file);
    $settings = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($settings)) {
        throw new RuntimeException('The module settings are not a JSON object.');
    }

    file_put_contents($file, json_encode($change($settings), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

    try {
        return $check();
    } finally {
        file_put_contents($file, $original);
    }
}

/**
 * @param array<array-key, mixed> $settings
 *
 * @return array<array-key, mixed>
 */
function openClientsWithout(array $settings, string $key): array
{
    unset($settings[$key]);

    return $settings;
}

function openClientsAuthorize(Client $client): HttpResponse
{
    return Browser::signedIn('writer')->get(OAuth::authorizationUrl(['code_challenge' => OAuth::pkce()['challenge']], $client));
}

function openClientsLog(): string
{
    return Fixtures::get()->instancePath() . '/storage/logs/laravel.log';
}

function openClientsLogSize(): int
{
    clearstatcache(true, openClientsLog());

    return is_file(openClientsLog()) ? (int) filesize(openClientsLog()) : 0;
}

/**
 * The refusals of a client that the log got after a byte offset.
 *
 * @return list<string>
 */
function openClientsRefusals(int $offset, string $clientId): array
{
    $client = '"client":' . json_encode($clientId, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    return array_values(array_filter(
        LogLines::after(openClientsLog(), $offset),
        static fn (string $line): bool => str_contains($line, 'BookStack Full MCP: client refused') && str_contains($line, $client),
    ));
}

function expectOpenClientsErrorPage(HttpResponse $response): void
{
    expect($response->header('Location'))->toBeNull()
        ->and($response->status)->toBeGreaterThanOrEqual(400)->toBeLessThan(500);
}

function expectInternalHostRefusal(int $offset, string $clientId): void
{
    $refusals = openClientsRefusals($offset, $clientId);

    expect($refusals)->toHaveCount(1)
        ->and($refusals[0] ?? '')->toContain('.INFO: BookStack Full MCP: client refused')
        ->toContain('"reason":"Invalid client metadata: the host of the metadata URL has an internal address."');
}

/**
 * The requests for a document that the metadata server of the checks got.
 */
function openClientsRequests(string $document): int
{
    $paths = file(CimdServer::log() . '.requests', FILE_IGNORE_NEW_LINES);
    if ($paths === false) {
        throw new RuntimeException('Cannot read the metadata request log.');
    }

    return count(array_keys($paths, '/' . $document, true));
}

it('refuses the metadata document of the checks on 127.0.0.1 when the settings list no origin, and the metadata server gets no request', function (): void {
    $client = Fixtures::get()->cimdClient();
    $before = CimdServer::reads('client.json');
    $offset = openClientsLogSize();

    $response = openClientsWithSettings(
        static fn (array $settings): array => openClientsWithout($settings, 'client_metadata_origins'),
        static fn (): HttpResponse => openClientsAuthorize($client),
    );

    expectOpenClientsErrorPage($response);
    expectInternalHostRefusal($offset, $client->id);
    expect(openClientsRequests('client.json'))->toBe($before);
});

it('refuses a host that resolves to a loopback address when the settings list no origin, without a connection', function (string $host): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $address = $listener === false ? false : stream_socket_get_name($listener, false);
    if ($listener === false || !is_string($address)) {
        throw new RuntimeException('Cannot listen on 127.0.0.1.');
    }

    $clientId = 'https://' . $host . ':' . substr($address, (int) strrpos($address, ':') + 1) . '/client.json';
    $offset = openClientsLogSize();

    $response = openClientsWithSettings(
        static fn (array $settings): array => openClientsWithout($settings, 'client_metadata_origins'),
        static fn (): HttpResponse => openClientsAuthorize(new Client($clientId, Fixtures::get()->cimdClient()->redirectUri)),
    );
    $read = [$listener];
    $write = null;
    $except = null;

    expectOpenClientsErrorPage($response);
    expectInternalHostRefusal($offset, $clientId);
    expect(stream_select($read, $write, $except, 0))->toBe(0);
    fclose($listener);
})->with([
    'localhost' => ['localhost'],
    'a short IPv4 form' => ['127.1'],
    'the IPv6 loopback' => ['[::1]'],
]);

it('lets a client that the settings do not list as native use a loopback redirect URI when the settings have no native_client_ids', function (): void {
    $client = new Client(Fixtures::get()->cimdClientId('web.json'), 'http://127.0.0.1:53682/callback');

    $open = openClientsWithSettings(
        static fn (array $settings): array => openClientsWithout($settings, 'native_client_ids'),
        static fn (): HttpResponse => openClientsAuthorize($client),
    );
    $listed = openClientsAuthorize($client);

    expect($open->status)->toBe(200)
        ->and($open->body)->toContain('BookStack Full MCP test client');
    expectOpenClientsErrorPage($listed);
});

it('applies a change of the settings file at the next request, without a restart', function (): void {
    $client = Fixtures::get()->cimdClient();
    $before = openClientsAuthorize($client);
    $offset = openClientsLogSize();

    $after = openClientsWithSettings(
        static fn (array $settings): array => ['client_metadata_origins' => []] + $settings,
        static fn (): HttpResponse => openClientsAuthorize($client),
    );
    $restored = openClientsAuthorize($client);
    $refusals = openClientsRefusals($offset, $client->id);

    expect($before->status)->toBe(200)
        ->and($restored->status)->toBe(200)
        ->and($refusals)->toHaveCount(1)
        ->and($refusals[0] ?? '')->toContain('"reason":"not a preregistered client nor an HTTPS metadata URL of an allowed origin"');
    expectOpenClientsErrorPage($after);
});
