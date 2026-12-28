<?php

declare(strict_types=1);

/*
 * The functions.php file of the theme of the test instance.
 *
 * BookStack creates a page in two steps: it saves a draft, then publishes it.
 * The publication stores the content and dispatches PAGE_CONTENT_PRE_STORE.
 * This listener makes the publication fail when the content contains the
 * marker below, so that the HTTP checks can compare the state that a failed
 * publication leaves through MCP and through REST. For a second marker, it
 * stores HTML that BookStack did not format, as a theme can.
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

    return str_contains($html, 'bsfm-http-unformatted-store') ? str_replace('<br>', '<br/>', $html) : null;
});

// Advance the revision, or delete the page, on the second internal read of a marked test page.
Event::listen(RouteMatched::class, static function (RouteMatched $event): void {
    static $seen = false;
    $request = $event->request;
    if (! $request->isMethod('GET') || ! $request->is('api/pages/*')) {
        return;
    }

    if ($seen === true) {
        $page = $request->segment(3);
        DB::table('entity_page_data')
            ->where('page_id', $page)
            ->where('markdown', 'bsfm-http-concurrent-edit')
            ->increment('revision_count');
        if (DB::table('entity_page_data')->where('page_id', $page)->where('markdown', 'bsfm-http-concurrent-delete')->exists()) {
            DB::table('entities')->where('id', $page)->where('type', 'page')->update(['deleted_at' => now()]);
        }
    }

    $seen = true;
});

// Give the "api" guard another driver for an MCP request with this marker, as the configuration of a host can.
Event::listen(RouteMatched::class, static function (RouteMatched $event): void {
    if ($event->request->is('mcp') && str_contains($event->request->getContent(), 'bsfm-http-session-api-guard')) {
        config(['auth.guards.api' => ['driver' => 'session', 'provider' => 'users']]);
    }
});
