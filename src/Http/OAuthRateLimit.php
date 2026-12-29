<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpFoundation\Response;

/**
 * The request limit of the OAuth routes: 30 requests per minute for each
 * client address, for all these routes together. Above the limit, the answer
 * is HTTP 429 with a Retry-After header.
 *
 * The middleware counts the request before the controller, so a limited
 * request reads no client metadata. It reads, checks and increments the
 * count under a lock of the BookStack cache for the address, so the requests
 * that several PHP workers serve at the same time count exactly. When the
 * lock does not come within about 1 s, or when the cache does not write the
 * count, the answer is also HTTP 429, with Retry-After 1.
 */
final class OAuthRateLimit
{
    /**
     * @param Closure(Request): Response $next
     *
     * @throws ThrottleRequestsException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = 'bookstack-full-mcp:oauth-limit:' . hash('sha256', "{$request->ip()}");
        // A lock that a stopped worker keeps expires after 10 s.
        $lock = Cache::lock($key . ':lock', 10);
        $count = static fn (): int => self::count($key);
        $retryAfter = $lock->get($count);
        $retryAfter = is_int($retryAfter) ? $retryAfter : self::wait($lock, $count);

        if ($retryAfter !== 0) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => $retryAfter]);
        }

        return $next($request);
    }

    /**
     * Tries to get the lock again 100 times, 10 ms apart.
     *
     * @param Closure(): int $count
     *
     * @return int 0 when the request may pass, else the seconds before the next request may pass
     */
    private static function wait(Lock $lock, Closure $count): int
    {
        foreach (array_pad([], 100, 10_000) as $microseconds) {
            Sleep::usleep($microseconds);
            $retryAfter = $lock->get($count);

            if (is_int($retryAfter)) {
                return $retryAfter;
            }
        }

        return 1;
    }

    /**
     * Counts the request in the window of 60 s that the first request of the
     * address starts. Runs under the lock of the address. One cache entry
     * keeps the count and the end of the window, so one write keeps both or
     * none. The entry expires at the end of the window. The file store
     * computes this expiry time from its own reading of the clock, so the
     * entry can stay after the end of its window: then a new window starts.
     *
     * @return int 0 when the request may pass, else the seconds before the next request may pass
     */
    private static function count(string $key): int
    {
        $now = Carbon::now()->getTimestamp();
        /** @var array{int, int}|null $window only this method writes the entry */
        $window = Cache::get($key);
        [$hits, $resetsAt] = $window !== null && $window[1] > $now ? $window : [0, $now + 60];

        if ($hits >= 30) {
            return $resetsAt - $now;
        }

        // The file store reports a failed write with an error, other stores
        // with false. Both refuse the request. Only the error goes to the log.
        $written = rescue(static fn (): bool => Cache::put($key, [$hits + 1, $resetsAt], $resetsAt - $now), false);

        return $written ? 0 : 1;
    }
}
