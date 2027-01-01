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

    private function __construct(public FileBytes $file, public string $mimeType)
    {
    }

    public static function readForUrl(StreamedResponse $response, string $url, EntityQueries $queries): self
    {
        if (! self::visible($url, $queries)) {
            throw new FileTransferFailed('Image not found or your account cannot see the related page, book, or shelf.');
        }

        return self::read($response);
    }

    public static function read(StreamedResponse $response): self
    {
        $length = $response->headers->get('Content-Length');
        $mime = $response->headers->get('Content-Type');
        if ($length === null || preg_match('/\A[0-9]+\z/', $length) !== 1 || $mime === null || ! str_starts_with($mime, 'image/')) {
            throw new FileTransferFailed('BookStack did not provide the image length and type.');
        }

        $size = FileBytes::bounded((int) $length);

        return new self(FileBytes::read(FileBytes::captured($response), $size), $mime);
    }

    /** Apply the relation check of BookStack ImageService even on public storage. */
    private static function visible(string $url, EntityQueries $queries): bool
    {
        $base = url('/uploads/images') . '/';
        if (! str_starts_with($url, $base)) {
            return false;
        }

        $parts = array_filter(
            explode('/', self::storedPath(substr($url, strlen($base)))),
            static fn (string $part): bool => str_contains($part, '.') || ! Str::startsWith($part, ['thumbs-', 'scaled-']),
        );
        $path = '/uploads/images/' . implode('/', $parts);

        // The database can match paths that the file system treats as different files.
        $image = Image::query()->where('path', $path)->get()
            ->first(static fn (Image $candidate): bool => $candidate->getAttribute('path') === $path);

        return $image !== null && self::canRead($image, $queries);
    }

    /**
     * The path of the file that BookStack storage reads for the path of an
     * image URL after the image folder (ImageStorageDisk). When the
     * normalization refuses the path, for example above the image folder,
     * the native route fails first and the module does not read the image.
     */
    private static function storedPath(string $path): string
    {
        return FilePathNormalizer::normalize(str_replace('uploads/images/', '', $path));
    }

    /** @return array<string, string> The entity type for each image type with an upload ID. */
    private static function relations(): array
    {
        return ['gallery' => 'page', 'drawio' => 'page', 'cover_book' => 'book', 'cover_bookshelf' => 'bookshelf'];
    }

    private static function canRead(Image $image, EntityQueries $queries): bool
    {
        if (in_array($image->type, ['user', 'system'], true)) {
            return true;
        }

        // BookStack creates no image of another type. The fallback keeps another type private.
        $entity = self::relations()[$image->type] ?? null;

        return $entity !== null && $queries->visibleForListForType($entity)->where('id', $image->uploaded_to)->toBase()->exists();
    }
}
