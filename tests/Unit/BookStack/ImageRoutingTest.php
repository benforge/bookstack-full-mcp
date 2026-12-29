<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\CoverImage;
use BookStackFullMcp\BookStack\FileTransferFailed;
use BookStackFullMcp\BookStack\FileUpload;
use BookStackFullMcp\BookStack\ImageContent;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

it('leaves a file error on a JSON response to the native route', function (): void {
    $error = new FileTransferFailed('Native error');
    $response = (new JsonResponse())->withException($error);

    CoverImage::throwRefusal($response);

    expect($response->exception)->toBe($error);
});

it('skips the cover check for a read even with an image argument', function (): void {
    $image = FileUpload::fromArgument(['name' => 'cover.png', 'content_base64' => base64_encode('bytes')]);

    expect(CoverImage::check(new Container(), new Operation('read', 'GET', 'books'), ['image' => $image]))->toBeNull();
});

it('refuses an image with a missing stream header', function (string $missing): void {
    $response = new StreamedResponse(null, 200, ['Content-Length' => '1', 'Content-Type' => 'image/png']);
    $response->headers->remove($missing);

    expect(fn (): ImageContent => ImageContent::read($response))
        ->toThrow(FileTransferFailed::class, 'BookStack did not provide the image length and type.');
})->with(['Content-Length', 'Content-Type']);

it('skips the cover check when creating a book without a file', function (): void {
    expect(CoverImage::check(new Container(), new Operation('create', 'POST', 'books'), []))->toBeNull();
});
