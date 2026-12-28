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
 * container, router and guard state with the state before the calls. Then it
 * reads the page again, with success and with a failure, while the "api" guard
 * already has an account, and checks that the guard keeps this account. It also
 * counts the "request" rebinding callbacks of the container, so a callback
 * that each call adds would show. It prints the result as JSON.
 *
 * The probe reads private properties to observe the state. The module does not.
 *
 * Usage: php routing-probe.php <instance-path> <first-user-id> <second-user-id> <page-id>
 */

use BookStack\Api\ApiTokenGuard;
use BookStack\Users\Models\User;
use BookStackFullMcp\BookStack\Identity;
use BookStackFullMcp\BookStack\GatewayResult;
use BookStackFullMcp\BookStack\RoutingGateway;
use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Tools\Operation;
use BookStackFullMcp\Tools\ToolRegistry;
use BookStackFullMcp\Tools\UnknownTool;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Request as RequestFacade;
use Illuminate\Foundation\Application;

require_once __DIR__ . '/host.php';

$instance = httpFixtureArgument(1);
$firstUserId = (int) httpFixtureArgument(2);
$secondUserId = (int) httpFixtureArgument(3);
$pageId = (int) httpFixtureArgument(4);
$app = loadBookStackFixture($instance);
$outer = Request::create('/__routing-probe', 'GET');
$app->instance('request', $outer);
$app->make(Kernel::class)->bootstrap();
$router = $app->make('router');
$auth = $app->make('auth');
$state = static function () use ($app, $router, $auth): array {
    $guards = (new ReflectionProperty(AuthManager::class, 'guards'))->getValue($auth);
    $callbacks = (new ReflectionProperty(Illuminate\Container\Container::class, 'reboundCallbacks'))->getValue($app);
    if (!is_array($guards) || !is_array($callbacks)) {
        throw new RuntimeException('The fixture cannot read the guard state and request callbacks.');
    }

    $users = routingProbeGuardUsers($guards);

    $requestCallbacks = $callbacks['request'] ?? [];
    if (!is_array($requestCallbacks)) {
        throw new RuntimeException('The request callbacks are not an array.');
    }

    return [
        'container request' => $app->make('request'),
        'request facade' => RequestFacade::getFacadeRoot(),
        'container route' => $app->bound(Route::class) ? $app->make(Route::class) : null,
        'router route' => $router->current(),
        'router request' => $router->getCurrentRequest(),
        'default guard' => $auth->getDefaultDriver(),
        'resolved guards' => $guards,
        'guard users' => $users,
        'request rebinding callbacks' => count($requestCallbacks),
    ];
};

$compare = static function (array $before, array $after): array {
    $same = [];

    foreach ($before as $key => $value) {
        $same[$key] = $value === $after[$key];
    }

    return $same;
};

$control = new class
{
    public bool $failInternalCall = false;

    public int $matchedApiRoutes = 0;
};
Event::listen(RouteMatched::class, static function (RouteMatched $event) use ($control): void {
    if ($event->request->is('api/*')) {
        ++$control->matchedApiRoutes;

        if ($control->failInternalCall) {
            throw new RuntimeException('Probe failure after the internal route matched.');
        }
    }
});

$router->get('__routing-probe', static function () use ($app, $auth, $state, $compare, $control, $firstUserId, $secondUserId, $pageId) {
    $accounts = routingProbeAccounts($auth, $firstUserId, $secondUserId);
    $operation = new Operation('bookstack_pages_read', 'GET', 'pages/{id}');
    $gateway = $app->make(RoutingGateway::class);
    $registry = new ToolRegistry($gateway, $operation);

    $before = $state();
    [$statuses, $unchanged] = routingProbeReadPages($app, $registry, $operation, $pageId, $accounts, $state, $compare, $before);

    $beforeUnknown = $control->matchedApiRoutes;
    $unknown = routingProbeUnknownTool($registry);

    $unknownDispatched = $control->matchedApiRoutes !== $beforeUnknown;

    $zip = routingProbeExportZip($app, $gateway, $accounts['writer'], $pageId);
    $unchanged['after ZIP'] = $compare($before, $state());

    $control->failInternalCall = true;
    $error = routingProbeFailedRead($app, $gateway, $accounts['writer'], $operation, $pageId);
    $unchanged['after error'] = $compare($before, $state());

    $control->failInternalCall = false;
    $preset = routingProbePresetGuard($app, $auth, $gateway, $operation, $pageId, $accounts, static function () use ($control): void {
        $control->failInternalCall = true;
    });

    return response()->json([
        'statuses' => $statuses,
        'unknown' => $unknown,
        'unknown dispatched' => $unknownDispatched,
        'zip' => $zip?->status,
        'error' => $error,
        'unchanged' => $unchanged,
        'preset guard' => $preset,
    ]);
});
$router->getRoutes()->refreshNameLookups();

