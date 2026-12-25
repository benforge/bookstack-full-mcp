<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Entities\Models\Page;
use BookStack\Entities\Queries\BookQueries;
use BookStack\Entities\Queries\ChapterQueries;
use BookStack\Entities\Queries\PageQueries;
use BookStackFullMcp\Tools\ExportFormat;
use Illuminate\Container\Container;
use Illuminate\Routing\Route;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

final readonly class ExportLinkRoute
{
    /** Keep the native API and export middleware, including the controller's checks. */
    public static function for(Route $export, ExportFormat $format, Container $app): Route
    {
        $route = clone $export;
        $route->flushController();
        $route->setAction([
            'middleware' => $export->gatherMiddleware(),
            'excluded_middleware' => $export->excludedMiddleware(),
            'uses' => static fn (string $id): Response => self::link($app, $export->uri(), (int) $id, $format),
        ]);

        return $route;
    }

    private static function link(Container $app, string $uri, int $id, ExportFormat $format): Response
    {
        // Use the same visibility queries and exceptions as the native export controllers.
        $entity = match (explode('/', $uri, 3)[1] ?? '') {
            'pages' => $app->make(PageQueries::class)->findVisibleByIdOrFail($id),
            'chapters' => $app->make(ChapterQueries::class)->findVisibleByIdOrFail($id),
            'books' => $app->make(BookQueries::class)->findVisibleByIdOrFail($id),
            default => throw new LogicException('No export link is available for this resource.'),
        };

        if ($entity instanceof Page && $entity->draft) {
            return new Response('', 204);
        }

        return new Response($entity->getUrl('/export/' . $format->value));
    }
}
