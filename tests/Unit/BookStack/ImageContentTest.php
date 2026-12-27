<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\FileTransferFailed;
use BookStackFullMcp\BookStack\ImageContent;
use Symfony\Component\HttpFoundation\StreamedResponse;

it('refuses invalid image headers before the stream starts', function (string $length, string $mime): void {
    $streamed = false;
    $response = new StreamedResponse(static function () use (&$streamed): void {
        $streamed = true;
    }, 200, ['Content-Length' => $length, 'Content-Type' => $mime]);

    expect(fn (): ImageContent => ImageContent::read($response))->toThrow(FileTransferFailed::class)
        ->and($streamed)->toBeFalse();
})->with([['1048577', 'image/png'], ['invalid', 'image/png'], ['12', 'text/html']]);

it('refuses a short image without leaking bytes or changing the output buffer level', function (bool $close): void {
    $level = ob_get_level();
    $response = new StreamedResponse(static function () use ($close): void {
        if ($close) {
            ob_end_clean();
        }
        echo 'partial';
    }, 200, ['Content-Length' => '20', 'Content-Type' => 'image/png']);

    expect(fn (): ImageContent => ImageContent::read($response))
        ->toThrow(FileTransferFailed::class, 'The BookStack file length does not match its content.')
        ->and(ob_get_level())->toBe($level);
})->with([true, false]);
