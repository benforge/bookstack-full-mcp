<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The request limit of the OAuth routes: 30 requests per minute for each
 * client address, for all these routes together. The limit applies before the
 * module finds the client, so a limited request reads no client metadata.
 * Above the limit, the answer is HTTP 429 with a Retry-After header.
 */
final class OAuthRateLimit
{
    private const string NAME = 'bookstack-full-mcp-oauth';

    private const int REQUESTS_PER_MINUTE = 30;

    public static function register(): void
    {
        RateLimiter::for(self::NAME, static fn (Request $request): Limit => Limit::perMinute(self::REQUESTS_PER_MINUTE)->by((string) $request->ip()));
    }

    public static function middleware(): string
    {
        return ThrottleRequests::using(self::NAME);
    }
}
