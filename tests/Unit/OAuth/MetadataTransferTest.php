<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\MetadataTransfer;

/*
 * curl gives the head line by line, then the body in parts. A callback that
 * returns another size than the size of its data stops the transfer.
 */

/**
 * Gives each line to the transfer as curl does, and returns the result of each call.
 *
 * @param list<string> $lines
 *
 * @return list<int>
 */
function metadataHeaderResults(MetadataTransfer $transfer, array $lines): array
{
    $handle = curl_init();
    assert($handle instanceof CurlHandle);

    return array_map(static fn (string $line): int => $transfer->header($handle, $line), $lines);
}

/**
 * @param list<string> $parts
 *
 * @return list<int>
 */
function metadataWriteResults(MetadataTransfer $transfer, array $parts): array
{
    $handle = curl_init();
    assert($handle instanceof CurlHandle);

    return array_map(static fn (string $part): int => $transfer->write($handle, $part), $parts);
}

it('gives the body of a complete response after its head', function (): void {
    $transfer = new MetadataTransfer(5120);
    $lines = ["HTTP/1.1 200 OK\r\n", "Content-Length: 7\r\n", "\r\n"];

    expect(metadataHeaderResults($transfer, $lines))->toBe([17, 19, 2])
        ->and(metadataWriteResults($transfer, ['{"a"', ':1}']))->toBe([4, 3])
        ->and($transfer->document(CURLE_OK))->toBe('{"a":1}');
});

it('reads header lines that end with a line feed only', function (): void {
    $transfer = new MetadataTransfer(5120);

    expect(metadataHeaderResults($transfer, ["HTTP/1.1 200 OK\n", "Transfer-Encoding: chunked\n", "\n"]))->toBe([16, 27, 1])
        ->and($transfer->document(CURLE_OK))->toBe('');
});

it('waits for the final head after an interim response', function (): void {
    $transfer = new MetadataTransfer(5120);
    $lines = ["HTTP/1.1 103 Early Hints\r\n", "\r\n", "HTTP/1.1 200 OK\r\n", "Content-Length: 2\r\n", "\r\n"];

    expect(metadataHeaderResults($transfer, $lines))->toBe([26, 2, 17, 19, 2])
        ->and(metadataWriteResults($transfer, ['{}']))->toBe([2])
        ->and($transfer->document(CURLE_OK))->toBe('{}');
});

it('reads a status below 200 as an interim response', function (): void {
    $transfer = new MetadataTransfer(5120);
    $lines = ["HTTP/1.1 199 Interim\r\n", "\r\n", "HTTP/1.1 200 OK\r\n", "Content-Length: 0\r\n", "\r\n"];

    expect(metadataHeaderResults($transfer, $lines))->toBe([22, 2, 17, 19, 2])
        ->and($transfer->document(CURLE_OK))->toBe('');
});

it('gives the refusal of a transfer that curl could not start', function (): void {
    expect(MetadataTransfer::failure(CURLE_FAILED_INIT)->getMessage())->toBe('Invalid client metadata: the metadata document cannot be fetched.');
});

it('refuses an interim response that is not valid', function (): void {
    $transfer = new MetadataTransfer(5120);

    expect(metadataHeaderResults($transfer, ["HTTP/1.1 103 Early Hints\r\n", "Link </a>\r\n", "\r\n"]))->toBe([26, 11, 0])
        ->and(fn (): string => $transfer->document(CURLE_WRITE_ERROR))->toThrow(InvalidClientMetadata::class, 'the response has a header line that is not valid');
});

it('stops the transfer at the end of a head that cannot give a complete document', function (string $head, string $reason): void {
    $transfer = new MetadataTransfer(5120);
    $lines = preg_split('/(?<=\n)/', $head, flags: PREG_SPLIT_NO_EMPTY);
    assert(is_array($lines));
    $results = metadataHeaderResults($transfer, $lines);

    expect(array_slice($results, 0, -1))->toBe(array_map(strlen(...), array_slice($lines, 0, -1)))
        ->and($results[count($results) - 1])->toBe(0)
        ->and(fn (): string => $transfer->document(CURLE_WRITE_ERROR))->toThrow(InvalidClientMetadata::class, $reason);
})->with([
    'another status' => ["HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\n\r\n", 'the metadata document has another status than 200'],
    'a content coding' => ["HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: 2\r\n\r\n", 'the document has a content coding'],
    'no delimitation' => ["HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n", 'the response has neither a Content-Length nor the chunked transfer coding'],
    'another transfer coding' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: gzip, chunked\r\n\r\n", 'the response has another transfer coding than chunked'],
    'HTTP/2' => ["HTTP/2 200\r\ncontent-length: 2\r\n\r\n", 'the response has no HTTP/1.1 status line'],
]);

