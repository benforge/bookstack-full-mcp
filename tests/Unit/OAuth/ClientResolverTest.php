<?php

declare(strict_types=1);

use BookStackFullMcp\Module\DataFolder;
use BookStackFullMcp\OAuth\ClientMetadata;
use BookStackFullMcp\OAuth\ClientResolver;
use BookStackFullMcp\OAuth\ResourceContext;
use BookStackFullMcp\Tests\Unit\OAuth\DnsServer;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Foundation\Application;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\Facade;

/*
 * For an origin that the settings do not list, the module resolves the host
 * of the metadata URL with the name servers that it gets, within the single
 * deadline of the read. These tests use a real DNS server of the tests, the
 * array cache of Laravel and the "single" log file of Laravel.
 */

/**
 * The log file and the cache of the current test.
 *
 * @return array{log: string, cache: Repository}
 */
function resolverServices(bool $new = false): array
{
    /** @var array{log: string, cache: Repository}|null $services */
    static $services = null;

    if ($new || $services === null) {
        $services = ['log' => sys_get_temp_dir() . '/bsfm-resolver-' . bin2hex(random_bytes(8)) . '.log', 'cache' => new Repository(new ArrayStore())];
    }

    return $services;
}

beforeEach(function (): void {
    $services = resolverServices(new: true);
    $app = new Application();
    $app->instance('cache', $services['cache']);
    $app->instance('config', new Config(['logging' => ['default' => 'single', 'channels' => ['single' => ['driver' => 'single', 'path' => $services['log']]]]]));
    $app->instance('log', new LogManager($app));
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
});

afterEach(function (): void {
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);

    if (is_file(resolverServices()['log'])) {
        unlink(resolverServices()['log']);
    }
});

/**
 * Resolves a client for a consent, with these settings and these answers
 * of one DNS server of the tests.
 *
 * @param array<string, mixed> $settings
 * @param array<string, array<string, mixed>> $answers
 *
 * @return array{?ClientMetadata, list<string>} the client and the queries that the DNS server got
 */
function resolveClient(string $clientId, array $settings, array $answers): array
{
    $data = new DataFolder(sys_get_temp_dir() . '/bsfm-' . bin2hex(random_bytes(12)));
    $data->createFolder();
    $data->createOnce(DataFolder::SETTINGS, json_encode((object) $settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    $context = new ResourceContext();
    $context->forConsent = true;
    $server = DnsServer::start($answers);

    try {
        return [(new ClientResolver($data, $context, [$server->endpoint]))->resolve($clientId), $server->queries()];
    } finally {
        $server->stop();
        unlink($data->file(DataFolder::SETTINGS));
        rmdir($data->path);
    }
}

/**
 * The refusals that the log got.
 *
 * @return list<string>
 */
function resolverRefusals(): array
{
    $log = resolverServices()['log'];
    $lines = is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];

    return array_values(array_filter($lines === false ? [] : $lines, static fn (string $line): bool => str_contains($line, 'BookStack Full MCP: client refused')));
}

function expectResolverRefusal(string $clientId, string $reason): void
{
    $refusals = resolverRefusals();

    expect($refusals)->toHaveCount(1)
        ->and($refusals[0] ?? '')->toContain('.INFO: BookStack Full MCP: client refused')
        ->toContain('"client":' . json_encode($clientId, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))
        ->toContain('"reason":"Invalid client metadata: ' . $reason . '."');
}

/**
 * A TCP server on the address, for the check. Gives 0 when the server got no
 * connection.
 *
 * @param Closure(string): void $check gets the port of the server
 */
function connectionsDuring(string $address, Closure $check): int
{
    $listener = stream_socket_server('tcp://' . $address . ':0');
    $name = $listener === false ? false : stream_socket_get_name($listener, false);
    assert($listener !== false && is_string($name));

    try {
        $check(substr($name, (int) strrpos($name, ':') + 1));
        $read = [$listener];
        $write = null;
        $except = null;

        return (int) stream_select($read, $write, $except, 0);
    } finally {
        fclose($listener);
    }
}

/**
 * The document of a client, as the cache of the module keeps it.
 */
function cacheClientDocument(string $clientId): void
{
    $document = json_encode(['client_id' => $clientId, 'client_name' => 'Cached client', 'redirect_uris' => ['https://client.example.test/callback'], 'token_endpoint_auth_method' => 'none'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    resolverServices()['cache']->put('bookstack-full-mcp:client-metadata:' . hash('sha256', $clientId), $document, 300);
}

it('refuses a host name with one internal address in either family, logs it, and opens no connection', function (string $listen, string $ipv4, string $ipv6): void {
    $connections = connectionsDuring($listen, function (string $port) use ($ipv4, $ipv6): void {
        $clientId = "https://dual.example.test:{$port}/client.json";
        [$client, $queries] = resolveClient($clientId, [], [
            'dual.example.test 1' => ['records' => [['dual.example.test', 1, $ipv4]]],
            'dual.example.test 28' => ['records' => [['dual.example.test', 28, $ipv6]]],
        ]);

        expect($client)->toBeNull()
            ->and($queries)->toBe(['dual.example.test 1', 'dual.example.test 28']);
        expectResolverRefusal($clientId, 'the host of the metadata URL has an internal address');
    });

    expect($connections)->toBe(0);
})->with([
    'an internal IPv6 address' => ['[::1]', '93.184.215.14', '::1'],
    'an internal IPv4 address' => ['127.0.0.1', '127.0.0.1', '2606:4700:4700::1111'],
]);

it('refuses a host name whose resolution takes longer than the single deadline of 5 s, and logs it', function (): void {
    $clientId = 'https://slow.example.test/client.json';
    $started = microtime(true);
    [$client] = resolveClient($clientId, [], ['slow.example.test 1' => ['silent' => true], 'slow.example.test 28' => ['delay' => 6000]]);
    $elapsed = microtime(true) - $started;

    expect($client)->toBeNull()
        ->and($elapsed)->toBeGreaterThan(4.95)->toBeLessThan(5.3);
    expectResolverRefusal($clientId, 'the name resolution of the metadata URL takes longer than the response timeout');
});

it('refuses a host name without an address in either family, and logs it', function (): void {
    $clientId = 'https://none.example.test/client.json';
    [$client] = resolveClient($clientId, [], []);

    expect($client)->toBeNull();
    expectResolverRefusal($clientId, 'the host of the metadata URL has no address');
});

it('checks the host before it uses a cached document', function (string $address, bool $accepted): void {
    $clientId = 'https://cached.example.test/client.json';
    cacheClientDocument($clientId);
    [$client] = resolveClient($clientId, [], ['cached.example.test 1' => ['records' => [['cached.example.test', 1, $address]]]]);

    expect($client?->name)->toBe($accepted ? 'Cached client' : null)
        ->and(resolverRefusals())->toHaveCount($accepted ? 0 : 1);

    if (!$accepted) {
        expectResolverRefusal($clientId, 'the host of the metadata URL has an internal address');
    }
})->with([
    'a public address' => ['93.184.215.14', true],
    'an internal address' => ['10.0.0.1', false],
]);

it('asks no name server for an origin that the settings list', function (): void {
    $clientId = 'https://listed.example.test/client.json';
    cacheClientDocument($clientId);
    [$client, $queries] = resolveClient($clientId, ['client_metadata_origins' => ['https://listed.example.test']], []);

    expect($client?->name)->toBe('Cached client')
        ->and($queries)->toBe([]);
});
