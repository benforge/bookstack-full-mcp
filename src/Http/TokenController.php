<?php

declare(strict_types=1);

namespace BookStackFullMcp\Http;

use BookStackFullMcp\OAuth\ReplayedRefreshToken;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Throwable;

/**
 * The token endpoint. Each request runs in one transaction: a failed check
 * leaves no new token, and a used code or refresh token stays used. The
 * revocation of an authorization after a replayed refresh token is the one
 * change that a refused request commits.
 */
final class TokenController
{
    public function __invoke(Request $request, AuthorizationServer $server): Response
    {
        DB::beginTransaction();

        try {
            $response = $server->respondToAccessTokenRequest(Psr::request($request), Psr::newResponse());
            DB::commit();
        } catch (ReplayedRefreshToken $exception) {
            DB::commit();

            return Psr::error($exception);
        } catch (OAuthServerException $exception) {
            DB::rollBack();

            return Psr::error($exception);
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        return Psr::response($response);
    }
}
