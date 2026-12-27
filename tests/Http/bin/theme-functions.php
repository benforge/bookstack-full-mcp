<?php

declare(strict_types=1);

/*
 * The functions.php file of the theme of the test instance.
 *
 * BookStack creates a page in two steps: it saves a draft, then publishes it.
 * The publication stores the content and dispatches PAGE_CONTENT_PRE_STORE.
 * This listener makes the publication fail when the content contains the
 * marker below, so that the HTTP checks can compare the state that a failed
 * publication leaves through MCP and through REST.
 */

use BookStack\Facades\Theme;
use BookStack\Theming\ThemeEvents;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

// BookStack can load this file more than once in one process, for example
// when it caches the routes. The file therefore declares no constant.
Theme::listen(ThemeEvents::PAGE_CONTENT_PRE_STORE, static function (string $html): ?string {
    if (str_contains($html, 'bsfm-http-publication-failure')) {
        throw new RuntimeException('The HTTP checks stop this publication.');
    }

    return null;
});

// Advance the revision on the second internal read of the marked test page.
Event::listen(RouteMatched::class, static function (RouteMatched $event): void {
    static $seen = false;
    $request = $event->request;
    if (! $request->isMethod('GET') || ! $request->is('api/pages/*')) {
        return;
    }

    if ($seen === true) {
        DB::table('entity_page_data')
            ->where('page_id', $request->segment(3))
            ->where('markdown', 'bsfm-http-concurrent-edit')
            ->increment('revision_count');
    }

    $seen = true;
});
