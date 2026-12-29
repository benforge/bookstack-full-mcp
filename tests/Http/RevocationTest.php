<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

it('stops at an unknown account before it checks the client option', function (): void {
    $command = (new PendingProcess(new Factory()))->path(Fixtures::get()->instancePath());
    $result = $command->run(['php', 'artisan', 'bookstack-full-mcp:revoke', 'missing@example.test', '--client']);

    expect($result->exitCode())->toBe(1)
        ->and(trim($result->output()))->toBe('BookStack account not found.');
});

it('treats a client option after the option separator as the account email', function (): void {
    $fixtures = Fixtures::get();
    $email = 'revoke-' . bin2hex(random_bytes(6)) . '@example.test';
    $account = $fixtures->nativeApi('POST', 'users', [
        'name' => 'HTTP Revocation',
        'email' => $email,
        'password' => bin2hex(random_bytes(12)),
        'roles' => [$fixtures->roleId('reader')],
        'send_invite' => false,
    ]);
    expect($account->status)->toBe(200);
    $userId = Json::int($account->json(), 'id');

    try {
        $email = '--client=' . $email;
        $update = Database::pdo()->prepare('UPDATE `' . $fixtures->database()['prefix'] . 'users` SET email = ? WHERE id = ?');
        $update->execute([$email, $userId]);

        $command = (new PendingProcess(new Factory()))->path($fixtures->instancePath());
        $result = $command->run(['php', 'artisan', 'bookstack-full-mcp:revoke', '--', $email]);

        expect($result->exitCode())->toBe(0);
    } finally {
        $deleted = $fixtures->nativeApi('DELETE', 'users/' . $userId);
    }

    expect($deleted->status)->toBe(204);
});

it('uses the token type hint when both tables have the same fingerprint', function (string $hint): void {
    $client = Fixtures::get()->preregisteredClient();
    $tokens = OAuth::issue('writer', OAuth::READ, $client);
    $fingerprint = hash('sha256', $tokens->refreshToken);
    Database::insert('full_mcp_access_tokens', [
        'fingerprint' => $fingerprint,
        'user_id' => Fixtures::get()->userId('writer'),
        'client_id' => $client->id,
        'scopes' => json_encode([OAuth::READ], JSON_THROW_ON_ERROR),
        'resource' => Fixtures::get()->resource(),
        'expires_at' => '2099-01-01 00:00:00',
    ]);

    try {
        $response = OAuth::revoke($tokens->refreshToken, $hint, $client->id);

        expect($response->status)->toBe(200)
            ->and(Database::rows('full_mcp_access_tokens', ['fingerprint' => $fingerprint, 'revoked' => (int) ($hint === 'access_token')]))->toHaveCount(1)
            ->and(Database::rows('full_mcp_refresh_tokens', ['fingerprint' => $fingerprint, 'revoked' => (int) ($hint === 'refresh_token')]))->toHaveCount(1);
    } finally {
        $prefix = Fixtures::get()->database()['prefix'];
        Database::pdo()->prepare('DELETE FROM `' . $prefix . 'full_mcp_access_tokens` WHERE fingerprint = ?')->execute([$fingerprint]);
    }
})->with(['access_token', 'refresh_token']);
