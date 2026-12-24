<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

/**
 * Runs a script of tests/Http/bin on the host of the test instance.
 */
final class Script
{
    /**
     * @param list<string> $arguments
     */
    public static function run(string $script, array $arguments = []): string
    {
        $path = dirname(__DIR__) . '/bin/' . $script;
        $command = str_ends_with($script, '.php') ? [PHP_BINARY, $path] : [$path];
        $line = implode(' ', array_map(escapeshellarg(...), [...$command, ...$arguments]));

        exec($line . ' 2>&1', $output, $exit);
        $result = implode("\n", $output);

        if ($exit !== 0) {
            throw new RuntimeException(sprintf('%s exited with %d: %s', $script, $exit, substr($result, -800)));
        }

        return $result;
    }
}
