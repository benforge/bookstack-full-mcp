<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

final class Json
{
    /**
     * Reads a dot-separated path, for example "result.tools".
     *
     * @param array<array-key, mixed> $data
     */
    public static function get(array $data, string $path): mixed
    {
        $value = $data;

        foreach (explode('.', $path) as $key) {
            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return null;
            }

            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function string(array $data, string $path): string
    {
        $value = self::get($data, $path);

        if (! is_string($value)) {
            throw new RuntimeException(sprintf('Expected a string at "%s" in %s', $path, self::encode($data)));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function int(array $data, string $path): int
    {
        $value = self::get($data, $path);

        if (! is_int($value)) {
            throw new RuntimeException(sprintf('Expected an integer at "%s" in %s', $path, self::encode($data)));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    public static function array(array $data, string $path): array
    {
        $value = self::get($data, $path);

        if (! is_array($value)) {
            throw new RuntimeException(sprintf('Expected an array at "%s" in %s', $path, self::encode($data)));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function encode(array $data): string
    {
        return substr((string) json_encode($data, JSON_UNESCAPED_SLASHES), 0, 500);
    }
}
