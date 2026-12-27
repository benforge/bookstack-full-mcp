<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\AttachmentContent;
use BookStackFullMcp\BookStack\FileBytes;
use BookStackFullMcp\BookStack\FileTransferFailed;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A native attachment read: the JSON of the attachment, with the base64 of
 * the file streamed in its content field.
 */
function nativeAttachmentStream(string $base64, bool &$streamed = false): StreamedResponse
{
    return new StreamedResponse(static function () use ($base64, &$streamed): void {
        $streamed = true;
        echo '{"id":7,"name":"Report","content":"';
        echo $base64;
        echo '","links":{"html":"<a href=\"x\">Report<\/a>"}}';
    }, 200, ['Content-Type' => 'application/json']);
}

it('gives the native JSON of a streamed file that has its declared length', function (): void {
    $bytes = random_bytes(3000);

    expect(AttachmentContent::verified(nativeAttachmentStream(base64_encode($bytes)), 3000))->toBe([
        'id' => 7,
        'name' => 'Report',
        'content' => base64_encode($bytes),
        'links' => ['html' => '<a href="x">Report</a>'],
    ]);
});

it('refuses a file above the limit before BookStack streams it', function (): void {
    $streamed = false;
    $response = nativeAttachmentStream('', $streamed);

    expect(fn (): array => AttachmentContent::verified($response, FileBytes::MAX_BYTES + 1))
        ->toThrow(FileTransferFailed::class, 'The file has 1048577 bytes. The limit is 1048576 bytes.')
        ->and($streamed)->toBeFalse();
});

it('refuses a streamed file that is shorter than its declared length', function (): void {
    $bytes = random_bytes(3000);

    expect(fn (): array => AttachmentContent::verified(nativeAttachmentStream(base64_encode(substr($bytes, 0, 2997))), 3000))
        ->toThrow(FileTransferFailed::class, 'The BookStack file length does not match its content.');
});

it('refuses a streamed body without a base64 content field', function (string $body): void {
    $response = new StreamedResponse(static function () use ($body): void {
        echo $body;
    });

    expect(fn (): array => AttachmentContent::verified($response, 0))
        ->toThrow(FileTransferFailed::class, 'The BookStack attachment read did not complete.');
})->with([
    'a cut JSON body' => ['{"id":7,"content":"QUJD'],
    'no content field' => ['{"id":7}'],
    'a content that is not a string' => ['{"id":7,"content":null}'],
    'a JSON list' => ['["QUJD"]'],
]);

it('refuses a streamed content that is not standard base64', function (): void {
    expect(fn (): array => AttachmentContent::verified(nativeAttachmentStream('QUI'), 2))
        ->toThrow(FileTransferFailed::class, 'The BookStack file length does not match its content.');
});
