<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Uploads\Attachment;
use BookStack\Uploads\AttachmentService;
use Illuminate\Container\Container;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reads the native read of a file attachment: BookStack streams the JSON of
 * the attachment with the file in base64 in its content field.
 */
final readonly class AttachmentContent
{
    /** The native read route of an attachment. */
    public const string PATH = 'attachments/{id}';

    /**
     * Reads the stream of the current internal request, as the account of
     * the request. The native read found the attachment, so the same query
     * finds it again and gives the size of its stored file.
     *
     * @return array<array-key, mixed>
     */
    public static function read(Container $app, StreamedResponse $response): array
    {
        $id = $app->make(Route::class)->parameter('id');
        $attachment = Attachment::visible()->findOrFail(is_string($id) ? $id : '');

        return self::verified($response, $app->make(AttachmentService::class)->getAttachmentFileSize($attachment));
    }

    /**
     * The native JSON, when the file is within the limit and its content
     * has the declared length.
     *
     * @return array<array-key, mixed>
     */
    public static function verified(StreamedResponse $response, int $declaredBytes): array
    {
        FileBytes::bounded($declaredBytes);

        ob_start();
        try {
            $response->sendContent();
        } finally {
            $body = (string) ob_get_clean();
        }

        $data = json_decode($body, true);
        $content = is_array($data) && !array_is_list($data) ? ($data['content'] ?? null) : null;

        if (!is_array($data) || !is_string($content)) {
            throw new FileTransferFailed('The BookStack attachment read did not complete.');
        }

        $bytes = FileBytes::decode($content);
        if ($bytes === null) {
            throw new FileTransferFailed('The BookStack file length does not match its content.');
        }

        FileBytes::read($bytes, $declaredBytes);

        return $data;
    }
}
