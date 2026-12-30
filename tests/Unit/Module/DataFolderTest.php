<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\ToolFamilies;
use BookStackFullMcp\Module\DataFolder;
use BookStackFullMcp\Module\InvalidSettings;
use BookStackFullMcp\Module\Settings;

it('reports invalid JSON and leaves the settings file intact', function (): void {
    $data = new DataFolder(sys_get_temp_dir() . '/bsfm-' . bin2hex(random_bytes(12)));
    $data->createFolder();
    $file = $data->file(DataFolder::SETTINGS);

    try {
        $data->createOnce(DataFolder::SETTINGS, '{');
        expect(fn () => $data->settings())->toThrow(InvalidSettings::class, 'the settings file is not valid JSON')
            ->and(file_get_contents($file))->toBe('{');
    } finally {
        unlink($file);
        rmdir($data->path);
    }
});

it('tells the administrator how to create a missing encryption key', function (): void {
    $data = new DataFolder(sys_get_temp_dir() . '/bsfm-' . bin2hex(random_bytes(12)));

    expect(fn () => $data->encryptionKey())
        ->toThrow(InvalidSettings::class, 'the encryption key is missing; run "php artisan bookstack-full-mcp:install"');
});

/**
 * Reads a settings file with this exact content through the data folder.
 */
function settingsFromFile(string $content): Settings
{
    $data = new DataFolder(sys_get_temp_dir() . '/bsfm-' . bin2hex(random_bytes(12)));
    $data->createFolder();
    $file = $data->file(DataFolder::SETTINGS);

    try {
        $data->createOnce(DataFolder::SETTINGS, $content);

        return $data->settings();
    } finally {
        unlink($file);
        rmdir($data->path);
    }
}

it('refuses a disabled_tool_families JSON object read from the settings file, empty or not', function (string $families): void {
    $allowed = implode(', ', ToolFamilies::names());

    expect(fn (): Settings => settingsFromFile('{"disabled_tool_families": ' . $families . '}'))
        ->toThrow(InvalidSettings::class, 'Invalid BookStack Full MCP settings: disabled_tool_families is not a list of family names. The allowed names are: ' . $allowed . '.');
})->with([
    'an empty object' => ['{}'],
    'an object with the keys of a list' => ['{"0": "users", "1": "write"}'],
    'an object with a family as key' => ['{"write": true}'],
]);

it('reads no disabled family from a settings file without the key or with an empty list', function (string $content): void {
    expect(settingsFromFile($content)->disabledToolFamilies)->toBe([]);
})->with([
    'no key' => ['{"client_metadata_origins": []}'],
    'an empty list' => ['{"disabled_tool_families": []}'],
]);

it('reads the family names of a list from the settings file', function (): void {
    expect(settingsFromFile('{"disabled_tool_families": ["users", "write"]}')->disabledToolFamilies)->toBe(['users', 'write']);
});

it('reads a client of a settings file that holds a property name starting with NUL, as without this key', function (): void {
    $settings = settingsFromFile('{"clients":[{"client_id":"app","redirect_uris":["https://client.test"],"\u0000x":1}]}');
    $client = $settings->client('app');

    expect($client)->not->toBeNull()
        ->and($client?->redirectUris)->toBe(['https://client.test'])
        ->and($settings->toArray()['disabled_tool_families'])->toBe([]);
});

it('refuses a disabled_tool_families JSON object with a property name starting with NUL', function (): void {
    $allowed = implode(', ', ToolFamilies::names());

    expect(fn (): Settings => settingsFromFile('{"disabled_tool_families":{"\u0000x":1}}'))
        ->toThrow(InvalidSettings::class, 'Invalid BookStack Full MCP settings: disabled_tool_families is not a list of family names. The allowed names are: ' . $allowed . '.');
});

it('still refuses invalid JSON that holds a property name starting with NUL', function (): void {
    expect(fn (): Settings => settingsFromFile('{"clients":[],"\u0000x":1'))
        ->toThrow(InvalidSettings::class, 'the settings file is not valid JSON');
});

it('reads the default settings from a settings file whose JSON is not an object or a list', function (string $content): void {
    expect(settingsFromFile($content)->toArray())->toBe(Settings::defaults()->toArray());
})->with([
    'a number' => ['42'],
    'null' => ['null'],
]);
