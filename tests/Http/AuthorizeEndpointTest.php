<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Html;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/**
 * Sends the request with the public access of BookStack on, then restores the
 * setting. With public access, the "auth" group of BookStack lets a visitor
 * without an account through.
 *
 * @param Closure(): HttpResponse $send
 */
function httpEndpointWithPublicAccess(Closure $send): HttpResponse
{
    $previous = Database::rows('settings', ['setting_key' => 'app-public'])[0]['value'] ?? null;
    Database::setting('app-public', 'true');

    try {
        return $send();
    } finally {
        Database::setting('app-public', is_string($previous) ? $previous : null);
    }
}

/**
 * Creates a disposable BookStack account through the REST API of BookStack,
 * and signs it in a new browser.
 *
 * @return array{id: int, browser: Browser}
 */
function httpEndpointSignedInNewAccount(): array
{
    $fixtures = Fixtures::get();
    $email = 'http-gone-' . bin2hex(random_bytes(6)) . '@example.test';
    $password = bin2hex(random_bytes(12));
    $created = $fixtures->nativeApi('POST', 'users', [
        'name' => 'HTTP Gone ' . bin2hex(random_bytes(4)),
        'email' => $email,
        'password' => $password,
        'roles' => [$fixtures->roleId('reader')],
        'send_invite' => false,
    ]);
    expect($created->status)->toBe(200);

    $browser = Browser::anonymous();
    $login = $fixtures->baseUrl() . '/login';
    $token = Html::csrfToken($browser->get($login)->body);
    $signIn = $browser->post($login, ['_token' => $token, 'email' => $email, 'password' => $password]);
    expect($signIn->status)->toBe(302)
        ->and($signIn->header('Location'))->not->toContain('/login');

    return ['id' => Json::int($created->json(), 'id'), 'browser' => $browser];
}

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
    $response = httpEndpointWithPublicAccess(
        static fn (): HttpResponse => Browser::anonymous()->get(OAuth::authorizationUrl(['code_challenge' => null]) . '&code_challenge='),
    );

    expect($response->status)->toBe(302)
        ->and($response->header('Location'))->toBe(Fixtures::get()->baseUrl() . '/login');
});

it('refuses the approval of a pending consent whose account is gone, and issues no code', function (): void {
    $account = httpEndpointSignedInNewAccount();
    $page = $account['browser']->get(OAuth::authorizationUrl(['code_challenge' => OAuth::pkce()['challenge']]));
    $form = Html::decisionForm($page->body, 'approve');
    expect($page->status)->toBe(200)
        ->and($form)->not->toBeNull();

    // The session keeps the pending consent, but its account no longer exists.
    expect(Fixtures::get()->nativeApi('DELETE', 'users/' . $account['id'])->status)->toBe(204);
    $codes = Database::dump('full_mcp_auth_codes');

    $decision = httpEndpointWithPublicAccess(static fn (): HttpResponse => $account['browser']->submit($form ?? throw new RuntimeException('No approve form.')));

    expect($decision->status)->toBe(400)
        ->and($decision->header('Location'))->toBeNull()
        ->and($decision->json())->toBe(['error' => 'invalid_request', 'error_description' => 'No pending authorization.'])
        ->and(Database::dump('full_mcp_auth_codes'))->toBe($codes);
});
