<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\ToolFamilies;
use BookStackFullMcp\Module\InvalidSettings;
use BookStackFullMcp\Module\Settings;
use BookStackFullMcp\OAuth\ClientMetadataDocument;

it('has no metadata origin, no client and no native client by default', function (): void {
    $settings = Settings::defaults();

    expect($settings->clientMetadataOrigins)->toBe([])
        ->and($settings->client('anything'))->toBeNull()
        ->and($settings->isNative('anything'))->toBeFalse()
        ->and($settings->toArray()['native_client_ids'])->toBe([])
        ->and(Settings::fromArray($settings->toArray()))->toEqual($settings);
});

it('reads the metadata origins, the preregistered clients and the native clients', function (): void {
    $settings = Settings::fromArray([
        'client_metadata_origins' => ['https://claude.ai', 'https://127.0.0.1:8444'],
        'native_client_ids' => ['my-client', 'https://claude.ai/oauth/native.json'],
        'clients' => [[
            'client_id' => 'my-client',
            'client_name' => 'My client',
            'redirect_uris' => ['http://localhost/callback'],
        ], [
            'client_id' => 'web-client',
            'redirect_uris' => ['https://client.example.test/callback'],
        ]],
    ]);
    $client = $settings->client('my-client');

    expect($settings->clientMetadataOrigins)->toBe(['https://claude.ai', 'https://127.0.0.1:8444'])
        ->and($client?->clientId)->toBe('my-client')
        ->and($client?->name)->toBe('My client')
        ->and($client?->redirectUris)->toBe(['http://localhost/callback'])
        ->and($client?->native)->toBeTrue()
        ->and($settings->client('web-client')?->native)->toBeFalse()
        ->and($settings->client('other'))->toBeNull()
        ->and($settings->isNative('my-client'))->toBeTrue()
        ->and($settings->isNative('https://claude.ai/oauth/native.json'))->toBeTrue()
        ->and($settings->isNative('MY-CLIENT'))->toBeFalse()
        ->and($settings->isNative('web-client'))->toBeFalse()
        ->and(Settings::fromArray($settings->toArray()))->toEqual($settings);
});

it('accepts HTTPS redirect URIs, and plain HTTP only on the supported loopback hosts of a native client', function (): void {
    $uris = ['https://client.example.test/cb', 'http://127.0.0.1/cb', 'http://[::1]:3118/cb', 'http://localhost/cb'];
    $settings = Settings::fromArray(['client_metadata_origins' => [], 'native_client_ids' => ['x'], 'clients' => [['client_id' => 'x', 'redirect_uris' => $uris]]]);

    expect($settings->client('x')?->redirectUris)->toBe($uris);
});

it('keeps the settings of an earlier version whose clients use only HTTPS redirect URIs', function (): void {
    $settings = Settings::fromArray(['client_metadata_origins' => [], 'clients' => [['client_id' => 'x', 'redirect_uris' => ['https://client.example.test/cb']]]]);

    expect($settings->client('x')?->redirectUris)->toBe(['https://client.example.test/cb'])
        ->and($settings->isNative('x'))->toBeFalse();
});

it('refuses settings that it cannot apply safely', function (array $settings, string $reason): void {
    expect(fn (): Settings => Settings::fromArray($settings))->toThrow(InvalidSettings::class, $reason);
})->with([
    'origins that are not a list' => [['client_metadata_origins' => 'https://claude.ai', 'clients' => []], 'client_metadata_origins'],
    'an HTTP origin' => [['client_metadata_origins' => ['http://claude.ai'], 'clients' => []], 'client_metadata_origins'],
    'an origin with a path' => [['client_metadata_origins' => ['https://claude.ai/x'], 'clients' => []], 'client_metadata_origins'],
    'clients that are not a list' => [['client_metadata_origins' => [], 'clients' => 'x'], 'clients'],
    'native client IDs that are not a list' => [['client_metadata_origins' => [], 'native_client_ids' => 'x', 'clients' => []], 'native_client_ids'],
    'an empty native client ID' => [['client_metadata_origins' => [], 'native_client_ids' => [''], 'clients' => []], 'native_client_ids'],
    'a native client ID that is not a string' => [['client_metadata_origins' => [], 'native_client_ids' => [42], 'clients' => []], 'native_client_ids'],
    'a client without an identifier' => [['client_metadata_origins' => [], 'clients' => [['client_name' => 'x', 'redirect_uris' => ['https://client.example.test/cb']]]], 'client_id'],
    'a client without a redirect URI' => [['client_metadata_origins' => [], 'clients' => [['client_id' => 'x', 'client_name' => 'x', 'redirect_uris' => []]]], 'redirect_uris'],
    'a client with a relative redirect URI' => [['client_metadata_origins' => [], 'clients' => [['client_id' => 'x', 'client_name' => 'x', 'redirect_uris' => ['/cb']]]], 'redirect_uris'],
    'a native client with a plain HTTP redirect URI outside loopback' => [['client_metadata_origins' => [], 'native_client_ids' => ['x'], 'clients' => [['client_id' => 'x', 'client_name' => 'x', 'redirect_uris' => ['http://client.example.test/cb']]]], 'redirect_uris'],
    'a native client with a plain HTTP redirect URI next to a valid one' => [['client_metadata_origins' => [], 'native_client_ids' => ['x'], 'clients' => [['client_id' => 'x', 'client_name' => 'x', 'redirect_uris' => ['http://localhost/cb', 'http://client.example.test/cb']]]], 'redirect_uris'],
    'a client of an earlier version with a plain HTTP loopback redirect URI' => [['client_metadata_origins' => [], 'clients' => [['client_id' => 'x', 'client_name' => 'x', 'redirect_uris' => ['http://localhost/cb']]]], 'redirect_uris'],
    'a web client with a plain HTTP loopback redirect URI' => [['client_metadata_origins' => [], 'native_client_ids' => ['y'], 'clients' => [['client_id' => 'x', 'client_name' => 'x', 'redirect_uris' => ['https://client.example.test/cb', 'http://127.0.0.1/cb']]]], 'redirect_uris'],
    'a client qualified as native with another case' => [['client_metadata_origins' => [], 'native_client_ids' => ['X'], 'clients' => [['client_id' => 'x', 'client_name' => 'x', 'redirect_uris' => ['http://[::1]/cb']]]], 'redirect_uris'],
    'two clients with one identifier' => [['client_metadata_origins' => [], 'clients' => [
        ['client_id' => 'x', 'client_name' => 'x', 'redirect_uris' => ['https://client.example.test/cb']],
        ['client_id' => 'x', 'client_name' => 'y', 'redirect_uris' => ['https://client.example.test/cb']],
    ]], 'client_id'],
]);

