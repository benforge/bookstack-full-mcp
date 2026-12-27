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
    private const float WAIT_SECONDS = 3.0;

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
        $deadline = microtime(true) + self::WAIT_SECONDS;

        for (;;) {
            $lines = self::after($path, $offset);
            $left = $deadline - microtime(true);

            if ($condition($lines) || $left <= 0) {
                return $lines;
            }

            usleep(min(self::POLL_MICROSECONDS, (int) ceil($left * 1_000_000)));
        }
    }
}
