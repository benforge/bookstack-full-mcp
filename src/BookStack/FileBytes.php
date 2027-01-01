<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The bytes of one file that an MCP client sends to BookStack or reads from
 * it, within the byte limit of the text exports.
 */
final readonly class FileBytes
{
    public const int MAX_BYTES = ExportTransfer::MAX_BYTES;

    /**
     * The length of the base64 text of MAX_BYTES bytes: 4 × ⌈MAX_BYTES / 3⌉.
     * Longer base64 text always gives more than MAX_BYTES bytes.
     */
    private const int MAX_BASE64 = 1398104;

    private function __construct(public string $bytes)
    {
    }

    /**
     * The bytes of a client file in standard base64 with padding, without
     * spaces or line breaks.
     */
    public static function fromBase64(string $base64): self
    {
        if (strlen($base64) > self::MAX_BASE64) {
            self::bounded(self::base64Size($base64));
        }

        $bytes = self::decode($base64) ?? throw new FileTransferFailed('The file content is not valid base64.');
        self::bounded(strlen($bytes));

        return new self($bytes);
    }

    /**
     * The bytes of a native file, which must have the length that BookStack
     * declares for it.
     */
    public static function read(string $bytes, int $declared): self
    {
        self::bounded($declared);

        if (strlen($bytes) !== $declared) {
            throw new FileTransferFailed('The BookStack file length does not match its content.');
        }

        return new self($bytes);
    }

    /**
     * The content that a native streamed response sends. The output buffer
     * level of the caller does not change, also when the stream fails.
     */
    public static function captured(StreamedResponse $response): string
    {
        // BookStack RangeSupportedStream removes the top buffer outside unit tests.
        $level = ob_get_level();
        ob_start();
        ob_start();
        try {
            $response->sendContent();

            return (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    /**
     * Refuses a file size above the limit, and gives the size back.
     */
    public static function bounded(int $bytes): int
    {
        if ($bytes > self::MAX_BYTES) {
            throw new FileTransferFailed(sprintf('The file has %d bytes. The limit is %d bytes.', $bytes, self::MAX_BYTES));
        }

        return $bytes;
    }

    /**
     * The bytes of standard base64 with padding, or null for any other text.
     * PHP also accepts spaces, line breaks and missing padding, so the bytes
     * must give the same text back.
     */
    public static function decode(string $base64): ?string
    {
        $bytes = base64_decode($base64, true);

        return is_string($bytes) && base64_encode($bytes) === $base64 ? $bytes : null;
    }

    /**
     * The number of bytes of standard base64 with padding, from its length
     * only, so that text far above the limit is not decoded. Only the last
     * four characters are decoded, to refuse unused bits that are not zero.
     */
    private static function base64Size(string $base64): int
    {
        $length = strlen($base64);
        if ($length % 4 !== 0 || preg_match('#\A[A-Za-z0-9+/]*={0,2}\z#', $base64) !== 1 || self::decode(substr($base64, -4)) === null) {
            throw new FileTransferFailed('The file content is not valid base64.');
        }

        return intdiv($length, 4) * 3 - substr_count(substr($base64, -2), '=');
    }
}
