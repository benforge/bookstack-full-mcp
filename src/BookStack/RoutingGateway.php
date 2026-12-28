<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Api\ApiTokenGuard;
use BookStack\Entities\Queries\EntityQueries;
use BookStack\Http\Middleware\TrimStrings;
use BookStackFullMcp\Tools\Export;
use BookStackFullMcp\Tools\Operation;
use BookStackFullMcp\Tools\PageAction;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use LogicException;
use Illuminate\Http\UploadedFile;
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
 * - the "api" guard gets back its previous user, and the default guard comes
 *   back. No guard is created again, so no request rebinding callback is added.
 *
 * A file argument goes to the route in a multipart request, as a REST client
 * sends it, from a temporary file that is deleted after the call.
 */
final readonly class RoutingGateway implements BookStackGateway
{
    public function __construct(private Container $app) {}

    public function send(Operation $operation, array $arguments): GatewayResult
    {
        if ($operation->pageAction instanceof PageAction) {
            return (new PageParts($this))->call($operation->pageAction, $arguments);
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
        ));
    }

    private function routingContext(): BookStackRoutingContext
    {
        $outer = $this->resolveHostBinding('request');
        $auth = $this->resolveHostBinding('auth');
        $events = $this->resolveHostBinding('events');
        $router = $this->resolveHostBinding('router');

        if (!$outer instanceof Request || !$auth instanceof AuthManager || !$events instanceof Dispatcher || !$router instanceof Router) {
            throw new LogicException('The BookStack application is not ready for an internal call.');
        }

        return new BookStackRoutingContext($outer, $auth, $events, $router);
    }

    private function dispatch(Request $inner, Operation $operation, Identity $identity, BookStackRoutingContext $context): GatewayResult
    {
        $guard = $context->auth->guard('api');

        if (!$guard instanceof ApiTokenGuard) {
            throw new LogicException('The BookStack "api" guard is not the API token guard.');
        }

        $defaultGuard = $context->auth->getDefaultDriver();
        $previousUser = $guard->hasUser() ? $guard->user() : null;
        $previousRoute = $this->app->bound(Route::class) ? $this->app->make(Route::class) : null;
        $internalRouter = $this->routerFor($inner, $context, $operation->export);

        $this->useRequest($inner);

        try {
            $guard->setUser($identity->user);
            $response = $internalRouter->dispatch($inner);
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
     * The body of a text export, image or attachment, read within the
     * byte limit, as the account of the call. Null for any other response.
     *
     * @return array<array-key, mixed>|string|ImageContent|null
     */
    private function boundedBody(Response $response, Operation $operation, Request $request): array|string|ImageContent|null
    {
        if ($operation->export?->format->isFile() === false) {
            return ExportTransfer::read($response);
        }

        if ($response instanceof StreamedResponse && $operation->path === AttachmentContent::PATH) {
            return AttachmentContent::read($this->app, $response);
        }

        if ($response instanceof StreamedResponse && in_array($operation->path, [ImageContent::BY_ID, ImageContent::BY_URL], true)) {
            if ($operation->path === ImageContent::BY_URL && !ImageContent::visible($request->string('url')->toString(), $this->app->make(EntityQueries::class))) {
                throw new FileTransferFailed('Image not found or your account cannot see the related page, book, or shelf.');
            }

            return ImageContent::read($response);
        }

        return null;
    }

    private function restoreContext(
        BookStackRoutingContext $context,
        ApiTokenGuard $guard,
        string $defaultGuard,
        ?Authenticatable $previousUser,
        ?Route $previousRoute,
    ): void {
        if ($previousUser === null) {
            $guard->forgetUser();
        } else {
            $guard->setUser($previousUser);
        }

        $context->auth->shouldUse($defaultGuard);

        if ($previousRoute === null) {
            $this->app->forgetInstance(Route::class);
        } else {
            $this->app->instance(Route::class, $previousRoute);
        }

        $this->useRequest($context->request);
    }

    private function resolveHostBinding(string $name): mixed
    {
        // The host can replace these bindings at runtime.
        return $this->app->make($name);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, UploadedFile> $files
     */
    private function internalRequest(Operation $operation, array $arguments, array $files): Request
    {
        $path = self::bindRouteArguments($operation, $arguments);

        $outer = $this->resolveHostBinding('request');
        $remoteAddress = $outer instanceof Request ? $outer->server('REMOTE_ADDR', '127.0.0.1') : '127.0.0.1';
        $read = $operation->method === 'GET';

        // Native REST query values arrive as strings.
        $query = $read && $arguments !== [] ? '?' . http_build_query($arguments) : '';
        [$form, $type, $content] = self::body($read, $arguments, $files);
        $request = Request::create(
            '/api/' . $path . $query,
            $operation->method,
            $form,
            [],
            $files,
            [
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => $type,
                'REMOTE_ADDR' => is_string($remoteAddress) ? $remoteAddress : '127.0.0.1',
            ],
            $content,
        );

        // The global middleware of BookStack trims the query and the JSON body of each REST request.
        (new TrimStrings())->handle($request, static fn (): null => null);

        return $request;
    }

    /**
     * The form fields, the content type and the content of a request: a
     * multipart form with the files, as a REST client sends a file, or a JSON
     * body for a write without a file.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, UploadedFile> $files
     *
     * @return array{array<array-key, mixed>, string, string|null}
     */
    private static function body(bool $read, array $arguments, array $files): array
    {
        if ($files === []) {
            return [[], 'application/json', $read ? null : json_encode($arguments, JSON_THROW_ON_ERROR)];
        }

        // Native REST form fields arrive as strings.
        parse_str(http_build_query($arguments), $form);

        return [$form, 'multipart/form-data', null];
    }

    /** @param array<string, mixed> $arguments */
    private static function bindRouteArguments(Operation $operation, array &$arguments): string
    {
        $path = $operation->path;

        foreach ($arguments as $name => $value) {
            if (!str_contains($path, '{' . $name . '}')) {
                continue;
            }

            if (!is_int($value) && !is_string($value)) {
                throw new InvalidArgumentException(sprintf('The "%s" argument must be an integer or a string.', $name));
            }

            $path = str_replace('{' . $name . '}', rawurlencode((string) $value), $path);
            unset($arguments[$name]);
        }

        if (preg_match('/\{[^}]+\}/', $path) === 1) {
            throw new InvalidArgumentException(sprintf('The route %s needs more arguments.', $operation->path));
        }

        return $path;
    }

    /**
     * A router that knows only the BookStack route of the request, with the
     * middleware groups, aliases and priority of the BookStack router.
     */
    private function routerFor(Request $request, BookStackRoutingContext $context, ?Export $export): Router
    {
        $bookStack = $context->router;
        $route = $bookStack->getRoutes()->match($request);
        $routes = new RouteCollection();
        $routes->add($export?->format->isFile() === true ? ExportLinkRoute::for($route, $export, $this->app) : $route);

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
