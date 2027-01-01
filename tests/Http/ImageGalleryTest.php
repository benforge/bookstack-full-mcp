<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\Multipart;
use BookStackFullMcp\Tests\Http\Support\OAuth;

const IMAGE_UNAVAILABLE = 'Image not found or your account cannot see the related page, book, or shelf.';

// Two black PNG images, 2 by 2 and 5 by 2 pixels.
const GALLERY_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgQAYAAA4AAbGa6gYAAAAASUVORK5CYII=';
const GALLERY_REPLACEMENT = 'iVBORw0KGgoAAAANSUhEUgAAAAUAAAACCAIAAAAfCIEKAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgwA8AACAAASxQOtYAAAAASUVORK5CYII=';

function galleryPng(): string
{
    return base64_decode(GALLERY_PNG, true);
}

/** @return array{name: string, content_base64: string} */
function galleryFile(string $bytes): array
{
    return ['name' => 'plan.png', 'content_base64' => base64_encode($bytes)];
}

/** @param array<string, int|string> $fields */
function galleryUpload(
    array $fields,
    string $bytes,
    string $account = 'writer',
    string $filename = 'plan.png',
): HttpResponse {
    $host = Fixtures::get();

    return Multipart::send(
        $host->baseUrl() . '/api/image-gallery',
        $host->nativeHeaders($account),
        $fields,
        $filename,
        $bytes,
        'image',
    );
}

/**
 * @param array<string, mixed> $arguments
 *
 * @return array<array-key, mixed>
 */
function galleryCall(string $token, string $action, array $arguments): array
{
    return Mcp::result(Mcp::callTool($token, 'bookstack_images_' . $action, $arguments));
}

/** @return array<array-key, mixed> */
function galleryStored(string $type = 'gallery'): array
{
    $response = galleryUpload([
        'type' => $type,
        'uploaded_to' => Fixtures::get()->pageId('shared'),
    ], galleryPng());
    expect($response->status)->toBe(200, $response->body);

    return $response->json();
}

/**
 * @param array<array-key, mixed> $image
 *
 * @return list<array{string, array<string, int|string>, string}>
 */
function galleryReads(array $image): array
{
    $id = Json::int($image, 'id');
    $url = ['url' => Json::string($image, 'url')];

    return [
        ['read_data', ['id' => $id], "image-gallery/$id/data"],
        ['read_data_for_url', $url, 'image-gallery/url/data?' . http_build_query($url)],
    ];
}

/** @param array<array-key, mixed> $image */
function expectGalleryBytes(string $token, array $image, string $bytes): void
{
    foreach (galleryReads($image) as [$action, $input, $path]) {
        $rest = Fixtures::get()->nativeReadAs('writer', $path);
        expect($rest->status)->toBe(200, $path)
            ->and(hash('sha256', $rest->body))->toBe(hash('sha256', $bytes));
        $result = galleryCall($token, $action, $input);
        expectImageResponse($result, $rest);
    }
}

/** @param array<array-key, mixed> $result */
function expectImageResponse(array $result, HttpResponse $rest): void
{
    expect(Json::get($result, 'content.0.type'))->toBe('image')
        ->and(Json::get($result, 'content.0.mimeType'))->toBe($rest->header('Content-Type'));
    $data = base64_decode(Json::string($result, 'content.0.data'), true);
    expect(hash('sha256', (string) $data))->toBe(hash('sha256', $rest->body));
}

function galleryCover(string $resource): int
{
    $host = Fixtures::get();
    $response = Multipart::send(
        $host->baseUrl() . '/api/' . $resource,
        $host->nativeHeaders('admin'),
        ['name' => 'Cover ' . bin2hex(random_bytes(5))],
        'cover.png',
        galleryPng(),
        'image',
    );
    expect($response->status)->toBe(200);

    return Json::int($response->json(), 'id');
}

function expectImageUrl(string $url): void
{
    $input = ['url' => $url];
    $rest = Fixtures::get()->nativeReadAs('writer', 'image-gallery/url/data?' . http_build_query($input));
    expect($rest->status)->toBe(200)->and($rest->body)->not->toBeEmpty();
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    expectImageResponse(galleryCall($token, 'read_data_for_url', $input), $rest);
}

it('reads a visible cover by URL like REST', function (string $resource): void {
    $id = galleryCover($resource);
    $entity = Fixtures::get()->nativeReadAs('writer', "$resource/$id");
    expectImageUrl(Json::string($entity->json(), 'cover.url'));
})->with(['books', 'shelves']);

