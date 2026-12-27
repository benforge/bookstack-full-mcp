<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * The BookStack file cache of the test instance: its entries that hold a
 * client metadata document, and the entries of the OAuth request counts. The
 * file store writes the expiry time as 10 digits, then the serialized value.
 * The document holds its own client_id.
 */
final class CimdCache
{
    /**
     * The cache files that hold the document of a client.
     *
     * @return list<string>
     */
    public static function files(string $clientId): array
    {
        $files = [];
        $needle = '"client_id":"' . $clientId . '"';
        $paths = glob(self::folder() . '/*/*/*');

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
        return self::expiresAt($clientId) - time();
    }

    /**
     * The Unix time at which the cached document of a client expires.
     */
    public static function expiresAt(string $clientId): int
    {
        return (int) substr(self::file($clientId), 0, 10);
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
     * Empties the BookStack cache of the instance: the client metadata
     * documents and the request counts of the limits.
     *
     * A check that expects a refusal must not find a document that an earlier
     * check left in the cache, for example the run of a mutant that accepted
     * this document. Each check also sends its requests from a new address, so
     * without this the cache would get more files at each check.
     */
    public static function clear(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::folder(), FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getFilename() !== '.gitignore') {
                unlink($file->getPathname());
            }
        }
    }

    /**
     * Writes an entry as the file store of Laravel does.
     */
    public static function put(string $key, mixed $value, int $expiresAt): void
    {
        $path = self::path($key);

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }

        file_put_contents($path, sprintf('%010d', $expiresAt) . serialize($value));
    }

    /**
     * The expiry time and the value of an entry, or null when the cache has no
     * file for the key.
     *
     * @return array{expires: int, value: mixed}|null
     */
    public static function entry(string $key): ?array
    {
        $path = self::path($key);
        clearstatcache(true, $path);

        if (! is_file($path)) {
            return null;
        }

        $content = (string) file_get_contents($path);

        return ['expires' => (int) substr($content, 0, 10), 'value' => unserialize(substr($content, 10), ['allowed_classes' => false])];
    }

    /**
     * The path of the cache file of a key, as the file store of Laravel makes it.
     */
    public static function path(string $key): string
    {
        $hash = sha1($key);

        return sprintf('%s/%s/%s/%s', self::folder(), substr($hash, 0, 2), substr($hash, 2, 2), $hash);
    }

    private static function folder(): string
    {
        return Fixtures::get()->instancePath() . '/storage/framework/cache';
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
