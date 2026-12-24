<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Reads the complete body of a native export within the MCP byte limit. */
final class ExportTransfer
{
    public const int MAX_BYTES = 1048576;

    public static function read(Response $response): string
    {
        $length = $response->headers->get('Content-Length');

        if ($length === null || preg_match('/\A[0-9]+\z/', $length) !== 1) {
            throw new ExportTransferFailed('BookStack did not provide the export length.');
        }

        if ((int) $length > self::MAX_BYTES) {
            throw new ExportTransferFailed(sprintf('The BookStack export exceeds %d bytes.', self::MAX_BYTES));
        }

        $body = $response instanceof StreamedResponse ? self::capture($response) : $response->getContent();

        if ($body === false || strlen($body) !== (int) $length) {
            throw new ExportTransferFailed('The BookStack export length does not match its body.');
        }

        return $body;
    }

    private static function capture(StreamedResponse $response): string|false
    {
        $level = ob_get_level();
        ob_start();

        // BookStack discards the top buffer before writing the declared byte count.
        // Give it an empty buffer so the capture and the caller's buffers stay in place.
        ob_start();

        try {
            $response->sendContent();

            if (ob_get_level() === $level + 2) {
                ob_end_flush();
            }

            return ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