/*
 * BookStack storage normalizes the path of the URL before it reads the file:
 * it removes "uploads/images/", empty and "." segments, and resolves "..".
 */
it('reads a gallery image by a URL path that BookStack storage normalizes, like REST', function (string $search, string $replace): void {
    $url = Json::string(galleryStored(), 'url');
    expect($url)->toStartWith(Fixtures::get()->baseUrl() . '/uploads/images/gallery/');

    expectImageUrl(str_replace($search, $replace, $url));
})->with([
    'a dot segment' => ['/uploads/images/', '/uploads/images/./'],
    'an empty segment' => ['/gallery/', '/gallery//'],
    'a parent segment' => ['/gallery/', '/gallery/../gallery/'],
    'the image folder again' => ['/uploads/images/', '/uploads/images/uploads/images/'],
]);

it('reads an avatar or site logo by URL like REST', function (string $type): void {
    $image = Database::rows('images', ['type' => $type, 'name' => $type === 'user' ? 'avatar.png' : 'logo.png']);
    expectImageUrl(Json::string($image, '0.url'));
})->with(['user', 'system']);

it('refuses a hidden cover by URL without claiming a REST error', function (string $resource, string $type): void {
    $host = Fixtures::get();
    $id = galleryCover($resource);
    $url = Json::string($host->nativeReadAs('admin', "$resource/$id")->json(), 'cover.url');
    expect($host->nativeApi('PUT', "content-permissions/$type/$id", [
        'fallback_permissions' => ['inheriting' => false, 'view' => false, 'create' => false, 'update' => false, 'delete' => false],
    ])->status)->toBe(200);
    expect($host->nativeReadAs('writer', "$resource/$id")->status)->toBe(404);
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    expectGalleryError(galleryCall($token, 'read_data_for_url', ['url' => $url]), IMAGE_UNAVAILABLE);
})->with([['books', 'book'], ['shelves', 'bookshelf']]);

it('matches the REST image cycle and replaces the file without changing the image ID', function (string $type): void {
    $host = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $fields = ['type' => $type, 'uploaded_to' => $host->pageId('shared'), 'name' => 'Floor plan'];
    $created = galleryCall($token, 'create', $fields + ['image' => galleryFile(galleryPng())]);
    $image = Json::array($created, 'structuredContent');
    $id = Json::int($image, 'id');
    $path = "image-gallery/$id";
    $query = ['filter' => ['id' => $id]];
    $list = galleryCall($token, 'list', $query);
    $read = galleryCall($token, 'read', ['id' => $id]);
    $listing = 'image-gallery?' . http_build_query($query);
    expect(array_intersect_key($image, $fields))->toEqual($fields)
        ->and(Json::get($list, 'structuredContent'))
        ->toBe($host->nativeReadAs('writer', $listing)->json())
        ->and(Json::get($read, 'structuredContent'))
        ->toBe($host->nativeReadAs('writer', $path)->json());

    $rename = galleryCall($token, 'update', ['id' => $id, 'name' => 'Ground floor']);
    expect(Json::get($rename, 'structuredContent.name'))->toBe('Ground floor')
        ->and(Json::get($rename, 'structuredContent'))->toEqual($host->nativeReadAs('writer', $path)->json());
    $bytes = base64_decode(GALLERY_REPLACEMENT, true);
    $replace = galleryCall($token, 'update', ['id' => $id, 'image' => galleryFile($bytes)]);
    expect(Json::get($replace, 'structuredContent.id'))->toBe($id);
    expectGalleryBytes($token, $image, $bytes);

    expect(Json::get(galleryCall($token, 'delete', ['id' => $id]), 'isError'))->toBeFalse()
        ->and($host->nativeReadAs('writer', $path)->status)->toBe(404);
})->with(['gallery', 'drawio']);

it('reads the native image by ID and URL with read consent', function (string $type): void {
    expectGalleryBytes(OAuth::token('writer', OAuth::READ)->accessToken, galleryStored($type), galleryPng());
})->with(['gallery', 'drawio']);

/** @param array<array-key, mixed> $result */
function expectGalleryError(array $result, string $message): void
{
    expect(Json::get($result, 'isError'))->toBeTrue()
        ->and(Json::get($result, 'structuredContent'))->toBeNull()
        ->and(Json::get($result, 'content'))->toBe([['type' => 'text', 'text' => $message]]);
}

function galleryError(HttpResponse $rest): string
{
    $body = $rest->json();

    return sprintf('BookStack returned HTTP %d: %s', $rest->status, Json::string($body, 'error.message') . $rest->validationDetails());
}

