<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Api\ApiTokenGuard;
use BookStack\Entities\Queries\EntityQueries;
use BookStack\Http\Middleware\TrimStrings;
use BookStackFullMcp\Tools\AccountLookup;
use BookStackFullMcp\Tools\Export;
use BookStackFullMcp\Tools\Operation;
use BookStackFullMcp\Tools\PageAction;
use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends a catalog operation to the native BookStack API route, in the same
 * application. The route runs with its "api" middleware group and its
 * controller middleware, so BookStack checks the rights of the account on
 * each call and logs the action in its name.
 *
 * The OAuth account goes on the "api" guard for this call only. The adapter
 * uses public Laravel APIs and no private property:
 * - a dedicated router dispatches the internal request, with the route that
 *   the BookStack router matches and the same middleware, so the current
 *   route and request of the BookStack router do not change;
 * - the container gets back its request and route after the call;
 * - the "api" guard gets back the account that it had before the call, for
 *   example from a theme listener, or forgets the account of the call.
 *   hasUser() reads this account without an authentication. The default
 *   guard comes back. No guard is created again, so no request
 *   rebinding callback is added.
 *
 * The module calls the gateway only from its MCP route. The router of
 * BookStack has bound that route.
 *
 * An account lookup has no REST route. It reads the models of BookStack as
 * the account of the request, without the "api" guard (AccountChoices).
 *
 * A file argument goes to the route as an uploaded file, from a temporary
 * file that is deleted after the call. The other arguments stay in the JSON
 * body, so that null and empty lists keep their meaning next to a file.
 * After the middleware of the route, as the account of the call, the gateway
 * checks that BookStack can decode a book or shelf cover (CoverImage). The
 * gallery routes validate their own image uploads.
 */
