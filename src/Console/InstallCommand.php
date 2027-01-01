<?php

declare(strict_types=1);

namespace BookStackFullMcp\Console;

use BookStackFullMcp\Module\DataFolder;
use BookStackFullMcp\Module\Endpoints;
use BookStackFullMcp\Module\InvalidSettings;
use BookStackFullMcp\Module\Settings;
use BookStackFullMcp\OAuth\Schema;
use Defuse\Crypto\Key;
use Illuminate\Console\Command;

/**
 * The explicit and idempotent install step of the module. It first refuses an
 * APP_URL in plain HTTP outside loopback, before it creates anything. It
 * creates what is missing and keeps what exists: the data folder, the
 * settings, the encryption key and the tables. It also brings the tables of an earlier
 * version up to date, and revokes the refresh tokens of an earlier version.
 * Run it after each install or upgrade.
 */
final class InstallCommand extends Command
{
    protected $signature = 'bookstack-full-mcp:install';

    protected $description = 'Create the data folder, settings, encryption key and tables of BookStack Full MCP when they are missing.';

    public function handle(DataFolder $data): int
    {
        if (! Endpoints::isSecureIssuer(config('app.url'))) {
            $this->error('APP_URL must use HTTPS. An OAuth issuer in plain HTTP sends the codes and the tokens in clear text. Only localhost, 127.0.0.1 and [::1] can use plain HTTP. Correct APP_URL in the BookStack .env file, then run this command again.');

            return self::FAILURE;
        }

        $this->report('data folder', $data->createFolder());
        $this->report('settings', $data->createOnce(
            DataFolder::SETTINGS,
            json_encode(Settings::defaults()->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        ));

        try {
            $data->settings();
        } catch (InvalidSettings $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->report('encryption key', $data->createOnce(DataFolder::ENCRYPTION_KEY, Key::createNewRandomKey()->saveToAsciiSafeString()));

        $this->installTables();

        return self::SUCCESS;
    }

    private function installTables(): void
    {
        foreach (Schema::install() as $item => $created) {
            $this->report($item, $created);
        }

        $revoked = Schema::revokeRefreshTokensWithoutAuthorization();

        if ($revoked > 0) {
            $this->line(sprintf('revoked %d refresh tokens of an earlier version and their access tokens; their clients must ask for consent again', $revoked));
        }
    }

    private function report(string $item, bool $created): void
    {
        $this->line(($created ? 'created ' : 'kept ') . $item);
    }
}
