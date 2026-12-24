<?php

declare(strict_types=1);

/*
 * Creates a native BookStack API token for a test account of a
 * disposable instance. The token is written to a private file and is never
 * printed.
 *
 * Usage: php seed-token.php <bookstack-dir> <output-file> [email]
 */

[, $instance, $output] = $argv;

require $instance . '/vendor/autoload.php';

$app = require $instance . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$user = BookStack\Users\Models\User::query()->where('email', '=', $argv[3] ?? 'admin@admin.com')->firstOrFail();
$secret = Illuminate\Support\Str::random(32);

$token = new BookStack\Api\ApiToken();
$token->forceFill([
    'name' => 'BookStack Full MCP HTTP checks',
    'token_id' => Illuminate\Support\Str::random(32),
    'secret' => Illuminate\Support\Facades\Hash::make($secret),
    'user_id' => $user->id,
    'expires_at' => now()->addDays(2),
])->save();

$umask = umask(0077);
file_put_contents($output, json_encode(['token' => 'Token ' . $token->token_id . ':' . $secret], JSON_THROW_ON_ERROR));
umask($umask);

echo "Native API token written to a private file.\n";
