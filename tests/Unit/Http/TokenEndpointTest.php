<?php

declare(strict_types=1);

use BookStackFullMcp\Http\OAuthRateLimit;
use BookStackFullMcp\Http\Psr;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpFoundation\Response;

it('gives Laravel the original response body as a string', function (): void {
    $message = Psr::newResponse();
    $message->getBody()->write('response body');

    expect(Psr::response($message)->getOriginalContent())->toBe('response body');
});

it('waits 10 ms before each of the 100 retries for a busy OAuth lock', function (): void {
    $previous = Container::getInstance();
    $app = new Application();
    $store = new ArrayStore();
    $app->instance('cache', new Repository($store));
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $request = Request::create('/mcp-oauth/token', 'POST');
    $lock = $store->lock('bookstack-full-mcp:oauth-limit:' . hash('sha256', "{$request->ip()}") . ':lock', 10);
    Sleep::fake();

    try {
        $lock->get();
        expect(fn () => (new OAuthRateLimit())->handle($request, static fn (): Response => new Response()))
            ->toThrow(ThrottleRequestsException::class);
        Sleep::assertSequence(array_fill(0, 100, Sleep::usleep(10_000)));
    } finally {
        Sleep::fake(false);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance($previous);
    }
});
