<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use Symfony\Component\HttpFoundation\Response;

/** Reads the complete body of a native text export within the MCP byte limit. */
final class ExportTransfer
{
    public const int MAX_BYTES = 1048576;

    public static function read(Response $response): string
    {
        $length = self::boundedLength($response);
        $body = $response->getContent();

        if ($body === false || strlen($body) !== $length) {
            throw new ExportTransferFailed('The BookStack export length does not match its body.');
        }

        return $body;
    }

    private static function boundedLength(Response $response): int
    {
        $length = $response->headers->get('Content-Length');

        if ($length === null || preg_match('/\A[0-9]+\z/', $length) !== 1) {
            throw new ExportTransferFailed('BookStack did not provide the export length.');
        }

        $bytes = (int) $length;
        if ($bytes > self::MAX_BYTES) {
            throw new ExportTransferFailed(sprintf('The BookStack export exceeds %d bytes.', self::MAX_BYTES));
        }

        return $bytes;
    }
}
