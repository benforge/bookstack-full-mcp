<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * The client presented a used or revoked refresh token. The answer is
 * invalid_grant, as for any refused refresh token, but the token endpoint
 * commits the revocation of the authorization before it answers.
 */
final class ReplayedRefreshToken extends OAuthServerException
{
}
