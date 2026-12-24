<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use League\OAuth2\Server\CryptKeyInterface;
use LogicException;

/**
 * League asks for a private key to sign JWT access tokens. The module issues
 * opaque tokens, so no key is ever read. A read is a programming error.
 */
final class UnusedSigningKey implements CryptKeyInterface
{
    public function getKeyPath(): string
    {
        throw new LogicException('The module issues opaque tokens and has no signing key.');
    }

    public function getPassPhrase(): ?string
    {
        return null;
    }

    public function getKeyContents(): string
    {
        throw new LogicException('The module issues opaque tokens and has no signing key.');
    }
}
