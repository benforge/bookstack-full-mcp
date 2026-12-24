<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Doubles;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * A response body whose reads fail after the given time, as a PHP 8.3 TLS
 * stream does when its read timeout expires.
 */
final class FailingStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    public function __construct(private readonly float $secondsPerRead)
    {
        $this->stream = Utils::streamFor('{"client_name":"any"}');
    }

    public function eof(): bool
    {
        return $this->stream->eof();
    }

    public function read(int $length): string
    {
        usleep((int) ceil($this->secondsPerRead * 1_000_000));

        throw new RuntimeException('Unable to read from stream');
    }
}
