<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\MetadataHead;
use BookStackFullMcp\Tests\Doubles\TimeoutRecorder;
use GuzzleHttp\Psr7\Utils;

it('reads the status, the content coding and the transfer coding of a response', function (): void {
    $head = MetadataHead::parse("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\ncontent-encoding: gzip\r\nContent-Encoding:  br \r\nTRANSFER-ENCODING: Chunked\r\n\r\n");

    expect($head->status)->toBe(200)
        ->and($head->contentCoding)->toBe('gzip, br')
        ->and($head->chunked)->toBeTrue();
});

it('reads a response without a content coding or a transfer coding', function (string $statusLine, int $status): void {
    $head = MetadataHead::parse($statusLine . "\r\nContent-Length: 2\r\n\r\n");

    expect($head->status)->toBe($status)
        ->and($head->contentCoding)->toBe('')
        ->and($head->chunked)->toBeFalse();
})->with([
    'HTTP/1.1' => ['HTTP/1.1 200 OK', 200],
    'HTTP/1.0' => ['HTTP/1.0 404 Not Found', 404],
    'no reason phrase' => ['HTTP/1.1 302', 302],
]);

it('reads a response without headers', function (): void {
    expect(MetadataHead::parse("HTTP/1.1 204 No Content\r\n\r\n")->status)->toBe(204);
});

it('refuses a response without an HTTP/1.x status line', function (string $statusLine): void {
    expect(fn (): MetadataHead => MetadataHead::parse($statusLine . "\r\nContent-Length: 2\r\n\r\n"))
        ->toThrow(InvalidClientMetadata::class, 'the response has no HTTP/1.1 status line');
})->with([
    'HTTP/2' => ['HTTP/2 200'],
    'HTTP/1.2' => ['HTTP/1.2 200 OK'],
    'four digits' => ['HTTP/1.1 2000 OK'],
    'two digits' => ['HTTP/1.1 20 OK'],
    'no space' => ['HTTP/1.1200 OK'],
    'text before' => ['X HTTP/1.1 200 OK'],
    'lower case' => ['http/1.1 200 OK'],
]);

it('refuses a transfer coding other than chunked', function (string $coding): void {
    expect(fn (): MetadataHead => MetadataHead::parse("HTTP/1.1 200 OK\r\nTransfer-Encoding: {$coding}\r\n\r\n"))
        ->toThrow(InvalidClientMetadata::class, 'the response has another transfer coding than chunked');
})->with(['gzip', 'gzip, chunked', 'chunked, chunked']);

it('refuses a header line that is not valid', function (string $line): void {
    expect(fn (): MetadataHead => MetadataHead::parse("HTTP/1.1 200 OK\r\n{$line}\r\n\r\n"))
        ->toThrow(InvalidClientMetadata::class, 'the response has a header line that is not valid');
})->with([
    'no colon' => ['Content-Type application/json'],
    'space before the colon' => ['Content-Type : application/json'],
    'empty name' => [': application/json'],
    'folded line' => [' application/json'],
]);

it('reads the head one byte at a time and leaves the body in the stream', function (): void {
    $head = "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\n";
    $stream = Utils::streamFor($head . '{}');
    $recorder = new TimeoutRecorder();

    expect(MetadataHead::read($stream, microtime(true) + 5, $recorder)->status)->toBe(200)
        ->and($stream->tell())->toBe(strlen($head))
        ->and($recorder->timeouts)->toHaveCount(strlen($head));
});

it('reads a head of exactly the limit', function (): void {
    $start = "HTTP/1.1 200 OK\r\nX-Filler: ";
    $head = $start . str_repeat('a', MetadataHead::MAX_BYTES - strlen($start) - 4) . "\r\n\r\n";

    expect(MetadataHead::read(Utils::streamFor($head), microtime(true) + 5, new TimeoutRecorder())->status)->toBe(200);
});

it('refuses a head larger than the limit after it reads the limit', function (): void {
    $stream = Utils::streamFor("HTTP/1.1 200 OK\r\nX-Filler: " . str_repeat('a', MetadataHead::MAX_BYTES) . "\r\n\r\n");

    expect(fn (): MetadataHead => MetadataHead::read($stream, microtime(true) + 5, new TimeoutRecorder()))
        ->toThrow(InvalidClientMetadata::class, 'the response headers are larger than 8192 bytes')
        ->and($stream->tell())->toBe(MetadataHead::MAX_BYTES);
});

it('refuses a response that ends before the end of its headers', function (): void {
    expect(fn (): MetadataHead => MetadataHead::read(Utils::streamFor("HTTP/1.1 200 OK\r\n"), microtime(true) + 5, new TimeoutRecorder()))
        ->toThrow(InvalidClientMetadata::class, 'the response ends before the end of its headers');
});

it('refuses the head when the deadline has passed', function (): void {
    $stream = Utils::streamFor("HTTP/1.1 200 OK\r\n\r\n");

    expect(fn (): MetadataHead => MetadataHead::read($stream, microtime(true) - 1, new TimeoutRecorder()))
        ->toThrow(InvalidClientMetadata::class, 'the document takes longer than the response timeout')
        ->and($stream->tell())->toBe(0);
});