echo $router->dispatch($outer)->getContent() . PHP_EOL;

/**
 * @param array<array-key, mixed> $guards
 * @return array<array-key, mixed>
 */
function routingProbeGuardUsers(array $guards): array
{
    $users = [];
    foreach ($guards as $name => $guard) {
        if (!$guard instanceof Guard) {
            throw new RuntimeException('The fixture found a value that is not an authentication guard.');
        }

        $users[$name] = $guard->hasUser() ? $guard->user()?->getAuthIdentifier() : null;
    }

    return $users;
}

/**
 * @param array<string, User> $accounts
 * @param Closure(): array<string, mixed> $state
 * @param Closure(array<string, mixed>, array<string, mixed>): array<array-key, bool> $compare
 * @param array<string, mixed> $before
 * @return array{array<string, int>, array<string, array<array-key, bool>>}
 */
function routingProbeReadPages(Application $app, ToolRegistry $registry, Operation $operation, int $pageId, array $accounts, Closure $state, Closure $compare, array $before): array
{
    $statuses = [];
    $unchanged = [];

    foreach ($accounts as $label => $user) {
        $app->instance(Identity::class, new Identity($user, ['mcp:read']));
        $result = $registry->call($operation->toolName, ['id' => $pageId]);
        if (!$result instanceof GatewayResult) {
            throw new RuntimeException('The routing probe did not get a BookStack result.');
        }

        $statuses[$label] = $result->status;
        $app->forgetInstance(Identity::class);
        $unchanged['after ' . $label] = $compare($before, $state());
    }

    return [$statuses, $unchanged];
}

function routingProbeUnknownTool(ToolRegistry $registry): ?string
{
    $unknown = null;

    try {
        $registry->call('bookstack_unknown_probe', []);
    } catch (UnknownTool $exception) {
        $unknown = $exception->getMessage();
    }

    return $unknown;
}

function routingProbeExportZip(Application $app, RoutingGateway $gateway, User $user, int $pageId): ?GatewayResult
{
    $app->instance(Identity::class, new Identity($user, ['mcp:read']));
    $zipOperation = Catalog::find('bookstack_pages_export_zip')?->operation;
    $zip = $zipOperation === null ? null : $gateway->send($zipOperation, ['id' => $pageId]);
    $app->forgetInstance(Identity::class);

    return $zip;
}

function routingProbeFailedRead(Application $app, RoutingGateway $gateway, User $user, Operation $operation, int $pageId): ?string
{
    $error = null;
    $app->instance(Identity::class, new Identity($user, ['mcp:read']));

    try {
        $gateway->send($operation, ['id' => $pageId]);
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
    }

    $app->forgetInstance(Identity::class);

    return $error;
}

/**
 * A theme listener can put an account on the "api" guard before the MCP
 * controller runs. The probe puts the second account there, then reads the
 * page as the writer, once with success and once with a failure. After each
 * call, the guard must give back the same account object.
 *
 * @param array<string, User> $accounts
 * @param Closure(): void $failNextCalls makes the internal calls fail after the route matches
 * @return array<string, bool|int>
 */
function routingProbePresetGuard(Application $app, AuthManager $auth, RoutingGateway $gateway, Operation $operation, int $pageId, array $accounts, Closure $failNextCalls): array
{
    $guard = $auth->guard('api');
    if (!$guard instanceof ApiTokenGuard) {
        throw new RuntimeException('The "api" guard is not the API token guard.');
    }

    $preset = $accounts['second'];
    $guard->setUser($preset);
    $kept = static fn (): bool => $guard->hasUser() && $guard->user() === $preset;

    $app->instance(Identity::class, new Identity($accounts['writer'], ['mcp:read']));
    $status = $gateway->send($operation, ['id' => $pageId])->status;
    $app->forgetInstance(Identity::class);
    $afterRead = $kept();
    $failNextCalls();
    $error = routingProbeFailedRead($app, $gateway, $accounts['writer'], $operation, $pageId);
    $afterError = $kept();
    $guard->forgetUser();

    return ['read' => $status, 'kept after read' => $afterRead, 'error' => $error !== null, 'kept after error' => $afterError];
}

/** @return array<string, User> */
function routingProbeAccounts(AuthManager $auth, int $firstUserId, int $secondUserId): array
{
    // Resolve the default and "api" guards, as a request that already used them would.
    $auth->guard();
    $auth->guard('api');

    return [
        'writer' => User::query()->findOrFail($firstUserId),
        'second' => User::query()->findOrFail($secondUserId),
        'writer again' => User::query()->findOrFail($firstUserId),
    ];
}
