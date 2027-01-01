<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\DisabledFamilies;
use BookStackFullMcp\Tests\Http\Support\DisposableAccount;
use BookStackFullMcp\Tests\Http\Support\EmailAddresses;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * BookStack has no REST route for the signed-in account, and its account
 * routes need the Manage users permission. The tool reads the account of the
 * MCP request in the application.
 */

it('reads exactly the ID and name of the signed-in account with read consent', function (string $account): void {
    $fixtures = Fixtures::get();
    $token = OAuth::issue($account, OAuth::READ)->accessToken;
    $rest = $fixtures->nativeApi('GET', 'users/' . $fixtures->userId($account));
    expect($rest->status)->toBe(200)
        ->and(EmailAddresses::in($rest->body))->toContain($fixtures->email($account));

    $response = Mcp::callTool($token, 'bookstack_my_account_read', []);
    $result = Mcp::result($response);

    expect(Json::get($result, 'isError'))->toBeFalse()
        ->and(Json::get($result, 'structuredContent'))->toBe([
            'id' => $fixtures->userId($account),
            'name' => Json::string($rest->json(), 'name'),
        ])
        ->and(EmailAddresses::in($response->body))->toBe([]);
})->with(['reader', 'writer']);

it('refuses an account without API access as it refuses the other tools', function (): void {
    DisposableAccount::with(['book-view-all'], function (DisposableAccount $account): void {
        $token = $account->token(OAuth::READ);
        $mine = Mcp::callTool($token, 'bookstack_my_account_read', []);
        $other = Mcp::callTool($token, 'bookstack_system_read', []);

        expect($mine->status)->toBe(403)
            ->and(Json::get($mine->json(), 'error_description'))->toBe('The BookStack account has no API access.')
            ->and($mine->json())->toBe($other->json())
            ->and($mine->json())->not->toHaveKey('result')
            ->and($mine->body)->not->toContain($account->name);
    });
});

it('lists and calls the tool only while its family is on', function (): void {
    $token = OAuth::issue('reader', OAuth::READ)->accessToken;
    $names = [];
    $call = null;

    DisabledFamilies::with(['my-account'], function () use ($token, &$names, &$call): void {
        $names = array_column(Json::array(Mcp::result(Mcp::legacy($token, 'tools/list')), 'tools'), 'name');
        $call = Mcp::callTool($token, 'bookstack_my_account_read', []);
    });

    expect($names)->not->toContain('bookstack_my_account_read')
        ->and($names)->toContain('bookstack_system_read')
        ->and($call?->status)->toBe(400)
        ->and(Json::get($call?->json() ?? [], 'error.message'))->toBe('Tool [bookstack_my_account_read] is disabled on this BookStack instance.')
        ->and($call?->body)->not->toContain('HTTP Reader');
    expect(Json::int(Mcp::result(Mcp::callTool($token, 'bookstack_my_account_read', [])), 'structuredContent.id'))
        ->toBe(Fixtures::get()->userId('reader'));
});

it('gives a name in the form of an email address as BookStack records it, in the name field only', function (): void {
    $name = 'http-named-' . bin2hex(random_bytes(4)) . '@example.test';

    DisposableAccount::with(['access-api'], function (DisposableAccount $account) use ($name): void {
        $rest = Fixtures::get()->nativeApi('GET', 'users/' . $account->id)->json();
        $response = Mcp::callTool($account->token(OAuth::READ), 'bookstack_my_account_read', []);
        $result = Mcp::result($response);

        expect(Json::string($rest, 'name'))->toBe($name)
            ->and(Json::string($rest, 'email'))->not->toBe($name)
            ->and(Json::get($result, 'structuredContent'))->toBe(['id' => $account->id, 'name' => $name])
            ->and(json_decode(Json::string($result, 'content.0.text'), true))->toBe(Json::get($result, 'structuredContent'))
            ->and(EmailAddresses::fields($result, $name))->toBe(['content.0.text', 'structuredContent.name'])
            ->and(substr_count($response->body, $name))->toBe(2)
            ->and(EmailAddresses::in($response->body))->toBe([$name]);
    }, $name);
});
