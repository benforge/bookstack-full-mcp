<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\GatewayResult;
use BookStackFullMcp\BookStack\ImageContent;
use Symfony\Component\HttpFoundation\StreamedResponse;

it('gives no message for an image, and never its bytes', function (): void {
    $response = new StreamedResponse(static function (): void {
        echo 'GIF89a image bytes';
    }, 200, ['Content-Length' => '18', 'Content-Type' => 'image/gif']);
    $result = new GatewayResult(200, ImageContent::read($response));

    expect($result->message())->toBe('');
});
