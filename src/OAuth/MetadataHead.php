<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use Psr\Http\Message\StreamInterface;

/**
 * The status line and the headers of the response to a Client ID Metadata
 * Document request, as the client needs them.
 *
 * The client reads the head one byte at a time, so the body stays in the
 * stream. Each read gets only the time left before the deadline, so a server
 * that sends its headers slowly cannot keep the client after the deadline.
 */
final readonly class MetadataHead
{
    public const int MAX_BYTES = 8192;

    private function __construct(
        public int $status,
        public string $contentCoding,
        public bool $chunked,
    ) {}

    /**
     * @param callable(float): bool $setReadTimeout applies a timeout in seconds to the next read of the stream,
     *                                              and returns false when it cannot
     *
     * @throws InvalidClientMetadata when the head is not valid, is larger than the limit or ends after the deadline
     * @throws \RuntimeException     when a read fails before the deadline
     */
    public static function read(StreamInterface $stream, float $deadline, callable $setReadTimeout): self
    {
        $head = '';

        while (!str_ends_with($head, "\r\n\r\n")) {
            if (strlen($head) >= self::MAX_BYTES) {
                throw InvalidClientMetadata::because(sprintf('the response headers are larger than %d bytes', self::MAX_BYTES));
            }

            if ($stream->eof()) {
                throw InvalidClientMetadata::because('the response ends before the end of its headers');
            }

            $head .= MetadataBody::readWithin($stream, 1, $deadline, $setReadTimeout);
        }

        return self::parse($head);
    }

    /**
     * @param string $head the status line and the header lines, each with its CRLF, then an empty line
     *
     * @throws InvalidClientMetadata
     */
    public static function parse(string $head): self
    {
        $lines = explode("\r\n", substr($head, 0, -4));

        if (preg_match('~^HTTP/1\.[01] ([0-9]{3})(?: |$)~', $lines[0], $match) !== 1) {
            throw InvalidClientMetadata::because('the response has no HTTP/1.1 status line');
        }

        $headers = self::headers(array_slice($lines, 1));
        $transferCoding = strtolower(implode(', ', $headers['transfer-encoding'] ?? []));

        if (!in_array($transferCoding, ['', 'chunked'], true)) {
            throw InvalidClientMetadata::because('the response has another transfer coding than chunked');
        }

        return new self((int) $match[1], implode(', ', $headers['content-encoding'] ?? []), $transferCoding === 'chunked');
    }

    /**
     * @param list<string> $lines
     *
     * @return array<string, list<string>> the values of each header, by name in lower case
     *
     * @throws InvalidClientMetadata
     */
    private static function headers(array $lines): array
    {
        $headers = [];

        foreach ($lines as $line) {
            if (preg_match('~^([!#$%&\'*+.^_`|\~0-9A-Za-z-]+):[ \t]*(.*?)[ \t]*$~', $line, $match) !== 1) {
                throw InvalidClientMetadata::because('the response has a header line that is not valid');
            }

            $headers[strtolower($match[1])][] = $match[2];
        }

        return $headers;
    }
}
