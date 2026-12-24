<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * Receives the body of a Client ID Metadata Document during the transfer.
 *
 * It keeps at most the size limit. The first byte over the limit throws, so
 * the HTTP client stops the transfer before it reads the rest of the body.
 */
final class MetadataBody implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    private int $received = 0;

    public function __construct(private readonly int $limit)
    {
        $this->stream = Utils::streamFor(Utils::tryFopen('php://temp', 'r+'));
    }

    /**
     * @throws InvalidClientMetadata when the body gets larger than the limit
     */
    public function write(string $string): int
    {
        $this->received += strlen($string);

        if ($this->received > $this->limit) {
            throw InvalidClientMetadata::because(sprintf('the document is larger than %d bytes', $this->limit));
        }

        return $this->stream->write($string);
    }
}
