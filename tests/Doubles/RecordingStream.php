<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Doubles;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * A response body that gives at most a chunk of bytes per read, as a network
 * stream does. Each read can also take some time, as a slow network does. It
 * records the length that each read asks for, the bytes that it returns to
 * the reader and the time at which each read ends.
 */
final class RecordingStream implements StreamInterface
{
    use StreamDecoratorTrait;

    /**
     * @var list<array{asked: int, returned: int}>
     */
    public array $reads = [];

    /**
     * @var list<float> the time, as from microtime(true), at which each read ended
     */
    public array $readEnds = [];

    private StreamInterface $stream;

    public function __construct(string $content, private readonly int $chunk, private readonly float $secondsPerRead = 0.0)
    {
        $this->stream = Utils::streamFor($content);
    }

    public function read(int $length): string
    {
        if ($this->secondsPerRead > 0) {
            usleep((int) ceil($this->secondsPerRead * 1_000_000));
        }

        $bytes = $this->stream->read(min($length, $this->chunk));
        $this->reads[] = ['asked' => $length, 'returned' => strlen($bytes)];
        $this->readEnds[] = microtime(true);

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
