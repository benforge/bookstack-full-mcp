<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

/**
 * The fixture file of the HTTP tests, also for each worker of a parallel run.
 */
final class FixtureFile
{
    public static function path(): string
    {
        $directory = getenv('HTTP_TEST_FIXTURES_DIR');
        if ($directory !== false) {
            return "{$directory}/" . self::workerToken() . '.json';
        }

        $file = getenv('HTTP_TEST_FIXTURES');

        return is_string($file) && $file !== '' ? $file : '/tmp/bookstack-full-mcp-http/run/fixtures.json';
    }

    /**
     * The scripts that set HTTP_TEST_FIXTURES_DIR start one instance for each
     * worker token from 1 to HTTP_TEST_PROCESSES. The default is 1, as in the scripts.
     */
    private static function workerToken(): int
    {
        $processes = getenv('HTTP_TEST_PROCESSES');
        $workers = self::positiveNumber($processes === false ? '1' : $processes);
        $worker = self::positiveNumber(getenv('TEST_TOKEN'));
        if ($worker === null || $workers === null || $worker > $workers) {
            throw new RuntimeException('The HTTP suite requires a Pest worker token.');
        }

        return $worker;
    }

    private static function positiveNumber(string|false $value): ?int
    {
        return is_string($value) && preg_match('/^[1-9]\d*$/D', $value) === 1 ? (int) $value : null;
    }
}
