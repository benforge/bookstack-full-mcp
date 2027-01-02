<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\RoutingGateway;
use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\Server;
use BookStackFullMcp\Mcp\ToolFamilies;
use BookStackFullMcp\Tests\Doubles\RecordingTransport;
use BookStackFullMcp\Tests\Http\Support\Json;
use Illuminate\Container\Container;

/**
 * @param list<string> $disabledFamilies
 */
function startedServer(array $disabledFamilies, RecordingTransport $transport): Server
{
    $server = new Server($transport, $disabledFamilies);
    $server->start();

    return $server;
}

/**
 * The tools that tools/list gives, as arrays.
 *
 * @param list<string> $disabledFamilies
 *
 * @return list<array<string, mixed>>
 */
function listedTools(array $disabledFamilies): array
{
    $container = Container::getInstance();
    $container->instance(RoutingGateway::class, new RoutingGateway($container));

    try {
        $context = startedServer($disabledFamilies, new RecordingTransport())->createContext();
    } finally {
        $container->forgetInstance(RoutingGateway::class);
    }

    return array_values($context->tools()->map(static fn ($tool): array => $tool->toArray())->all());
}

/**
 * The JSON-RPC answer of the server to one request.
 *
 * @param list<string> $disabledFamilies
 * @param array<string, mixed> $params
 *
 * @return array<array-key, mixed>
 */
function familyAnswer(array $disabledFamilies, string $method, array $params): array
{
    $container = Container::getInstance();
    $container->instance(RoutingGateway::class, new RoutingGateway($container));

    try {
        $transport = new RecordingTransport();
        startedServer($disabledFamilies, $transport)->handle(json_encode([
            'jsonrpc' => '2.0',
            'id' => 7,
            'method' => $method,
            'params' => $params,
        ], JSON_THROW_ON_ERROR));
    } finally {
        $container->forgetInstance(RoutingGateway::class);
    }

    $answer = json_decode($transport->sent()[0], true, flags: JSON_THROW_ON_ERROR);

    return is_array($answer) ? $answer : [];
}

/**
 * The JSON-RPC answer to a call of the given tool.
 *
 * @param list<string> $disabledFamilies
 *
 * @return array<array-key, mixed>
 */
function callAnswer(array $disabledFamilies, string $tool): array
{
    return familyAnswer($disabledFamilies, 'tools/call', ['name' => $tool, 'arguments' => ['id' => 1]]);
}

/**
 * The server instructions that initialize gives.
 *
 * @param list<string> $disabledFamilies
 */
function serverInstructions(array $disabledFamilies): string
{
    return Json::string(familyAnswer($disabledFamilies, 'initialize', []), 'result.instructions');
}

/**
 * The tool names that a text gives.
 *
 * @return list<string>
 */
function namedTools(string $text): array
{
    preg_match_all('/\bbookstack_\w+/', $text, $matches);

    return array_values(array_unique($matches[0]));
}

/**
 * The description that tools/list gives for one tool.
 *
 * @param list<string> $disabledFamilies
 */
function listedDescription(array $disabledFamilies, string $tool): string
{
    foreach (listedTools($disabledFamilies) as $listed) {
        if (Json::string($listed, 'name') === $tool) {
            return Json::string($listed, 'description');
        }
    }

    throw new RuntimeException('The tool ' . $tool . ' is not listed.');
}

const CHOICES_SENTENCE = 'To choose a role or an account in a permission or owner change, use bookstack_content_permissions_choices_list. It needs mcp:write, not mcp:admin.';

const OWN_ACCOUNT_SENTENCE = 'For the ID and name of the signed-in account, use bookstack_my_account_read.';

/** The disabled families, separated by commas. */
const GUIDED_FAMILIES = [
    'my-account' => 'my-account',
    'content-permissions' => 'content-permissions',
    'write' => 'write',
    'users' => 'users',
    'roles' => 'roles',
    'audit-log' => 'audit-log',
    'admin' => 'admin',
    'users and roles' => 'users,roles',
];

/**
 * The names of the tools that tools/list gives.
 *
 * @param list<string> $disabledFamilies
 *
 * @return list<string>
 */
function listedNames(array $disabledFamilies): array
{
    return array_map(static fn (array $tool): string => Json::string($tool, 'name'), listedTools($disabledFamilies));
}

it('lists all the tools of the catalog when no family is disabled', function (): void {
    $names = array_column(listedTools([]), 'name');

    expect($names)->toBe(array_map(static fn ($entry): string => $entry->operation->toolName, Catalog::entries()));
});

