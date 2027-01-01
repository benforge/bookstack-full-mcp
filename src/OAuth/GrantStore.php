<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use BookStack\Users\Models\User;
use BookStackFullMcp\BookStack\AccountAccess;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use League\OAuth2\Server\Exception\OAuthServerException;
use stdClass;

/**
 * Stores codes and tokens in the module tables.
 *
 * Access and refresh tokens are opaque random values. Only their SHA-256
 * fingerprint is stored. A code or a refresh token is used once: the token
 * endpoint runs in a transaction, and the row is locked when it is read, so
 * concurrent requests wait and then see the row as used.
 *
 * Each refresh token belongs to an authorization: the consent that its chain
 * of rotations started from. A replaced refresh token that comes back
 * revokes its authorization (RFC 9700, section 4.14.2). The client
 * identifiers are compared in PHP, never by the collation of the tables.
 */
final readonly class GrantStore
{
    public function __construct(private AccountAccess $accountAccess)
    {
    }

    /**
     * @param list<string> $scopes
     */
    public function storeCode(string $id, int $userId, string $clientId, array $scopes, string $resource, DateTimeImmutable $expiresAt): void
    {
        DB::table(Schema::AUTH_CODES)->insert(['id' => $id] + self::grantRow($userId, $clientId, $scopes, $resource, $expiresAt));
    }

    /**
     * Locks the code row until the end of the transaction.
     *
     * @return StoredGrant|null null when the code is unknown, used or expired
     */
    public function lockUsableCode(string $id): ?StoredGrant
    {
        $row = DB::table(Schema::AUTH_CODES)->where('id', $id)->lockForUpdate()->first();

        return GrantRow::usable($row);
    }

    public function markCodeUsed(string $id): void
    {
        DB::table(Schema::AUTH_CODES)->where('id', $id)->update(['revoked' => true]);
    }

    /**
     * @param list<string> $scopes
     */
    public function storeAccessToken(string $token, int $userId, string $clientId, array $scopes, string $resource, DateTimeImmutable $expiresAt): void
    {
        DB::table(Schema::ACCESS_TOKENS)->insert(['fingerprint' => Fingerprint::of($token)] + self::grantRow($userId, $clientId, $scopes, $resource, $expiresAt));
    }

    /**
     * @return StoredGrant|null null when the token is unknown, revoked or expired
     */
    public function usableAccessToken(string $token): ?StoredGrant
    {
        return GrantRow::usable(DB::table(Schema::ACCESS_TOKENS)->where('fingerprint', Fingerprint::of($token))->first());
    }

    /**
     * Records a new consent.
     *
     * @return string the identifier of the authorization
     */
    public static function newAuthorization(int $userId, string $clientId): string
    {
        $id = bin2hex(random_bytes(16));
        DB::table(Schema::AUTHORIZATIONS)->insert(['id' => $id, 'user_id' => $userId, 'client_id' => $clientId]);

        return $id;
    }

    /**
     * @param list<string> $scopes
     */
    public function storeRefreshToken(string $token, string $accessToken, string $authorizationId, int $userId, string $clientId, array $scopes, string $resource, DateTimeImmutable $expiresAt): void
    {
        DB::table(Schema::REFRESH_TOKENS)->insert([
            'fingerprint' => Fingerprint::of($token),
            'access_token_fingerprint' => Fingerprint::of($accessToken),
            'authorization_id' => $authorizationId,
        ] + self::grantRow($userId, $clientId, $scopes, $resource, $expiresAt));
    }

    /**
     * Uses a refresh token once, for the rotation. The access token issued
     * with it is revoked too.
     *
     * The request first locks the authorization of the token, then the token.
     * The requests on the tokens of one authorization thus run one after the
     * other, in the same lock order. When the client of the token presents a
     * used or revoked refresh token, its authorization is revoked with all its
     * tokens, and the client must ask for consent again. The caller must
     * commit this revocation (see ReplayedRefreshToken).
     *
     * @throws OAuthServerException
     */
    public function consumeRefreshToken(string $token, string $clientId): StoredGrant
    {
        $fingerprint = Fingerprint::of($token);
        // The authorization of a refresh token is set once, so this read needs no lock.
        $authorizationId = DB::table(Schema::REFRESH_TOKENS)->where('fingerprint', $fingerprint)->value('authorization_id');
        $authorization = is_string($authorizationId)
            ? AuthorizationRevocation::lock($authorizationId)
            : null;
        $row = self::lockRefreshToken($fingerprint, $clientId);

        // A refresh token of an earlier version has no authorization. The
        // install step revoked it, and it changes nothing.
        if (! is_string($authorizationId) || ! $authorization instanceof stdClass) {
            throw OAuthServerException::invalidRefreshToken('The refresh token has no authorization.');
        }

        $this->checkRefreshAccount($row);
        self::rejectReplay($row, $authorizationId);

        $grant = GrantRow::usable($row);

        if (! $grant instanceof StoredGrant || GrantRow::revoked($authorization)) {
            throw OAuthServerException::invalidRefreshToken('The refresh token is unknown, used, revoked or expired.');
        }

        DB::table(Schema::REFRESH_TOKENS)->where('fingerprint', $fingerprint)->update(['revoked' => true]);
        DB::table(Schema::ACCESS_TOKENS)->where('fingerprint', GrantRow::text($row, 'access_token_fingerprint'))->update(['revoked' => true]);

        return $grant->withAuthorization($authorizationId);
    }

    public function revoke(string $token, ?string $clientId, bool $refreshFirst): void
    {
        AuthorizationRevocation::forToken($token, $clientId, $refreshFirst);
    }

    private function checkRefreshAccount(stdClass $row): void
    {
        $userId = GrantRow::userId($row);
        if (! $this->accountAccess->allows(User::query()->find($userId))) {
            throw OAuthServerException::invalidRefreshToken('The BookStack account has no API access.');
        }
    }

    private static function rejectReplay(stdClass $row, string $authorizationId): void
    {
        if (GrantRow::revoked($row)) {
            $count = AuthorizationRevocation::revokeLocked($authorizationId);
            if ($count > 0) {
                DB::afterCommit(static fn () => Log::warning('OAuth authorization revoked after refresh token replay.', [
                    'user_id' => GrantRow::userId($row),
                    'client_id' => ClientMetadataDocument::logIdentifier(GrantRow::text($row, 'client_id')),
                    'count' => $count,
                ]));
            }

            throw ReplayedRefreshToken::invalidRefreshToken('The refresh token is used or revoked. Its authorization is revoked.');
        }
    }

    private static function lockRefreshToken(string $fingerprint, string $clientId): stdClass
    {
        $row = DB::table(Schema::REFRESH_TOKENS)->where('fingerprint', $fingerprint)->lockForUpdate()->first();

        if (! $row instanceof stdClass) {
            throw OAuthServerException::invalidRefreshToken('The refresh token is unknown, used, revoked or expired.');
        }

        if (GrantRow::text($row, 'client_id') !== $clientId) {
            throw OAuthServerException::invalidRefreshToken('The refresh token belongs to another client.');
        }

        return $row;
    }

    /**
     * @param list<string> $scopes
     *
     * @return array<string, mixed>
     */
    private static function grantRow(int $userId, string $clientId, array $scopes, string $resource, DateTimeImmutable $expiresAt): array
    {
        return [
            'user_id' => $userId,
            'client_id' => $clientId,
            'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR),
            'resource' => $resource,
            'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
        ];
    }
}
