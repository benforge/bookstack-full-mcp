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
     * @param list<string> $scopes
     */
    public function storeRefreshToken(string $token, string $accessToken, int $userId, string $clientId, array $scopes, string $resource, DateTimeImmutable $expiresAt): void
    {
        DB::table(Schema::REFRESH_TOKENS)->insert([
            'fingerprint' => Fingerprint::of($token),
            'access_token_fingerprint' => Fingerprint::of($accessToken),
        ] + self::grantRow($userId, $clientId, $scopes, $resource, $expiresAt));
    }

    /**
     * Uses a refresh token once, for the rotation. The access token issued
     * with it is revoked too.
     *
     * @throws OAuthServerException
     */
    public function consumeRefreshToken(string $token, string $clientId): StoredGrant
    {
        $fingerprint = Fingerprint::of($token);
        $row = DB::table(Schema::REFRESH_TOKENS)->where('fingerprint', $fingerprint)->lockForUpdate()->first();
        $grant = self::usable($row);

        if (!$grant instanceof StoredGrant || !$row instanceof stdClass) {
            throw OAuthServerException::invalidRefreshToken('The refresh token is unknown, used, revoked or expired.');
        }

        if ($grant->clientId !== $clientId) {
            throw OAuthServerException::invalidRefreshToken('The refresh token belongs to another client.');
        }

        DB::table(Schema::REFRESH_TOKENS)->where('fingerprint', $fingerprint)->update(['revoked' => true]);
        DB::table(Schema::ACCESS_TOKENS)->where('fingerprint', self::text($row, 'access_token_fingerprint'))->update(['revoked' => true]);

        return $grant;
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
     * it. With a client, a token of another client stays valid.
     */
    public function revoke(string $token, ?string $clientId, bool $refreshFirst): void
    {
        $fingerprint = Fingerprint::of($token);
        $kinds = $refreshFirst ? [Schema::REFRESH_TOKENS, Schema::ACCESS_TOKENS] : [Schema::ACCESS_TOKENS, Schema::REFRESH_TOKENS];

        foreach ($kinds as $table) {
            $query = DB::table($table)->where('fingerprint', $fingerprint);
            $row = ($clientId === null ? $query : $query->where('client_id', $clientId))->first();

            if (!$row instanceof stdClass) {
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

    private static function usable(mixed $row): ?StoredGrant
    {
        if (!$row instanceof stdClass || !in_array($row->revoked, [0, '0', false], true)) {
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
