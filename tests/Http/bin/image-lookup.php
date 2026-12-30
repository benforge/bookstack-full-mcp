<?php

declare(strict_types=1);

use BookStack\Entities\Queries\EntityQueries;
use BookStack\Uploads\Image;
use BookStackFullMcp\BookStack\ImageContent;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

require_once __DIR__ . '/host.php';

$app = bootBookStackFixture(httpFixtureArgument(1));
DB::beginTransaction();
try {
    // A cursor stops at the first match. An unfiltered query also loads the unrelated image.
    $path = '/uploads/images/system/lookup.png';
    foreach (['/uploads/images/system/other.png', $path, $path] as $file) {
        DB::table('images')->insert(['type' => 'system', 'name' => 'Lookup', 'path' => $file, 'url' => url($file)]);
    }

    $paths = [];
    Image::retrieved(static function (Image $image) use (&$paths): void {
        $paths[] = $image->getAttribute('path');
    });
    $response = new StreamedResponse(static function (): void {
        echo 'x';
    }, 200, ['Content-Length' => '1', 'Content-Type' => 'image/png']);
    ImageContent::readForUrl($response, url($path), $app->make(EntityQueries::class));
    echo json_encode($paths, JSON_THROW_ON_ERROR);
} finally {
    DB::rollBack();
}