it('refuses a foreign image URL like REST', function (): void {
    $input = ['url' => 'https://other.example.test/uploads/images/gallery/plan.png'];
    $rest = Fixtures::get()->nativeReadAs('writer', 'image-gallery/url/data?' . http_build_query($input));
    expect($rest->status)->toBe(404);
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    expectGalleryError(
        galleryCall($token, 'read_data_for_url', $input),
        galleryError($rest),
    );
});

/*
 * BookStack storage refuses a path above the image folder, so REST refuses
 * the URL and the module reads no file.
 */
it('refuses an image URL path above the image folder like REST', function (): void {
    $input = ['url' => Fixtures::get()->baseUrl() . '/uploads/images/gallery/../../../.env'];
    $rest = Fixtures::get()->nativeReadAs('writer', 'image-gallery/url/data?' . http_build_query($input));
    expect($rest->status)->not->toBe(200);
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    expectGalleryError(galleryCall($token, 'read_data_for_url', $input), galleryError($rest));
});

it('keeps both image reads private when the page is hidden', function (): void {
    $host = Fixtures::get();
    $page = $host->nativeApi('POST', 'pages', [
        'book_id' => $host->hiddenParentId('book'),
        'name' => 'Private diagram',
        'html' => '<p>Private</p>',
    ]);
    $image = galleryUpload([
        'type' => 'gallery',
        'uploaded_to' => Json::int($page->json(), 'id'),
    ], galleryPng(), 'admin')->json();
    $rest = $host->nativeReadAs('writer', 'image-gallery/' . Json::int($image, 'id') . '/data');
    expect($rest->status)->toBe(404);
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    foreach (galleryReads($image) as [$action, $input]) {
        expectGalleryError(galleryCall($token, $action, $input), $action === 'read_data' ? galleryError($rest) : IMAGE_UNAVAILABLE);
    }

    $dotted = str_replace('/uploads/images/', '/uploads/images/./', Json::string($image, 'url'));
    expectGalleryError(galleryCall($token, 'read_data_for_url', ['url' => $dotted]), IMAGE_UNAVAILABLE);
});

it('checks image access by the exact case of the URL path', function (bool $privateFirst): void {
    $host = Fixtures::get();
    $page = $host->nativeApi('POST', 'pages', [
        'book_id' => $host->hiddenParentId('book'),
        'name' => 'Private floor plan',
        'html' => '<p>Private</p>',
    ]);
    $privateId = Json::int($page->json(), 'id');
    $images = [];
    $pages = ['png' => $host->pageId('shared'), 'PNG' => $privateId];
    foreach ($privateFirst ? array_reverse($pages) : $pages as $extension => $pageId) {
        $fields = ['type' => 'gallery', 'uploaded_to' => $pageId];
        $upload = galleryUpload($fields, galleryPng(), 'admin', "$privateId-plan.$extension");
        expect($upload->status)->toBe(200, $upload->body);
        $images[$extension] = $upload->json();
    }

    $visible = Json::string($images['png'], 'path');
    $hidden = Json::string($images['PNG'], 'path');
    expect($visible)->not->toBe($hidden)
        ->and(strtolower($visible))->toBe(strtolower($hidden));

    expectImageUrl(Json::string($images['png'], 'url'));
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $input = ['url' => Json::string($images['PNG'], 'url')];
    expectGalleryError(galleryCall($token, 'read_data_for_url', $input), IMAGE_UNAVAILABLE);
})->with(['private first' => true, 'visible first' => false]);

it('reads exactly one MiB and refuses larger stored images on both routes', function (): void {
    $image = galleryStored();
    $file = Fixtures::get()->instancePath() . '/public' . Json::string($image, 'path');
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $bytes = str_pad(galleryPng(), 1048576, 'x');
    file_put_contents($file, $bytes);
    expectGalleryBytes($token, $image, $bytes);
    file_put_contents($file, $bytes . 'x');
    foreach (galleryReads($image) as [$action, $input]) {
        expectGalleryError(
            galleryCall($token, $action, $input),
            'The file has 1048577 bytes. The limit is 1048576 bytes.',
        );
    }
});

it('matches REST upload refusals without creating an image', function (string $account, string $type, bool $valid, int $status): void {
    $fields = [
        'type' => $type,
        'uploaded_to' => Fixtures::get()->pageId('shared'),
        'name' => bin2hex(random_bytes(6)),
    ];
    $bytes = $valid ? galleryPng() : 'plain text';
    $rest = galleryUpload($fields, $bytes, $account);
    expect($rest->status)->toBe($status);
    $token = OAuth::token($account, OAuth::WRITE)->accessToken;
    $result = galleryCall($token, 'create', $fields + [
        'image' => galleryFile($bytes),
    ]);
    expectGalleryError($result, galleryError($rest));
    expect(Database::rows('images', $fields))->toBe([]);
})->with([
    'invalid file' => ['writer', 'gallery', false, 422],
    'no image permission' => ['second', 'gallery', true, 403],
]);

