<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\MetadataBody;
use BookStackFullMcp\Tests\Doubles\FailingStream;
use BookStackFullMcp\Tests\Doubles\RecordingStream;
use BookStackFullMcp\Tests\Doubles\TimeoutRecorder;

/**
 * Reads the stream with the limit of the module and a deadline in the future.
 */
function readMetadataBody(RecordingStream $stream): string
{
    return MetadataBody::read($stream, 5120, microtime(true) + 5, static fn (float $seconds): bool => true);
}

it('returns a body of exactly the limit and asks each read for the bytes left plus one', function (): void {
    $stream = new RecordingStream(str_repeat('a', 5120), 1000);

    expect(readMetadataBody($stream))->toBe(str_repeat('a', 5120))
        ->and(array_column($stream->reads, 'asked'))->toBe([5121, 4121, 3121, 2121, 1121, 121])
        ->and($stream->bytesReturned())->toBe(5120);
});

it('refuses a body of the limit plus one byte, after the stream returned 5121 bytes', function (): void {
    $stream = new RecordingStream(str_repeat('a', 5121), 16384);

    expect(fn (): string => readMetadataBody($stream))
        ->toThrow(InvalidClientMetadata::class, 'larger than 5120 bytes (the client read 5121 bytes)')
        ->and($stream->reads)->toBe([['asked' => 5121, 'returned' => 5121]]);
});

it('reads at most the limit plus one byte of an oversized body', function (int $chunk): void {
    $stream = new RecordingStream(str_repeat('a', 1024 * 1024), $chunk);

    expect(fn (): string => readMetadataBody($stream))->toThrow(InvalidClientMetadata::class, 'the client read 5121 bytes');

    $returned = 0;

    foreach ($stream->reads as $read) {
        // Each read asks for the bytes left up to the limit, plus one byte to detect a larger body.
        expect($read['asked'])->toBe(5121 - $returned);
        $returned += $read['returned'];
    }

    expect($stream->bytesReturned())->toBe(5121);
})->with([
    'one byte per read' => [1],
    '1000 bytes per read' => [1000],
    'the cURL write size' => [16384],
    'a larger network buffer' => [65536],
]);

it('stops reading when the response deadline has passed', function (): void {
    $stream = new RecordingStream(str_repeat('a', 100), 1000);
    $recorder = new TimeoutRecorder();

    expect(fn (): string => MetadataBody::read($stream, 5120, microtime(true) - 1, $recorder))
        ->toThrow(InvalidClientMetadata::class, 'longer than the response timeout')
        ->and($stream->reads)->toBe([])
        ->and($recorder->timeouts)->toBe([]);
});

it('applies the time left before the deadline to each read of a slow body read in parts', function (): void {
    $stream = new RecordingStream(str_repeat('a', 3000), 1000, 0.05);
    $recorder = new TimeoutRecorder();
    $started = microtime(true);
    $deadline = $started + 5;

    expect(MetadataBody::read($stream, 5120, $deadline, $recorder))->toBe(str_repeat('a', 3000))
        ->and(array_column($stream->reads, 'returned'))->toBe([1000, 1000, 1000, 0])
        ->and($recorder->timeouts)->toHaveCount(4);

    // The reader applies the timeout just before each read. The timeout is
    // at most the time left after the previous read, and at least the time
    // left when the reader applies it. So the partial reads use the budget.
    $previousEnd = $started;

    foreach ($recorder->timeouts as $index => $timeout) {
        expect($timeout['seconds'])->toBeLessThanOrEqual($deadline - $previousEnd)
            ->toBeGreaterThanOrEqual($deadline - $timeout['at']);
        $previousEnd = $stream->readEnds[$index];
    }

    expect($recorder->timeouts[3]['seconds'])->toBeLessThanOrEqual(5 - 3 * 0.05);
});

it('refuses a body whose last read starts before the deadline and reaches the end of the stream after it', function (): void {
    $stream = new RecordingStream('{"client_name":"slow"}', 1000, 0.2);
    $recorder = new TimeoutRecorder();
    $deadline = microtime(true) + 0.1;

    expect(fn (): string => MetadataBody::read($stream, 5120, $deadline, $recorder))
        ->toThrow(InvalidClientMetadata::class, 'longer than the response timeout')
        // One read gave the full body and reached the end of the stream after the deadline.
        ->and($stream->reads)->toBe([['asked' => 5121, 'returned' => 22]])
        ->and($stream->eof())->toBeTrue()
        ->and($stream->readEnds[0])->toBeGreaterThan($deadline)
        // That read started before the deadline, with the time left as its timeout.
        ->and($recorder->timeouts)->toHaveCount(1)
        ->and($recorder->timeouts[0]['seconds'])->toBeGreaterThan(0)->toBeLessThanOrEqual(0.1);
});

it('refuses the body when the read timeout cannot be applied to the stream', function (): void {
    $stream = new RecordingStream('{"client_name":"any"}', 1000);

    expect(fn (): string => MetadataBody::read($stream, 5120, microtime(true) + 5, new TimeoutRecorder(applies: false)))
        ->toThrow(InvalidClientMetadata::class, 'cannot limit the read time')
        ->and($stream->reads)->toBe([]);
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

it('refuses a body with a content coding, because the client asks for none', function (string $contentEncoding): void {
    expect(fn () => MetadataBody::checkContentCoding($contentEncoding))
        ->toThrow(InvalidClientMetadata::class, sprintf('the document has the content coding "%s", but the client asks for none (Accept-Encoding: identity)', $contentEncoding));
})->with([
    'gzip' => ['gzip'],
    'deflate' => ['deflate'],
    'gzip in upper case' => ['GZIP'],
    'brotli' => ['br'],
    'two codings' => ['gzip, identity'],
]);
