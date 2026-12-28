<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

/**
 * Small PNG files for the image checks. BookStack keeps the bytes of these
 * files: a resized copy would be larger than the file.
 */
final class Png
{
    /**
     * An image of 2 x 2 pixels of a random colour, so that each file has its
     * own SHA-256.
     */
    public static function random(): string
    {
        $row = "\0" . str_repeat(random_bytes(3), 2);
        $data = gzcompress($row . $row, 9);

        return "\x89PNG\r\n\x1a\n"
            . self::chunk('IHDR', pack('NNCCCCC', 2, 2, 8, 2, 0, 0, 0))
            . self::chunk('IDAT', is_string($data) ? $data : '')
            . self::chunk('IEND', '');
    }

    /**
     * A file of this size that starts with the PNG signature, which BookStack
     * reads as a PNG image.
     */
    public static function ofSize(int $bytes): string
    {
        $image = self::random();

        return $image . str_repeat("\0", max(0, $bytes - strlen($image)));
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }
}
