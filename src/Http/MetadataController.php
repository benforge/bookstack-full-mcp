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
        $metadata = [];
        $metadata['resource'] = Endpoints::resource();
        $metadata['authorization_servers'] = [Endpoints::issuer()];
        $metadata['scopes_supported'] = array_keys(Scopes::descriptions());
        $metadata['bearer_methods_supported'] = ['header'];

        return response()->json($metadata);
    }

    public function authorizationServer(): JsonResponse
    {
        $metadata = [];
        $metadata['issuer'] = Endpoints::issuer();
        $metadata['authorization_endpoint'] = Endpoints::authorization();
        $metadata['token_endpoint'] = Endpoints::token();
        $metadata['revocation_endpoint'] = Endpoints::revocation();
        $metadata['response_types_supported'] = ['code'];
        $metadata['grant_types_supported'] = ['authorization_code', 'refresh_token'];
        $metadata['code_challenge_methods_supported'] = ['S256'];
        $metadata['token_endpoint_auth_methods_supported'] = ['none'];
        $metadata['revocation_endpoint_auth_methods_supported'] = ['none'];
        $metadata['scopes_supported'] = array_keys(Scopes::descriptions());
        $metadata['client_id_metadata_document_supported'] = true;
        $metadata['authorization_response_iss_parameter_supported'] = true;

        return response()->json($metadata);
    }
}
