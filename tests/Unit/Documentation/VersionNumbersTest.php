<?php

declare(strict_types=1);

/*
 * The README and the guide give no product or dependency version.
 * The release notes keep the versions. A version number has two or three
 * numeric parts, with an optional prefix or suffix: v12.03.4, ^8.3, 8.3+,
 * 1.4.x, 0.1.0-dev. A number with four parts, such as 127.0.0.1, is not a
 * version number.
 */

const DOCUMENTATION_ROOT = __DIR__ . '/../../..';

const VERSION_NUMBER = '/(?<![\d.])\d+\.\d+(?:\.\d+)?(?!\.?\d)/';

/**
 * @return list<string>
 */
function versionNumbers(string $text): array
{
    preg_match_all(VERSION_NUMBER, $text, $matches);

    return $matches[0];
}

/**
 * @return list<string> One "file:line: version" entry for each version number.
 */
function documentationVersionNumbers(): array
{
    $guide = glob(DOCUMENTATION_ROOT . '/docs/guide/*.md');
    $files = ['README.md', ...array_map(
        static fn (string $path): string => 'docs/guide/' . basename($path),
        $guide === false ? [] : $guide,
    )];
    $found = [];

    foreach ($files as $file) {
        $lines = file(DOCUMENTATION_ROOT . '/' . $file, FILE_IGNORE_NEW_LINES);

        foreach ($lines === false ? [] : $lines as $index => $line) {
            foreach (versionNumbers($line) as $version) {
                $found[] = sprintf('%s:%d: %s', $file, $index + 1, $version);
            }
        }
    }

    return $found;
}

it('finds a version number', function (string $text): void {
    expect(versionNumbers($text))->not->toBe([]);
})->with([
    '1.2', '1.2.3', 'v1.2.3', 'V1.2', 'PHP 8.3', 'PHP 8.3.', '^8.3', '>=8.3', '~1.4.0',
    '8.3+', '1.4.x', '0.1.0-dev', '1.4.0-beta.1', '1.2.3+build', '8.3/8.4',
    'https://example.com/blob/v12.03.4/routes/api.php',
]);

it('ignores numbers that are not version numbers', function (string $text): void {
    expect(versionNumbers($text))->toBe([]);
})->with([
    'http://127.0.0.1:8080/mcp', '1,048,576 bytes', '1. Install the module.',
    '2026-07-28', 'mcp:read', 'page 12',
]);

it('reads the README and the guide pages', function (): void {
    expect(DOCUMENTATION_ROOT . '/README.md')->toBeFile()
        ->and(glob(DOCUMENTATION_ROOT . '/docs/guide/*.md'))->not->toBe([]);
});

it('keeps version numbers out of the README and the guide', function (): void {
    expect(documentationVersionNumbers())->toBe([]);
});

it('keeps the MCP Registry version equal to the module version', function (): void {
    $version = static function (string $file): mixed {
        $manifest = json_decode((string) file_get_contents(DOCUMENTATION_ROOT . '/' . $file), true, flags: JSON_THROW_ON_ERROR);

        return is_array($manifest) ? $manifest['version'] ?? null : null;
    };

    $module = $version('module/bookstack-module.json');

    expect($module)->toBeString()
        ->and($version('server.json'))->toBe($module);
});
