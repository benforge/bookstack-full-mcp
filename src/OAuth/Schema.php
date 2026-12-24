<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema as Tables;

/**
 * The OAuth tables of the module. Only the install command creates them.
 * Tokens are stored by their fingerprint. Codes are stored by the random
 * identifier inside the encrypted code.
 */
final class Schema
{
    public const string AUTH_CODES = 'full_mcp_auth_codes';

    public const string ACCESS_TOKENS = 'full_mcp_access_tokens';

    public const string REFRESH_TOKENS = 'full_mcp_refresh_tokens';

    /**
     * Creates the missing tables and keeps the existing ones.
     *
     * @return array<string, bool> table name => true when it was created
     */
    public static function install(): array
    {
        $tables = [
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
                self::grantColumns($table);
            },
        ];

        $created = [];

        foreach ($tables as $name => $definition) {
            $created[$name] = !Tables::hasTable($name);

            if ($created[$name]) {
                Tables::create($name, $definition);
            }
        }

        return $created;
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
