<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

/**
 * The lines of a log file that a test reads.
 */
final class LogLines
{
    /**
     * The HTTPS metadata server waits up to 2 s for the client to close the
     * connection before it writes its log line. 1 s more is a margin.
     */
    private const int WAIT_NANOSECONDS = 3_000_000_000;

    private const int POLL_MICROSECONDS = 50_000;

    /**
     * The lines of a log file after a byte offset.
     *
     * @return list<string>
     */
    public static function after(string $path, int $offset): array
    {
        clearstatcache(true, $path);
        $content = is_file($path) ? file_get_contents($path, offset: $offset) : '';

        $lines = preg_split('/\R/', (string) $content, flags: PREG_SPLIT_NO_EMPTY);

        return $lines === false ? [] : $lines;
    }

    /**
     * The lines of a log file after a byte offset, when they meet the
     * condition. Reads the file every 50 ms, for 3 s at most. Then gives the
     * last lines that it read, also if they do not meet the condition.
     *
     * @param callable(list<string>): bool $condition
     *
     * @return list<string>
     */
    public static function when(string $path, int $offset, callable $condition): array
    {
        $deadline = self::now() + self::WAIT_NANOSECONDS;
        $lines = [];

        while (self::now() < $deadline) {
            $lines = self::after($path, $offset);
            if ($condition($lines)) {
                return $lines;
            }

            $left = $deadline - self::now();
            if ($left > 0) {
                usleep(min(self::POLL_MICROSECONDS, (int) ceil($left / 1_000)));
            }
        }

        return $lines;
    }

    private static function now(): int|float
    {
        $time = hrtime(true);
        assert(is_int($time) || is_float($time));

        return $time;
    }
}
