<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use BookStackFullMcp\Module\Endpoints;
use BookStackFullMcp\OAuth\Scopes;
use Illuminate\Http\JsonResponse;

/**
 * Publishes the protected resource metadata (RFC 9728) and the authorization
 * server metadata (RFC 8414). Clients register with CIMD or are preregistered.
 * There is no dynamic client registration.
 */
final class MetadataController
{
    public function protectedResource(): JsonResponse
    {
        return response()->json([
            'resource' => Endpoints::resource(),
            'authorization_servers' => [Endpoints::issuer()],
            'scopes_supported' => array_keys(Scopes::descriptions()),
            'bearer_methods_supported' => ['header'],
        ]);
    }

    public function authorizationServer(): JsonResponse
    {
        return response()->json([
            'issuer' => Endpoints::issuer(),
            'authorization_endpoint' => Endpoints::authorization(),
            'token_endpoint' => Endpoints::token(),
            'revocation_endpoint' => Endpoints::revocation(),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => array_keys(Scopes::descriptions()),
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }
}
