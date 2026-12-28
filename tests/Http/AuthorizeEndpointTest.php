<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Html;
use BookStackFullMcp\Tests\Http\Support\OAuth;

it('refuses an empty or a non-string PKCE challenge with an error page and no redirect', function (string $challenge): void {
    $url = OAuth::authorizationUrl(['code_challenge' => null]) . '&' . $challenge;
    $response = Browser::signedIn('writer')->get($url);

    expect($response->status)->toBe(400)
        ->and($response->header('Location'))->toBeNull()
        ->and($response->json())->toBe([
            'error' => 'invalid_request',
            'error_description' => 'PKCE with the S256 method is required.',
        ]);
})->with([
    'empty' => ['code_challenge='],
    'array' => ['code_challenge%5B%5D=' . OAuth::pkce()['challenge']],
]);

it('identifies each pending consent with a key of 40 random letters and digits', function (): void {
    $page = Browser::signedIn('writer')->get(OAuth::authorizationUrl(['code_challenge' => OAuth::pkce()['challenge']]));

    expect($page->status)->toBe(200)
        ->and(Html::decisionForm($page->body, 'approve')?->fields['authorization'] ?? null)->toMatch('/^[A-Za-z0-9]{40}$/');
});

it('sends a visitor of a public BookStack to the sign-in before it checks the PKCE challenge', function (): void {
    $previous = Database::rows('settings', ['setting_key' => 'app-public'])[0]['value'] ?? null;
    Database::setting('app-public', 'true');

    try {
        $response = Browser::anonymous()->get(OAuth::authorizationUrl(['code_challenge' => null]) . '&code_challenge=');
    } finally {
        Database::setting('app-public', is_string($previous) ? $previous : null);
    }

    expect($response->status)->toBe(302)
        ->and($response->header('Location'))->toBe(Fixtures::get()->baseUrl() . '/login');
});
