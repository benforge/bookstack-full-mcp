<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

/**
 * The bytes of one file that an MCP client sends to BookStack or reads from
 * it, within the byte limit of the text exports.
 */
final readonly class FileBytes
{
    public const int MAX_BYTES = ExportTransfer::MAX_BYTES;

    private function __construct(public string $bytes) {}

    /**
     * The bytes of a client file in standard base64 with padding, without
     * spaces or line breaks.
     */
    public static function fromBase64(string $base64): self
    {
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
}
