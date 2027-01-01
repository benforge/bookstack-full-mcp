<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

/** The BookStack bindings needed for one internal request. */
final readonly class BookStackRoutingContext
{
    public function __construct(
        public Request $request,
        public AuthManager $auth,
        public Dispatcher $events,
        public Router $router,
    ) {
    }
}
