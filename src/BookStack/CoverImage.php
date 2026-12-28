<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Uploads\ImageResizer;
use BookStackFullMcp\Tools\Operation;
use Illuminate\Container\Container;
use Throwable;

/**
 * Checks the cover image of a book or shelf before the native route gets it.
 * On an update, BookStack applies the other fields and deletes the current
 * cover before it resizes the new one. An image that BookStack cannot decode
 * then fails with HTTP 500 and leaves the book or shelf without a cover.
 */
final readonly class CoverImage
{
    /** Gallery uploads use the same argument name as covers. */
    public const string ARGUMENT = 'image';

    public const string UNREADABLE = 'BookStack cannot read the file as an image. Send a complete JPEG, PNG, GIF, WebP or AVIF file.';

    public static function appliesTo(Operation $operation): bool
    {
        return match ($operation->method) {
            'POST' => in_array($operation->path, ['books', 'shelves'], true),
            'PUT' => in_array($operation->path, ['books/{id}', 'shelves/{id}'], true),
            default => false,
        };
    }

    /**
     * Resizes the image as BookStack resizes a new cover, and refuses the
     * file when the image processing of BookStack fails.
     */
    public static function verify(Container $app, FileUpload $upload): void
    {
        try {
            $app->make(ImageResizer::class)->resizeImageData($upload->content->bytes, 512, 512, true);
        } catch (Throwable) {
            throw new FileTransferFailed(self::UNREADABLE);
        }
    }
}
