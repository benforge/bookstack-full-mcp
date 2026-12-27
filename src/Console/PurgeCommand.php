<?php

declare(strict_types=1);

namespace BookStackFullMcp\Console;

use BookStackFullMcp\OAuth\ExpiredGrants;
use Illuminate\Console\Command;

/**
 * Deletes the expired codes and tokens, and the authorizations that have no
 * refresh token left. The administrator runs it on a schedule.
 */
final class PurgeCommand extends Command
{
    protected $signature = 'bookstack-full-mcp:purge';

    protected $description = 'Delete the expired OAuth codes and tokens of BookStack Full MCP, and the authorizations without a refresh token.';

    public function handle(): int
    {
        foreach (ExpiredGrants::purge() as $table => $count) {
            $this->line(sprintf('deleted %d row(s) from table %s', $count, $table));
        }

        return self::SUCCESS;
    }
}
