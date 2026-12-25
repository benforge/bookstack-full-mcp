<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as Tables;

/**
 * The OAuth tables of the module. Only the install command creates them.
 * Tokens are stored by their fingerprint. Codes are stored by the random
 * identifier inside the encrypted code. An authorization is one consent:
 * each refresh token belongs to the authorization that its chain of
 * rotations started from. A refresh token of an earlier version has no
 * authorization, and the install step revokes it.
 */
final class Schema
{
    public const string AUTH_CODES = 'full_mcp_auth_codes';

    public const string ACCESS_TOKENS = 'full_mcp_access_tokens';

    public const string REFRESH_TOKENS = 'full_mcp_refresh_tokens';

    public const string AUTHORIZATIONS = 'full_mcp_authorizations';

    private const string AUTHORIZATION_COLUMN = 'authorization_id';

    /**
     * Creates the missing tables and keeps the existing ones. Adds the
     * authorization column to a refresh token table of an earlier version.
     *
     * @return array<string, bool> item ("table <name>" or "column <table>.<name>") => true when it was created
     */
    public static function install(): array
    {
        $created = [];

        foreach (self::definitions() as $name => $definition) {
            $created['table ' . $name] = !Tables::hasTable($name);

            if ($created['table ' . $name]) {
                Tables::create($name, $definition);
            }
        }

        if (!Tables::hasColumn(self::REFRESH_TOKENS, self::AUTHORIZATION_COLUMN)) {
            Tables::table(self::REFRESH_TOKENS, self::authorizationColumn(...));
            $created['column ' . self::REFRESH_TOKENS . '.' . self::AUTHORIZATION_COLUMN] = true;
        }

        return $created;
    }

    /**
     * Revokes the refresh tokens of an earlier version and the access tokens
     * issued with them.
     *
     * An earlier version did not record the authorization of a refresh
     * token. The account and the client do not tell the consents apart, so
     * these tokens get no authorization. Their clients must ask for consent
     * once. The tokens that have an authorization stay as they are. A second
     * run finds nothing to revoke.
     *
     * @return int the number of refresh tokens revoked
     */
    public static function revokeRefreshTokensWithoutAuthorization(): int
    {
        $revoked = 0;

        DB::transaction(static function () use (&$revoked): void {
            $earlier = DB::table(self::REFRESH_TOKENS)->whereNull(self::AUTHORIZATION_COLUMN)->where('revoked', false);

            DB::table(self::ACCESS_TOKENS)
                ->whereIn('fingerprint', (clone $earlier)->select('access_token_fingerprint'))
                ->update(['revoked' => true]);
            $revoked = $earlier->update(['revoked' => true]);
        });

        return $revoked;
    }

    /** @return array<string, \Closure(Blueprint): void> */
    private static function definitions(): array
    {
        return [
            self::AUTHORIZATIONS => static function (Blueprint $table): void {
                $table->char('id', 32)->primary();
                $table->unsignedInteger('user_id')->index();
                $table->string('client_id', 2048);
                $table->boolean('revoked')->default(false);
                $table->timestamp('created_at')->useCurrent();
            },
            self::AUTH_CODES => static function (Blueprint $table): void {
                $table->string('id', 100)->primary();
                self::grantColumns($table);
            },
            self::ACCESS_TOKENS => static function (Blueprint $table): void {
                $table->char('fingerprint', 64)->primary();
                self::grantColumns($table);
            },
            self::REFRESH_TOKENS => static function (Blueprint $table): void {
                $table->char('fingerprint', 64)->primary();
                $table->char('access_token_fingerprint', 64)->index();
                self::authorizationColumn($table);
                self::grantColumns($table);
            },
        ];
    }

    private static function authorizationColumn(Blueprint $table): void
    {
        $table->char(self::AUTHORIZATION_COLUMN, 32)->nullable()->index();
    }

    private static function grantColumns(Blueprint $table): void
    {
        $table->unsignedInteger('user_id')->index();
        $table->string('client_id', 2048);
        $table->text('scopes');
        $table->string('resource', 2048);
        $table->boolean('revoked')->default(false);
        $table->dateTime('expires_at');
        $table->timestamp('created_at')->useCurrent();
    }
}
