<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Doubles;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * A response body that gives at most a chunk of bytes per read, as a network
 * stream does. It records the length that each read asks for and the bytes
 * that it returns to the reader.
 */
final class RecordingStream implements StreamInterface
{
    use StreamDecoratorTrait;

    /**
     * @var list<array{asked: int, returned: int}>
     */
    public array $reads = [];

    private StreamInterface $stream;

    public function __construct(string $content, private readonly int $chunk)
    {
        $this->stream = Utils::streamFor($content);
    }

    public function read(int $length): string
    {
        $bytes = $this->stream->read(min($length, $this->chunk));
        $this->reads[] = ['asked' => $length, 'returned' => strlen($bytes)];

        return $bytes;
    }

    /**
     * The bytes that the stream returned to the reader.
     */
    public function bytesReturned(): int
    {
        return array_sum(array_column($this->reads, 'returned'));
    }
}
