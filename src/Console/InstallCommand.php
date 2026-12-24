<?php

declare(strict_types=1);

namespace BookStackFullMcp\Console;

use BookStackFullMcp\Module\DataFolder;
use BookStackFullMcp\Module\InvalidSettings;
use BookStackFullMcp\Module\Settings;
use BookStackFullMcp\OAuth\Schema;
use Defuse\Crypto\Key;
use Illuminate\Console\Command;

/**
 * The explicit and idempotent install step of the module. It creates what is
 * missing and keeps what exists: the data folder, the settings, the
 * encryption key and the tables. Run it after each install or upgrade.
 */
final class InstallCommand extends Command
{
    protected $signature = 'bookstack-full-mcp:install';

    protected $description = 'Create the data folder, settings, encryption key and tables of BookStack Full MCP when they are missing.';

    public function handle(DataFolder $data): int
    {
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

        foreach (Schema::install() as $table => $created) {
            $this->report('table ' . $table, $created);
        }

        return self::SUCCESS;
    }

    private function report(string $item, bool $created): void
    {
        $this->line(($created ? 'created ' : 'kept ') . $item);
    }
}
