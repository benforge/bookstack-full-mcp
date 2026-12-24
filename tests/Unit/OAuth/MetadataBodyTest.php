<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\MetadataBody;
use BookStackFullMcp\Tests\Doubles\RecordingStream;

/**
 * Reads the stream with the limit of the module and a deadline in the future.
 */
function readMetadataBody(RecordingStream $stream): string
{
    return MetadataBody::read($stream, 5120, microtime(true) + 5);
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

    expect(fn (): string => MetadataBody::read($stream, 5120, microtime(true) - 1))
        ->toThrow(InvalidClientMetadata::class, 'longer than the response timeout')
        ->and($stream->reads)->toBe([]);
});
