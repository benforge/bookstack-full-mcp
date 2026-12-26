<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use GuzzleHttp\Psr7\Stream;
use RuntimeException;

/**
 * Fetches a Client ID Metadata Document over HTTPS.
 *
 * One deadline of 5 seconds bounds the connection, the TLS handshake, the
 * request, the response headers and the body. Each read of the response gets
 * only the time left before this deadline. The body has a size limit that
 * applies to each read. The client does not follow a redirect, asks for the
 * document without a content coding and refuses a response with a content
 * coding.
 */
final class MetadataFetch
{
    /**
     * @param string $url an HTTPS URL that ClientMetadataDocument::acceptsUrl() accepts
     *
     * @return string the body of the document
     *
     * @throws InvalidClientMetadata with a reason that the module writes itself
     */
    public static function document(string $url): string
    {
        $deadline = microtime(true) + 5;
        $connection = MetadataConnection::open($url, $deadline);
        $stream = new Stream($connection);

        try {
            return self::read($connection, $stream, $deadline);
        } catch (RuntimeException $exception) {
            throw $exception instanceof InvalidClientMetadata ? $exception : InvalidClientMetadata::because('the metadata document cannot be read');
        } finally {
            // Closing the stream closes the connection, so the transfer stops.
            $stream->close();
        }
    }

    /**
     * @param resource $connection
     *
     * @throws RuntimeException
     */
    private static function read($connection, Stream $stream, float $deadline): string
    {
        $setReadTimeout = static fn (float $seconds): bool => MetadataConnection::setReadTimeout($connection, $seconds);
        $head = MetadataHead::read($stream, $deadline, $setReadTimeout);

        if ($head->status !== 200) {
            throw InvalidClientMetadata::because('the metadata document has another status than 200');
        }

        MetadataBody::checkContentCoding($head->contentCoding);

        if ($head->chunked && stream_filter_append($connection, 'dechunk', STREAM_FILTER_READ) === false) {
            throw InvalidClientMetadata::because('the client cannot decode the chunked body');
        }

        return MetadataBody::read($stream, 5120, $deadline, $setReadTimeout);
    }
}
