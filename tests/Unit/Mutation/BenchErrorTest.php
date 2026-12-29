<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\BenchError;
use BookStackFullMcp\Tests\Http\Support\FixtureFile;
use BookStackFullMcp\Tests\Http\Support\Fixtures;

/*
 * The mutation report check refuses a mutant that a BenchError killed. These
 * tests keep the error for the conditions of the bench, and keep the errors
 * that depend on the module out of it.
 */

it('throws a bench error when the fixture file is missing', function (): void {
    $previous = getenv('HTTP_TEST_FIXTURES_DIR');
    putenv('HTTP_TEST_FIXTURES_DIR=/nonexistent-bsfm-fixtures');
    putenv('TEST_TOKEN=1');

    try {
        expect(Fixtures::get(...))->toThrow(BenchError::class, 'Fixture file not found: /nonexistent-bsfm-fixtures/1.json');
    } finally {
        putenv($previous === false ? 'HTTP_TEST_FIXTURES_DIR' : "HTTP_TEST_FIXTURES_DIR={$previous}");
        putenv('TEST_TOKEN');
    }
});

it('throws a bench error when the Pest worker has no token', function (): void {
    $previous = getenv('HTTP_TEST_FIXTURES_DIR');
    putenv('HTTP_TEST_FIXTURES_DIR=/nonexistent-bsfm-fixtures');
    putenv('TEST_TOKEN');

    try {
        expect(FixtureFile::path(...))->toThrow(BenchError::class, 'The HTTP suite requires a Pest worker token.');
    } finally {
        putenv($previous === false ? 'HTTP_TEST_FIXTURES_DIR' : "HTTP_TEST_FIXTURES_DIR={$previous}");
    }
});

it('keeps the bench error out of the files whose conditions depend on the module', function (string $file): void {
    expect(file_get_contents(dirname(__DIR__, 2) . "/Http/Support/{$file}"))->not->toContain('BenchError');
})->with([
    'the readers of JSON data' => 'Json.php',
    'the cache of the client metadata' => 'CimdCache.php',
    'the response of a request' => 'HttpResponse.php',
    'the OAuth flow' => 'OAuth.php',
    'the consent page' => 'Html.php',
    'the sign-in of an account' => 'Browser.php',
    'the locks of the authorization' => 'AuthorizationLock.php',
    'the scripts that run module code' => 'Script.php',
]);
