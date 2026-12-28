<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Entities\Models\Page;
use BookStack\Entities\Queries\BookQueries;
use BookStack\Entities\Queries\ChapterQueries;
use BookStack\Entities\Queries\PageQueries;
use BookStackFullMcp\Tools\Export;
use BookStackFullMcp\Tools\ExportFamily;
use Illuminate\Container\Container;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

final readonly class ExportLinkRoute
{
    /**
     * Keep the native middleware and replace the controller action.
     * Check visibility before returning a link instead of rendering the file.
     */
    public static function for(Route $native, Export $export, Container $app): Route
    {
        $route = clone $native;
        $route->flushController();
        $route->setAction([
            'middleware' => $native->gatherMiddleware(),
            'excluded_middleware' => $native->excludedMiddleware(),
            'uses' => static fn (string $id): Response => self::link($app, (int) $id, $export),
        ]);

        return $route;
    }

    private static function link(Container $app, int $id, Export $export): Response
    {
        // Use the same visibility queries and exceptions as the native export controllers.
        $entity = match ($export->family) {
            ExportFamily::Page => $app->make(PageQueries::class)->findVisibleByIdOrFail($id),
            ExportFamily::Chapter => $app->make(ChapterQueries::class)->findVisibleByIdOrFail($id),
            ExportFamily::Book => $app->make(BookQueries::class)->findVisibleByIdOrFail($id),
        };

        if ($entity instanceof Page && $entity->draft) {
            return new Response('', 204);
        }

        return new Response($entity->getUrl('/export/' . $export->format->value));
    }
}