it('refuses an image type outside the enum of the tool before calling BookStack', function (string $type): void {
    $fields = ['type' => $type, 'uploaded_to' => Fixtures::get()->pageId('shared'), 'name' => bin2hex(random_bytes(6))];
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $result = galleryCall($token, 'create', $fields + ['image' => galleryFile(galleryPng())]);
    expectGalleryError($result, 'The "type" argument must be one of: gallery, drawio.');
    expect(Database::rows('images', $fields))->toBe([]);
})->with(['cover', 'avatar', 'Gallery']);

it('matches the REST refusal of an unreadable replacement and keeps the gallery file', function (): void {
    $host = Fixtures::get();
    $image = galleryStored();
    $id = Json::int($image, 'id');
    $bytes = 'plain text';
    $rest = Multipart::send(
        $host->baseUrl() . "/api/image-gallery/$id",
        $host->nativeHeaders('writer'),
        ['_method' => 'PUT'],
        'plan.png',
        $bytes,
        'image',
    );
    expect($rest->status)->toBe(422);

    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $result = galleryCall($token, 'update', ['id' => $id, 'image' => galleryFile($bytes)]);
    expectGalleryError($result, galleryError($rest));
    expectGalleryBytes($token, $image, galleryPng());
});

it('refuses all three image writes with a read token', function (): void {
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $image = galleryStored();
    $page = ['uploaded_to' => Json::int($image, 'uploaded_to')];
    $id = ['id' => Json::int($image, 'id')];
    $before = Database::rows('images', $page);
    foreach ([
        'create' => $page + ['type' => 'gallery', 'image' => galleryFile(galleryPng())],
        'update' => $id + ['name' => 'Changed'],
        'delete' => $id,
    ] as $action => $input) {
        $response = Mcp::callTool($token, 'bookstack_images_' . $action, $input);
        expect($response->status)->toBe(403)
            ->and($response->header('WWW-Authenticate'))->toContain('insufficient_scope');
    }
    expect(Database::rows('images', $page))->toBe($before);
});

it('preserves the native GIF media type on both reads', function (): void {
    $host = Fixtures::get();
    $bytes = base64_decode('R0lGODdhAgACAIAAAAAAAAAAACwAAAAAAgACAAACAoRRADs=', true);
    $fields = ['type' => 'gallery', 'uploaded_to' => $host->pageId('shared')];
    $rest = galleryUpload($fields, $bytes, filename: 'icon.gif');
    expect($rest->status)->toBe(200);
    expectGalleryBytes(OAuth::token('writer', OAuth::READ)->accessToken, $rest->json(), $bytes);
});

it('applies the native name limit and image permissions to existing images', function (): void {
    $host = Fixtures::get();
    $id = Json::int(galleryStored(), 'id');
    $path = "image-gallery/$id";
    $before = $host->nativeReadAs('writer', $path)->json();
    foreach ([
        ['writer', 'update', 'PUT', ['name' => str_repeat('x', 181)], 422],
        ['second', 'update', 'PUT', ['name' => 'Refused'], 403],
        ['second', 'delete', 'DELETE', [], 403],
    ] as [$account, $action, $method, $change, $status]) {
        $rest = $host->nativeAs($account, $method, $path, $change);
        expect($rest->status)->toBe($status);
        $token = OAuth::token($account, OAuth::WRITE)->accessToken;
        expectGalleryError(galleryCall($token, $action, ['id' => $id] + $change), galleryError($rest));
    }
    expect($host->nativeReadAs('writer', $path)->json())->toBe($before);
});

it('reads a visible thumbnail at the URL that BookStack returns', function (): void {
    $host = Fixtures::get();
    $input = ['url' => Json::string(galleryStored(), 'thumbs.gallery')];
    $rest = $host->nativeReadAs('writer', 'image-gallery/url/data?' . http_build_query($input));
    expect($rest->status)->toBe(200);
    $result = galleryCall(OAuth::token('writer', OAuth::READ)->accessToken, 'read_data_for_url', $input);
    expect(Json::get($result, 'content.0.data'))->toBe(base64_encode($rest->body))
        ->and(Json::get($result, 'content.0.mimeType'))->toBe($rest->header('Content-Type'));
});
