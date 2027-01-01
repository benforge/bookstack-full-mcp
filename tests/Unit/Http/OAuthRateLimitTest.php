<?php

declare(strict_types=1);

use BookStackFullMcp\Http\OAuthRateLimit;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Cache\Repository;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpFoundation\Response;

/*
 * The limit with the array store of Laravel, which has real locks, and a
 * fixed time. The HTTP checks prove it with the file store of BookStack and
 * several PHP workers.
 */

/**
 * The array store and the events of the cache of the current test.
 *
 * @return array{store: ArrayStore, events: Dispatcher}
 */
function rateLimitCache(bool $new = false): array
{
    /** @var array{store: ArrayStore, events: Dispatcher}|null $cache */
    static $cache = null;

    if ($new || $cache === null) {
        $cache = ['store' => new ArrayStore(), 'events' => new Dispatcher()];
    }

    return $cache;
}

beforeEach(function (): void {
    $cache = rateLimitCache(new: true);
    $repository = new Repository($cache['store']);
    $repository->setEventDispatcher($cache['events']);
    $app = new Application();
    $app->instance('cache', $repository);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    Carbon::setTestNow(Carbon::parse('2026-12-26 12:00:00'));
});

afterEach(function (): void {
    Carbon::setTestNow();
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);
});

/**
 * Sends one request from an address through the limit. Gives the status, and
 * the Retry-After header of a refused request.
 *
 * @return array{int, mixed}
 */
function rateLimitRequest(string $address = '192.0.2.10'): array
{
    $request = Request::create('/mcp-oauth/token', 'POST', server: ['REMOTE_ADDR' => $address]);

    try {
        return [(new OAuthRateLimit())->handle($request, static fn (): Response => new Response('passed'))->getStatusCode(), null];
    } catch (ThrottleRequestsException $exception) {
        expect($exception->getMessage())->toBe('Too Many Attempts.');

        return [$exception->getStatusCode(), $exception->getHeaders()['Retry-After'] ?? null];
    }
}

/**
 * @return list<int>
 */
function rateLimitStatuses(int $requests, string $address = '192.0.2.10'): array
{
    return array_map(static fn (): int => rateLimitRequest($address)[0], range(1, $requests));
}

function rateLimitKey(string $address = '192.0.2.10'): string
{
    return 'bookstack-full-mcp:oauth-limit:' . hash('sha256', $address);
}

function rateLimitLockName(string $address): string
{
    return rateLimitKey($address) . ':lock';
}

it('lets 30 requests of one address through, then answers 429 with the seconds left of the minute', function (): void {
    expect(rateLimitStatuses(30))->toBe(array_fill(0, 30, 200))
        ->and(rateLimitRequest())->toBe([429, 60]);

    Carbon::setTestNow(Carbon::now()->addSeconds(45));

    expect(rateLimitRequest())->toBe([429, 15]);
});

it('starts a new window of 30 requests at the end of the minute', function (): void {
    rateLimitStatuses(31);
    Carbon::setTestNow(Carbon::now()->addSeconds(60));

    expect(rateLimitStatuses(30))->toBe(array_fill(0, 30, 200))
        ->and(rateLimitRequest())->toBe([429, 60]);
});

it('counts each client address on its own', function (): void {
    rateLimitStatuses(30);

    expect(rateLimitRequest('192.0.2.10'))->toBe([429, 60])
        ->and(rateLimitRequest('192.0.2.20'))->toBe([200, null]);
});

it('keeps the count under a lock of the address that expires after 10 s', function (): void {
    $cache = rateLimitCache();
    $expiresAt = null;
    $cache['events']->listen(WritingKey::class, static function () use ($cache, &$expiresAt): void {
        $lock = $cache['store']->locks[rateLimitLockName('192.0.2.10')] ?? [];
        $expiresAt = ($lock['expiresAt'] ?? null) instanceof Carbon ? $lock['expiresAt']->getTimestamp() : null;
    });

    rateLimitRequest();

    expect($expiresAt)->toBe(Carbon::now()->getTimestamp() + 10)
        ->and($cache['store']->locks)->toBe([]);
});

