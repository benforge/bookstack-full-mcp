<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\Multipart;
use BookStackFullMcp\Tests\Http\Support\OAuth;

it('refuses a foreign image URL that BookStack resolves to a stored image', function (): void {
    $host = Fixtures::get();
    // A black PNG image of 2 by 2 pixels.
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgQAYAAA4AAbGa6gYAAAAASUVORK5CYII=', true);
    $fields = ['type' => 'gallery', 'uploaded_to' => $host->pageId('shared')];
    $upload = Multipart::send($host->baseUrl() . '/api/image-gallery', $host->nativeHeaders('writer'), $fields, 'plan.png', $png, 'image');
    expect($upload->status)->toBe(200, $upload->body);
    $base = $host->baseUrl() . '/uploads/images/';
    $url = Json::string($upload->json(), 'url');
    expect($url)->toStartWith($base);

    // BookStack removes the dot segments of the path, so this URL of another host reads the stored file.
    // The URL also has the stored path at the end of a prefix as long as the base URL.
    $prefix = '/../../uploads/images/';
    $input = ['url' => 'https://' . str_repeat('a', strlen($base) - strlen('https://' . $prefix)) . $prefix . substr($url, strlen($base))];
    expect(substr($input['url'], strlen($base)))->toBe(substr($url, strlen($base)));
    $rest = $host->nativeReadAs('writer', 'image-gallery/url/data?' . http_build_query($input));
    expect($rest->status)->toBe(200)
        ->and(hash('sha256', $rest->body))->toBe(hash('sha256', $png));

    $reply = Mcp::result(Mcp::callTool(OAuth::token('writer', OAuth::READ)->accessToken, 'bookstack_images_read_data_for_url', $input));
    expect(Json::get($reply, 'isError'))->toBeTrue()
        ->and(Json::get($reply, 'content'))->toBe([['type' => 'text', 'text' => 'Image not found or your account cannot see the related page, book, or shelf.']]);
});

it('refuses an image URL path that BookStack storage refuses above the image folder', function (): void {
    $host = Fixtures::get();
    $input = ['url' => $host->baseUrl() . '/uploads/images/gallery/../../../.env'];
    expect($host->nativeReadAs('writer', 'image-gallery/url/data?' . http_build_query($input))->status)->not->toBe(200);

    $reply = Mcp::result(Mcp::callTool(OAuth::token('writer', OAuth::READ)->accessToken, 'bookstack_images_read_data_for_url', $input));
    expect(Json::get($reply, 'isError'))->toBeTrue()
        ->and(Json::get($reply, 'content'))->toBe([['type' => 'text', 'text' => 'Image not found or your account cannot see the related page, book, or shelf.']]);
});
