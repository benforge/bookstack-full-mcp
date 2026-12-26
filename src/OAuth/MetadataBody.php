<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Reads the body of a Client ID Metadata Document from the response stream.
 *
 * Each read asks for the bytes left up to the size limit, plus one byte to
 * detect a larger document. So the stream gives at most the limit plus one
 * byte to the client, also when the server declares no size.
 *
 * Each read also gets only the time left before the deadline as its timeout.
 * The reader checks the deadline again after each read, so a read that ends
 * after the deadline makes the reader refuse the document, also when this
 * read reaches the end of the stream.
 *
 * The client asks for the document without a content coding, so the size
 * limit and the timeout apply to the bytes of the connection. A body with a
 * content coding is refused before the client reads it.
 */
final class MetadataBody
{
    /**
     * @param string $contentEncoding the Content-Encoding header of the response, or an empty string
     *
     * @throws InvalidClientMetadata when the response has a content coding
     */
    public static function checkContentCoding(string $contentEncoding): void
    {
        $coding = trim($contentEncoding);

        if ($coding !== '') {
            throw InvalidClientMetadata::because(sprintf('the document has the content coding "%s", but the client asks for none (Accept-Encoding: identity)', $coding));
        }
    }

    /**
     * @param float                 $deadline       the time, as from microtime(true), after which the client stops reading
     * @param callable(float): bool $setReadTimeout applies a timeout in seconds to the next read of the stream,
     *                                              and returns false when it cannot
     *
     * @throws InvalidClientMetadata when the body is larger than the limit, the deadline has passed
     *                               or the read time cannot be limited
     * @throws RuntimeException      when a read fails before the deadline
     */
    public static function read(StreamInterface $stream, int $limit, float $deadline, callable $setReadTimeout): string
    {
        $body = '';

        while (!$stream->eof()) {
            $body .= self::readWithin($stream, $limit + 1 - strlen($body), $deadline, $setReadTimeout);

            if (strlen($body) > $limit) {
                throw InvalidClientMetadata::because(sprintf('the document is larger than %d bytes (the client read %d bytes)', $limit, strlen($body)));
            }
        }

        return $body;
    }

    /**
     * Reads at most the given number of bytes, with one read of the stream
     * that gets only the time left before the deadline.
     *
     * @param callable(float): bool $setReadTimeout applies a timeout in seconds to the next read of the stream,
     *                                              and returns false when it cannot
     *
     * @throws InvalidClientMetadata when the deadline has passed or the read time cannot be limited
     * @throws RuntimeException      when the read fails before the deadline
     */
    public static function readWithin(StreamInterface $stream, int $length, float $deadline, callable $setReadTimeout): string
    {
        $left = $deadline - microtime(true);

        if ($left <= 0) {
            throw self::tooLong();
        }

        if (!$setReadTimeout($left)) {
            throw InvalidClientMetadata::because('the client cannot limit the read time of the document');
        }

        $bytes = self::readChunk($stream, $length, $deadline);

        if (microtime(true) > $deadline) {
            throw self::tooLong();
        }

        return $bytes;
    }

    private static function readChunk(StreamInterface $stream, int $length, float $deadline): string
    {
        try {
            return $stream->read($length);
        } catch (RuntimeException $exception) {
            // With PHP 8.3, a read of a TLS stream fails when its timeout expires.
            throw microtime(true) > $deadline ? self::tooLong() : $exception;
        }
    }

    public static function tooLong(): InvalidClientMetadata
    {
        return InvalidClientMetadata::because('the document takes longer than the response timeout');
    }
}
