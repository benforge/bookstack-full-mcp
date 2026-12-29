<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Html;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * The sign-in before the consent route checks the request. With public access,
 * a visitor without an account goes to the BookStack sign-in first, also when
 * the request is not valid, and comes back to the same request after it.
 */

/**
 * The query parameters of a URL, sorted by name. Laravel sorts them in the
 * URL that it keeps for the redirect after the sign-in.
 *
 * @return array<array-key, mixed>
 */
function httpConsentSignInQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    ksort($query);

    return $query;
}

/**
 * Sends the consent request as a visitor of a public BookStack, signs the
 * visitor in as the writer, then sends the request again in the same session.
 *
 * @return array{visit: HttpResponse, back: string, again: HttpResponse}
 */
function httpConsentSignInVisit(string $url): array
{
    $fixtures = Fixtures::get();
    $previous = Database::rows('settings', ['setting_key' => 'app-public'])[0]['value'] ?? null;
    Database::setting('app-public', 'true');
    try {
        $browser = Browser::anonymous();
        $visit = $browser->get($url);
        $token = Html::csrfToken($browser->get($fixtures->baseUrl() . '/login')->body);
        $login = $browser->post($fixtures->baseUrl() . '/login', ['_token' => $token, 'email' => $fixtures->email('writer'), 'password' => $fixtures->password('writer')]);
        $back = (string) $login->header('Location');

        return ['visit' => $visit, 'back' => $back, 'again' => $browser->get($back)];
    } finally {
        Database::setting('app-public', is_string($previous) ? $previous : null);
    }
}

it('sends a visitor of a public BookStack to the sign-in before it checks the request, then back to the same request', function (?string $resource, ?string $challenge, int $status): void {
    $overrides = ['resource' => $resource ?? Fixtures::get()->resource(), 'code_challenge' => $challenge];
    $url = OAuth::authorizationUrl($overrides, Fixtures::get()->preregisteredClient());

    $result = httpConsentSignInVisit($url);

    expect($result['visit']->status)->toBe(302)
        ->and($result['visit']->header('Location'))->toBe(Fixtures::get()->baseUrl() . '/login')
        ->and(strtok($result['back'], '?'))->toBe(strtok($url, '?'))
        ->and(httpConsentSignInQuery($result['back']))->toBe(httpConsentSignInQuery($url))
        ->and($result['again']->status)->toBe($status);
})->with([
    'another resource' => ['https://other.example.test/mcp', OAuth::pkce()['challenge'], 400],
    'no PKCE challenge' => [null, null, 400],
    'a valid request' => [null, OAuth::pkce()['challenge'], 200],
]);
