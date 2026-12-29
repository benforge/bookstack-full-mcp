<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\BenchError;
use BookStackFullMcp\Tests\Http\Support\FixtureFile;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Html;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Script;

/*
 * The mutation report check refuses a mutant that a BenchError killed. These
 * tests keep the error for the conditions of the bench, and keep the errors
 * that depend on the module out of it.
 */

/**
 * Runs the callback with the given environment variables (null removes one),
 * then gives each variable its earlier value back, also after a failure.
 *
 * @param array<string, ?string> $variables
 */
function withBenchEnvironment(array $variables, Closure $run): void
{
    $previous = array_map(getenv(...), array_keys($variables));
    foreach ($variables as $name => $value) {
        putenv($value === null ? $name : "{$name}={$value}");
    }

    try {
        $run();
    } finally {
        foreach (array_keys($variables) as $position => $name) {
            putenv($previous[$position] === false ? $name : "{$name}={$previous[$position]}");
        }
    }
}

function thrownBy(Closure $run): Throwable
{
    try {
        $run();
    } catch (Throwable $error) {
        return $error;
    }

    throw new LogicException('The callback did not throw.');
}

it('throws a bench error when the fixture file is missing', function (): void {
    withBenchEnvironment(
        ['HTTP_TEST_FIXTURES_DIR' => '/nonexistent-bsfm-fixtures', 'TEST_TOKEN' => '1'],
        function (): void {
            expect(Fixtures::get(...))->toThrow(BenchError::class, 'Fixture file not found: /nonexistent-bsfm-fixtures/1.json');
        },
    );
});

it('throws a bench error when the Pest worker has no token', function (): void {
    withBenchEnvironment(
        ['HTTP_TEST_FIXTURES_DIR' => '/nonexistent-bsfm-fixtures', 'TEST_TOKEN' => null],
        function (): void {
            expect(FixtureFile::path(...))->toThrow(BenchError::class, 'The HTTP suite requires a Pest worker token.');
        },
    );
});

it('gives the token of the Pest worker back after the bench checks', function (): void {
    withBenchEnvironment(['TEST_TOKEN' => '7'], function (): void {
        withBenchEnvironment(['TEST_TOKEN' => null], static fn (): null => null);
        expect(getenv('TEST_TOKEN'))->toBe('7');

        expect(fn () => withBenchEnvironment(['TEST_TOKEN' => '1'], static fn () => throw new RuntimeException('failed')))
            ->toThrow(RuntimeException::class, 'failed');
        expect(getenv('TEST_TOKEN'))->toBe('7');
    });
});

it('does not throw a bench error for a condition that depends on the module', function (Closure $condition): void {
    $error = thrownBy($condition);

    expect($error)->toBeInstanceOf(RuntimeException::class);
    expect($error)->not->toBeInstanceOf(BenchError::class);
})->with([
    'a string that the response does not hold' => fn () => Json::string([], 'result.name'),
    'an integer that the response does not hold' => fn () => Json::int(['count' => 'many'], 'count'),
    'an array that the response does not hold' => fn () => Json::array(['items' => 3], 'items'),
    'a response body that is not JSON' => fn () => (new HttpResponse(502, [], 'Bad gateway'))->json(),
    'a consent page without a CSRF token' => fn () => Html::csrfToken('<html></html>'),
    'a consent form without an action' => fn () => Html::decisionForm('<form data-decision="approve"></form>', 'approve'),
    'a script that fails' => fn () => Script::run('nonexistent-script.sh'),
]);
