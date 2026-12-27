<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\MetadataHead;

it('reads the status, the content coding and the chunked transfer coding of a response', function (): void {
    $head = MetadataHead::parse("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\ncontent-encoding: gzip\r\nContent-Encoding:  br \r\nTRANSFER-ENCODING: Chunked\r\n\r\n");

    expect($head->status)->toBe(200)
        ->and($head->contentCoding)->toBe('gzip, br')
        ->and($head->delimited)->toBeTrue();
});

it('reads a response with a Content-Length, without a content coding or a transfer coding', function (string $statusLine, int $status): void {
    $head = MetadataHead::parse($statusLine . "\r\ncontent-length: 2\r\n\r\n");

    expect($head->status)->toBe($status)
        ->and($head->contentCoding)->toBeNull()
        ->and($head->delimited)->toBeTrue();
})->with([
    'HTTP/1.1' => ['HTTP/1.1 200 OK', 200],
    'HTTP/1.0' => ['HTTP/1.0 404 Not Found', 404],
    'no reason phrase' => ['HTTP/1.1 302', 302],
]);

it('reads a response without headers, so without delimitation', function (): void {
    $head = MetadataHead::parse("HTTP/1.1 204 No Content\r\n\r\n");

    expect($head->status)->toBe(204)
        ->and($head->delimited)->toBeFalse();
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

it('accepts the head of a complete metadata document', function (string $head): void {
    MetadataHead::parse($head)->checkDocument();

    expect(MetadataHead::parse($head)->status)->toBe(200);
})->with([
    'Content-Length' => ["HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\n"],
    'chunked' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n"],
]);

it('refuses the head of a response that cannot give a complete metadata document', function (string $head, string $reason): void {
    expect(fn () => MetadataHead::parse($head)->checkDocument())->toThrow(InvalidClientMetadata::class, $reason);
})->with([
    'another status' => ["HTTP/1.1 201 Created\r\nContent-Length: 2\r\n\r\n", 'the metadata document has another status than 200'],
    'a redirect' => ["HTTP/1.1 302 Found\r\nLocation: /other.json\r\nContent-Length: 0\r\n\r\n", 'the metadata document has another status than 200'],
    'a content coding' => ["HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 2\r\n\r\n", 'the document has a content coding, but the client asks for none (Accept-Encoding: identity)'],
    'an empty Content-Encoding header' => ["HTTP/1.1 200 OK\r\nContent-Encoding: \r\nContent-Length: 2\r\n\r\n", 'the document has a content coding, but the client asks for none (Accept-Encoding: identity)'],
    'the identity content coding' => ["HTTP/1.1 200 OK\r\nContent-Encoding: identity\r\nContent-Length: 2\r\n\r\n", 'the document has a content coding'],
    'neither Content-Length nor chunked' => ["HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n", 'the response has neither a Content-Length nor the chunked transfer coding'],
]);
