<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use BookStackFullMcp\Module\DataFolder;
use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\ResourceContext;
use DateInterval;
use League\OAuth2\Server\AuthorizationServer;

/**
 * Builds the League authorization server of the module: the code grant with
 * PKCE and the refresh grant, with opaque tokens.
 */
final class ServerFactory
{
    public const string CODE_TTL = 'PT10M';

    public const string ACCESS_TOKEN_TTL = 'PT1H';

    public const string REFRESH_TOKEN_TTL = 'P30D';

    public static function make(DataFolder $data, ClientRepository $clients, GrantStore $store, ResourceContext $context): AuthorizationServer
    {
        $server = new AuthorizationServer(
            $clients,
            new AccessTokenRepository($store, $context),
            new ScopeRepository(),
            new UnusedSigningKey(),
            $data->encryptionKey(),
            new OpaqueTokenResponse(),
        );

        $refreshTokens = new RefreshTokenRepository($store, $context);
        $code = new AuthCodeGrant(new AuthCodeRepository($store, $context), $refreshTokens, new DateInterval(self::CODE_TTL));
        $code->setRefreshTokenTTL(new DateInterval(self::REFRESH_TOKEN_TTL));
        $server->enableGrantType($code, new DateInterval(self::ACCESS_TOKEN_TTL));

        $refresh = new RefreshTokenGrant($refreshTokens, $store, $context);
        $refresh->setRefreshTokenTTL(new DateInterval(self::REFRESH_TOKEN_TTL));
        $server->enableGrantType($refresh, new DateInterval(self::ACCESS_TOKEN_TTL));

        return $server;
    }
}
