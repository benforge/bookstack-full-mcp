<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use RuntimeException;

/**
 * Drives the authorization code flow with PKCE as an MCP client would.
 */
final class OAuth
{
    public const string READ = 'mcp:read';

    public const string WRITE = 'mcp:read mcp:write';

    /**
     * @var array<array-key, mixed>|null
     */
    private static ?array $metadata = null;

    /**
     * @var array<string, TokenSet>
     */
    private static array $tokens = [];

    /**
     * @return array<array-key, mixed>
     */
    public static function metadata(): array
    {
        if (self::$metadata !== null) {
            return self::$metadata;
        }

        $response = Http::send('GET', Fixtures::get()->baseUrl() . '/.well-known/oauth-authorization-server', ['Accept' => 'application/json']);

        if ($response->status !== 200) {
            throw new RuntimeException(sprintf('Authorization server metadata returned HTTP %d.', $response->status));
        }

        return self::$metadata = $response->json();
    }

    public static function endpoint(string $name): string
    {
        return Json::string(self::metadata(), $name);
    }

    /**
     * @return array{verifier: string, challenge: string}
     */
    public static function pkce(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return ['verifier' => $verifier, 'challenge' => $challenge];
    }

    /**
     * @param array<string, string|null> $overrides a null value removes the parameter
     */
    public static function authorizationUrl(array $overrides = [], ?Client $client = null): string
    {
        $client ??= Fixtures::get()->cimdClient();
        $parameters = array_filter($overrides + [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirectUri,
            'scope' => self::READ,
            'state' => bin2hex(random_bytes(8)),
            'code_challenge_method' => 'S256',
            'resource' => Fixtures::get()->resource(),
        ], static fn (?string $value): bool => $value !== null);

        return self::endpoint('authorization_endpoint') . '?' . http_build_query($parameters);
    }

    /**
     * Opens the authorization URL as the signed-in user and takes the given decision.
     */
    public static function authorize(string $user, string $url, string $decision = 'approve'): Authorization
    {
        $browser = Browser::signedIn($user);
        $page = $browser->get($url);

        if ($page->status !== 200) {
            return new Authorization($page, null);
        }

        $form = Html::decisionForm($page->body, $decision)
            ?? throw new RuntimeException(sprintf('No "%s" form on the consent page (HTTP %d).', $decision, $page->status));

        return new Authorization($browser->submit($form), $page->body);
    }

    /**
     * Reads the authorization response at the redirect URI, as the client does.
     * The metadata announces RFC 9207, so the response must name the issuer
     * that the client discovered.
     */
    public static function callback(HttpResponse $response): string
    {
        $query = $response->locationQuery();

        if (($query['iss'] ?? null) !== self::endpoint('issuer')) {
            throw new RuntimeException('The authorization response does not come from the expected issuer.');
        }

        return $query['code']
            ?? throw new RuntimeException(sprintf('No code in the authorization response (HTTP %d).', $response->status));
    }

    /**
     * Gets an authorization code with the consent of the user.
     *
     * @return array{code: string, verifier: string, consent: ?string}
     */
    public static function code(string $user, string $scope, ?Client $client = null): array
    {
        $pkce = self::pkce();
        $authorization = self::authorize($user, self::authorizationUrl([
            'scope' => $scope,
            'code_challenge' => $pkce['challenge'],
        ], $client));

        return [
            'code' => self::callback($authorization->response),
            'verifier' => $pkce['verifier'],
            'consent' => $authorization->consentPage,
        ];
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    public static function exchangeFields(string $code, string $verifier, array $overrides = [], ?Client $client = null): array
    {
        $client ??= Fixtures::get()->cimdClient();

        return $overrides + [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $client->redirectUri,
            'client_id' => $client->id,
            'code_verifier' => $verifier,
            'resource' => Fixtures::get()->resource(),
        ];
    }

    /**
     * @param array<string, string> $overrides
     */
    public static function exchange(string $code, string $verifier, array $overrides = [], ?Client $client = null): HttpResponse
    {
        return Http::send('POST', self::endpoint('token_endpoint'), ['Accept' => 'application/json'], self::exchangeFields($code, $verifier, $overrides, $client));
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    public static function refreshFields(string $refreshToken, array $overrides = []): array
    {
        return $overrides + [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => Fixtures::get()->cimdClient()->id,
            'resource' => Fixtures::get()->resource(),
        ];
    }

    /**
     * @param array<string, string> $overrides
     */
    public static function refresh(string $refreshToken, array $overrides = []): HttpResponse
    {
        return Http::send('POST', self::endpoint('token_endpoint'), ['Accept' => 'application/json'], self::refreshFields($refreshToken, $overrides));
    }

    public static function revoke(string $token, string $hint, ?string $clientId = null): HttpResponse
    {
        return Http::send('POST', self::endpoint('revocation_endpoint'), ['Accept' => 'application/json'], [
            'token' => $token,
            'token_type_hint' => $hint,
            'client_id' => $clientId ?? Fixtures::get()->cimdClient()->id,
        ]);
    }

    /**
     * Sends the same token request several times at once.
     *
     * @param array<string, string> $fields
     *
     * @return list<HttpResponse>
     */
    public static function race(array $fields, int $times): array
    {
        $request = ['POST', self::endpoint('token_endpoint'), ['Accept' => 'application/json'], $fields];

        return Http::parallel(array_fill(0, $times, $request));
    }

    /**
     * Runs the whole flow and returns a fresh token set.
     */
    public static function issue(string $user, string $scope, ?Client $client = null): TokenSet
    {
        $code = self::code($user, $scope, $client);
        $response = self::exchange($code['code'], $code['verifier'], [], $client);

        if ($response->status !== 200) {
            throw new RuntimeException(sprintf('Token exchange returned HTTP %d: %s', $response->status, substr($response->body, 0, 300)));
        }

        return TokenSet::from($response->json());
    }

    /**
     * Returns a cached token set for the user and scope.
     */
    public static function token(string $user, string $scope): TokenSet
    {
        return self::$tokens[$user . ' ' . $scope] ??= self::issue($user, $scope);
    }
}
