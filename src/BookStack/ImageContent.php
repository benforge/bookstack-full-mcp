<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Uploads\Image;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A native gallery stream with its verified length and BookStack media type. */
final readonly class ImageContent
{
    public const string BY_ID = 'image-gallery/{id}/data';

    public const string BY_URL = 'image-gallery/url/data';

    private function __construct(public FileBytes $file, public string $mimeType) {}

    /** Local storage can serve a URL without checking the page of the original image. */
    public static function visible(string $url): bool
    {
        $base = url('/uploads/images') . '/';
        if (!str_starts_with($url, $base)) {
            return false;
        }

        // BookStack stores scaled copies in a subfolder of the original image.
        $path = preg_replace('~/(?:thumbs|scaled)-[0-9]+-[0-9]*/(?=[^/]+$)~', '/', substr($url, strlen($base)));

        return Image::visible()->where('path', '/uploads/images/' . $path)->toBase()->exists();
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
