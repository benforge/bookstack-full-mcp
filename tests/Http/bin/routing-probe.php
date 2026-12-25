<?php

declare(strict_types=1);

/*
 * Checks in one reused Laravel application that the internal calls of the
 * BookStack adapter give back the initial context. The built-in HTTP server
 * boots the application for each request, so the HTTP checks cannot show this.
 *
 * The probe boots the test instance once and dispatches an outer request to a
 * probe route. It reads a page with two accounts, streams a ZIP export, then
 * forces a failure after the router matches a page read. After each call it compares the
 * container, router and guard state with the state before the calls. It also
 * counts the "request" rebinding callbacks of the container, so a callback
 * that each call adds would show. It prints the result as JSON.
 *
 * The probe reads private properties to observe the state. The module does not.
 *
 * Usage: php routing-probe.php <instance-path> <first-user-id> <second-user-id> <page-id>
 */

use BookStack\Users\Models\User;
use BookStackFullMcp\BookStack\Identity;
use BookStackFullMcp\BookStack\RoutingGateway;
use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Tools\Operation;
use BookStackFullMcp\Tools\ToolRegistry;
use BookStackFullMcp\Tools\UnknownTool;
use Illuminate\Auth\AuthManager;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Request as RequestFacade;

[, $instance, $firstUserId, $secondUserId, $pageId] = $argv;

require $instance . '/vendor/autoload.php';
$app = require $instance . '/bootstrap/app.php';

$outer = Request::create('/__routing-probe', 'GET');
$app->instance('request', $outer);
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

/** @var Router $router */
$router = $app->make('router');
/** @var AuthManager $auth */
$auth = $app->make('auth');

$read = static fn (object $object, string $property): mixed => (fn (): mixed => $this->{$property})->call($object);

$state = static function () use ($app, $router, $auth, $read): array {
    $guards = $read($auth, 'guards');
    $rebound = $read($app, 'reboundCallbacks');

    return [
        'container request' => $app->make('request'),
        'request facade' => RequestFacade::getFacadeRoot(),
        'container route' => $app->bound(Route::class) ? $app->make(Route::class) : null,
        'router route' => $router->current(),
        'router request' => $router->getCurrentRequest(),
        'default guard' => $auth->getDefaultDriver(),
        'resolved guards' => $guards,
        'guard users' => array_map(static fn ($guard) => $guard->hasUser() ? $guard->user()?->getAuthIdentifier() : null, $guards),
        'request rebinding callbacks' => count($rebound['request'] ?? []),
    ];
};

$compare = static function (array $before, array $after): array {
    $same = [];

    foreach ($before as $key => $value) {
        $same[$key] = $value === $after[$key];
    }

    return $same;
};

$failInternalCall = false;
$matchedApiRoutes = 0;
Event::listen(RouteMatched::class, static function (RouteMatched $event) use (&$failInternalCall, &$matchedApiRoutes): void {
    if ($event->request->is('api/*')) {
        ++$matchedApiRoutes;

        if ($failInternalCall) {
            throw new RuntimeException('Probe failure after the internal route matched.');
        }
    }
});

$router->get('__routing-probe', static function () use ($app, $auth, $state, $compare, &$failInternalCall, &$matchedApiRoutes, $firstUserId, $secondUserId, $pageId) {
    // Resolve the default and "api" guards, as a request that already used them would.
    $auth->guard();
    $auth->guard('api');

    $operation = new Operation('bookstack_pages_read', 'GET', 'pages/{id}');
    $gateway = $app->make(RoutingGateway::class);
    $registry = new ToolRegistry($gateway, $operation);
    $accounts = [
        'writer' => User::query()->findOrFail((int) $firstUserId),
        'second' => User::query()->findOrFail((int) $secondUserId),
        'writer again' => User::query()->findOrFail((int) $firstUserId),
    ];

    $before = $state();
    $statuses = [];
    $unchanged = [];

    foreach ($accounts as $label => $user) {
        $app->instance(Identity::class, new Identity($user, ['mcp:read']));
        $statuses[$label] = $registry->call($operation->toolName, ['id' => (int) $pageId])->status;
        $app->forgetInstance(Identity::class);
        $unchanged['after ' . $label] = $compare($before, $state());
    }

    $beforeUnknown = $matchedApiRoutes;
    $unknown = null;

    try {
        $registry->call('bookstack_unknown_probe', []);
    } catch (UnknownTool $exception) {
        $unknown = $exception->getMessage();
    }

    $unknownDispatched = $matchedApiRoutes !== $beforeUnknown;

    $app->instance(Identity::class, new Identity($accounts['writer'], ['mcp:read']));
    $zipOperation = Catalog::find('bookstack_pages_export_zip')?->operation;
    $zip = $zipOperation === null ? null : $gateway->send($zipOperation, ['id' => (int) $pageId]);
    $app->forgetInstance(Identity::class);
    $unchanged['after ZIP'] = $compare($before, $state());

    $failInternalCall = true;
    $error = null;
    $app->instance(Identity::class, new Identity($accounts['writer'], ['mcp:read']));

    try {
        $gateway->send($operation, ['id' => (int) $pageId]);
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
    }

    $app->forgetInstance(Identity::class);
    $unchanged['after error'] = $compare($before, $state());

    return response()->json([
        'statuses' => $statuses,
        'unknown' => $unknown,
        'unknown dispatched' => $unknownDispatched,
        'zip' => $zip?->status,
        'error' => $error,
        'unchanged' => $unchanged,
    ]);
});
$router->getRoutes()->refreshNameLookups();

echo $router->dispatch($outer)->getContent() . PHP_EOL;
