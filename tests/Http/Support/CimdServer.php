<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

/**
 * The HTTPS server of the client metadata documents of the checks
 * (tests/Http/bin/cimd-server.php). It logs one JSON line for each request.
 * It writes the line after it closes the connection, so the line can come
 * after the response of BookStack. A test that expects a new line waits for it.
 */
final class CimdServer
{
    public static function log(): string
    {
        return Fixtures::get()->runPath() . '/cimd-transfers.jsonl';
    }

    /**
     * Wait for the transfer of each request that the server received before
     * this count. Otherwise a late line can look like a read by the next request.
     */
    public static function reads(string $document): int
    {
        $paths = file(self::log() . '.requests', FILE_IGNORE_NEW_LINES);
        if ($paths === false) {
            throw new RuntimeException('Cannot read the metadata request log.');
        }

        $started = count(array_keys($paths, '/' . $document, true));
        $reads = self::readsAtLeast($document, $started);
        expect($reads)->toBeGreaterThanOrEqual($started, 'Missing transfer for ' . $document);

        return $reads;
    }

    /**
     * The number of requests for a document since the start of the instance,
     * after a wait until it is at least the given number.
     */
    public static function readsAtLeast(string $document, int $reads): int
    {
        $lines = LogLines::when(self::log(), 0, static fn (array $lines): bool => self::count($lines, $document) >= $reads);

        return self::count($lines, $document);
    }

    /**
     * The last log line of the transfers of a document after a byte offset of
     * a transfer log. Fails the test if the line does not come.
     *
     * @return array<mixed>
     */
    public static function lastTransfer(string $log, int $offset, string $document): array
    {
        $lines = LogLines::when($log, $offset, static fn (array $lines): bool => self::last($lines, $document) !== null);
        $found = self::last($lines, $document);

        expect($found)->not->toBeNull('The metadata server has no transfer of ' . $document);
        assert(is_array($found));

        return $found;
    }

    /**
     * @param list<string> $lines
     */
    private static function count(array $lines, string $document): int
    {
        return count(array_filter($lines, static fn (string $line): bool => str_contains($line, '"path":"/' . $document . '"')));
    }

    /**
     * @param list<string> $lines
     *
     * @return array<mixed>|null
     */
    private static function last(array $lines, string $document): ?array
    {
        $found = null;

        foreach ($lines as $line) {
            $transfer = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            if (is_array($transfer) && ($transfer['path'] ?? null) === '/' . $document) {
                $found = $transfer;
            }
        }

        return $found;
    }
}
