<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\Client;
use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Html;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Installation;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * The consent page shows the host of the redirect URI that the server
 * validated, just before the approve button. When this host is on the
 * computer of the user, the page also shows a warning. A decision sends the
 * user only to the redirect URI that the page showed.
 */

/**
 * Runs a check with one more native preregistered client in the module
 * settings, with the given redirect URIs. The check gets a closure that
 * registers other redirect URIs for this client. The settings come back when
 * the check ends.
 *
 * @param list<string> $redirectUris
 * @param Closure(Closure(list<string>): void): void $check
 */
function withConsentSiteClient(array $redirectUris, Closure $check): void
{
    $file = Installation::get()->dataPath() . '/settings.json';
    $original = (string) file_get_contents($file);
    $register = static function (array $uris) use ($file, $original): void {
        $settings = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
        assert(is_array($settings) && is_array($settings['clients']) && is_array($settings['native_client_ids']));
        $settings['native_client_ids'][] = consentSiteClientId();
        $settings['clients'][] = ['client_id' => consentSiteClientId(), 'client_name' => 'Consent site test client', 'redirect_uris' => $uris];
        file_put_contents($file, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    };
    $register($redirectUris);

    try {
        $check($register);
    } finally {
        file_put_contents($file, $original);
    }
}

function consentSiteClientId(): string
{
    return 'bsfm-http-consent-site';
}

/**
 * The consent page of a valid request of the given client.
 *
 * @param array<string, string|null> $overrides
 */
function consentSitePage(Client $client, array $overrides = []): string
{
    $url = OAuth::authorizationUrl($overrides + ['code_challenge' => OAuth::pkce()['challenge']], $client);
    $response = Browser::signedIn('writer')->get($url);

    expect($response->status)->toBe(200)
        ->and(Html::decisionForm($response->body, 'approve'))->not->toBeNull();

    return $response->body;
}

/**
 * The HTML of the site paragraph and of the warning, or null for a warning
 * that is not there. Both come just before the approve form.
 *
 * @return array{site: string, warning: string|null}
 */
function consentSiteParts(string $page): array
{
    $pattern = '~<p id="redirect-site">(.*?)</p>\s*(?:<p id="local-redirect-warning">(.*?)</p>\s*)?<form\b[^>]*\bdata-decision="approve"~s';

    if (preg_match($pattern, $page, $match) !== 1) {
        throw new RuntimeException('The consent page has no redirect site just before the approve form.');
    }

    return ['site' => $match[1], 'warning' => ($match[2] ?? '') === '' ? null : $match[2]];
}

function expectConsentSite(string $page, string $hostHtml, bool $local): void
{
    $parts = consentSiteParts($page);

    expect($parts['site'])->toBe('After you approve, BookStack sends you to this site: <strong>' . $hostHtml . '</strong>');

    if (!$local) {
        expect($parts['warning'])->toBeNull();

        return;
    }

    expect($parts['warning'])->toBe('Warning: this site is an application on this computer. Approve only if you started this connection from an application on this computer a short time ago.');
}

it('shows the host of the redirect URI of a preregistered client near the approve button, with a warning only for a host on this computer', function (string $uri, string $hostHtml, bool $local): void {
    $registered = ['https://app.example.test/callback', 'http://127.0.0.1/callback', 'http://[::1]/callback', 'http://localhost/callback', 'https://localhost/callback'];

    withConsentSiteClient($registered, function () use ($uri, $hostHtml, $local): void {
        expectConsentSite(consentSitePage(new Client(consentSiteClientId(), $uri)), $hostHtml, $local);
    });
})->with([
    'an HTTPS site' => ['https://app.example.test/callback', 'app.example.test', false],
    'IPv4 loopback with a port' => ['http://127.0.0.1:53305/callback', '127.0.0.1', true],
    'IPv6 loopback with a port' => ['http://[::1]:53305/callback', '[::1]', true],
    'localhost with a port' => ['http://localhost:53305/callback', 'localhost', true],
    'HTTPS on localhost' => ['https://localhost/callback', 'localhost', true],
]);

it('shows the host of the redirect URI of a CIMD client, with a warning only for a host on this computer', function (string $uri, string $hostHtml, bool $local): void {
    expectConsentSite(consentSitePage(Fixtures::get()->cimdClient()->withRedirectUri($uri)), $hostHtml, $local);
})->with([
    'an HTTPS site' => ['https://client.example.test/callback', 'client.example.test', false],
    'IPv4 loopback with a port' => ['http://127.0.0.1:53305/callback', '127.0.0.1', true],
]);

it('shows the host of the only registered redirect URI when the request has no redirect URI', function (string $client, string $hostHtml, bool $local): void {
    $fixture = $client === 'web' ? Fixtures::get()->webClient() : Fixtures::get()->preregisteredClient();

    expectConsentSite(consentSitePage($fixture, ['redirect_uri' => null]), $hostHtml, $local);
})->with([
    'an HTTPS site' => ['web', 'client.example.test', false],
    'localhost' => ['native', 'localhost', true],
]);

it('shows the host as the redirect URI gives it, escaped as text, without a conversion of an IDN', function (string $uri, string $hostHtml): void {
    withConsentSiteClient([$uri], function () use ($uri, $hostHtml): void {
        expectConsentSite(consentSitePage(new Client(consentSiteClientId(), $uri)), $hostHtml, false);
    });
})->with([
    'a Unicode IDN' => ['https://bücher.example.test/callback', 'bücher.example.test'],
    'an IDN in its ASCII form' => ['https://xn--bcher-kva.example.test/callback', 'xn--bcher-kva.example.test'],
    'HTML characters' => ['https://a<b>&c.example.test/callback', 'a&lt;b&gt;&amp;c.example.test'],
]);

/**
 * Opens the consent page of a request without a redirect URI, for the client
 * with the single redirect URI https://app.example.test/callback. Then
 * registers the given redirect URIs and takes the decision.
 *
 * @param Closure(list<string>): void $register
 * @param list<string> $redirectUris
 */
function consentSiteDecisionAfterChange(Closure $register, string $decision, array $redirectUris): HttpResponse
{
    $browser = Browser::signedIn('writer');
    $client = new Client(consentSiteClientId(), 'https://app.example.test/callback');
    $page = $browser->get(OAuth::authorizationUrl(['redirect_uri' => null, 'code_challenge' => OAuth::pkce()['challenge']], $client));
    $form = Html::decisionForm($page->body, $decision)
        ?? throw new RuntimeException(sprintf('No "%s" form on the consent page (HTTP %d).', $decision, $page->status));
    expectConsentSite($page->body, 'app.example.test', false);

    $register($redirectUris);

    return $browser->submit($form);
}

it('refuses the decision, without a code or a redirect, when the only redirect URI of the client changes after the consent page', function (string $decision, string $changed): void {
    withConsentSiteClient(['https://app.example.test/callback'], function (Closure $register) use ($decision, $changed): void {
        $codes = Database::dump('full_mcp_auth_codes');
        $response = consentSiteDecisionAfterChange($register, $decision, [$changed]);

        expect($response->status)->toBe(400)
            ->and($response->header('Location'))->toBeNull()
            ->and($response->json())->toBe([
                'error' => 'invalid_request',
                'error_description' => 'The redirect address of the client changed after the consent page. Start the connection again from the client.',
            ])
            ->and(Database::dump('full_mcp_auth_codes'))->toBe($codes);
    });
})->with(['approve', 'deny'])->with([
    'another site' => ['https://other.example.test/callback'],
    'another path on the same site' => ['https://app.example.test/other-callback'],
]);

it('sends the decision to the only redirect URI of the client when it does not change after the consent page', function (): void {
    withConsentSiteClient(['https://app.example.test/callback'], function (Closure $register): void {
        $approval = consentSiteDecisionAfterChange($register, 'approve', ['https://app.example.test/callback']);
        $denial = consentSiteDecisionAfterChange($register, 'deny', ['https://app.example.test/callback']);

        expect($approval->status)->toBe(302)
            ->and(strtok((string) $approval->header('Location'), '?'))->toBe('https://app.example.test/callback')
            ->and(OAuth::callback($approval))->not->toBe('')
            ->and($denial->status)->toBe(302)
            ->and(strtok((string) $denial->header('Location'), '?'))->toBe('https://app.example.test/callback')
            ->and($denial->locationQuery()['error'] ?? null)->toBe('access_denied');
    });
});
