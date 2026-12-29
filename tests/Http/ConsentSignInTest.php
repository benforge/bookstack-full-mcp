<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\ConsentSignIn;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Html;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * The sign-in before the consent route checks the request. With public access,
 * a visitor without an account goes to the BookStack sign-in first, also when
 * the request is not valid, and comes back to the same request after it.
 */

it('sends a visitor of a public BookStack to the sign-in before it checks the request, then back to the same request', function (?string $resource, ?string $challenge, int $status): void {
    $overrides = ['resource' => $resource ?? Fixtures::get()->resource(), 'code_challenge' => $challenge];
    $url = OAuth::authorizationUrl($overrides, Fixtures::get()->preregisteredClient());

    ConsentSignIn::withPublicAccess(function () use ($url, $status): void {
        $login = Fixtures::get()->baseUrl() . '/login';
        $browser = Browser::anonymous();
        $visit = $browser->get($url);
        expect($visit->status)->toBe(302)
            ->and($visit->header('Location'))->toBe($login);

        $token = Html::csrfToken($browser->get($login)->body);
        $page = ConsentSignIn::returnTo($browser, $token, $url);
        expect($page->status)->toBe($status);
    });
})->with([
    'another resource' => ['https://other.example.test/mcp', OAuth::pkce()['challenge'], 400],
    'no PKCE challenge' => [null, null, 400],
    'a valid request' => [null, OAuth::pkce()['challenge'], 200],
]);
