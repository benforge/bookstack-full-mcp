<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Entities\Queries\BookQueries;
use BookStack\Entities\Queries\BookshelfQueries;
use BookStack\Permissions\Permission;
use BookStack\Uploads\ImageResizer;
use BookStackFullMcp\Tools\Operation;
use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Container\Container;
use Throwable;

/**
 * Checks the cover image of a book or shelf before the native route gets it.
 * On an update, BookStack applies the other fields and deletes the current
 * cover before it resizes the new one. An image that BookStack cannot decode
 * then fails with HTTP 500 and leaves the book or shelf without a cover.
 *
 * The check runs only for a call that BookStack accepts for the rights and the
 * visibility of the account. For another call, the native route gives its
 * refusal, and the module does not decode the file.
 */
final readonly class CoverImage
{
    /** Gallery uploads use the same argument name as covers. */
    public const string ARGUMENT = 'image';

    public const string UNREADABLE = 'BookStack cannot read the file as an image. Send a complete JPEG, PNG, GIF, WebP or AVIF file.';

    /**
     * The check of the cover of a book or shelf, for the gateway to run as the
     * account of the call before the route. Null without a cover.
     *
     * @param array<string, mixed> $arguments
     *
     * @return (Closure(AuthManager): void)|null
     */
    public static function check(Container $app, Operation $operation, array $arguments): ?Closure
    {
        $cover = $arguments[self::ARGUMENT] ?? null;

        if (!$cover instanceof FileUpload || !self::appliesTo($operation)) {
            return null;
        }

        return static function (AuthManager $auth) use ($app, $operation, $arguments, $cover): void {
            // The rights checks of BookStack read the account on the default guard, which the "api" middleware group sets.
            $auth->shouldUse('api');
            self::verify($app, $operation, $arguments, $cover);
        };
    }

    private static function appliesTo(Operation $operation): bool
    {
        return match ($operation->method) {
            'POST' => in_array($operation->path, ['books', 'shelves'], true),
            'PUT' => in_array($operation->path, ['books/{id}', 'shelves/{id}'], true),
            default => false,
        };
    }

    /**
     * Resizes the image as BookStack resizes a new cover, and refuses the
     * file when the image processing of BookStack fails. Does nothing when
     * BookStack refuses the call for the rights or the visibility of the
     * current account.
     *
     * @param array<string, mixed> $arguments
     */
    private static function verify(Container $app, Operation $operation, array $arguments, FileUpload $upload): void
    {
        if (!self::permits($app, $operation, $arguments)) {
            return;
        }

        try {
            $app->make(ImageResizer::class)->resizeImageData($upload->content->bytes, 512, 512, true);
        } catch (Throwable) {
            throw new FileTransferFailed(self::UNREADABLE);
        }
    }

    /**
     * The checks of BookApiController and BookshelfApiController before their
     * validation, for the current account: the create right, or the visible
     * book or shelf and the update right on it.
     *
     * @param array<string, mixed> $arguments
     */
    private static function permits(Container $app, Operation $operation, array $arguments): bool
    {
        $shelf = str_starts_with($operation->path, 'shelves');

        if ($operation->method === 'POST') {
            return userCan($shelf ? Permission::BookshelfCreateAll : Permission::BookCreateAll);
        }

        // The argument check of the tool requires the ID as an integer.
        $id = $arguments['id'] ?? null;
        $entity = is_int($id) || is_string($id) ? $app->make($shelf ? BookshelfQueries::class : BookQueries::class)->findVisibleById(intval($id)) : null;

        return $entity !== null && userCan($shelf ? Permission::BookshelfUpdate : Permission::BookUpdate, $entity);
    }
}
