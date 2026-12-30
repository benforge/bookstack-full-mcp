<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\Multipart;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Png;
use BookStackFullMcp\Tests\Http\Support\Script;

it('reads a scaled image only under the exact image folder', function (): void {
    $host = Fixtures::get();
    $upload = Multipart::send(
        $host->baseUrl() . '/api/image-gallery',
        $host->nativeHeaders('writer'),
        ['type' => 'gallery', 'uploaded_to' => $host->pageId('shared')],
        'plan.png',
        Png::random(),
        'image',
    );
    expect($upload->status)->toBe(200);
    $url = Json::string($upload->json(), 'thumbs.display');
    expect($url)->toContain('/scaled-');

    // BookStack strips the prefix even without the final slash.
    $other = str_replace('/uploads/images/', '/uploads/images', $url);
    $rest = $host->nativeReadAs('writer', 'image-gallery/url/data?' . http_build_query(['url' => $other]));
    expect($rest->status)->toBe(200);

    $token = OAuth::issue('writer', OAuth::READ)->accessToken;
    $read = static fn (string $path): array => Mcp::result(Mcp::callTool($token, 'bookstack_images_read_data_for_url', ['url' => $path]));
    expect(Json::get($read($url), 'content.0.data'))->toBe(base64_encode($rest->body))
        ->and(Json::get($read($other), 'content'))->toBe([
            ['type' => 'text', 'text' => 'Image not found or your account cannot see the related page, book, or shelf.'],
        ]);
});

it('loads all and only the image rows that match the path', function (): void {
    $paths = Script::run('image-lookup.php', [Fixtures::get()->instancePath()]);
    $path = '/uploads/images/system/lookup.png';

    expect(json_decode($paths, true, flags: JSON_THROW_ON_ERROR))->toBe([$path, $path]);
});
