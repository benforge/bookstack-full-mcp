<?php

declare(strict_types=1);

use BookStackFullMcp\Http\Psr;
use Illuminate\Http\Request;

/*
 * Symfony accepts null in the values of a header. A PSR-7 header has string
 * values only, and League reads the first value of a header at index 0.
 */

it('gives the PSR-7 request the string values of each header as a list', function (): void {
    $request = Request::create('https://bookstack.test/mcp/oauth/token', 'POST');
    $request->headers->set('X-Values', null);
    $request->headers->set('X-Values', 'second', false);

    expect($request->headers->all('X-Values'))->toBe([null, 'second']);

    expect(Psr::request($request)->getHeader('X-Values'))->toBe(['second']);
});

it('gives Laravel the original response body as a string', function (): void {
    $message = Psr::newResponse();
    $message->getBody()->write('response body');

    expect(Psr::response($message)->getOriginalContent())->toBe('response body');
});
