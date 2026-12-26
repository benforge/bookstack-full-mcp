<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

/**
 * The entries of the BookStack file cache of the test instance that hold a
 * client metadata document. The file store writes the expiry time as 10
 * digits, then the serialized value. The document holds its own client_id.
 */
final class CimdCache
{
    /**
     * The cache files that hold the document of a client, or of each client
     * whose client_id starts with the given text.
     *
     * @return list<string>
     */
    public static function files(string $clientId, bool $exact = true): array
    {
        $files = [];
        $folder = Fixtures::get()->instancePath() . '/storage/framework/cache';
        $needle = '"client_id":"' . $clientId . ($exact ? '"' : '');

        $paths = glob($folder . '/*/*/*');

        foreach ($paths === false ? [] : $paths as $file) {
            if (is_file($file) && str_contains((string) file_get_contents($file), $needle)) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * The seconds left before the cached document of a client expires.
     */
    public static function secondsLeft(string $clientId): int
    {
        return (int) substr(self::file($clientId), 0, 10) - time();
    }

    /**
     * Makes the cached document of a client expire, as if its time had passed.
     */
    public static function expire(string $clientId): void
    {
        $content = self::file($clientId);
        $path = self::files($clientId)[0];

        file_put_contents($path, sprintf('%010d', time() - 1) . substr($content, 10));
    }

    /**
     * Removes all the cached documents of the metadata servers of the checks.
     *
     * A check that expects a refusal must not find a document that an earlier
     * check left in the cache, for example the run of a mutant that accepted
     * this document. So each HTTP check starts without a cached document.
     */
    public static function forgetAll(): void
    {
        foreach ([Fixtures::get()->cimdClientId(''), Fixtures::get()->untrustedCimdClientId()] as $prefix) {
            foreach (self::files(substr($prefix, 0, (int) strrpos($prefix, '/') + 1), false) as $file) {
                unlink($file);
            }
        }
    }

    private static function file(string $clientId): string
    {
        $files = self::files($clientId);

        if (count($files) !== 1) {
            throw new RuntimeException(sprintf('The cache has %d entries for %s.', count($files), $clientId));
        }

        return (string) file_get_contents($files[0]);
    }
}