it('counts the request once and stops waiting as soon as a retry gets the lock', function (): void {
    $lock = Cache::lock(rateLimitLockName('192.0.2.10'), 10);
    expect($lock->get())->toBeTrue();
    Sleep::fake();

    try {
        $waits = 0;
        Sleep::whenFakingSleep(static function () use ($lock, &$waits): void {
            ++$waits;
            if ($waits === 3) {
                $lock->release();
            }
        });

        expect(rateLimitRequest())->toBe([200, null])
            ->and(Cache::get(rateLimitKey()))->toBe([1, Carbon::now()->getTimestamp() + 60]);
        Sleep::assertSleptTimes(3);
    } finally {
        Sleep::fake(false);
    }
});

it('waits 10 ms before each of the 100 retries for a busy lock of the address', function (): void {
    Cache::lock(rateLimitLockName('192.0.2.10'), 10)->get();
    Sleep::fake();

    try {
        expect(rateLimitRequest())->toBe([429, 1]);
        Sleep::assertSequence(array_fill(0, 100, Sleep::usleep(10_000)));
    } finally {
        Sleep::fake(false);
    }
});

/**
 * Sends one request through the limit, and gives its result and its duration in seconds. Stops a wait
 * that does not end after 4 s, 1.5 s after the longest accepted wait.
 *
 * @return array{array{int, mixed}, float}
 */
function rateLimitTimedRequest(): array
{
    $handler = pcntl_signal_get_handler(SIGALRM);
    if (! pcntl_signal(SIGALRM, static function (): never {
        throw new RuntimeException('The request did not end within 4 s.');
    })) {
        throw new RuntimeException('Cannot set the request alarm.');
    }

    $async = pcntl_async_signals(true);
    pcntl_alarm(4);
    $started = microtime(true);
    try {
        $result = rateLimitRequest();
    } finally {
        pcntl_alarm(0);
        pcntl_async_signals($async);
        if (! pcntl_signal(SIGALRM, $handler)) {
            throw new RuntimeException('Cannot restore the signal handler.');
        }
    }

    return [$result, microtime(true) - $started];
}

it('answers 429 with Retry-After 1 when the lock of the address stays taken for about 1 s', function (): void {
    Cache::lock(rateLimitLockName('192.0.2.10'), 10)->get();

    [$result, $elapsed] = rateLimitTimedRequest();

    // 100 retries, 10 ms apart, took 1.042 to 1.049 s in 5 runs on the development server.
    // Allow more than 1 s for a loaded runner: a CI runner took 0.308 s more than a 3 s wait of CimdServerTest.
    expect($result)->toBe([429, 1])
        ->and($elapsed)->toBeGreaterThan(0.95)->toBeLessThan(2.5)
        ->and(rateLimitRequest('192.0.2.20'))->toBe([200, null]);
});

it('opens a new window of 60 s when the count of the address outlives the end of its window', function (int $hits, int $resetsIn): void {
    $now = Carbon::now()->getTimestamp();
    Cache::put(rateLimitKey(), [$hits, $now + $resetsIn], 3600);
    $seconds = null;
    rateLimitCache()['events']->listen(WritingKey::class, static function (WritingKey $event) use (&$seconds): void {
        $seconds = $event->seconds;
    });

    expect(rateLimitRequest())->toBe([200, null])
        ->and(Cache::get(rateLimitKey()))->toBe([1, $now + 60])
        ->and($seconds)->toBe(60);
})->with([
    '30 requests, window ends now' => [30, 0],
    '30 requests, window ended 5 s ago' => [30, -5],
    '29 requests, window ends now' => [29, 0],
    '29 requests, window ended 5 s ago' => [29, -5],
]);

it('answers 429 with Retry-After 1 to a request in the last second of a window with 30 requests', function (): void {
    $now = Carbon::now()->getTimestamp();
    Cache::put(rateLimitKey(), [30, $now + 1], 3600);

    expect(rateLimitRequest())->toBe([429, 1])
        ->and(Cache::get(rateLimitKey()))->toBe([30, $now + 1]);
});
