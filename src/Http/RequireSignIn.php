<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a visitor without a signed-in account to the BookStack sign-in. With
 * public access, the "auth" group of BookStack lets such a visitor through.
 * BookStack keeps the URL of the request and goes back to it after the
 * sign-in. The guard runs before the module reads the client metadata.
 */
final class RequireSignIn
{
    /**
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user() instanceof Authenticatable) {
            return redirect()->guest(url('/login'));
        }

        return $next($request);
    }
}
