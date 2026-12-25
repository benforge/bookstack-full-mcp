<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\ExportTransfer;
use BookStackFullMcp\BookStack\ExportTransferFailed;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

it('refuses to read a stream as a text export', function (): void {
    $stream = new StreamedResponse(static function (): void {
        echo 'sample';
    }, 200, ['Content-Length' => '6']);

    expect(fn (): string => ExportTransfer::read($stream))
        ->toThrow(ExportTransferFailed::class, 'The BookStack export length does not match its body.');
});

it('refuses a text export without a valid declared length', function (?string $length): void {
    $headers = $length === null ? [] : ['Content-Length' => $length];
    expect(fn (): string => ExportTransfer::read(new Response('sample', 200, $headers)))
        ->toThrow(ExportTransferFailed::class, 'BookStack did not provide the export length.');
})->with([null, 'unknown']);

it('refuses a text export when the body is shorter than its declared length', function (): void {
    expect(fn (): string => ExportTransfer::read(new Response('sample', 200, ['Content-Length' => '7'])))
        ->toThrow(ExportTransferFailed::class, 'The BookStack export length does not match its body.');
});
