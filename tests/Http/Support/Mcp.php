<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

/**
 * Sends JSON-RPC messages to the MCP endpoint with one of the three planned profiles.
 *
 * Profiles 2025-11-25 and 2025-06-18 use the initialize handshake.
 * Profile 2026-07-28 sends the version and capabilities in each request.
 */
final class Mcp
{
    public const string MODERN = '2026-07-28';

    public const string CURRENT = '2025-11-25';

    public const string CODEX = '2025-06-18';

    private static int $id = 0;

    /**
     * @return array<array-key, mixed>
     */
    public static function result(HttpResponse $response): array
    {
        expect($response->status)->toBe(200);

        return Json::array($response->json(), 'result');
    }

    public static function url(): string
    {
        return Fixtures::get()->resource();
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $headers
     */
    public static function legacy(?string $token, string $method, array $params = [], string $version = self::CURRENT, array $headers = []): HttpResponse
    {
        if ($method !== 'initialize') {
            $headers += ['MCP-Protocol-Version' => $version];
        }

        if ($token !== null) {
            $headers += ['Authorization' => 'Bearer ' . $token];
        }

        $message = ['jsonrpc' => '2.0', 'id' => ++self::$id, 'method' => $method];

        if ($params !== []) {
            $message['params'] = $params;
        }

        return Http::json('POST', self::url(), $message, $headers);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $headers
     */
    public static function modern(?string $token, string $method, array $params = [], array $headers = []): HttpResponse
    {
        $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion' => self::MODERN,
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
            'io.modelcontextprotocol/clientInfo' => ['name' => 'bookstack-full-mcp-http-tests', 'version' => '0.0.0'],
        ];

        $headers += [
            'MCP-Protocol-Version' => self::MODERN,
            'Mcp-Method' => $method,
        ];

        // The Mcp-Name header gives the name, or the URI of resources/read.
        $name = $method === 'resources/read' ? ($params['uri'] ?? null) : ($params['name'] ?? null);
        if (is_string($name)) {
            $headers += ['Mcp-Name' => $name];
        }

        if ($token !== null) {
            $headers += ['Authorization' => 'Bearer ' . $token];
        }

        return Http::json('POST', self::url(), ['jsonrpc' => '2.0', 'id' => ++self::$id, 'method' => $method, 'params' => $params], $headers);
    }

    public static function initialize(?string $token, string $version): HttpResponse
    {
        return self::legacy($token, 'initialize', [
            'protocolVersion' => $version,
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'bookstack-full-mcp-http-tests', 'version' => '0.0.0'],
        ], $version);
    }

    /**
     * Sends a JSON-RPC notification, a message without an id, with a handshake profile.
     */
    public static function notify(string $token, string $method, string $version): HttpResponse
    {
        return Http::json('POST', self::url(), ['jsonrpc' => '2.0', 'method' => $method], [
            'MCP-Protocol-Version' => $version,
            'Authorization' => 'Bearer ' . $token,
        ]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function callTool(string $token, string $name, array $arguments, string $profile = self::CURRENT): HttpResponse
    {
        $params = ['name' => $name, 'arguments' => (object) $arguments];

        return $profile === self::MODERN
            ? self::modern($token, 'tools/call', $params)
            : self::legacy($token, 'tools/call', $params, $profile);
    }
}
