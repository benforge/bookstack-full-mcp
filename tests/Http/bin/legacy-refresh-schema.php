<?php

declare(strict_types=1);

/*
 * Puts the OAuth tables of the test instance back in the state of an earlier
 * version of the module: no authorization table, and refresh tokens without
 * an authorization. The tokens stay as they are.
 *
 * Usage: php legacy-refresh-schema.php <instance>
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

[, $instance] = $argv;

require $instance . '/vendor/autoload.php';
$app = require $instance . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (Schema::hasColumn('full_mcp_refresh_tokens', 'authorization_id')) {
    Schema::table('full_mcp_refresh_tokens', static function (Blueprint $table): void {
        $table->dropIndex(['authorization_id']);
        $table->dropColumn('authorization_id');
    });
}

Schema::dropIfExists('full_mcp_authorizations');

echo 'Earlier OAuth schema restored.', PHP_EOL;
