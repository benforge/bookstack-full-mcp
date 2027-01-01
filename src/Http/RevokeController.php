<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use BookStackFullMcp\OAuth\GrantStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Token revocation (RFC 7009) for public clients. The token must belong to
 * the client that asks. The answer is 200 in every other case, as RFC 7009
 * requires, so the endpoint does not tell which tokens exist.
 */
final class RevokeController
{
    public function __invoke(Request $request, GrantStore $store): JsonResponse
    {
        $token = $request->input('token');
        $clientId = $request->input('client_id');

        if (! is_string($token) || $token === '' || ! is_string($clientId) || $clientId === '') {
            return response()->json(['error' => 'invalid_request'], 400);
        }

        $store->revoke($token, $clientId, $request->input('token_type_hint') === 'refresh_token');

        return response()->json([]);
    }
}
