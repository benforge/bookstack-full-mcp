<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Entities\Queries\BookQueries;
use BookStack\Entities\Queries\BookshelfQueries;
use BookStack\Permissions\Permission;
use BookStack\Uploads\ImageResizer;
use BookStackFullMcp\Tools\Operation;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * Checks the cover image of a book or shelf before the native controller gets
 * it, after the middleware of the native route: the API limit and the API
 * authentication of BookStack. On an update, BookStack applies the other
 * fields and deletes the current cover before it resizes the new one. An
 * image that BookStack cannot decode then fails with HTTP 500 and leaves the
 * book or shelf without a cover.
 *
 * The check runs only for a call that BookStack accepts for the API limit,
 * the rights and the visibility of the account. For another call, the native
 * route gives its refusal, and the module does not decode the file.
 */
final readonly class CoverImage
{
    /** The file argument that holds the cover image of a book or shelf. */
    public const string ARGUMENT = 'image';

    public const string UNREADABLE = 'BookStack cannot read the file as an image. Send a complete JPEG, PNG, GIF, WebP or AVIF file.';

    /**
     * The check of the cover of a book or shelf, as a middleware for the
     * gateway to run after the middleware of the native route. Null without a
     * cover. When BookStack cannot decode the cover, the middleware gives a
     * response that holds the refusal (throwRefusal()), and the controller does
     * not run.
     *
     * @param array<string, mixed> $arguments
     *
     * @return (Closure(Request, Closure(Request): mixed): mixed)|null
     */
    public static function check(Container $app, Operation $operation, array $arguments): ?Closure
    {
        $cover = $arguments[self::ARGUMENT] ?? null;

        if (! $cover instanceof FileUpload || ! self::appliesTo($operation)) {
            return null;
        }

        // The API authentication of the route put the account of the call on the default guard, which the rights checks of BookStack read.
        return static fn (Request $request, Closure $next): mixed => self::readable($app, $operation, $arguments, $cover)
            ? $next($request)
            : (new Response('', 422))->withException(new FileTransferFailed(self::UNREADABLE));
    }

    /**
     * Throws the refusal of the check when the response of the native route
     * holds it.
     */
    public static function throwRefusal(SymfonyResponse $response): void
    {
        if ($response instanceof Response && $response->exception instanceof FileTransferFailed) {
            throw $response->exception;
        }
    }

    /** Whether the operation takes a cover: the create or the update of a book or shelf. */
    private static function appliesTo(Operation $operation): bool
    {
        return match ($operation->method) {
            'POST' => in_array($operation->path, ['books', 'shelves'], true),
            'PUT' => in_array($operation->path, ['books/{id}', 'shelves/{id}'], true),
            default => false,
        };
    }

    /**
     * Resizes the image as BookStack resizes a new cover. False when the
     * image processing of BookStack fails. True without a resize when
     * BookStack refuses the call for the rights or the visibility of the
     * current account.
     *
     * @param array<string, mixed> $arguments
     */
    private static function readable(Container $app, Operation $operation, array $arguments, FileUpload $upload): bool
    {
        if (! self::permits($app, $operation, $arguments)) {
            return true;
        }

        try {
            $app->make(ImageResizer::class)->resizeImageData($upload->content->bytes, 512, 512, true);
        } catch (Throwable) {
            return false;
        }

        return true;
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