it('accepts a head of exactly 8192 bytes', function (): void {
    $transfer = new MetadataTransfer(5120);
    $start = "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n";
    $filler = 'X-Filler: ' . str_repeat('a', 8192 - strlen($start) - 14) . "\r\n";

    expect(metadataHeaderResults($transfer, ["HTTP/1.1 200 OK\r\n", "Content-Length: 0\r\n", $filler, "\r\n"]))->toBe([17, 19, strlen($filler), 2])
        ->and($transfer->document(CURLE_OK))->toBe('');
});

it('stops the transfer at the line that makes the head larger than 8192 bytes', function (): void {
    $transfer = new MetadataTransfer(5120);
    $start = "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n";
    $filler = 'X-Filler: ' . str_repeat('a', 8192 - strlen($start) - 11) . "\r\n";

    expect(metadataHeaderResults($transfer, ["HTTP/1.1 200 OK\r\n", "Content-Length: 0\r\n", $filler]))->toBe([17, 19, 0])
        ->and(fn (): string => $transfer->document(CURLE_WRITE_ERROR))->toThrow(InvalidClientMetadata::class, 'the response headers are larger than 8192 bytes');
});

it('gives a body of exactly the limit', function (): void {
    $transfer = new MetadataTransfer(5120);

    expect(metadataWriteResults($transfer, [str_repeat('a', 5000), str_repeat('b', 120)]))->toBe([5000, 120])
        ->and($transfer->document(CURLE_OK))->toBe(str_repeat('a', 5000) . str_repeat('b', 120));
});

it('stops the transfer when the body gets larger than the limit and keeps the limit plus one byte', function (int $first, int $second, int $firstResult): void {
    $transfer = new MetadataTransfer(5120);
    $parts = $second === 0 ? [str_repeat('a', $first)] : [str_repeat('a', $first), str_repeat('b', $second)];

    expect(metadataWriteResults($transfer, $parts))->toBe($second === 0 ? [$firstResult] : [$firstResult, 0])
        ->and(fn (): string => $transfer->document(CURLE_WRITE_ERROR))
        ->toThrow(InvalidClientMetadata::class, 'the document is larger than 5120 bytes (the client read 5121 bytes)');
})->with([
    'one part of 5121 bytes' => [5121, 0, 0],
    'one part of 16 KiB' => [16384, 0, 0],
    'a part after the limit' => [5120, 1, 5120],
    'a large part after a first part' => [5000, 16384, 5000],
]);

it('uses the limit that it gets', function (): void {
    $transfer = new MetadataTransfer(3);

    expect(metadataWriteResults($transfer, ['abcd']))->toBe([0])
        ->and(fn (): string => $transfer->document(CURLE_WRITE_ERROR))
        ->toThrow(InvalidClientMetadata::class, 'the document is larger than 3 bytes (the client read 4 bytes)');
});

it('gives a stable reason for each transfer error, without the message of curl', function (int $error, string $reason): void {
    expect(fn (): string => (new MetadataTransfer(5120))->document($error))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: ' . $reason . '.');
})->with([
    'timeout' => [CURLE_OPERATION_TIMEDOUT, 'the document takes longer than the response timeout'],
    'body shorter than its size' => [CURLE_PARTIAL_FILE, 'the response ends before the end of the document'],
    'connection refused' => [CURLE_COULDNT_CONNECT, 'the metadata document cannot be fetched'],
    'certificate not trusted' => [CURLE_SSL_CACERT, 'the metadata document cannot be fetched'],
    'name not resolved' => [CURLE_COULDNT_RESOLVE_HOST, 'the metadata document cannot be fetched'],
]);

it('gives the reason of its own refusal before the error of curl', function (): void {
    $transfer = new MetadataTransfer(5120);
    metadataHeaderResults($transfer, ["HTTP/1.1 500 Internal Server Error\r\n", "Content-Length: 0\r\n", "\r\n"]);

    expect(fn (): string => $transfer->document(CURLE_OPERATION_TIMEDOUT))
        ->toThrow(InvalidClientMetadata::class, 'the metadata document has another status than 200');
});
