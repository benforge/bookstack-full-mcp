<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Entities\Queries\EntityQueries;
use BookStack\Uploads\Image;
use BookStack\Util\FilePathNormalizer;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A native image stream with its verified length and BookStack media type. */
final readonly class ImageContent
{
    public const string BY_ID = 'image-gallery/{id}/data';

    public const string BY_URL = 'image-gallery/url/data';

    /** The entity that BookStack relates to each image type with its upload ID. */
    private const array RELATIONS = ['gallery' => 'page', 'drawio' => 'page', 'cover_book' => 'book', 'cover_bookshelf' => 'bookshelf'];

    private function __construct(public FileBytes $file, public string $mimeType) {}

    public static function readForUrl(StreamedResponse $response, string $url, EntityQueries $queries): self
    {
        if (!self::visible($url, $queries)) {
            throw new FileTransferFailed('Image not found or your account cannot see the related page, book, or shelf.');
        }

        return self::read($response);
    }

    /** Apply the relation check of BookStack ImageService even on public storage. */
    private static function visible(string $url, EntityQueries $queries): bool
    {
        $base = url('/uploads/images') . '/';
        $stored = str_starts_with($url, $base) ? self::storedPath(substr($url, strlen($base))) : null;
        if ($stored === null) {
            return false;
        }

        $parts = array_filter(
            explode('/', $stored),
            static fn (string $part): bool => str_contains($part, '.') || !Str::startsWith($part, ['thumbs-', 'scaled-']),
        );
        $path = '/uploads/images/' . implode('/', $parts);
        $image = Image::query()->where('path', $path)->first();

        return $image !== null && self::canRead($image, $queries);
    }

    /**
     * The path of the file that BookStack storage reads for the path of an
     * image URL after the image folder (ImageStorageDisk), or null for a path
     * that its normalization refuses, for example above the image folder.
     */
    private static function storedPath(string $path): ?string
    {
        return rescue(static fn (): string => FilePathNormalizer::normalize(str_replace('uploads/images/', '', $path)), null, false);
    }

    private static function canRead(Image $image, EntityQueries $queries): bool
    {
        if (in_array($image->type, ['user', 'system'], true)) {
            return true;
        }

        // BookStack creates no image of another type. The fallback keeps another type private.
        $entity = self::RELATIONS[$image->type] ?? null;

        return $entity !== null && $queries->visibleForListForType($entity)->where('id', $image->uploaded_to)->toBase()->exists();
    }

    public static function read(StreamedResponse $response): self
    {
        $length = $response->headers->get('Content-Length');
        $mime = $response->headers->get('Content-Type');
        if ($length === null || preg_match('/\A[0-9]+\z/', $length) !== 1 || $mime === null || !str_starts_with($mime, 'image/')) {
            throw new FileTransferFailed('BookStack did not provide the image length and type.');
        }

        $size = FileBytes::bounded((int) $length);

        return new self(FileBytes::read(self::capture($response), $size), $mime);
    }

    private static function capture(StreamedResponse $response): string
    {
        // BookStack RangeSupportedStream removes the top buffer outside unit tests.
        $level = ob_get_level();
        ob_start();
        ob_start();
        try {
            $response->sendContent();

            return (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
