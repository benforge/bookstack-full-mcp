<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\MetadataBody;
use BookStackFullMcp\Tests\Doubles\FailingStream;
use BookStackFullMcp\Tests\Doubles\TimeoutRecorder;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * Reads the stream with the limit of the module and a deadline in the future.
 */
function readMetadataBody(StreamInterface $stream): string
{
    return MetadataBody::read($stream, 5120, microtime(true) + 5, static fn (float $seconds): bool => true);
}

it('returns a body of exactly the limit from a real stream', function (): void {
    $stream = Utils::streamFor(str_repeat('a', 5120));

    expect(readMetadataBody($stream))->toBe(str_repeat('a', 5120))
        ->and($stream->tell())->toBe(5120);
});

it('refuses an oversized body after it reads the limit plus one byte', function (int $size): void {
    $stream = Utils::streamFor(str_repeat('a', $size));

    expect(fn (): string => readMetadataBody($stream))
        ->toThrow(InvalidClientMetadata::class, 'larger than 5120 bytes (the client read 5121 bytes)')
        ->and($stream->tell())->toBe(5121);
})->with([
    'one byte above the limit' => [5121],
    'one mebibyte' => [1024 * 1024],
]);

it('stops reading when the response deadline has passed', function (): void {
    $stream = Utils::streamFor(str_repeat('a', 100));
    $recorder = new TimeoutRecorder();

    expect(fn (): string => MetadataBody::read($stream, 5120, microtime(true) - 1, $recorder))
        ->toThrow(InvalidClientMetadata::class, 'longer than the response timeout')
        ->and($stream->tell())->toBe(0)
        ->and($recorder->timeouts)->toBe([]);
});

it('refuses the body when the read timeout cannot be applied to the stream', function (): void {
    $stream = Utils::streamFor('{"client_name":"any"}');

    expect(fn (): string => MetadataBody::read($stream, 5120, microtime(true) + 5, new TimeoutRecorder(applies: false)))
        ->toThrow(InvalidClientMetadata::class, 'cannot limit the read time')
        ->and($stream->tell())->toBe(0);
});

it('refuses the body as too long when a read fails after the deadline', function (): void {
    expect(fn (): string => MetadataBody::read(new FailingStream(0.2), 5120, microtime(true) + 0.1, new TimeoutRecorder()))
        ->toThrow(InvalidClientMetadata::class, 'the document takes longer than the response timeout');
});

it('keeps the read error when a read fails before the deadline', function (): void {
    expect(fn (): string => MetadataBody::read(new FailingStream(0), 5120, microtime(true) + 5, new TimeoutRecorder()))
        ->toThrow(RuntimeException::class, 'Unable to read from stream');
});

it('accepts a body without a content coding', function (): void {
    expect(fn () => MetadataBody::checkContentCoding(''))->not->toThrow(Throwable::class);
});

it('refuses a body with a content coding, with a reason that does not copy the header', function (string $contentEncoding): void {
    expect(fn () => MetadataBody::checkContentCoding($contentEncoding))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the document has a content coding, but the client asks for none (Accept-Encoding: identity).');
})->with([
    'gzip' => ['gzip'],
    'deflate' => ['deflate'],
    'gzip in upper case' => ['GZIP'],
    'brotli' => ['br'],
    'two codings' => ['gzip, identity'],
]);
