<?php

declare(strict_types=1);

namespace BookStackFullMcp\Module;

use BookStackFullMcp\Http\AppendIssuer;
use BookStackFullMcp\Http\AuthorizationRequestGuard;
use BookStackFullMcp\Http\AuthorizeController;
use BookStackFullMcp\Http\McpAuthenticate;
use BookStackFullMcp\Http\McpController;
use BookStackFullMcp\Http\MetadataController;
use BookStackFullMcp\Http\OAuthRateLimit;
use BookStackFullMcp\Http\RequireSignIn;
use BookStackFullMcp\Http\RevokeController;
use BookStackFullMcp\Http\TokenController;
use BookStackFullMcp\Http\TokenRequestGuard;
use BookStackFullMcp\OAuth\ClientResolver;
use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\League\ClientRepository;
use BookStackFullMcp\OAuth\League\ServerFactory;
use BookStackFullMcp\OAuth\ResourceContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Laravel\Mcp\Server\Middleware\ReorderJsonAccept;
use Laravel\Mcp\Server\Middleware\ValidateMcpHeaders;
use Laravel\Mcp\Server\Middleware\ValidateOrigin;
use League\OAuth2\Server\AuthorizationServer;

/**
 * Explicit start-up of the module through the BookStack theme events.
 *
 * The module does not register the Laravel MCP service provider: that
 * provider adds global middleware to every BookStack route and loads
 * application routes. The module binds only its own services and routes.
 * It creates no table and no file at boot: the install command does that.
 */
final class Bootstrap
{
    public static function boot(Application $app, string $modulePath): void
    {
        $app->singleton(DataFolder::class, static fn (Application $app): DataFolder => new DataFolder($app->storagePath('bookstack-full-mcp')));
        $app->singleton(ResourceContext::class);
        $app->singleton(AuthorizationServer::class, static fn (Application $app): AuthorizationServer => ServerFactory::make(
            $app->make(DataFolder::class),
            new ClientRepository($app->make(ClientResolver::class)),
            $app->make(GrantStore::class),
            $app->make(ResourceContext::class),
        ));

        View::addNamespace('bookstack-full-mcp', $modulePath . '/templates');
        self::oauthRoutes();

        Route::get('mcp', [McpController::class, 'notAllowed'])->middleware(ValidateOrigin::class);
        Route::delete('mcp', [McpController::class, 'notAllowed'])->middleware(ValidateOrigin::class);
        Route::post('mcp', [McpController::class, 'post'])->middleware(self::mcpMiddleware());
    }

    /**
     * The consent routes, inside the "web" and "auth" groups of BookStack.
     */
    public static function consentRoutes(Router $router): void
    {
        $router->get('mcp-oauth/authorize', [AuthorizeController::class, 'show'])
            ->middleware([OAuthRateLimit::class, RequireSignIn::class, AuthorizationRequestGuard::class, AppendIssuer::class]);
        $router->post('mcp-oauth/authorize', [AuthorizeController::class, 'decide'])
            ->middleware([OAuthRateLimit::class, AppendIssuer::class]);
    }

    /**
     * The middleware of the MCP endpoint. A method, not a class constant: a
     * test runs the code of a method, so the mutation tests can test each item.
     *
     * @return list<class-string>
     */
    private static function mcpMiddleware(): array
    {
        return [ValidateOrigin::class, ReorderJsonAccept::class, McpAuthenticate::class, ValidateMcpHeaders::class];
    }

    /**
     * The OAuth routes outside the consent page. The token and revocation
     * routes are outside the API group of BookStack, so the module limits them.
     */
    private static function oauthRoutes(): void
    {
        Route::get('.well-known/oauth-protected-resource/mcp', [MetadataController::class, 'protectedResource']);
        Route::get('.well-known/oauth-protected-resource', [MetadataController::class, 'protectedResource']);
        Route::get('.well-known/oauth-authorization-server', [MetadataController::class, 'authorizationServer']);
        Route::post('mcp-oauth/token', TokenController::class)->middleware([OAuthRateLimit::class, TokenRequestGuard::class]);
        Route::post('mcp-oauth/revoke', RevokeController::class)->middleware(OAuthRateLimit::class);
    }
}
