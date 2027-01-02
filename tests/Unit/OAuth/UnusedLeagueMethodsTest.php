<?php

declare(strict_types=1);

use BookStackFullMcp\Module\DataFolder;
use BookStackFullMcp\OAuth\ClientResolver;
use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\League\AccessTokenRepository;
use BookStackFullMcp\OAuth\League\ClientRepository;
use BookStackFullMcp\OAuth\League\RefreshTokenRepository;
use BookStackFullMcp\OAuth\League\UnusedSigningKey;
use BookStackFullMcp\OAuth\ResourceContext;

/*
 * The League interfaces ask for these methods, but the server of the module
 * never calls them: RefreshTokenGrant replaces the refresh steps of League,
 * the module has no resource server of League, each client is public and no
 * token is signed. A call is a programming error, so it fails instead of
 * giving an answer that no check has proved.
 */

function unusedGrantStore(): GrantStore
{
    // The grant store needs the account check of BookStack, which the unit
    // tests do not load. These methods do not call the store.
    return (new ReflectionClass(GrantStore::class))->newInstanceWithoutConstructor();
}

it('refuses each League call that the module replaces', function (Closure $call, string $message): void {
    expect($call)->toThrow(LogicException::class, $message);
})->with([
    'revoke an access token' => [
        static fn () => (new AccessTokenRepository(unusedGrantStore(), new ResourceContext()))->revokeAccessToken('token'),
        'The refresh grant of the module revokes the access token through the grant store.',
    ],
    'check an access token' => [
        static fn () => (new AccessTokenRepository(unusedGrantStore(), new ResourceContext()))->isAccessTokenRevoked('token'),
        'The module checks its access tokens through the grant store.',
    ],
    'revoke a refresh token' => [
        static fn () => (new RefreshTokenRepository(unusedGrantStore(), new ResourceContext()))->revokeRefreshToken('token'),
        'The refresh grant of the module consumes the refresh token through the grant store.',
    ],
    'check a refresh token' => [
        static fn () => (new RefreshTokenRepository(unusedGrantStore(), new ResourceContext()))->isRefreshTokenRevoked('token'),
        'The refresh grant of the module consumes the refresh token through the grant store.',
    ],
    'check a client secret' => [
        static fn () => (new ClientRepository(new ClientResolver(new DataFolder('/nonexistent'), new ResourceContext())))->validateClient('client', 'secret', 'authorization_code'),
        'The module has public clients only, so no client secret is checked.',
    ],
    'read the path of the signing key' => [
        static fn () => (new UnusedSigningKey())->getKeyPath(),
        'The module issues opaque tokens and has no signing key.',
    ],
    'read the signing key' => [
        static fn () => (new UnusedSigningKey())->getKeyContents(),
        'The module issues opaque tokens and has no signing key.',
    ],
]);

it('gives no pass phrase for the signing key that it does not have', function (): void {
    expect((new UnusedSigningKey())->getPassPhrase())->toBeNull();
});
