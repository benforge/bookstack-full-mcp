<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * The status line and the headers of the response to a Client ID Metadata
 * Document request, as the client needs them.
 */
final readonly class MetadataHead
{
    private function __construct(
        public int $status,
        /** The values of the Content-Encoding headers, or null without this header. */
        public ?string $contentCoding,
        public bool $delimited,
    ) {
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

        if (! in_array($transferCoding, ['', 'chunked'], true)) {
            throw InvalidClientMetadata::because('the response has another transfer coding than chunked');
        }

        // Only a Content-Length or the last chunk of the chunked transfer
        // coding shows that the client got the full body (RFC 9112, section 6.3).
        $delimited = $transferCoding === 'chunked' || isset($headers['content-length']);

        $contentCoding = isset($headers['content-encoding']) ? implode(', ', $headers['content-encoding']) : null;

        return new self((int) $match[1], $contentCoding, $delimited);
    }

    /**
     * Refuses a response that cannot give a complete metadata document.
     *
     * @throws InvalidClientMetadata
     */
    public function checkDocument(): void
    {
        if ($this->status !== 200) {
            throw InvalidClientMetadata::because('the metadata document has another status than 200');
        }

        // The client sends Accept-Encoding: identity, so a document has no
        // Content-Encoding header, not even an empty one.
        if ($this->contentCoding !== null) {
            throw InvalidClientMetadata::because('the document has a content coding, but the client asks for none (Accept-Encoding: identity)');
        }

        if (! $this->delimited) {
            throw InvalidClientMetadata::because('the response has neither a Content-Length nor the chunked transfer coding');
        }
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
