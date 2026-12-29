<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\ExportTransfer;
use BookStackFullMcp\BookStack\FileBytes;
use BookStackFullMcp\BookStack\FileTransferFailed;

it('keeps the byte limit of the text exports', function (): void {
    expect(FileBytes::MAX_BYTES)->toBe(ExportTransfer::MAX_BYTES)
        ->and(FileBytes::MAX_BYTES)->toBe(1048576);
});

it('decodes standard base64 with padding to the same bytes', function (string $bytes): void {
    expect(FileBytes::fromBase64(base64_encode($bytes))->bytes)->toBe($bytes);
})->with([
    'no byte' => [''],
    'one byte' => ["\xff"],
    'two bytes' => ["\x00\xfe"],
    'three bytes' => ['abc'],
    'random bytes' => [random_bytes(1000)],
]);

it('refuses a client file that is not standard base64 with padding', function (string $base64): void {
    expect(fn (): FileBytes => FileBytes::fromBase64($base64))
        ->toThrow(FileTransferFailed::class, 'The file content is not valid base64.');
})->with([
    'a character outside the alphabet' => ['QUJ*'],
    'the URL alphabet' => ['-_-_'],
    'no padding' => ['QUI'],
    'too much padding' => ['QQ==='],
    'a space' => ['QU JD'],
    'a line break' => ["QUJD\n"],
    'unused bits that are not zero' => ['QR=='],
]);

it('accepts a client file of exactly the limit and refuses one byte more with its size and the limit', function (): void {
    $limit = str_repeat('a', FileBytes::MAX_BYTES);

    expect(strlen(FileBytes::fromBase64(base64_encode($limit))->bytes))->toBe(FileBytes::MAX_BYTES)
        ->and(fn (): FileBytes => FileBytes::fromBase64(base64_encode($limit . 'a')))
        ->toThrow(FileTransferFailed::class, 'The file has 1048577 bytes. The limit is 1048576 bytes.');
});

it('refuses base64 text far above the limit without decoding it, with the size and the limit', function (): void {
    // 4 MiB of base64 text gives 3 MiB of bytes. Its decoding and the check
    // of the decoded bytes would use more than 6 MiB of memory.
    $base64 = str_repeat('QUJD', 1048576);
    memory_reset_peak_usage();
    $before = memory_get_peak_usage();

    expect(fn (): FileBytes => FileBytes::fromBase64($base64))
        ->toThrow(FileTransferFailed::class, 'The file has 3145728 bytes. The limit is 1048576 bytes.')
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(1048576);
});

it('gives the size of padded base64 text above the limit, and refuses other text above the limit as not valid base64', function (): void {
    $padded = base64_encode(str_repeat('a', FileBytes::MAX_BYTES + 4));

    expect(fn (): FileBytes => FileBytes::fromBase64($padded))
        ->toThrow(FileTransferFailed::class, 'The file has 1048580 bytes. The limit is 1048576 bytes.')
        ->and(fn (): FileBytes => FileBytes::fromBase64($padded . "\n"))
        ->toThrow(FileTransferFailed::class, 'The file content is not valid base64.')
        ->and(fn (): FileBytes => FileBytes::fromBase64(substr($padded, 0, -1)))
        ->toThrow(FileTransferFailed::class, 'The file content is not valid base64.')
        ->and(fn (): FileBytes => FileBytes::fromBase64('=' . substr($padded, 1)))
        ->toThrow(FileTransferFailed::class, 'The file content is not valid base64.');
});

it('checks the unused bits of base64 text above the limit', function (string $end, string $message): void {
    expect(fn (): FileBytes => FileBytes::fromBase64(str_repeat('QUJD', 349526) . $end))
        ->toThrow(FileTransferFailed::class, $message);
})->with([
    'two padding signs' => ['YQ==', 'The file has 1048579 bytes. The limit is 1048576 bytes.'],
    'two padding signs after unused bits that are not zero' => ['YR==', 'The file content is not valid base64.'],
    'one padding sign' => ['YWI=', 'The file has 1048580 bytes. The limit is 1048576 bytes.'],
    'one padding sign after unused bits that are not zero' => ['YWJ=', 'The file content is not valid base64.'],
]);

it('reads native file bytes that have the declared length', function (): void {
    $bytes = random_bytes(64);

    expect(FileBytes::read($bytes, 64)->bytes)->toBe($bytes);
});

it('refuses native file bytes that do not have the declared length', function (int $declared): void {
    expect(fn (): FileBytes => FileBytes::read('sample', $declared))
        ->toThrow(FileTransferFailed::class, 'The BookStack file length does not match its content.');
})->with([5, 7, 0]);

it('refuses a declared native file length above the limit with the size and the limit', function (): void {
    expect(fn (): FileBytes => FileBytes::read('', FileBytes::MAX_BYTES + 10))
        ->toThrow(FileTransferFailed::class, 'The file has 1048586 bytes. The limit is 1048576 bytes.')
        ->and(fn (): int => FileBytes::bounded(FileBytes::MAX_BYTES + 1))
        ->toThrow(FileTransferFailed::class, 'The file has 1048577 bytes. The limit is 1048576 bytes.')
        ->and(FileBytes::bounded(FileBytes::MAX_BYTES))->toBe(FileBytes::MAX_BYTES);
});