it('disables no tool family by default and writes the key as an empty list', function (): void {
    $settings = Settings::defaults();

    expect($settings->disabledToolFamilies)->toBe([])
        ->and($settings->toArray()['disabled_tool_families'])->toBe([])
        ->and(Settings::fromArray([])->disabledToolFamilies)->toBe([])
        ->and(Settings::fromArray(['disabled_tool_families' => []])->disabledToolFamilies)->toBe([]);
});

it('reads the disabled tool families in the order given and writes them back', function (): void {
    $settings = Settings::fromArray(['disabled_tool_families' => ['users', 'write']]);

    expect($settings->disabledToolFamilies)->toBe(['users', 'write'])
        ->and($settings->toArray()['disabled_tool_families'])->toBe(['users', 'write'])
        ->and(Settings::fromArray($settings->toArray()))->toEqual($settings);
});

it('accepts each family name of the catalog', function (): void {
    expect(Settings::fromArray(['disabled_tool_families' => ToolFamilies::names()])->disabledToolFamilies)->toBe(ToolFamilies::names());
});

it('refuses disabled tool families that it cannot apply safely, and lists the allowed names', function (array $settings, string $reason): void {
    $allowed = implode(', ', ToolFamilies::names());

    expect(fn (): Settings => Settings::fromArray($settings))
        ->toThrow(InvalidSettings::class, 'Invalid BookStack Full MCP settings: ' . $reason . ' The allowed names are: ' . $allowed . '.');
})->with([
    'an unknown name' => [['disabled_tool_families' => ['user']], 'disabled_tool_families names an unknown family.'],
    'a name with another case' => [['disabled_tool_families' => ['Write']], 'disabled_tool_families names an unknown family.'],
    'a known name next to an unknown one' => [['disabled_tool_families' => ['write', 'pagez']], 'disabled_tool_families names an unknown family.'],
    'a duplicate' => [['disabled_tool_families' => ['write', 'pages', 'write']], 'disabled_tool_families names "write" twice.'],
    'a value that is not a list' => [['disabled_tool_families' => 'write'], 'disabled_tool_families is not a list of family names.'],
    'an object' => [['disabled_tool_families' => ['write' => true]], 'disabled_tool_families is not a list of family names.'],
    'null' => [['disabled_tool_families' => null], 'disabled_tool_families is not a list of family names.'],
    'a name that is not text' => [['disabled_tool_families' => [1]], 'disabled_tool_families must hold only text family names.'],
    'a nested list' => [['disabled_tool_families' => [['write']]], 'disabled_tool_families must hold only text family names.'],
]);

it('rejects an origin without a host without a PHP warning', function (): void {
    set_error_handler(static function (int $severity, string $message): never {
        throw new ErrorException($message, severity: $severity);
    });

    try {
        expect(fn () => Settings::fromArray(['client_metadata_origins' => ['relative']]))
            ->toThrow(InvalidSettings::class, 'client_metadata_origins');
    } finally {
        restore_error_handler();
    }
});

it('rejects an empty client identifier', function (): void {
    expect(fn () => Settings::fromArray(['clients' => [['client_id' => '', 'redirect_uris' => ['https://client.test']]]]))
        ->toThrow(InvalidSettings::class, 'each client needs its own non-empty client_id');
});

it('names the client and the redirect URI rule in a settings error', function (): void {
    expect(fn () => Settings::fromArray(['clients' => [['client_id' => 'desktop', 'redirect_uris' => ['/cb']]]]))
        ->toThrow(InvalidSettings::class, 'the redirect_uris of client "desktop" are not valid: ' . ClientMetadataDocument::REDIRECT_URI_RULE);
});
