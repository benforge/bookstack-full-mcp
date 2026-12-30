<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Script;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

it('preserves the request context and separates route, query, JSON and file arguments', function (): void {
    $fixtures = Fixtures::get();
    $result = (new PendingProcess(new Factory()))->run([
        'php',
        __DIR__ . '/Probes/routing.php',
        $fixtures->instancePath(),
        (string) $fixtures->userId('writer'),
        (string) $fixtures->pageId('writer_only'),
    ]);

    expect($result->exitCode())->toBe(0, $result->errorOutput());
    expect(json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'read' => [
            'uri' => '/api/probe/42?id=3&page=2',
            'query' => ['id' => '3', 'page' => '2'],
            'accept' => 'application/json',
            'address' => '192.0.2.41',
            'facade' => true,
            'middleware' => [true, true],
        ],
        'restored' => true,
        'write' => ['query' => [], 'body' => ['name' => 'Report'], 'file' => true],
        'stream' => '',
        'exportStatus' => 200,
    ]);
});

/**
 * Writes the same role through REST and through the tool, with the same
 * X-Forwarded-For header. Returns the address that BookStack logged for each.
 *
 * @return array{rest: string, tool: string}
 */
function loggedAddresses(string $forwarded): array
{
    $fixtures = Fixtures::get();
    $token = OAuth::issue('rolemanager', 'mcp:read mcp:admin')->accessToken;
    $header = ['X-Forwarded-For' => $forwarded];
    $name = 'Address ' . bin2hex(random_bytes(4));
    $rest = Http::json('POST', $fixtures->baseUrl() . '/api/roles', ['display_name' => $name], $fixtures->nativeHeaders('rolemanager') + $header);
    $tool = Mcp::result(Mcp::legacy($token, 'tools/call', ['name' => 'bookstack_roles_create', 'arguments' => (object) ['display_name' => $name]], Mcp::CURRENT, $header));
    expect($rest->status)->toBe(200)
        ->and(Json::get($tool, 'isError'))->toBeFalse();
    $ids = [Json::int($rest->json(), 'id'), Json::int($tool, 'structuredContent.id')];
    $addresses = array_map(static function (int $id) use ($fixtures, $name): string {
        $log = $fixtures->nativeApi('GET', 'audit-log?' . http_build_query(['filter' => ['detail' => "($id) $name"]]));
        expect($fixtures->nativeApi('DELETE', 'roles/' . $id)->status)->toBe(204);

        return Json::string($log->json(), 'data.0.ip');
    }, $ids);

    return ['rest' => $addresses[0], 'tool' => $addresses[1]];
}

/** @param Closure(): void $check */
function withTrustedProxy(Closure $check): void
{
    $fixtures = Fixtures::get();
    $address = Http::useNewSourceAddress();
    $file = $fixtures->instancePath() . '/.env';
    $original = (string) file_get_contents($file);
    file_put_contents($file, $original . "APP_PROXIES=$address\n");

    try {
        $check();
    } finally {
        file_put_contents($file, $original);
    }
}

it('logs the address of the client that a trusted proxy forwards, as REST does', function (): void {
    withTrustedProxy(static function (): void {
        expect(loggedAddresses('203.0.113.7'))->toBe(['rest' => '203.0.113.7', 'tool' => '203.0.113.7']);
    });
});

it('limits tool calls per client address behind a trusted proxy', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::issue('writer', OAuth::READ)->accessToken;
    $params = ['name' => 'bookstack_books_read', 'arguments' => ['id' => $fixtures->bookId()]];
    $read = static fn (string $ip): array => Mcp::result(Mcp::legacy($token, 'tools/call', $params, Mcp::CURRENT, ['X-Forwarded-For' => $ip]));
    $client = '203.0.113.8';
    $limit = static fn (string $action): string => Script::run('api-limit.php', [$fixtures->instancePath(), $client, $action]);

    withTrustedProxy(static function () use ($client, $limit, $read, $fixtures): void {
        $limit('fill');
        try {
            $limited = $read($client);
            expect(Json::get($limited, 'isError'))->toBeTrue()
                ->and(Json::get($limited, 'structuredContent'))->toBeNull()
                ->and(Json::string($limited, 'content.0.text'))->toStartWith('BookStack returned HTTP 429: ');
            $other = $read('203.0.113.9');
            expect(Json::get($other, 'isError'))->toBeFalse()
                ->and(Json::int($other, 'structuredContent.id'))->toBe($fixtures->bookId());
        } finally {
            $limit('clear');
        }
    });
});

it('ignores X-Forwarded-For from a client that is not a trusted proxy, as REST does', function (): void {
    $address = Http::useNewSourceAddress();

    expect(loggedAddresses('203.0.113.7'))->toBe(['rest' => $address, 'tool' => $address]);
});