it('lists no tool of a disabled family, and the other tools with the same schema', function (): void {
    $all = listedTools([]);
    $kept = listedTools(['users', 'write']);
    $expected = array_values(array_filter($all, static function (array $tool): bool {
        $entry = Catalog::find(Json::string($tool, 'name'));
        assert($entry !== null);

        return $entry->scope !== 'mcp:write' && !str_starts_with($entry->operation->path, 'users');
    }));
    // Without the write family, the role list description has no referral to the tool to choose.
    $expected = array_map(static fn (array $tool): array => Json::string($tool, 'name') === 'bookstack_roles_list'
        ? array_replace($tool, ['description' => Catalog::find('bookstack_roles_list')->description ?? ''])
        : $tool, $expected);

    expect($kept)->toEqual($expected)
        ->and(count($kept))->toBe(54);
});

it('refuses a call to a disabled tool and names the tool and the instance setting', function (): void {
    $answer = callAnswer(['pages'], 'bookstack_pages_delete');

    expect(Json::int($answer, 'id'))->toBe(7)
        ->and(Json::int($answer, 'error.code'))->toBe(-32602)
        ->and(Json::string($answer, 'error.message'))->toBe('Tool [bookstack_pages_delete] is disabled on this BookStack instance.')
        ->and($answer)->not->toHaveKey('result');
});

it('gives the error that the troubleshoot guide quotes for a disabled tool', function (): void {
    $message = Json::string(callAnswer(['pages'], 'bookstack_pages_delete'), 'error.message');
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/troubleshoot.md');

    expect($guide)->toContain('`' . str_replace('bookstack_pages_delete', '<name>', $message) . '`');
});

it('tells the client first which tools give the account and role IDs, then which tools need mcp:admin', function (): void {
    expect(serverInstructions([]))->toBe(
        OWN_ACCOUNT_SENTENCE . ' ' . CHOICES_SENTENCE
        . ' These tools need mcp:admin: bookstack_users_list, bookstack_users_read, bookstack_users_create, bookstack_users_update, bookstack_users_delete, bookstack_audit_log_list, bookstack_roles_list, bookstack_roles_read, bookstack_roles_create, bookstack_roles_update, bookstack_roles_delete.'
        . ' Tools act on BookStack with the rights of the signed-in account.',
    );
});

it('names in the server instructions each guided tool that the instance lists, and no other tool', function (string $families): void {
    $disabled = explode(',', $families);
    $listed = listedNames($disabled);
    $guided = ['bookstack_my_account_read', 'bookstack_content_permissions_choices_list'];
    foreach (Catalog::entries() as $entry) {
        if ($entry->scope === 'mcp:admin') {
            $guided[] = $entry->operation->toolName;
        }
    }

    $named = namedTools(serverInstructions($disabled));
    sort($named);
    $expected = array_values(array_intersect($guided, $listed));
    sort($expected);

    expect($named)->toBe($expected);
})->with(GUIDED_FAMILIES);

it('keeps only the rights sentence in the server instructions when every family is disabled', function (): void {
    expect(serverInstructions(ToolFamilies::names()))->toBe('Tools act on BookStack with the rights of the signed-in account.');
});

it('starts the descriptions of the role and account lists with the tools to choose a role or an account', function (): void {
    expect(listedDescription([], 'bookstack_roles_list'))
        ->toBe(CHOICES_SENTENCE . ' ' . Catalog::find('bookstack_roles_list')?->description)
        ->and(listedDescription([], 'bookstack_users_list'))
        ->toBe(CHOICES_SENTENCE . ' ' . OWN_ACCOUNT_SENTENCE . ' ' . Catalog::find('bookstack_users_list')?->description);
});

it('names in the descriptions of the role and account lists only the tools that the instance lists', function (string $families): void {
    $disabled = explode(',', $families);
    $listed = listedNames($disabled);
    $descriptions = '';

    foreach (array_intersect(['bookstack_roles_list', 'bookstack_users_list'], $listed) as $tool) {
        $description = listedDescription($disabled, $tool);
        $catalogDescription = Catalog::find($tool)->description ?? '';
        expect(substr($description, -strlen($catalogDescription)))->toBe($catalogDescription);
        $descriptions .= $description . ' ';
    }

    expect(array_diff(namedTools($descriptions), $listed))->toBe([]);
})->with(GUIDED_FAMILIES);

it('keeps the tool to choose in the account list description when only the own account tool is disabled', function (): void {
    expect(listedDescription(['my-account'], 'bookstack_users_list'))
        ->toBe(CHOICES_SENTENCE . ' ' . Catalog::find('bookstack_users_list')?->description);
});
