<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\RoutingGateway;
use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Mcp\Server;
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
 * The JSON-RPC answer to a call of the given tool.
 *
 * @param list<string> $disabledFamilies
 *
 * @return array<array-key, mixed>
 */
function callAnswer(array $disabledFamilies, string $tool): array
{
    $container = Container::getInstance();
    $container->instance(RoutingGateway::class, new RoutingGateway($container));

    try {
        $transport = new RecordingTransport();
        startedServer($disabledFamilies, $transport)->handle(json_encode([
            'jsonrpc' => '2.0',
            'id' => 7,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => ['id' => 1]],
        ], JSON_THROW_ON_ERROR));
    } finally {
        $container->forgetInstance(RoutingGateway::class);
    }

    $answer = json_decode($transport->sent()[0], true, flags: JSON_THROW_ON_ERROR);

    return is_array($answer) ? $answer : [];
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

        return $entry->scope !== 'mcp:write' && ! str_starts_with($entry->operation->path, 'users');
    }));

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
