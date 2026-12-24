<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use Psr\Http\Message\StreamInterface;

/**
 * Reads the body of a Client ID Metadata Document from the response stream.
 *
 * Each read asks for the bytes left up to the size limit, plus one byte to
 * detect a larger document. So the stream gives at most the limit plus one
 * byte to the client, also when the server declares no size.
 */
final class MetadataBody
{
    /**
     * @param float $deadline the time, as from microtime(true), after which the client stops reading
     *
     * @throws InvalidClientMetadata when the body is larger than the limit or the deadline has passed
     */
    public static function read(StreamInterface $stream, int $limit, float $deadline): string
    {
        $body = '';

        while (!$stream->eof()) {
            if (microtime(true) > $deadline) {
                throw InvalidClientMetadata::because('the document takes longer than the response timeout');
            }

            $body .= $stream->read($limit + 1 - strlen($body));

            if (strlen($body) > $limit) {
                throw InvalidClientMetadata::because(sprintf('the document is larger than %d bytes (the client read %d bytes)', $limit, strlen($body)));
            }
        }

        return $body;
    }
}
