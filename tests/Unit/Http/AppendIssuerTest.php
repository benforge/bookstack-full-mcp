<?php

declare(strict_types=1);

use BookStackFullMcp\Http\AppendIssuer;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/*
 * Only a redirect with a code or an error is an authorization response. The
 * middleware returns any other response as it is, without the "iss" parameter.
 * The HTTP checks prove the "iss" parameter on the authorization responses.
 */

it('returns a response that is not an authorization response without a change', function (int $status, string $location): void {
    $response = new Response('', $status, ['Location' => $location]);

    $handled = (new AppendIssuer())->handle(
        Request::create('https://wiki.test/mcp-oauth/authorize'),
        static fn (): Response => $response,
    );

    expect($handled)->toBe($response)
        ->and($handled->headers->get('Location'))->toBe($location);
})->with([
    'not a redirect, with a code' => [201, 'https://client.test/callback?code=abc'],
    'redirect without a query' => [302, 'https://client.test/callback'],
    'redirect without a code or an error' => [302, 'https://client.test/callback?state=xyz'],
]);