final readonly class RoutingGateway implements BookStackGateway
{
    public function __construct(private Container $app)
    {
    }

    public function send(Operation $operation, array $arguments): GatewayResult
    {
        if ($operation->pageAction instanceof PageAction) {
            return (new PageParts($this))->call($operation->pageAction, $arguments);
        }

        if ($operation->accountLookup instanceof AccountLookup) {
            return AccountChoices::read($operation->accountLookup, $this->app->make(Identity::class)->user, $arguments);
        }

        $identity = $this->app->make(Identity::class);
        $uploads = [];

        foreach ($arguments as $name => $value) {
            if ($value instanceof FileUpload) {
                $uploads[$name] = $value;
            }
        }

        return FileUpload::withTemporaryFiles($uploads, fn (array $files): GatewayResult => $this->dispatch(
            $this->internalRequest($operation, array_diff_key($arguments, $uploads), $files),
            $operation,
            $identity,
            $this->routingContext(),
            CoverImage::check($this->app, $operation, $arguments),
        ));
    }

    private function routingContext(): BookStackRoutingContext
    {
        // The host can replace these bindings at runtime. Laravel binds each class to the alias of its service.
        $outer = $this->app->make(Request::class);
        $auth = $this->app->make(AuthManager::class);
        $events = $this->app->make(Dispatcher::class);
        $router = $this->app->make(Router::class);

        return new BookStackRoutingContext($outer, $auth, $events, $router);
    }

    /**
     * @param (Closure(Request, Closure(Request): mixed): mixed)|null $coverCheck runs after the middleware of the route
     */
    private function dispatch(Request $inner, Operation $operation, Identity $identity, BookStackRoutingContext $context, ?Closure $coverCheck): GatewayResult
    {
        $guard = $context->auth->guard('api');

        if (! $guard instanceof ApiTokenGuard) {
            throw new LogicException('The BookStack "api" guard is not the API token guard.');
        }

        $defaultGuard = $context->auth->getDefaultDriver();
        $previousUser = $guard->hasUser() ? $guard->user() : null;
        $previousRoute = $this->app->make(Route::class);
        $internalRouter = $this->routerFor($inner, $context, $operation->export, $coverCheck);

        $this->useRequest($inner);

        try {
            $guard->setUser($identity->user);
            $response = $internalRouter->dispatch($inner);
            CoverImage::throwRefusal($response);
            $body = $response->getStatusCode() === 200 ? $this->boundedBody($response, $operation, $inner) : null;

            if ($body !== null) {
                return new GatewayResult(200, $body);
            }
        } finally {
            $this->restoreContext($context, $guard, $defaultGuard, $previousUser, $previousRoute);
        }

        return self::result($response);
    }

    /**
     * Read exports, images and attachments within the byte limit as the caller.
     * Return null for any other response.
     *
     * @return array<array-key, mixed>|string|ImageContent|null
     */
    private function boundedBody(Response $response, Operation $operation, Request $request): array|string|ImageContent|null
    {
        if ($operation->export?->format->isFile() === false) {
            return ExportTransfer::read($response);
        }

        if (! $response instanceof StreamedResponse) {
            return null;
        }

        return match ($operation->path) {
            AttachmentContent::PATH => AttachmentContent::read($this->app, $response),
            ImageContent::BY_ID => ImageContent::read($response),
            ImageContent::BY_URL => ImageContent::readForUrl($response, $request->string('url')->toString(), $this->app->make(EntityQueries::class)),
            default => null,
        };
    }

    private function restoreContext(
        BookStackRoutingContext $context,
        ApiTokenGuard $guard,
        string $defaultGuard,
        ?Authenticatable $previousUser,
        Route $previousRoute,
    ): void {
        if ($previousUser === null) {
            $guard->forgetUser();
        } else {
            $guard->setUser($previousUser);
        }

        $context->auth->shouldUse($defaultGuard);
        $this->app->instance(Route::class, $previousRoute);
        $this->useRequest($context->request);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, UploadedFile> $files
     */
    private function internalRequest(Operation $operation, array $arguments, array $files): Request
    {
        $path = self::bindRouteArguments($operation, $arguments);

        // The global TrustProxies middleware does not run for the internal request.
        // Use the address that it resolved for the outer request.
        $remoteAddress = $this->app->make(Request::class)->ip();
        $read = $operation->method === 'GET';

        // Native REST query values arrive as strings.
        $query = $read && $arguments !== [] ? '?' . http_build_query($arguments) : '';
        $request = Request::create(
            '/api/' . $path . $query,
            $operation->method,
            [],
            [],
            $files,
            [
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => 'application/json',
                'REMOTE_ADDR' => $remoteAddress ?? '127.0.0.1',
            ],
            $read ? null : json_encode($arguments, JSON_THROW_ON_ERROR),
        );

        // The global middleware of BookStack trims the query and the JSON body of each REST request.
        (new TrimStrings())->handle($request, static fn (): null => null);

        return $request;
    }

    /**
     * Tools require integer IDs and a string for the content type.
     * Remove each route argument from the query or body after binding it.
     *
     * @param array<string, mixed> $arguments
     */
    private static function bindRouteArguments(Operation $operation, array &$arguments): string
    {
        $path = $operation->path;

        foreach ($arguments as $name => $value) {
            if (str_contains($path, '{' . $name . '}') && (is_int($value) || is_string($value))) {
                $path = str_replace('{' . $name . '}', rawurlencode((string) $value), $path);
                unset($arguments[$name]);
            }
        }

        return $path;
    }

    /**
     * A router that knows only the BookStack route of the request, with the
     * middleware groups, aliases and priority of the BookStack router.
     *
     * @param (Closure(Request, Closure(Request): mixed): mixed)|null $middleware runs after the middleware of the route
     */
    private function routerFor(Request $request, BookStackRoutingContext $context, ?Export $export, ?Closure $middleware): Router
    {
        $bookStack = $context->router;
        $route = $bookStack->getRoutes()->match($request);
        $routes = new RouteCollection();
        $routes->add($export?->format->isFile() === true ? ExportLinkRoute::for($route, $export, $this->app) : self::withMiddleware($route, $middleware));

        $router = new Router($context->events, $this->app);
        $router->setRoutes($routes);
        $router->middlewarePriority = $bookStack->middlewarePriority;

        foreach ($bookStack->getMiddlewareGroups() as $name => $middleware) {
            if (is_string($name) && is_array($middleware)) {
                $router->middlewareGroup($name, $middleware);
            }
        }

        foreach ($bookStack->getMiddleware() as $alias => $middleware) {
            if (is_string($alias) && is_string($middleware)) {
                $router->aliasMiddleware($alias, $middleware);
            }
        }

        return $router;
    }

    /**
     * A copy of the native route that runs the middleware after the
     * middleware of the route, or the native route without a middleware. The
     * route of the BookStack router does not change.
     *
     * @param (Closure(Request, Closure(Request): mixed): mixed)|null $middleware
     */
    private static function withMiddleware(Route $native, ?Closure $middleware): Route
    {
        if (! $middleware instanceof Closure) {
            return $native;
        }

        $action = $native->getAction();
        $route = clone $native;
        $route->flushController();
        $route->setAction(['middleware' => [...$native->gatherMiddleware(), $middleware]] + (is_array($action) ? $action : []));

        return $route;
    }

    private function useRequest(Request $request): void
    {
        $this->app->instance('request', $request);
        Facade::clearResolvedInstance('request');
    }

    private static function result(Response $response): GatewayResult
    {
        $content = (string) $response->getContent();
        $decoded = json_decode($content, true);

        return new GatewayResult($response->getStatusCode(), is_array($decoded) ? $decoded : $content);
    }
}
