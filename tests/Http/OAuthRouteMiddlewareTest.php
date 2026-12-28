<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Html;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * The middleware of the token route and of the two consent routes: the request
 * limit, the sign-in, the checks of the consent request and the issuer.
 */

/**
 * A consent request of the preregistered client, as the signed-in writer.
 *
 * @param array<string, string|null> $overrides
 */
function httpRouteConsentRequest(array $overrides = []): HttpResponse
{
    $url = OAuth::authorizationUrl($overrides + ['code_challenge' => OAuth::pkce()['challenge']], Fixtures::get()->preregisteredClient());

    return Browser::signedIn('writer')->get($url);
}

it('answers 429 on the token route and on both consent routes after 30 OAuth requests of one address', function (): void {
    $client = Fixtures::get()->preregisteredClient()->id;
    $browser = Browser::signedIn('writer');
    $csrf = Html::csrfToken($browser->get(Fixtures::get()->baseUrl() . '/')->body);
    for ($request = 1; $request <= 30; ++$request) {
        OAuth::revoke('not-a-token', 'access_token', $client);
    }

    $token = OAuth::exchange('not-a-code', OAuth::pkce()['verifier'], ['client_id' => $client]);
    $consent = httpRouteConsentRequest();
    $decision = $browser->post(OAuth::endpoint('authorization_endpoint'), ['_token' => $csrf, 'decision' => 'approve']);

    expect([$token->status, $consent->status, $decision->status])->toBe([429, 429, 429]);
});

it('refuses a consent request for another resource with a JSON error, without a consent page', function (): void {
    $response = httpRouteConsentRequest(['resource' => 'https://other.example.test/mcp']);

    expect($response->status)->toBe(400)
        ->and(Json::get($response->json(), 'error'))->toBe('invalid_target');
});

it('adds the issuer to the error redirect of a consent request', function (): void {
    $response = httpRouteConsentRequest(['scope' => 'mcp:use']);

    expect($response->status)->toBe(302)
        ->and($response->locationQuery()['error'] ?? null)->toBe('invalid_scope')
        ->and($response->locationQuery()['iss'] ?? null)->toBe(Fixtures::get()->baseUrl());
});

it('sends a visitor of a public BookStack to the sign-in before the consent page', function (): void {
    $previous = Database::rows('settings', ['setting_key' => 'app-public'])[0]['value'] ?? null;
    Database::setting('app-public', 'true');

    try {
        $response = Browser::anonymous()->get(OAuth::authorizationUrl(['code_challenge' => OAuth::pkce()['challenge']], Fixtures::get()->preregisteredClient()));
    } finally {
        Database::setting('app-public', is_string($previous) ? $previous : null);
    }

    expect($response->status)->toBe(302)
        ->and($response->header('Location'))->toBe(Fixtures::get()->baseUrl() . '/login');
});
