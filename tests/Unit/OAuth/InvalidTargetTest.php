<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\ResourceContext;
use League\OAuth2\Server\Exception\OAuthServerException;

it('gives an invalid target refusal the code of the League invalid request refusals', function (): void {
    expect(ResourceContext::invalidTarget('The resource is unknown for this request.')->getCode())
        ->toBe(OAuthServerException::invalidRequest('resource')->getCode());
});
