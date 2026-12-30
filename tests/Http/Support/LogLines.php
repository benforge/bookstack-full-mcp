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
     * The size of a log file in bytes. A file that does not exist yet has size 0.
     */
    public static function size(string $path): int
    {
        clearstatcache(true, $path);

        return is_file($path) ? (int) filesize($path) : 0;
    }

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
        $deadline = hrtime(true) + self::WAIT_NANOSECONDS;
        $lines = [];

        while (hrtime(true) < $deadline) {
            $lines = self::after($path, $offset);
            if ($condition($lines)) {
                return $lines;
            }

            $left = $deadline - hrtime(true);
            if ($left > 0) {
                usleep(min(self::POLL_MICROSECONDS, (int) ceil($left / 1_000)));
            }
        }

        return $lines;
    }

    /**
     * The lines of a log file after a byte offset, when one of them contains
     * the text. Waits as when() does, then fails with a bench error that
     * names the text and the wait.
     *
     * @return list<string>
     */
    public static function withText(string $path, int $offset, string $text): array
    {
        $lines = self::when($path, $offset, static fn (array $lines): bool => self::contains($lines, $text));

        if (! self::contains($lines, $text)) {
            throw new BenchError(sprintf(
                'No line with "%s" in %s after a wait of %d s.',
                $text,
                $path,
                intdiv(self::WAIT_NANOSECONDS, 1_000_000_000),
            ));
        }

        return $lines;
    }

    /**
     * @param list<string> $lines
     */
    private static function contains(array $lines, string $text): bool
    {
        return str_contains(implode("\n", $lines), $text);
    }
}
