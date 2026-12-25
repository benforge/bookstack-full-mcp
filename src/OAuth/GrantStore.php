<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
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
final class GrantStore
{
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

        return self::usable($row);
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
        return self::usable(DB::table(Schema::ACCESS_TOKENS)->where('fingerprint', Fingerprint::of($token))->first());
    }

    /**
     * Records a new consent.
     *
     * @return string the identifier of the authorization
     */
    public function newAuthorization(int $userId, string $clientId): string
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
            ? DB::table(Schema::AUTHORIZATIONS)->where('id', $authorizationId)->lockForUpdate()->first()
            : null;
        $row = self::lockRefreshToken($fingerprint, $clientId);

        // A refresh token of an earlier version has no authorization. The
        // install step revoked it, and it changes nothing.
        if (!is_string($authorizationId) || !$authorization instanceof stdClass) {
            throw OAuthServerException::invalidRefreshToken('The refresh token has no authorization.');
        }

        $this->rejectReplay($row, $authorizationId);

        $grant = self::usable($row);

        if (!$grant instanceof StoredGrant || self::revoked($authorization)) {
            throw OAuthServerException::invalidRefreshToken('The refresh token is unknown, used, revoked or expired.');
        }

        DB::table(Schema::REFRESH_TOKENS)->where('fingerprint', $fingerprint)->update(['revoked' => true]);
        DB::table(Schema::ACCESS_TOKENS)->where('fingerprint', self::text($row, 'access_token_fingerprint'))->update(['revoked' => true]);

        return $grant->withAuthorization($authorizationId);
    }

    private function rejectReplay(stdClass $row, string $authorizationId): void
    {
        if (self::revoked($row)) {
            $this->revokeAuthorization($authorizationId);

            throw ReplayedRefreshToken::invalidRefreshToken('The refresh token is used or revoked. Its authorization is revoked.');
        }
    }

    private static function lockRefreshToken(string $fingerprint, string $clientId): stdClass
    {
        $row = DB::table(Schema::REFRESH_TOKENS)->where('fingerprint', $fingerprint)->lockForUpdate()->first();

        if (!$row instanceof stdClass) {
            throw OAuthServerException::invalidRefreshToken('The refresh token is unknown, used, revoked or expired.');
        }

        if (self::text($row, 'client_id') !== $clientId) {
            throw OAuthServerException::invalidRefreshToken('The refresh token belongs to another client.');
        }

        return $row;
    }

    /**
     * @return StoredGrant|null null when the token is unknown, used, revoked or expired
     */
    public function usableRefreshToken(string $token): ?StoredGrant
    {
        return self::usable(DB::table(Schema::REFRESH_TOKENS)->where('fingerprint', Fingerprint::of($token))->first());
    }

    /**
     * Revokes a token (RFC 7009). A refresh token takes its access token with
     * it. With a client, a token of another client stays valid. The client
     * identifiers are compared in PHP, because the collation of the table can
     * compare two different identifiers as equal, for example by case.
     */
    public function revoke(string $token, ?string $clientId, bool $refreshFirst): void
    {
        $fingerprint = Fingerprint::of($token);
        $kinds = $refreshFirst ? [Schema::REFRESH_TOKENS, Schema::ACCESS_TOKENS] : [Schema::ACCESS_TOKENS, Schema::REFRESH_TOKENS];

        foreach ($kinds as $table) {
            $row = DB::table($table)->where('fingerprint', $fingerprint)->first();

            if (!$row instanceof stdClass || ($clientId !== null && self::text($row, 'client_id') !== $clientId)) {
                continue;
            }

            DB::table($table)->where('fingerprint', $fingerprint)->update(['revoked' => true]);

            if ($table === Schema::REFRESH_TOKENS) {
                DB::table(Schema::ACCESS_TOKENS)->where('fingerprint', self::text($row, 'access_token_fingerprint'))->update(['revoked' => true]);
            }

            return;
        }
    }

    /**
     * Revokes the authorization, its refresh tokens and the access tokens
     * issued with them. Other authorizations stay valid.
     */
    private function revokeAuthorization(string $id): void
    {
        DB::table(Schema::AUTHORIZATIONS)->where('id', $id)->update(['revoked' => true]);
        $accessTokens = DB::table(Schema::REFRESH_TOKENS)
            ->where('authorization_id', $id)
            ->where('revoked', false)
            ->lockForUpdate()
            ->pluck('access_token_fingerprint')
            ->all();
        DB::table(Schema::REFRESH_TOKENS)->where('authorization_id', $id)->update(['revoked' => true]);
        DB::table(Schema::ACCESS_TOKENS)->whereIn('fingerprint', $accessTokens)->update(['revoked' => true]);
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

    private static function revoked(stdClass $row): bool
    {
        return !in_array($row->revoked ?? null, [0, '0', false], true);
    }

    private static function usable(mixed $row): ?StoredGrant
    {
        if (!$row instanceof stdClass || self::revoked($row)) {
            return null;
        }

        $expiresAt = new DateTimeImmutable(self::text($row, 'expires_at'));

        if ($expiresAt <= new DateTimeImmutable()) {
            return null;
        }

        $scopes = json_decode(self::text($row, 'scopes'), true);
        $userId = $row->user_id;

        return new StoredGrant(
            is_int($userId) || is_string($userId) ? (int) $userId : 0,
            self::text($row, 'client_id'),
            is_array($scopes) ? array_values(array_filter($scopes, is_string(...))) : [],
            self::text($row, 'resource'),
        );
    }

    private static function text(stdClass $row, string $column): string
    {
        $value = $row->{$column} ?? null;

        return is_string($value) ? $value : '';
    }
}
